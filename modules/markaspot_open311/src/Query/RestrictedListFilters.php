<?php

declare(strict_types=1);

namespace Drupal\markaspot_open311\Query;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\markaspot_open311\Authentication\VerifiedApiKeyStore;
use Drupal\markaspot_open311\Plugin\rest\resource\GeoreportRequestIndexResource;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Applies registered equality filters to the existing GeoReport list query.
 */
final class RestrictedListFilters {

  /**
   * Registered filters keyed by request parameter.
   *
   * @var array<string, \Drupal\markaspot_open311\Query\RestrictedListFilterInterface>
   */
  private array $filters = [];

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly RequestStack $requestStack,
    private readonly VerifiedApiKeyStore $apiKeyStore,
  ) {}

  /**
   * Registers a named filter supplied by an installed integration module.
   */
  public function addFilter(RestrictedListFilterInterface $filter): void {
    $parameter = $filter->parameter();
    if (!preg_match('/^field_[a-z][a-z0-9_]*$/D', $parameter)
      || in_array($parameter, GeoreportRequestIndexResource::ALLOWED_FIELD_FILTERS, TRUE)
      || isset($this->filters[$parameter])) {
      throw new \LogicException("Invalid or duplicate restricted GeoReport filter: $parameter.");
    }
    $this->filters[$parameter] = $filter;
  }

  /**
   * Adds configured filters only for the credential authenticated by Drupal.
   */
  public function apply(QueryInterface $query, AccountInterface $account, array $parameters): void {
    if ($this->filters === []) {
      return;
    }

    $request = $this->requestStack->getCurrentRequest();
    if ($request === NULL) {
      return;
    }
    $credential = $this->apiKeyStore->credentialId($request, $account);
    if ($credential === NULL) {
      return;
    }

    $grants = $this->configFactory->get('markaspot_open311.restricted_list_filters')->get('grants');
    $allowed = is_array($grants) ? ($grants[$credential] ?? NULL) : NULL;
    if (!is_array($allowed)) {
      return;
    }
    foreach ($this->filters as $parameter => $filter) {
      if (array_key_exists($parameter, $parameters) && in_array($parameter, $allowed, TRUE)) {
        $value = $filter->normalize($parameters[$parameter]);
        if ($value !== NULL) {
          $query->condition($filter->field(), $value, '=');
        }
      }
    }
  }

}
