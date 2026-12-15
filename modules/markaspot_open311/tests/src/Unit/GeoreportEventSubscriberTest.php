<?php

namespace Drupal\Tests\markaspot_open311\Unit;

use Drupal\Core\EventSubscriber\ExceptionLoggingSubscriber;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Path\CurrentPathStack;
use Drupal\markaspot_open311\EventSubscriber\GeoreportEventSubscriber;
use Drupal\markaspot_open311\Exception\GeoreportException;
use Drupal\Tests\UnitTestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Serializer\SerializerInterface;

/**
 * Tests the GeoreportEventSubscriber.
 *
 * @group markaspot_open311
 * @coversDefaultClass \Drupal\markaspot_open311\EventSubscriber\GeoreportEventSubscriber
 */
class GeoreportEventSubscriberTest extends UnitTestCase {

  /**
   * The subscriber under test.
   *
   * @var \Drupal\markaspot_open311\EventSubscriber\GeoreportEventSubscriber
   */
  protected GeoreportEventSubscriber $subscriber;

  /**
   * Mocked serializer.
   *
   * @var \Symfony\Component\Serializer\SerializerInterface|\PHPUnit\Framework\MockObject\MockObject
   */
  protected $serializer;

  /**
   * Mocked current path.
   *
   * @var \Drupal\Core\Path\CurrentPathStack|\PHPUnit\Framework\MockObject\MockObject
   */
  protected $currentPath;

  /**
   * Mocked HTTP kernel.
   *
   * @var \Symfony\Component\HttpKernel\HttpKernelInterface|\PHPUnit\Framework\MockObject\MockObject
   */
  protected $kernel;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->serializer = $this->createMock(SerializerInterface::class);
    $this->currentPath = $this->createMock(CurrentPathStack::class);
    $this->kernel = $this->createMock(HttpKernelInterface::class);

    $this->subscriber = new GeoreportEventSubscriber(
      $this->serializer,
      $this->currentPath
    );
  }

  /**
   * @covers ::getSubscribedEvents
   */
  public function testGetSubscribedEvents(): void {
    $events = GeoreportEventSubscriber::getSubscribedEvents();

    $this->assertArrayHasKey(KernelEvents::EXCEPTION, $events);
    $this->assertEquals(['onException'], $events[KernelEvents::EXCEPTION][0]);
    $this->assertEquals(['onRateLimitException', 55], $events[KernelEvents::EXCEPTION][1]);
  }

  /**
   * @covers ::onException
   */
  public function testIgnoresNonGeoreportPaths(): void {
    $this->currentPath->method('getPath')->willReturn('/node/1');

    $exception = new \RuntimeException('Test error');
    $request = Request::create('/node/1');
    $event = new ExceptionEvent($this->kernel, $request, HttpKernelInterface::MAIN_REQUEST, $exception);

    $this->subscriber->onException($event);

    // No response should be set for non-georeport paths.
    $this->assertNull($event->getResponse());
  }

  /**
   * @covers ::onException
   */
  public function testHandlesGenericExceptionOnGeoreportPath(): void {
    $this->currentPath->method('getPath')
      ->willReturn('/georeport/v2/requests.json');

    $exception = new \RuntimeException('Something went wrong', 500);

    $request = Request::create('/georeport/v2/requests.json');
    $event = new ExceptionEvent($this->kernel, $request, HttpKernelInterface::MAIN_REQUEST, $exception);

    $this->serializer->method('serialize')
      ->willReturn('{"error":{"code":500,"description":"Something went wrong"}}');

    $this->subscriber->onException($event);

    $response = $event->getResponse();
    $this->assertNotNull($response);
    $this->assertEquals(500, $response->getStatusCode());
    $this->assertStringContainsString('application/json', $response->headers->get('Content-Type'));
  }

  /**
   * @covers ::onException
   */
  public function testHandlesXmlFormatException(): void {
    $this->currentPath->method('getPath')
      ->willReturn('/georeport/v2/requests.xml');

    $exception = new \RuntimeException('Bad XML', 400);

    $request = Request::create('/georeport/v2/requests.xml');
    $event = new ExceptionEvent($this->kernel, $request, HttpKernelInterface::MAIN_REQUEST, $exception);

    $this->serializer->method('serialize')
      ->with($this->anything(), 'xml')
      ->willReturn('<error><code>400</code></error>');

    $this->subscriber->onException($event);

    $response = $event->getResponse();
    $this->assertNotNull($response);
    $this->assertEquals(400, $response->getStatusCode());
    $this->assertStringContainsString('application/xml', $response->headers->get('Content-Type'));
  }

  /**
   * @covers ::onException
   */
  public function testHandlesZeroExceptionCodeAs500(): void {
    $this->currentPath->method('getPath')
      ->willReturn('/georeport/v2/requests.json');

    $exception = new \RuntimeException('Unknown error', 0);

    $request = Request::create('/georeport/v2/requests.json');
    $event = new ExceptionEvent($this->kernel, $request, HttpKernelInterface::MAIN_REQUEST, $exception);

    $this->serializer->method('serialize')
      ->willReturn('{"error":"Unknown error"}');

    $this->subscriber->onException($event);

    $response = $event->getResponse();
    $this->assertEquals(500, $response->getStatusCode());
  }

  /**
   * @covers ::onRateLimitException
   * @covers ::onException
   */
  public function testForwardsRetryAfterHeaderOn429JsonAndXml(): void {
    $cases = [
      'json' => ['/georeport/v2/requests.json', 'json', '{"error":{"code":429}}', 'application/json'],
      'xml' => ['/georeport/v2/requests.xml', 'xml', '<error><code>429</code></error>', 'application/xml'],
    ];

    foreach ($cases as [$path, $format, $serialized, $expectedContentType]) {
      $currentPath = $this->createMock(CurrentPathStack::class);
      $currentPath->method('getPath')->willReturn($path);
      $serializer = $this->createMock(SerializerInterface::class);
      $serializer->method('serialize')
        ->with($this->anything(), $format)
        ->willReturn($serialized);
      $subscriber = new GeoreportEventSubscriber($serializer, $currentPath);

      $exception = (new GeoreportException('Too many requests. Please slow down.', 429))
        ->setHeaders([
          'Retry-After' => '75',
          'Content-Type' => 'text/plain',
        ]);
      $request = Request::create($path);
      $event = new ExceptionEvent($this->kernel, $request, HttpKernelInterface::MAIN_REQUEST, $exception);

      $subscriber->onRateLimitException($event);

      $response = $event->getResponse();
      $this->assertNotNull($response);
      $this->assertSame(429, $response->getStatusCode());
      $this->assertSame('75', $response->headers->get('Retry-After'));
      $this->assertSame($expectedContentType, $response->headers->get('Content-Type'));
      $this->assertTrue($event->isPropagationStopped());
    }
  }

  /**
   * @covers ::onRateLimitException
   */
  public function testOnRateLimitExceptionIgnoresNon429Exceptions(): void {
    $this->currentPath->method('getPath')->willReturn('/georeport/v2/requests.json');

    foreach ([
      new GeoreportException('Bad input', 400),
      new GeoreportException('Storage unavailable', 500),
      new \RuntimeException('Unexpected failure', 429),
    ] as $exception) {
      $request = Request::create('/georeport/v2/requests.json');
      $event = new ExceptionEvent($this->kernel, $request, HttpKernelInterface::MAIN_REQUEST, $exception);

      $this->subscriber->onRateLimitException($event);

      $this->assertNull($event->getResponse());
      $this->assertFalse($event->isPropagationStopped());
    }
  }

  /**
   * @covers ::onRateLimitException
   */
  public function testOnRateLimitExceptionIgnoresNonGeoreportPaths(): void {
    $this->currentPath->method('getPath')->willReturn('/node/1');

    $exception = (new GeoreportException('Too many requests.', 429))
      ->setHeaders(['Retry-After' => '60']);
    $event = new ExceptionEvent(
      $this->kernel,
      Request::create('/node/1'),
      HttpKernelInterface::MAIN_REQUEST,
      $exception,
    );

    $this->subscriber->onRateLimitException($event);

    $this->assertNull($event->getResponse());
    $this->assertFalse($event->isPropagationStopped());
  }

  /**
   * @covers ::onRateLimitException
   * @covers ::onException
   */
  public function testFallsBackToJsonForExtensionlessAndFormGeoreportPaths(): void {
    foreach (['/georeport/v2/requests', '/georeport/v2/requests.form'] as $path) {
      $currentPath = $this->createMock(CurrentPathStack::class);
      $currentPath->method('getPath')->willReturn($path);
      $serializer = $this->createMock(SerializerInterface::class);
      $serializer->expects($this->once())
        ->method('serialize')
        ->with($this->anything(), 'json')
        ->willReturn('{"error":{"code":429,"description":"Too many requests."}}');
      $subscriber = new GeoreportEventSubscriber($serializer, $currentPath);

      $exception = (new GeoreportException('Too many requests.', 429))
        ->setHeaders(['Retry-After' => '60']);
      $event = new ExceptionEvent(
        $this->kernel,
        Request::create($path),
        HttpKernelInterface::SUB_REQUEST,
        $exception,
      );

      $subscriber->onRateLimitException($event);

      $response = $event->getResponse();
      $this->assertNotNull($response);
      $this->assertSame(429, $response->getStatusCode());
      $this->assertSame('application/json', $response->headers->get('Content-Type'));
      $this->assertSame('60', $response->headers->get('Retry-After'));
      $this->assertSame('{"error":{"code":429,"description":"Too many requests."}}', $response->getContent());
      $this->assertTrue($event->isPropagationStopped());
    }
  }

  /**
   * Verifies 429 GeoreportExceptions bypass ExceptionLoggingSubscriber.
   *
   * Also verifies 400 GeoreportExceptions log as client warnings (not php
   * errors) while 500 GeoreportExceptions still log as php errors.
   */
  public function testExceptionLoggingInteractionWithDrupalCore(): void {
    $this->currentPath->method('getPath')->willReturn('/georeport/v2/requests.json');
    $this->serializer->method('serialize')->willReturn('{"error":{"code":429}}');

    $channels = [];
    $loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $loggerFactory->method('get')->willReturnCallback(function (string $channel) use (&$channels) {
      if (!isset($channels[$channel])) {
        $mock = $this->createMock(LoggerChannelInterface::class);
        $mock->method('log')->willReturnCallback(function ($level) use (&$channels, $channel): void {
          $channels[$channel . ':log'][] = $level;
        });
        $mock->method('warning')->willReturnCallback(function () use (&$channels, $channel): void {
          $channels[$channel . ':warning'][] = TRUE;
        });
        $channels[$channel] = $mock;
      }
      return $channels[$channel];
    });

    $dispatcher = new EventDispatcher();
    $dispatcher->addSubscriber(new ExceptionLoggingSubscriber($loggerFactory));
    $dispatcher->addSubscriber($this->subscriber);

    // 429: handled before ExceptionLoggingSubscriber; no php or client error.
    $rateLimitException = (new GeoreportException('Too many requests. Please slow down.', 429))
      ->setHeaders(['Retry-After' => '64']);
    $this->assertInstanceOf(HttpExceptionInterface::class, $rateLimitException);
    $rateLimitEvent = new ExceptionEvent(
      $this->kernel,
      Request::create('/georeport/v2/requests.json'),
      HttpKernelInterface::MAIN_REQUEST,
      $rateLimitException,
    );
    $dispatcher->dispatch($rateLimitEvent, KernelEvents::EXCEPTION);

    $this->assertSame(429, $rateLimitEvent->getResponse()?->getStatusCode());
    $this->assertSame('64', $rateLimitEvent->getResponse()?->headers->get('Retry-After'));
    $this->assertArrayNotHasKey('php:log', $channels);
    $this->assertArrayNotHasKey('client error:warning', $channels);

    // 400: logged as client error warning, never as php error.
    $badRequestEvent = new ExceptionEvent(
      $this->kernel,
      Request::create('/georeport/v2/requests.json'),
      HttpKernelInterface::MAIN_REQUEST,
      new GeoreportException('Invalid jurisdiction_id.', 400),
    );
    $dispatcher->dispatch($badRequestEvent, KernelEvents::EXCEPTION);

    $this->assertSame(400, $badRequestEvent->getResponse()?->getStatusCode());
    $this->assertArrayNotHasKey('php:log', $channels);
    $this->assertCount(1, $channels['client error:warning'] ?? []);

    // 500: still logged as php error.
    $serverErrorEvent = new ExceptionEvent(
      $this->kernel,
      Request::create('/georeport/v2/requests.json'),
      HttpKernelInterface::MAIN_REQUEST,
      new GeoreportException('Image import storage is unavailable.', 500),
    );
    $dispatcher->dispatch($serverErrorEvent, KernelEvents::EXCEPTION);

    $this->assertSame(500, $serverErrorEvent->getResponse()?->getStatusCode());
    $this->assertCount(1, $channels['php:log'] ?? []);
  }

}
