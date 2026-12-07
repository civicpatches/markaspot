<?php

namespace Drupal\markaspot_publisher;

use Drupal\Component\Datetime\Time;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\Config;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\TermInterface;

/**
 * Class PublisherService finds all service requests that can be published.
 */
class PublisherService implements PublisherServiceInterface {

  /**
   * Entity manager Service Object.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * Config Factory Service Object.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * Time service.
   *
   * @var \Drupal\Component\Datetime\TimeInterface
   */
  protected TimeInterface $time;

  /**
   * Constructs a new PublisherService object.
   */
  public function __construct(
    EntityTypeManagerInterface $entity_type_manager,
    ConfigFactoryInterface $config_factory,
    ?TimeInterface $time = NULL,
  ) {
    $this->entityTypeManager = $entity_type_manager;
    $this->configFactory = $config_factory;
    $this->time = $time ?? new Time();
  }

  /**
   * Checks whether automatic publication is allowed on the given weekday.
   *
   * @param int|null $timestamp
   *   Optional UNIX timestamp; defaults to the current wall-clock time.
   *
   * @return bool
   *   TRUE when publishing is allowed on the weekday of the timestamp.
   */
  public function isPublishingAllowed(?int $timestamp = NULL): bool {
    $now = $timestamp ?? $this->time->getCurrentTime();
    return PublishSchedule::isAllowedForConfig($this->configFactory, $now);
  }

  /**
   * Normalizes status_publishable config values to positive status term IDs.
   *
   * Accepts both associative maps ([5 => '5', 30 => '30']) and plain lists
   * ([42, 99]), skipping unchecked zero or malformed values so candidate
   * selection and queue-worker validation always agree.
   *
   * @param mixed $raw
   *   Raw status_publishable configuration value.
   *
   * @return string[]
   *   Unique positive status term IDs as strings.
   */
  public static function normalizeStatusIds(mixed $raw): array {
    if (!is_array($raw)) {
      return [];
    }
    $ids = [];
    foreach ($raw as $value) {
      if (is_bool($value)) {
        continue;
      }
      if (is_int($value)) {
        if ($value > 0) {
          $ids[(string) $value] = (string) $value;
        }
        continue;
      }
      if (is_string($value)) {
        $trimmed = trim($value);
        if ($trimmed !== '' && ctype_digit($trimmed) && (int) $trimmed > 0) {
          $id = (string) (int) $trimmed;
          $ids[$id] = $id;
        }
      }
    }
    return array_values($ids);
  }

  /**
   * Resolves the global default publication delay in days.
   */
  public static function resolveDefaultDays(Config $config): int {
    $configured = (int) $config->get('default_days');
    return $configured > 0 ? $configured : 30;
  }

  /**
   * Resolves the manual-unpublish detection threshold in hours.
   */
  public static function resolveManualUnpublishThreshold(Config $config): int {
    $configured = (int) $config->get('manual_unpublish_threshold');
    return $configured > 0 ? $configured : 6;
  }

  /**
   * Resolves the effective publication delay in days for a category term.
   */
  public static function resolveCategoryPublishDays(?TermInterface $term, int $defaultDays): int {
    if ($term && $term->hasField('field_publish_days') && !$term->get('field_publish_days')->isEmpty()) {
      $override = (int) $term->get('field_publish_days')->value;
      if ($override > 0) {
        return $override;
      }
    }
    return $defaultDays;
  }

  /**
   * Resolves the effective publication delay in days for a service request.
   */
  public static function resolvePublishDaysForNode(NodeInterface $node, Config $config): int {
    $defaultDays = self::resolveDefaultDays($config);
    if (!$node->hasField('field_category') || $node->get('field_category')->isEmpty()) {
      return $defaultDays;
    }
    $term = $node->get('field_category')->entity;
    return self::resolveCategoryPublishDays($term instanceof TermInterface ? $term : NULL, $defaultDays);
  }

  /**
   * Checks whether a report still satisfies the publication age and edit gates.
   */
  public static function isNodeDueForPublication(
    NodeInterface $node,
    Config $config,
    int $now,
    ?string $timezoneName = NULL,
  ): bool {
    $days = self::resolvePublishDaysForNode($node, $config);
    $thresholdHours = self::resolveManualUnpublishThreshold($config);
    [$createdCutoff, $changedCutoff] = PublishSchedule::cutoffTimestamps($now, $days, $thresholdHours, $timezoneName);
    return (int) $node->getCreatedTime() <= $createdCutoff
      && (int) $node->getChangedTime() <= $changedCutoff;
  }

  /**
   * Helper function to flatten array.
   *
   * @param array $array
   *   Array with keys.
   *
   * @return array
   *   Return flattened array
   */
  public function arrayFlatten(array $array) {
    $result = [];
    foreach ($array as $value) {
      array_push($result, $value);
    }
    return $result;
  }

  /**
   * Load service requests eligible for publishing.
   *
   * @return \Drupal\Core\Entity\EntityInterface[]
   *   Return nodes.
   */
  public function load() {
    $now = $this->time->getCurrentTime();
    if (!$this->isPublishingAllowed($now)) {
      return [];
    }

    $config = $this->configFactory->get('markaspot_publisher.settings');
    $timezone = $this->configFactory->get('system.date')->get('timezone.default');
    $timezoneName = is_string($timezone) ? $timezone : NULL;

    // Global default days and term overrides.
    // Default to 30 days if not set.
    $default_days = self::resolveDefaultDays($config);
    $tids = self::normalizeStatusIds($config->get('status_publishable'));

    // Ensure we have valid status IDs.
    if (empty($tids)) {
      \Drupal::logger('markaspot_publisher')->warning('No valid publishable status terms configured. Skipping publication.');
      return [];
    }

    $storage = $this->entityTypeManager->getStorage('node');
    $term_storage = $this->entityTypeManager->getStorage('taxonomy_term');

    // Get category processing data from config or set default.
    $days = $config->get('days');
    if (empty($days)) {
      // Initialize with categories from the database.
      $query = \Drupal::entityQuery('taxonomy_term')
        ->condition('vid', 'service_category');
      $query->accessCheck(FALSE);
      $category_tids = $query->execute();
      $days = array_fill_keys($category_tids, $default_days);

      // Save to config.
      \Drupal::configFactory()->getEditable('markaspot_publisher.settings')
        ->set('days', $days)
        ->save();
    }

    // Process all categories per run to avoid missing nodes due to rotation.
    $categories = !empty($days) ? array_keys($days) : [];
    $nids = [];

    \Drupal::logger('markaspot_publisher')->notice('Processing @count categories in this run', ['@count' => count($categories)]);

    // Get threshold for manual unpublishing in seconds (from hours).
    $threshold_hours = self::resolveManualUnpublishThreshold($config);

    foreach ($categories as $category_tid) {
      // Determine threshold days: default or term override.
      $term = $term_storage->load($category_tid);
      $day = self::resolveCategoryPublishDays($term instanceof TermInterface ? $term : NULL, $default_days);

      [$date, $changed_cutoff] = PublishSchedule::cutoffTimestamps($now, $day, $threshold_hours, $timezoneName);

      $query = $storage->getQuery()
        ->condition('field_category', $category_tid)
      // Use creation date instead of changed date.
        ->condition('created', $date, '<=')
        ->condition('type', 'service_request')
        ->condition('field_status', $tids, 'IN')
      // Only unpublished nodes.
        ->condition('status', 0)
        // Add condition to detect intentional unpublishing.
        // The condition below ensures that nodes that were modified long after
        // creation are excluded.
        ->condition('changed', $changed_cutoff, '<=')
        // Limit to 20 nodes per category.
        ->range(0, 20)
        // Lets modules exclude reports that must stay unpublished until a
        // person decides (e.g. markaspot_ai screening holds).
        ->addTag('markaspot_publisher_candidates');
      $query->accessCheck(FALSE);

      $result = $query->execute();
      if (!empty($result)) {
        $nids = array_merge($nids, $result);
        \Drupal::logger('markaspot_publisher')->notice('Found @count publishable nodes for category @cat', [
          '@count' => count($result),
          '@cat' => $category_tid,
        ]);
      }
    }

    // Return a limited number of nodes.
    $nids = array_slice($nids, 0, 50);
    \Drupal::logger('markaspot_publisher')->notice('Returning @count nodes for publishing', ['@count' => count($nids)]);

    return $storage->loadMultiple($nids);
  }

}
