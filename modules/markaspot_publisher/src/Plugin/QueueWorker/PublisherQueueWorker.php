<?php

namespace Drupal\markaspot_publisher\Plugin\QueueWorker;

use Drupal\Component\Datetime\Time;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\Config;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\Queue\SuspendQueueException;
use Drupal\markaspot_publisher\Exception\PublicationVetoedException;
use Drupal\markaspot_publisher\PublisherService;
use Drupal\markaspot_publisher\PublishSchedule;
use Drupal\markaspot_publisher\UnpublishHold;
use Drupal\node\NodeInterface;
use Drupal\service_request\RevisionLog;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Publishes service request nodes.
 *
 * @QueueWorker(
 *   id = "markaspot_publisher_queue_worker",
 *   title = @Translation("Publish Service Request Nodes"),
 *   cron = {"time" = 60}
 * )
 */
class PublisherQueueWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  /**
   * The publisher service.
   *
   * @var \Drupal\markaspot_publisher\PublisherServiceInterface
   */
  protected $publisherService;

  /**
   * The logger channel.
   *
   * @var \Drupal\Core\Logger\LoggerChannelInterface
   */
  protected $logger;

  /**
   * The config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected ConfigFactoryInterface $configFactory;

  /**
   * The time service.
   *
   * @var \Drupal\Component\Datetime\TimeInterface
   */
  protected TimeInterface $time;

  /**
   * The database connection.
   *
   * @var \Drupal\Core\Database\Connection
   */
  protected Connection $database;

  /**
   * The durable unpublish hold store.
   *
   * @var \Drupal\markaspot_publisher\UnpublishHold
   */
  protected UnpublishHold $unpublishHold;

  /**
   * Constructs a new PublisherQueueWorker.
   *
   * @param array $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin id.
   * @param mixed $plugin_definition
   *   The plugin implementation definition.
   * @param \Drupal\markaspot_publisher\PublisherServiceInterface $publisher_service
   *   The publisher service.
   * @param \Drupal\Core\Logger\LoggerChannelInterface $logger
   *   The logger channel.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $moduleHandler
   *   The module handler for optional publication holds.
   * @param \Drupal\Core\Config\ConfigFactoryInterface|null $configFactory
   *   The config factory.
   * @param \Drupal\Component\Datetime\TimeInterface|null $time
   *   The time service.
   * @param \Drupal\Core\Database\Connection|null $database
   *   The database connection.
   * @param \Drupal\markaspot_publisher\UnpublishHold|null $unpublishHold
   *   The durable unpublish hold store.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    $publisher_service,
    LoggerChannelInterface $logger,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ModuleHandlerInterface $moduleHandler,
    ?ConfigFactoryInterface $configFactory = NULL,
    ?TimeInterface $time = NULL,
    ?Connection $database = NULL,
    ?UnpublishHold $unpublishHold = NULL,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
    $this->publisherService = $publisher_service;
    $this->logger = $logger;
    // @phpstan-ignore globalDrupalDependencyInjection.useDependencyInjection
    $this->configFactory = $configFactory ?? \Drupal::configFactory();
    $this->time = $time ?? new Time();
    // @phpstan-ignore globalDrupalDependencyInjection.useDependencyInjection
    $this->database = $database ?? \Drupal::database();
    // @phpstan-ignore globalDrupalDependencyInjection.useDependencyInjection
    $this->unpublishHold = $unpublishHold ?? \Drupal::service('markaspot_publisher.unpublish_hold');
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('markaspot_publisher.publisher'),
      $container->get('logger.factory')->get('markaspot_publisher'),
      $container->get('entity_type.manager'),
      $container->get('module_handler'),
      $container->get('config.factory'),
      $container->get('datetime.time'),
      $container->get('database'),
      $container->get('markaspot_publisher.unpublish_hold')
    );
  }

  /**
   * Processes a single queued item.
   *
   * @param mixed $data
   *   The queued data, provided as an associative array,
   *   e.g. ['nid' => 123].
   */
  public function processItem($data) {
    $nid = $data['nid'] ?? NULL;
    if (!$nid) {
      $this->logger->warning('Queue item is missing a node ID.');
      return;
    }

    $currentTime = $this->assertPublishingAllowed();

    $this->logger->notice('Starting processing for node ID: @nid', ['@nid' => $nid]);

    // Load the node by ID.
    $storage = $this->entityTypeManager->getStorage('node');
    $node = $storage->loadUnchanged($nid);
    if (!$node instanceof NodeInterface) {
      $this->logger->warning('Node with ID @nid not found.', ['@nid' => $nid]);
      return;
    }

    try {
      // Load configuration.
      $config = $this->configFactory->get('markaspot_publisher.settings');
      $timezone = $this->configFactory->get('system.date')->get('timezone.default');
      $timezoneName = is_string($timezone) ? $timezone : NULL;

      // Check if the node is already published.
      if ($node->isPublished()) {
        $this->logger->notice('Node ID @nid is already published. Skipping.', [
          '@nid' => $nid,
        ]);
        return;
      }

      // Check whether the workflow status is still eligible for publication.
      $publishable_statuses = $config->get('status_publishable');
      if (!$this->isPublishableStatus($node, $publishable_statuses)) {
        $current_status = $node->hasField('field_status') ? $node->get('field_status')->target_id : NULL;
        $this->logger->notice('Node ID @nid is no longer in a publishable status (current: @current). Skipping.', [
          '@nid' => $nid,
          '@current' => $current_status,
        ]);
        return;
      }

      // Recheck the current revision before passing it to the hold hooks.
      $node = $storage->loadUnchanged($nid);
      if (!$node instanceof NodeInterface
        || $node->isPublished()
        || !$this->isPublishableStatus($node, $publishable_statuses)
        || !PublisherService::isNodeDueForPublication($node, $config, $currentTime, $timezoneName)) {
        $this->logger->notice('Node ID @nid is no longer eligible for publication. Skipping.', ['@nid' => $nid]);
        return;
      }

      $held = FALSE;
      $this->moduleHandler->alter('markaspot_publisher_hold', $held, $node);
      if ($held) {
        $this->logger->notice('Node ID @nid is held from automatic publication. Skipping.', ['@nid' => $nid]);
        return;
      }

      // Recheck the weekday gate right before saving so a midnight boundary
      // crossed during entity loading or hold hooks cannot publish on a paused
      // weekday. Use the verified wall-clock time for the revision timestamp so
      // a Sunday 23:59 request publishing on Monday does not stamp Sunday.
      $publishedAt = $this->assertPublishingAllowed();

      // Publish the node in a dedicated system revision without changing
      // field_status.
      $node->setPublished();
      $node->setNewRevision(TRUE);
      $node->setRevisionUserId(0);
      $node->setRevisionCreationTime($publishedAt);
      $logMessage = $this->buildRevisionLogMessage($node, $config);
      if ($this->moduleHandler->moduleExists('service_request') && class_exists(RevisionLog::class)) {
        RevisionLog::setMessage($node, $logMessage);
      }
      else {
        $node->setRevisionLogMessage($logMessage);
      }
      // A hold placed during this save may only be released by another path.
      // Wrap in a transaction so even a late reordered presave hook that keeps
      // the report unpublished cannot commit a bogus publication revision.
      $node->markaspotPublisherSave = TRUE;
      $transaction = $this->database->startTransaction();
      try {
        $node->save();
        if (!$node->isPublished()) {
          throw new PublicationVetoedException('Automatic publication left the report unpublished.');
        }
      }
      catch (\Throwable $saveError) {
        $transaction->rollBack();
        throw $saveError;
      }
      finally {
        unset($transaction);
        unset($node->markaspotPublisherSave);
      }
      $this->logger->notice('Node ID @nid published successfully.', ['@nid' => $nid]);
    }
    catch (SuspendQueueException $e) {
      throw $e;
    }
    catch (\Exception $e) {
      $suspended = $this->findExceptionInChain($e, SuspendQueueException::class);
      if ($suspended instanceof SuspendQueueException) {
        $storage->resetCache([$nid]);
        throw $suspended;
      }
      if ($this->findExceptionInChain($e, PublicationVetoedException::class) !== NULL) {
        $storage->resetCache([$nid]);
        // Hold vetoed reports so they cannot occupy the category batch limit on
        // every subsequent cron run. Explicit publication or deletion releases
        // the hold automatically.
        $this->unpublishHold->hold((int) $nid);
        $this->logger->warning('Node ID @nid was kept unpublished by a presave hook; holding report and skipping publication.', ['@nid' => $nid]);
        return;
      }
      $this->logger->critical('Queue processing failed for node @nid: @error', [
        '@nid' => $nid,
        '@error' => $e->getMessage() . "\n" . $e->getTraceAsString(),
      ]);
    }
  }

  /**
   * Finds the first matching exception type in a throwable's previous chain.
   *
   * @param \Throwable $exception
   *   The caught exception.
   * @param class-string<\Throwable> $class
   *   The exception class to look for.
   *
   * @return \Throwable|null
   *   The matching exception instance, or NULL when absent.
   */
  private function findExceptionInChain(\Throwable $exception, string $class): ?\Throwable {
    for ($current = $exception; $current !== NULL; $current = $current->getPrevious()) {
      if ($current instanceof $class) {
        return $current;
      }
    }
    return NULL;
  }

  /**
   * Ensures automatic publication is permitted at the current wall-clock time.
   *
   * @return int
   *   The current UNIX timestamp evaluated against the schedule.
   *
   * @throws \Drupal\Core\Queue\SuspendQueueException
   *   Thrown when automatic publication is paused on the current weekday.
   */
  private function assertPublishingAllowed(): int {
    $currentTime = $this->time->getCurrentTime();
    $allowed = $this->publisherService instanceof PublisherService
      ? $this->publisherService->isPublishingAllowed($currentTime)
      : PublishSchedule::isAllowedForConfig($this->configFactory, $currentTime);
    if (!$allowed) {
      $config = $this->configFactory->get('markaspot_publisher.settings');
      if (PublishSchedule::normalizeFromConfig($config) === []) {
        $this->logger->warning('Automatic publication suspended: no valid weekdays are enabled in publish_weekdays.');
        throw new SuspendQueueException('No valid weekdays are enabled in publish_weekdays.');
      }
      throw new SuspendQueueException('Automatic publication is paused on this weekday.');
    }
    return $currentTime;
  }

  /**
   * Checks whether the node's workflow status is configured as publishable.
   */
  private function isPublishableStatus(NodeInterface $node, mixed $publishableStatuses): bool {
    if (!$node->hasField('field_status')) {
      return FALSE;
    }
    $currentStatus = $node->get('field_status')->target_id;
    if ($currentStatus === NULL || $currentStatus === '') {
      return FALSE;
    }
    $allowedIds = PublisherService::normalizeStatusIds($publishableStatuses);
    return in_array((string) $currentStatus, $allowedIds, TRUE);
  }

  /**
   * Builds the audit revision log message for an automatic publication.
   *
   * Uses the numeric status ID instead of the taxonomy term label so the
   * verbatim revision message never bypasses catalog scope access checks.
   */
  private function buildRevisionLogMessage(NodeInterface $node, Config $config): string {
    $days = PublisherService::resolvePublishDaysForNode($node, $config);
    $unit = $days === 1 ? 'day' : 'days';
    $statusId = $node->hasField('field_status') ? $node->get('field_status')->target_id : NULL;
    if ($statusId !== NULL && $statusId !== '') {
      return sprintf('Published automatically after %d %s (status #%s).', $days, $unit, (string) $statusId);
    }
    return sprintf('Published automatically after %d %s.', $days, $unit);
  }

}
