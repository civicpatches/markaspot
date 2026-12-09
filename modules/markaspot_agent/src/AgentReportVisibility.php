<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Utility\Html;
use Drupal\Core\Access\AccessManagerInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\EntityReferenceFieldItemListInterface;
use Drupal\Core\Session\AccountSwitcherInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\group\Entity\GroupInterface;
use Drupal\markaspot_agent\Cache\UncachedReads;
use Drupal\markaspot_agent\Enum\Cause;
use Drupal\markaspot_group\Service\JurisdictionHierarchyResolverInterface;
use Drupal\markaspot_group\Service\WorkspaceVisibilityInterface;
use Drupal\markaspot_nuxt\Service\FeatureScopeResolver;
use Drupal\markaspot_open311\Plugin\rest\resource\GeoreportRequestIndexResource;
use Drupal\markaspot_open311\Service\GeoreportProcessorServiceInterface;
use Drupal\markaspot_open311\Service\StatusClassifier;
use Drupal\media\MediaInterface;
use Drupal\node\NodeInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Determines report ownership and anonymous access for the agent.
 */
final class AgentReportVisibility {

  private const PUBLIC_LIST_ROUTE = 'rest.georeport_request_index_resource.GET.json';
  public const MAX_PHOTO_DESCRIPTIONS = 3;
  public const MAX_PHOTO_DESCRIPTION_LENGTH = 500;
  private const GENERIC_ALT_TEXTS = [
    'documented situation as per description',
    'dokumentierte situation gemäß beschreibung',
  ];

  /**
   * Constructs the agent's report visibility service.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly Connection $database,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly JurisdictionHierarchyResolverInterface $hierarchy,
    private readonly JurisdictionHierarchyResolverInterface $publicHierarchy,
    private readonly WorkspaceVisibilityInterface $visibility,
    private readonly GeoreportProcessorServiceInterface $georeport,
    private readonly AccountSwitcherInterface $accountSwitcher,
    private readonly RequestStack $requests,
    private readonly StatusClassifier $statuses,
    private readonly FeatureScopeResolver $features,
    private readonly AccessManagerInterface $access,
    private readonly TimeInterface $time,
  ) {}

  /**
   * Resolves the root of a Drupal jurisdiction from its current parent chain.
   */
  public function rootOfArea(int $area): ?int {
    return UncachedReads::run(function () use ($area): ?int {
      $this->hierarchy->resetCache();
      $groups = $this->loadAreaChains([$area]);
      return isset($groups[$area]) ? $this->hierarchy->getRootJurisdictionId($area) : NULL;
    });
  }

  /**
   * Binds the city and checks the report's visibility.
   *
   * @return array{city: ?int, reason: ?\Drupal\markaspot_agent\Enum\Cause}
   *   The established city, if safe to use, and the visibility failure.
   */
  public function assess(int $report, ?int $city = NULL): array {
    $result = $this->inspect([$report], $city)[$report];
    return ['city' => $result['city'], 'reason' => $result['reason']];
  }

  /**
   * Compares the agent's visibility rule with the anonymous GeoReport list.
   *
   * @return array{agent_count: int, georeport_count: int, agent_only: list<int>, georeport_only: list<int>}
   *   Counts and sorted node IDs on either side of the difference.
   */
  public function compareWithGeoReport(int $city, GeoreportRequestIndexResource $list): array {
    if ($city <= 0 || $this->rootOfArea($city) !== $city) {
      throw new \InvalidArgumentException('An existing root city is required.');
    }

    $parameters = ['jurisdiction_id' => $city];
    $request = Request::create('/georeport/v2/requests.json', 'GET', $parameters + ['meta' => 'true']);
    return UncachedReads::run(fn () => $this->asAnonymous(function (AnonymousUserSession $anonymous) use ($parameters, $city, $list, $request): array {
      $this->publicHierarchy->resetCache();
      $georeport = [];
      if ($this->access->checkNamedRoute(self::PUBLIC_LIST_ROUTE, [], $anonymous)) {
        $georeport = $this->readGeoReportNodeIds($list, $request, $parameters, $anonymous);
      }

      // Start before the list-specific filters so the agent can also surface
      // an ID that the list excludes.
      $candidates = $this->georeport->createNodeQuery($parameters, $anonymous)->execute();
      $agent = [];
      foreach (array_chunk(array_map('intval', $candidates), 100) as $batch) {
        foreach ($this->inspect($batch, $city) as $id => $decision) {
          if ($decision['reason'] === NULL) {
            $agent[] = $id;
          }
        }
      }

      sort($agent, SORT_NUMERIC);
      sort($georeport, SORT_NUMERIC);
      return [
        'agent_count' => count($agent),
        'georeport_count' => count($georeport),
        'agent_only' => array_values(array_diff($agent, $georeport)),
        'georeport_only' => array_values(array_diff($georeport, $agent)),
      ];
    }, $request));
  }

  /**
   * Reads all anonymous list pages and resolves their public IDs to node IDs.
   *
   * @return list<int>
   *   The node IDs represented in the list response.
   */
  private function readGeoReportNodeIds(GeoreportRequestIndexResource $list, Request $request, array $parameters, AnonymousUserSession $anonymous): array {
    $ids = [];
    $offset = 0;
    $bundle = $this->configFactory->get('markaspot_open311.settings')->get('bundle') ?? 'service_request';
    do {
      $request->query->set('offset', $offset);
      $page = $list->get();
      $requestIds = array_column($page['requests'], 'service_request_id');
      if ($requestIds !== []) {
        $matches = $this->georeport->createNodeQuery($parameters, $anonymous)
          ->condition('type', $bundle)
          ->condition('request_id', $requestIds, 'IN')
          ->execute();
        $matches = array_fill_keys(array_map('intval', $matches), TRUE);
        if (count($matches) !== count($requestIds) || array_intersect_key($matches, $ids) !== []) {
          throw new \UnexpectedValueException('GeoReport request IDs could not be mapped uniquely to node IDs.');
        }
        $ids += $matches;
      }
      $offset += $page['meta']['limit'];
    } while ($offset < $page['meta']['total']);

    return array_keys($ids);
  }

  /**
   * Resolves visibility for the default report just written by the outer save.
   *
   * @return array{city: ?int, reason: ?\Drupal\markaspot_agent\Enum\Cause, body_denied: bool}
   *   The final root, any visibility failure, and a separate field denial.
   */
  public function assessSavedReport(NodeInterface $node): array {
    $result = $this->inspect([(int) $node->id()], NULL, $node)[(int) $node->id()];
    $bodyDenied = $result['reason'] === NULL && !$this->canViewBody($node);
    return [
      'city' => $result['city'],
      'reason' => $bodyDenied ? Cause::NotPublic : $result['reason'],
      'body_denied' => $bodyDenied,
    ];
  }

  /**
   * Checks the anonymous field grant without reading the original body.
   */
  public function canViewBody(NodeInterface $node): bool {
    return $this->asAnonymous(static fn (AnonymousUserSession $anonymous): bool =>
      $node->hasField('body') && $node->getUntranslated()->get('body')->access('view', $anonymous));
  }

  /**
   * Reads the formatted public address when anonymous field access permits it.
   */
  public function publicAddress(NodeInterface $node): ?string {
    $node = $node->getUntranslated();
    return $this->asAnonymous(static function (AnonymousUserSession $anonymous) use ($node): ?string {
      if (!$node->hasField('field_address') || $node->get('field_address')->isEmpty()) {
        return NULL;
      }
      $field = $node->get('field_address');
      if (!$field->access('view', $anonymous)) {
        return NULL;
      }
      $item = $field->first();
      if ($item === NULL) {
        return NULL;
      }
      $line1 = trim((string) ($item->get('address_line1')->getValue() ?? ''));
      $postal = trim((string) ($item->get('postal_code')->getValue() ?? ''));
      $locality = trim((string) ($item->get('locality')->getValue() ?? ''));
      $cityPart = trim($postal . ' ' . $locality);
      $parts = array_values(array_filter([$line1, $cityPart], static fn (string $part): bool => $part !== ''));
      return $parts === [] ? NULL : implode(', ', $parts);
    });
  }

  /**
   * Reads privacy-clean, anonymously visible photo findings for a report.
   *
   * @return list<string>
   *   Up to 3 deduplicated plain-text photo descriptions.
   */
  public function publicPhotoDescriptions(NodeInterface $node): array {
    $node = $node->getUntranslated();
    return UncachedReads::run(fn (): array => $this->asAnonymous(static function (AnonymousUserSession $anonymous) use ($node): array {
      if (!$node->hasField('field_request_media') || $node->get('field_request_media')->isEmpty()) {
        return [];
      }
      $field = $node->get('field_request_media');
      if (!$field instanceof EntityReferenceFieldItemListInterface || !$field->access('view', $anonymous)) {
        return [];
      }
      $langcode = strtolower($node->language()->getId());
      $descriptions = [];
      $seen = [];
      foreach ($field->referencedEntities() as $entity) {
        if (!$entity instanceof MediaInterface) {
          continue;
        }
        $media = $entity->getUntranslated();
        if (!$media->isPublished() || !$media->access('view', $anonymous)) {
          continue;
        }
        if (self::mediaHasPrivacyHold($media)) {
          continue;
        }
        $text = self::extractMediaPhotoText($media, $anonymous, $langcode);
        if ($text === NULL || isset($seen[$text])) {
          continue;
        }
        $seen[$text] = TRUE;
        $descriptions[] = $text;
        if (count($descriptions) >= self::MAX_PHOTO_DESCRIPTIONS) {
          break;
        }
      }
      return $descriptions;
    }));
  }

  /**
   * Checks whether a media item carries any persisted or raw privacy hold.
   */
  public static function mediaHasPrivacyHold(MediaInterface $media): bool {
    if ($media->hasField('field_ai_privacy_flag') && (bool) $media->get('field_ai_privacy_flag')->value) {
      return TRUE;
    }
    if ($media->hasField('field_ai_privacy_issues')
      && trim((string) $media->get('field_ai_privacy_issues')->value) !== '') {
      return TRUE;
    }
    if ($media->hasField('field_ai_metadata') && !$media->get('field_ai_metadata')->isEmpty()) {
      $raw = trim((string) $media->get('field_ai_metadata')->value);
      if ($raw !== '') {
        $meta = json_decode($raw, TRUE);
        // Fail closed when persisted AI metadata cannot be decoded as JSON.
        if (!is_array($meta) || self::metadataHasPrivacyFlag($meta)) {
          return TRUE;
        }
      }
    }
    return FALSE;
  }

  /**
   * Checks raw vision and intake-screening privacy markers in AI metadata.
   *
   * @param array<string, mixed> $meta
   *   Decoded JSON metadata from field_ai_metadata.
   */
  private static function metadataHasPrivacyFlag(array $meta): bool {
    if (!empty($meta['privacy_flag']) || !empty($meta['privacy_issues'])) {
      return TRUE;
    }
    if (isset($meta['privacy_image_flags']) && is_array($meta['privacy_image_flags'])
      && array_filter($meta['privacy_image_flags']) !== []) {
      return TRUE;
    }
    $intake = $meta['intake_suggestions'] ?? NULL;
    if (!is_array($intake)) {
      return FALSE;
    }
    if (!empty($intake['privacy_flag']) || !empty($intake['privacy_issues'])) {
      return TRUE;
    }
    return isset($intake['privacy_image_flags']) && is_array($intake['privacy_image_flags'])
      && array_filter($intake['privacy_image_flags']) !== [];
  }

  /**
   * Extracts a clean factual photo description from public media fields.
   */
  private static function extractMediaPhotoText(MediaInterface $media, AnonymousUserSession $anonymous, string $langcode): ?string {
    if ($media->hasField('field_ai_metadata')
      && !$media->get('field_ai_metadata')->isEmpty()
      && $media->get('field_ai_metadata')->access('view', $anonymous)) {
      $meta = json_decode((string) $media->get('field_ai_metadata')->value, TRUE);
      if (is_array($meta)) {
        $fromMeta = self::extractDescriptionFromMetadata($meta, $langcode);
        if ($fromMeta !== NULL) {
          return $fromMeta;
        }
      }
    }
    if ($media->hasField('field_media_image')
      && !$media->get('field_media_image')->isEmpty()
      && $media->get('field_media_image')->access('view', $anonymous)) {
      $item = $media->get('field_media_image')->first();
      if ($item !== NULL && $item->getDataDefinition()->getPropertyDefinition('alt') !== NULL) {
        $alt = self::cleanPhotoText((string) ($item->get('alt')->getValue() ?? ''));
        if ($alt !== NULL && !in_array(mb_strtolower($alt, 'UTF-8'), self::GENERIC_ALT_TEXTS, TRUE)
          && !preg_match('/\A[A-Za-z0-9._-]+\.(?:jpe?g|png|webp|heic|gif)\z/i', $alt)) {
          return $alt;
        }
      }
    }
    return NULL;
  }

  /**
   * Reads factual description keys from decoded vision metadata.
   *
   * @param array<string, mixed> $meta
   *   Decoded JSON metadata from field_ai_metadata.
   * @param string $langcode
   *   Lowercase original language code of the report.
   */
  private static function extractDescriptionFromMetadata(array $meta, string $langcode): ?string {
    $containers = [];
    if (isset($meta['intake_suggestions']) && is_array($meta['intake_suggestions'])) {
      $containers[] = $meta['intake_suggestions'];
    }
    $containers[] = $meta;
    $preferredKeys = ['description'];
    if ($langcode !== '' && preg_match('/\A[a-z]{2}(?:-[a-z]{2})?\z/', $langcode)) {
      $preferredKeys[] = 'description_' . $langcode;
    }
    foreach ($containers as $source) {
      foreach ($preferredKeys as $key) {
        if (isset($source[$key]) && is_string($source[$key])) {
          $clean = self::cleanPhotoText($source[$key]);
          if ($clean !== NULL) {
            return $clean;
          }
        }
      }
    }
    foreach ($containers as $source) {
      foreach ($source as $key => $value) {
        if (is_string($key) && is_string($value) && preg_match('/\Adescription_[a-z]{2}(?:-[a-z]{2})?\z/', $key)) {
          $clean = self::cleanPhotoText($value);
          if ($clean !== NULL) {
            return $clean;
          }
        }
      }
    }
    return NULL;
  }

  /**
   * Normalizes and bounds plain-text photo findings.
   */
  private static function cleanPhotoText(string $raw): ?string {
    $plain = Html::decodeEntities(strip_tags($raw));
    $normalized = trim((string) preg_replace('/\s+/u', ' ', $plain));
    if ($normalized === '') {
      return NULL;
    }
    return mb_substr($normalized, 0, self::MAX_PHOTO_DESCRIPTION_LENGTH, 'UTF-8');
  }

  /**
   * Checks the city's current product setting before text can be sent.
   */
  public function allowsTextProcessing(int $city): bool {
    return $this->areaAllowsTextProcessing($city, $city);
  }

  /**
   * Rechecks the effective AI setting for the report about to be sent.
   */
  public function allowsReportTextProcessing(NodeInterface $report, int $city): bool {
    $area = $report->hasField('field_jurisdiction') ? (int) $report->get('field_jurisdiction')->target_id : 0;
    return $this->areaAllowsTextProcessing($area, $city);
  }

  /**
   * Reads current hierarchy and feature fields for the addressed area.
   */
  private function areaAllowsTextProcessing(int $area, int $city): bool {
    return UncachedReads::run(function () use ($area, $city): bool {
      $this->hierarchy->resetCache();
      $this->publicHierarchy->resetCache();
      $groups = $this->loadAreaChains([$area]);
      return isset($groups[$area]) && $this->hierarchy->getRootJurisdictionId($area) === $city
        && $this->features->isEnabledEffective('aiProcessing', $groups[$area], FALSE);
    });
  }

  /**
   * Reads only the original-language body of a visible, open report.
   *
   * @return array{city: ?int, reason: ?\Drupal\markaspot_agent\Enum\Cause, text: ?string}
   *   The city, failure reason, and text when processing can read it.
   */
  public function readText(int $report, int $city): array {
    $result = $this->readReport($report, $city);
    return ['city' => $result['city'], 'reason' => $result['reason'], 'text' => $result['text']];
  }

  /**
   * Returns the same fresh report used for the anonymous body read.
   *
   * @return array{city: ?int, reason: ?\Drupal\markaspot_agent\Enum\Cause, text: ?string, report: ?\Drupal\node\NodeInterface, body_denied: bool}
   *   The accessible report and text, or the cause and whether only the body
   *   was inaccessible on an otherwise public, open report.
   */
  public function readReport(int $report, int $city): array {
    $result = $this->inspect([$report], $city)[$report];
    $reason = $result['reason'];
    $node = $result['report'];
    $text = NULL;
    $bodyDenied = FALSE;
    if ($reason === NULL && $node !== NULL) {
      if ($this->isClosedStatus($this->statusId($node))) {
        $reason = Cause::ReportClosed;
      }
      else {
        $text = $this->asAnonymous(static function (AnonymousUserSession $anonymous) use ($node): ?string {
          if (!$node->hasField('body')) {
            return NULL;
          }
          $body = $node->get('body');
          if (!$body->access('view', $anonymous)) {
            return NULL;
          }
          return self::bodyText($node);
        });
        if ($text === NULL) {
          $reason = Cause::NotPublic;
          $bodyDenied = TRUE;
        }
      }
    }
    return [
      'city' => $result['city'],
      'reason' => $reason,
      'text' => $text,
      'report' => $reason === NULL ? $node : NULL,
      'body_denied' => $bodyDenied,
    ];
  }

  /**
   * Normalizes the original body for access-checked reads and save comparison.
   *
   * Callers must establish anonymous visibility before using it as check input.
   */
  public static function bodyText(NodeInterface $node): string {
    $node = $node->getUntranslated();
    if (!$node->hasField('body')) {
      return '';
    }
    $body = $node->get('body');
    return self::normalizeBodyText((string) $body->value, $body->format);
  }

  /**
   * Normalizes body values also read directly from the default revision.
   */
  public static function normalizeBodyText(string $value, ?string $format): string {
    return $format === 'plain_text' ? $value : trim(Html::decodeEntities(strip_tags($value)));
  }

  /**
   * Checks visibility and status before delivering an open proposal.
   *
   * @param list<int> $reports
   *   Candidate report IDs from the proposal store.
   * @param int $city
   *   The recorded root jurisdiction.
   *
   * @return array<int, array{report: ?\Drupal\node\NodeInterface, reason: ?\Drupal\markaspot_agent\Enum\Cause}>
   *   Eligible reports and the applicable visibility or status cause.
   */
  public function assessProposals(array $reports, int $city): array {
    $eligible = [];
    foreach ($this->assessProposalContext($reports, $city) as $id => $current) {
      $eligible[$id] = [
        'report' => $current['reason'] === NULL ? $current['report'] : NULL,
        'reason' => $current['reason'],
      ];
    }
    return $eligible;
  }

  /**
   * Assesses the report for a decision or a system end, including reason facts.
   *
   * @param list<int> $reports
   *   Candidate report IDs from the proposal store.
   * @param int $city
   *   The recorded root jurisdiction.
   *
   * @return array<int, array{report: ?\Drupal\node\NodeInterface, city: ?int, reason: ?\Drupal\markaspot_agent\Enum\Cause}>
   *   The current reports, actual roots and any visibility or status failure.
   */
  public function assessProposalContext(array $reports, int $city): array {
    $decisions = [];
    $closedStatuses = [];
    foreach ($this->inspect($reports, $city, currentProposal: TRUE) as $id => $result) {
      $report = $result['report'];
      if ($result['reason'] !== NULL || $report === NULL) {
        $reason = match (TRUE) {
          $result['root'] !== NULL && $result['root'] !== $city => Cause::DifferentCity,
          $report !== NULL && !$report->isPublished() => Cause::Unpublished,
          default => Cause::NoLongerVisible,
        };
        $decisions[$id] = ['report' => $report, 'city' => $result['root'], 'reason' => $reason];
        continue;
      }
      $status = $this->statusId($report);
      $closed = $closedStatuses[$status] ??= $this->isClosedStatus($status);
      $decisions[$id] = [
        'report' => $report,
        'city' => $result['root'],
        'reason' => $closed ? Cause::ReportClosed : NULL,
      ];
    }
    return $decisions;
  }

  /**
   * Reads the current reports and evaluates the same rule for every candidate.
   *
   * @param list<int> $ids
   *   The candidate report IDs.
   * @param int|null $expectedCity
   *   The Drupal-recorded city to require, or NULL to establish the city.
   * @param \Drupal\node\NodeInterface|null $saved
   *   The current default report on the save path, if already loaded.
   * @param bool $currentProposal
   *   Whether the check concerns current proposal state, including edits made
   *   after a long-running cron request began.
   *
   * @return array<int, array{city: ?int, root: ?int, reason: ?\Drupal\markaspot_agent\Enum\Cause, report: ?\Drupal\node\NodeInterface}>
   *   The visibility decision and current untranslated report for each ID.
   */
  private function inspect(array $ids, ?int $expectedCity, ?NodeInterface $saved = NULL, bool $currentProposal = FALSE): array {
    return UncachedReads::run(fn () => $this->inspectCurrent($ids, $expectedCity, $saved, $currentProposal));
  }

  /**
   * Evaluates the product's public projection using current report fields.
   *
   * @param list<int> $ids
   *   The candidate report IDs.
   * @param int|null $expectedCity
   *   The required root, or NULL to establish the root.
   * @param \Drupal\node\NodeInterface|null $saved
   *   The current default report on the save path, if already loaded.
   * @param bool $currentProposal
   *   Whether to include edits made after the request began.
   *
   * @return array<int, array{city: ?int, root: ?int, reason: ?\Drupal\markaspot_agent\Enum\Cause, report: ?\Drupal\node\NodeInterface}>
   *   The visibility decision and current untranslated report for each ID.
   */
  private function inspectCurrent(array $ids, ?int $expectedCity, ?NodeInterface $saved, bool $currentProposal): array {
    if ($ids === []) {
      return [];
    }
    $this->hierarchy->resetCache();
    if ($saved === NULL) {
      $storage = $this->entityTypeManager->getStorage('node');
      $reports = $storage->loadMultiple($ids);
    }
    else {
      $reports = [(int) $saved->id() => $saved];
    }
    $relatedAreas = $this->relatedAreas($ids);

    $areasByReport = [];
    $allAreas = [];
    foreach ($reports as $id => $report) {
      if (!$report instanceof NodeInterface || $report->bundle() !== 'service_request') {
        continue;
      }
      $report = $report->getUntranslated();
      $reports[$id] = $report;
      if (!$report->hasField('field_jurisdiction') || $report->get('field_jurisdiction')->isEmpty()) {
        continue;
      }
      $fieldAreas = array_map('intval', array_column($report->get('field_jurisdiction')->getValue(), 'target_id'));
      $areas = array_values(array_unique([...$fieldAreas, ...($relatedAreas[$id] ?? [])]));
      $areasByReport[$id] = $areas;
      $allAreas += array_fill_keys($areas, TRUE);
    }

    $groups = $this->loadAreaChains(array_keys($allAreas));
    foreach (array_keys($groups) as $area) {
      $this->visibility->resetCache($area);
    }
    $results = [];
    $queryIds = [];
    foreach ($ids as $id) {
      $report = $reports[$id] ?? NULL;
      if (!$report instanceof NodeInterface || $report->bundle() !== 'service_request') {
        $results[$id] = ['city' => NULL, 'root' => NULL, 'reason' => Cause::NotPublic, 'report' => NULL];
        continue;
      }
      $areas = $areasByReport[$id] ?? [];
      $city = NULL;
      $root = NULL;
      $reason = Cause::AmbiguousArea;
      if ($areas !== []) {
        $roots = array_values(array_unique(array_map(
          fn (int $area): ?int => isset($groups[$area]) ? $this->hierarchy->getRootJurisdictionId($area) : NULL,
          $areas,
        )));
        $root = count($roots) === 1 ? $roots[0] : NULL;
        if ($root !== NULL && ($expectedCity === NULL || $expectedCity === $root)) {
          $city = $root;
          $reason = $this->areaVisibility($report, $areas);
          if ($reason === NULL) {
            $queryIds[$city][] = $id;
          }
        }
      }
      $results[$id] = ['city' => $city, 'root' => $root, 'reason' => $reason, 'report' => $report];
    }

    if ($queryIds !== []) {
      $this->publicHierarchy->resetCache();
      // GeoReport's exclusive cutoff represents the start of a list request.
      // Save and proposal paths use the cutoff of a fresh list request,
      // including a report committed in the current second.
      $cutoff = $this->time->getRequestTime();
      if ($saved !== NULL || $currentProposal) {
        $cutoff = max($cutoff, $this->time->getCurrentTime() + 1);
      }
      $visible = $this->asAnonymous(function (AnonymousUserSession $anonymous) use ($queryIds, $cutoff): array {
        if (!$this->access->checkNamedRoute(self::PUBLIC_LIST_ROUTE, [], $anonymous)) {
          return [];
        }
        $bundle = $this->configFactory->get('markaspot_open311.settings')->get('bundle') ?? 'service_request';
        $matches = [];
        foreach ($queryIds as $city => $candidates) {
          $found = $this->georeport->createNodeQuery(['jurisdiction_id' => $city], $anonymous)
            ->condition('type', $bundle)
            ->condition('changed', $cutoff, '<')
            ->condition('nid', $candidates, 'IN')->execute();
          // Entity queries can key results by revision ID.
          $matches += array_fill_keys((array) $found, TRUE);
        }
        return $matches;
      });
      foreach ($queryIds as $candidates) {
        foreach ($candidates as $id) {
          if (!isset($visible[$id])) {
            $results[$id]['reason'] = Cause::NotPublic;
          }
        }
      }
    }
    return $results;
  }

  /**
   * Reads jurisdiction relationships without Group's per-entity cache.
   *
   * @param list<int> $ids
   *   The report IDs.
   *
   * @return array<int, list<int>>
   *   The jurisdiction group IDs for each related report.
   */
  private function relatedAreas(array $ids): array {
    $type = $this->configFactory->get('markaspot_open311.settings')->get('jurisdiction_group_type') ?: 'jur';
    $rows = $this->database->select('group_relationship_field_data', 'relationship')
      ->fields('relationship', ['entity_id', 'gid'])
      ->condition('entity_id', $ids, 'IN')
      ->condition('plugin_id', 'group_node:service_request')
      ->condition('group_type', $type)
      ->distinct()
      ->execute();
    $areas = [];
    foreach ($rows as $row) {
      $areas[(int) $row->entity_id][] = (int) $row->gid;
    }
    return $areas;
  }

  /**
   * Refreshes the starting groups and the parents that the resolvers will use.
   *
   * @param list<int> $ids
   *   The starting jurisdiction IDs.
   *
   * @return array<int, \Drupal\group\Entity\GroupInterface>
   *   The groups loaded from storage for this evaluation.
   */
  private function loadAreaChains(array $ids): array {
    $storage = $this->entityTypeManager->getStorage('group');
    $groups = [];
    $seen = [];
    $ids = array_values(array_unique($ids));
    while ($ids !== []) {
      $seen += array_fill_keys($ids, TRUE);
      $level = $storage->loadMultiple($ids);
      $ids = [];
      foreach ($level as $id => $group) {
        if (!$group instanceof GroupInterface) {
          continue;
        }
        $groups[$id] = $group;
        if ($group->hasField('field_parent_jurisdiction') && !$group->get('field_parent_jurisdiction')->isEmpty()) {
          $parent = (int) $group->get('field_parent_jurisdiction')->target_id;
          if (!isset($seen[$parent])) {
            $ids[$parent] = $parent;
          }
        }
      }
    }
    return $groups;
  }

  /**
   * Checks publication and every workspace on each established path.
   *
   * @param \Drupal\node\NodeInterface $report
   *   The report.
   * @param list<int> $areas
   *   The report's areas with known paths to its city.
   */
  private function areaVisibility(NodeInterface $report, array $areas): ?Cause {
    if (!$report->isPublished()) {
      return Cause::NotPublic;
    }
    foreach ($areas as $area) {
      foreach ([$area, ...$this->hierarchy->getAncestorIds($area)] as $ancestor) {
        if (!$this->visibility->canAnonymousView($ancestor)) {
          return Cause::RestrictedArea;
        }
      }
    }
    return NULL;
  }

  /**
   * Reads the current product status term ID.
   */
  private function statusId(NodeInterface $report): int {
    return $report->hasField('field_status') ? (int) $report->get('field_status')->target_id : 0;
  }

  /**
   * Applies the product's closed status rule to a freshly loaded term.
   */
  public function isClosedStatus(int $status): bool {
    if ($status === 0) {
      return FALSE;
    }
    return UncachedReads::run(fn () => $this->statuses->isClosed($status));
  }

  /**
   * Returns all jurisdiction IDs belonging to a root city subtree.
   *
   * @return list<int>
   *   The root city ID and its descendant jurisdiction IDs.
   */
  public function cityAreaIds(int $city): array {
    return UncachedReads::run(function () use ($city): array {
      $this->hierarchy->resetCache();
      return array_values(array_map('intval', $this->hierarchy->getDescendantIds($city)));
    });
  }

  /**
   * Returns all currently configured closed service status term IDs.
   *
   * @return list<int>
   *   Sorted unique closed status term IDs.
   */
  public function closedStatusIds(): array {
    return UncachedReads::run(fn (): array => array_values(array_map('intval', $this->statuses->closedTids())));
  }

  /**
   * Runs a query or field access check with Drupal's anonymous account.
   *
   * @param callable(\Drupal\Core\Session\AnonymousUserSession): T $callback
   *   The anonymous operation.
   * @param \Symfony\Component\HttpFoundation\Request|null $request
   *   An optional dedicated request for the anonymous operation.
   *
   * @return T
   *   The operation's result.
   *
   * @template T
   */
  private function asAnonymous(callable $callback, ?Request $request = NULL): mixed {
    $anonymous = new AnonymousUserSession();
    $this->accountSwitcher->switchTo($anonymous);
    try {
      // Contrib entity query access expects a request, even in a worker.
      if ($this->requests->getCurrentRequest() === NULL) {
        $request ??= Request::create('/');
      }
      if ($request !== NULL) {
        $this->requests->push($request);
      }
      return $callback($anonymous);
    }
    finally {
      if ($request !== NULL && $this->requests->getCurrentRequest() === $request) {
        $this->requests->pop();
      }
      $this->accountSwitcher->switchBack();
    }
  }

}
