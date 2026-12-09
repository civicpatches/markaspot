<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_agent\Kernel;

use Drupal\Core\Access\CsrfRequestHeaderAccessCheck;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\group\Entity\Group;
use Drupal\node\Entity\Node;
use Drupal\user\Entity\User;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sends real cookie requests to the proposal decision and delivery routes.
 */
abstract class AgentProposalDecisionTestBase extends AgentReportListTestBase {

  /**
   * Seeds a proposal for a publicly visible report that Office A can edit.
   */
  protected function seedProposal(): void {
    $this->report = $this->report('Decidable report', $this->officeA);
    $this->proposal = $this->propose($this->report);
  }

  /**
   * Performs a decision through Drupal's routing and access checks.
   *
   * @return array{\Symfony\Component\HttpFoundation\Response, array}
   *   The response and its JSON.
   */
  protected function postDecision(string $decision, ?User $actor, string $csrf = 'valid', ?Group $root = NULL, ?int $proposal = NULL, string $prefix = '', string $content = ''): array {
    $city = ($root ?? $this->city)->id();
    $proposal ??= $this->proposal;
    $request = Request::create("$prefix/api/markaspot-agent/$city/proposals/$proposal/$decision", 'POST', server: [
      'HTTP_ACCEPT' => 'application/json',
    ], content: $content);
    if ($actor !== NULL) {
      $this->attachCookie($request, $actor);
      if ($csrf === 'valid') {
        $stack = $this->container->get('request_stack');
        $stack->push($request);
        try {
          $request->headers->set('X-CSRF-Token', $this->container->get('csrf_token')->get(CsrfRequestHeaderAccessCheck::TOKEN_KEY));
        }
        finally {
          $stack->pop();
        }
      }
      elseif ($csrf === 'wrong') {
        $request->headers->set('X-CSRF-Token', 'invalid');
      }
    }
    $this->container->get('router.request_context')->fromRequest($request);
    $this->container->get('current_route_match')->resetRouteMatch();
    $this->container->get('current_user')->setAccount(new AnonymousUserSession());
    $response = $this->container->get('http_kernel')->handle($request);
    $this->container->get('kernel')->terminate($request, $response);
    $context = "$decision, actor " . ($actor?->id() ?? 'anonymous') . ", $csrf CSRF, HTTP " . $response->getStatusCode();
    $this->assertTrue($response->headers->hasCacheControlDirective('private'), $context);
    $this->assertTrue($response->headers->hasCacheControlDirective('no-store'), $context);
    $this->assertStringContainsString('application/json', (string) $response->headers->get('Content-Type'));
    return [$response, json_decode((string) $response->getContent(), TRUE, flags: JSON_THROW_ON_ERROR)];
  }

  /**
   * Checks the narrowed rows, count and category signs together.
   */
  protected function assertDelivered(bool $visible, ?User $actor = NULL): void {
    $actor ??= $this->moderatorA;
    $this->assertInstanceOf(Node::class, $this->report);
    $this->assertPage($this->get(self::COLLECTION, $this->narrowing(), $actor), $visible ? [$this->report] : [], (int) $visible);
    [, $signs] = $this->get('/api/markaspot-agent/' . $this->city->id() . '/list-signs', [
      '_format' => 'json',
      'uuids' => $this->report->uuid(),
    ], $actor);
    $this->assertSame($visible ? [$this->report->uuid() => $this->target->getName()] : [], $signs);
  }

  /**
   * Checks the fixed conflict response.
   */
  protected function assertRefusal(string $reason, string $decision = 'undo', ?User $actor = NULL): void {
    [$response, $document] = $this->postDecision($decision, $actor ?? $this->moderatorA);
    $this->assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
    $this->assertSame(['reason' => $reason], $document);
  }

  /**
   * Checks a successful response and its proposal binding.
   */
  protected function assertDecisionState(string $decision, string $state, ?User $actor = NULL): void {
    [$response, $document] = $this->postDecision($decision, $actor ?? $this->moderatorA);
    $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
    $this->assertSame(['proposal' => $this->proposal, 'state' => $state], $document);
  }

}
