<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Controller;

use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\markaspot_agent\Enum\SystemPath;
use Drupal\markaspot_agent\ProposalStore;
use Drupal\markaspot_agent\ReportProposalEligibility;
use Drupal\markaspot_agent\SaveActor;
use Drupal\taxonomy\TermInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Reads category signs for the rows on a dashboard page.
 */
final class ReportListSignController {

  private const MAX_UUIDS = 100;

  /**
   * Constructs the private list sign controller.
   */
  public function __construct(
    private readonly SaveActor $actor,
    private readonly AccountProxyInterface $account,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ReportProposalEligibility $eligibility,
    private readonly ProposalStore $proposals,
  ) {}

  /**
   * Returns only the eligible requested UUIDs and proposed category names.
   */
  public function read(Request $request, string $city): JsonResponse {
    if ($this->actor->identify() instanceof SystemPath) {
      throw new AccessDeniedHttpException();
    }
    $root = filter_var($city, FILTER_VALIDATE_INT);
    if ($root === FALSE || !$this->eligibility->canAddressRoot($root, $this->account)) {
      throw new NotFoundHttpException();
    }

    $ids = $this->proposals->openReportIdsForUuids($root, ProposalStore::CATEGORY_CAPABILITY, $this->requestedUuids($request));
    $reports = $this->entityTypeManager->getStorage('node')->loadMultiple($ids);
    $targets = $this->eligibility->targets($root, ProposalStore::CATEGORY_CAPABILITY, $this->account, $reports);
    $terms = $this->entityTypeManager->getStorage('taxonomy_term')->loadMultiple(array_values($targets));
    $signs = [];
    foreach ($targets as $id => $target) {
      $term = $terms[$target] ?? NULL;
      if ($term instanceof TermInterface) {
        $signs[$reports[$id]->uuid()] = $term->getName();
      }
    }
    return new JsonResponse((object) $signs);
  }

  /**
   * Validates the bounded comma-delimited list of service request UUIDs.
   *
   * @return list<string>
   *   The requested UUIDs.
   */
  private function requestedUuids(Request $request): array {
    $value = $request->query->all()['uuids'] ?? '';
    if (!is_string($value)) {
      throw new BadRequestHttpException('The uuids parameter must be a comma-separated list.');
    }
    if ($value === '') {
      return [];
    }
    $uuids = explode(',', $value, self::MAX_UUIDS + 1);
    if (count($uuids) > self::MAX_UUIDS) {
      throw new BadRequestHttpException('At most 100 report UUIDs may be requested.');
    }
    foreach ($uuids as $uuid) {
      if (strlen($uuid) !== 36 || !Uuid::isValid($uuid)) {
        throw new BadRequestHttpException('Invalid report UUID.');
      }
    }
    return $uuids;
  }

}
