<?php

declare(strict_types=1);

namespace Drupal\markaspot_agent\Plugin\QueueWorker;

use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\markaspot_agent\AgentAttemptRunner;
use Drupal\markaspot_agent\AgentRecords;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Wakes one check that may have become due.
 */
#[QueueWorker(
  id: AgentAttemptRunner::QUEUE,
  title: new TranslatableMarkup('Due agent checks'),
  cron: ['time' => AgentRecords::ATTEMPT_LEASE],
)]
final class AgentDueCheckWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  /**
   * Constructs the wake-up worker.
   *
   * @param array $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Closure(): \Drupal\markaspot_agent\AgentAttemptRunner $attempts
   *   Resolves the runner only while processing a valid queue item.
   */
  public function __construct(array $configuration, $plugin_id, $plugin_definition, private readonly \Closure $attempts) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static($configuration, $plugin_id, $plugin_definition, static fn (): AgentAttemptRunner => $container->get(AgentAttemptRunner::class));
  }

  /**
   * {@inheritdoc}
   */
  public function processItem($data): void {
    if (is_int($data) && $data > 0) {
      try {
        ($this->attempts)()->wake($data);
      }
      catch (\Throwable) {
        // The next cron run recovers the attempt. Do not log provider data.
      }
    }
  }

}
