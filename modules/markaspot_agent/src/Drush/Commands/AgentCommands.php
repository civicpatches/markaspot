<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Drush\Commands;

use Drupal\markaspot_agent\AgentBudget;
use Drupal\markaspot_agent\AgentCronTiming;
use Drupal\markaspot_agent\AgentDestinationGate;
use Drupal\markaspot_agent\AgentReportVisibility;
use Drupal\markaspot_agent\AgentSettings;
use Drupal\markaspot_agent\Record\ModelIdentity;
use Drupal\markaspot_open311\Plugin\rest\resource\GeoreportRequestIndexResource;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Operator commands for agent settings and pre-pilot verification.
 */
final class AgentCommands extends DrushCommands {

  /**
   * Constructs the operator commands.
   */
  public function __construct(
    private readonly AgentSettings $settings,
    private readonly ContainerInterface $container,
  ) {
    parent::__construct();
  }

  /**
   * Creates the command object from the Drupal container.
   */
  public static function create(ContainerInterface $container): self {
    return new self($container->get(AgentSettings::class), $container);
  }

  /**
   * Enables one city and leaves it stopped.
   */
  #[CLI\Command(name: 'mas:agent:enable')]
  #[CLI\Argument(name: 'city', description: 'Root jurisdiction ID.')]
  #[CLI\Argument(name: 'dayLimit', description: 'Positive daily budget.')]
  public function enable(int $city, int $dayLimit = AgentBudget::DEFAULT_DAY_LIMIT): int {
    $changed = FALSE;
    $status = $this->run(function () use ($city, $dayLimit, &$changed): bool {
      $changed = $this->settings->enable($city, $dayLimit);
      return $changed;
    }, 'City enabled and stopped.', 'City already enabled.');
    if ($status === self::EXIT_SUCCESS && $changed && $dayLimit < AgentBudget::REQUEST_LIMIT) {
      $this->io()->warning(sprintf('Day limit %d is below the per-request reservation ceiling (%d); checks will defer until the limit is raised.', $dayLimit, AgentBudget::REQUEST_LIMIT));
    }
    return $status;
  }

  /**
   * Disables one city and closes its open work.
   */
  #[CLI\Command(name: 'mas:agent:disable')]
  #[CLI\Argument(name: 'city', description: 'Root jurisdiction ID.')]
  public function disable(int $city): int {
    return $this->run(fn (): bool => $this->settings->disable($city), 'City disabled and open work closed.', 'City already disabled.');
  }

  /**
   * Sets the enabled city's day limit.
   */
  #[CLI\Command(name: 'mas:agent:set-day-limit')]
  #[CLI\Argument(name: 'city', description: 'Root jurisdiction ID.')]
  #[CLI\Argument(name: 'dayLimit', description: 'Positive daily budget.')]
  public function setDayLimit(int $city, int $dayLimit): int {
    $changed = FALSE;
    $status = $this->run(function () use ($city, $dayLimit, &$changed): bool {
      $changed = $this->settings->setDayLimit($city, $dayLimit);
      return $changed;
    }, 'Day limit changed.', 'Day limit unchanged.');
    if ($status === self::EXIT_SUCCESS && $changed && $dayLimit < AgentBudget::REQUEST_LIMIT) {
      $this->io()->warning(sprintf('Day limit %d is below the per-request reservation ceiling (%d); checks will defer until the limit is raised.', $dayLimit, AgentBudget::REQUEST_LIMIT));
    }
    return $status;
  }

  /**
   * Records the installation's tested combination.
   */
  #[CLI\Command(name: 'mas:agent:enter-combination')]
  #[CLI\Argument(name: 'city', description: 'Root jurisdiction ID for the event.')]
  #[CLI\Argument(name: 'provider', description: 'Effective provider code.')]
  #[CLI\Argument(name: 'model', description: 'Effective model identifier.')]
  #[CLI\Argument(name: 'host', description: 'Bare endpoint host.')]
  #[CLI\Argument(name: 'apiVersion', description: 'Effective API version, required for Azure.')]
  public function enterCombination(int $city, string $provider, string $model, string $host, ?string $apiVersion = NULL): int {
    return $this->run(function () use ($city, $provider, $model, $host, $apiVersion): bool {
      $this->settings->enterCombination($city, new ModelIdentity($provider, $model, strtolower($host), $apiVersion));
      return TRUE;
    }, 'Tested combination recorded.', '');
  }

  /**
   * Checks the registered provider connection with one synthetic tool.
   */
  #[CLI\Command(name: 'mas:agent:check-connection')]
  public function checkConnection(): int {
    try {
      $result = $this->container->get(AgentDestinationGate::class)->checkConnection();
    }
    catch (\Throwable) {
      $result = ['provider' => NULL, 'model' => NULL, 'host' => NULL, 'outcome' => 'no_message'];
    }
    $this->writeResult($result);
    return $result['outcome'] === 'ok' ? self::EXIT_SUCCESS : self::EXIT_FAILURE;
  }

  /**
   * Compares agent visibility with anonymous GeoReport on a scrubbed copy.
   */
  #[CLI\Command(name: 'mas:agent:compare-georeport')]
  #[CLI\Argument(name: 'city', description: 'Root jurisdiction ID on a scrubbed copy.')]
  public function compareGeoReport(int $city): int {
    try {
      $list = $this->container->get('plugin.manager.rest')->createInstance('georeport_request_index_resource');
      assert($list instanceof GeoreportRequestIndexResource);
      $result = $this->container->get(AgentReportVisibility::class)->compareWithGeoReport($city, $list);
    }
    catch (\Throwable) {
      return self::EXIT_FAILURE;
    }
    $this->writeResult($result);
    return $result['agent_only'] === [] && $result['georeport_only'] === [] ? self::EXIT_SUCCESS : self::EXIT_FAILURE;
  }

  /**
   * Times one city's existing due work on a scrubbed copy without a model.
   */
  #[CLI\Command(name: 'mas:agent:time-cron')]
  #[CLI\Argument(name: 'city', description: 'Root jurisdiction ID with due checks.')]
  #[CLI\Option(name: 'scrubbed-copy', description: 'Confirm that the database is a scrubbed copy.')]
  public function timeCron(int $city, array $options = ['scrubbed-copy' => FALSE]): int {
    if (empty($options['scrubbed-copy'])) {
      return self::EXIT_FAILURE;
    }
    try {
      $result = $this->container->get(AgentCronTiming::class)->run($city, TRUE);
    }
    catch (\Throwable) {
      return self::EXIT_FAILURE;
    }
    $this->writeResult($result);
    return self::EXIT_SUCCESS;
  }

  /**
   * Prints the verification data as one unstyled JSON object.
   */
  private function writeResult(array $result): void {
    $this->output()->writeln(json_encode($result, JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
  }

  /**
   * Prints the fixed result without echoing command inputs or query errors.
   *
   * @param callable(): bool $write
   *   The settings operation.
   * @param string $changed
   *   The success message for a change.
   * @param string $unchanged
   *   The message for an idempotent call.
   */
  private function run(callable $write, string $changed, string $unchanged): int {
    try {
      $result = $write();
    }
    catch (\DomainException | \InvalidArgumentException $exception) {
      $this->io()->error($exception->getMessage());
      return self::EXIT_FAILURE;
    }
    catch (\Throwable) {
      $this->io()->error('Agent settings could not be changed.');
      return self::EXIT_FAILURE;
    }
    $this->io()->writeln($result ? $changed : $unchanged);
    return self::EXIT_SUCCESS;
  }

}
