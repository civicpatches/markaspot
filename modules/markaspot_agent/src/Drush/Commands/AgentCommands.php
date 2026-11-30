<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Drush\Commands;

use Drupal\markaspot_agent\AgentSettings;
use Drupal\markaspot_agent\Record\ModelIdentity;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Operator-only writes for agent settings.
 */
final class AgentCommands extends DrushCommands {

  /**
   * Constructs the operator commands.
   */
  public function __construct(private readonly AgentSettings $settings) {
    parent::__construct();
  }

  /**
   * Creates the command object from the Drupal container.
   */
  public static function create(ContainerInterface $container): self {
    return new self($container->get(AgentSettings::class));
  }

  /**
   * Enables one city and leaves it stopped.
   */
  #[CLI\Command(name: 'mas:agent:enable')]
  #[CLI\Argument(name: 'city', description: 'Root jurisdiction ID.')]
  #[CLI\Argument(name: 'dayLimit', description: 'Positive daily budget.')]
  public function enable(int $city, int $dayLimit): int {
    return $this->run(fn (): bool => $this->settings->enable($city, $dayLimit), 'City enabled and stopped.', 'City already enabled.');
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
    return $this->run(fn (): bool => $this->settings->setDayLimit($city, $dayLimit), 'Day limit changed.', 'Day limit unchanged.');
  }

  /**
   * Records the installation's tested combination.
   */
  #[CLI\Command(name: 'mas:agent:enter-combination')]
  #[CLI\Argument(name: 'city', description: 'Root jurisdiction ID for the event.')]
  #[CLI\Argument(name: 'account', description: 'Active Drupal account ID for operator attribution.')]
  #[CLI\Argument(name: 'provider', description: 'Effective provider code.')]
  #[CLI\Argument(name: 'model', description: 'Effective model identifier.')]
  #[CLI\Argument(name: 'host', description: 'Bare endpoint host.')]
  #[CLI\Argument(name: 'apiVersion', description: 'Effective API version, required for Azure.')]
  public function enterCombination(int $city, int $account, string $provider, string $model, string $host, ?string $apiVersion = NULL): int {
    return $this->run(function () use ($city, $account, $provider, $model, $host, $apiVersion): bool {
      $this->settings->enterCombination($city, new ModelIdentity($provider, $model, strtolower($host), $apiVersion), $account);
      return TRUE;
    }, 'Tested combination recorded.', '');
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
