<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_nuxt\Unit;

use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Cache\Context\CacheContextsManager;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\group\Entity\GroupInterface;
use Drupal\markaspot_group\Service\JurisdictionHierarchyResolverInterface;
use Drupal\markaspot_nuxt\Controller\DashboardCategoryScopeController;
use Drupal\taxonomy\TermInterface;
use Drupal\Tests\UnitTestCase;

require_once dirname(__DIR__, 4) . '/markaspot_group/src/Trait/JurisdictionIdResolverTrait.php';
require_once dirname(__DIR__, 4) . '/markaspot_group/src/Service/TenantAdminHelper.php';
require_once dirname(__DIR__, 3) . '/src/Controller/DashboardCategoryScopeController.php';

/**
 * Unit tests for DashboardCategoryScopeController access and payload contract.
 *
 * @group markaspot_nuxt
 */
final class DashboardCategoryScopeControllerTest extends UnitTestCase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $container = new ContainerBuilder();
    $cacheContextsManager = $this->createMock(CacheContextsManager::class);
    $cacheContextsManager->method('assertValidTokens')->willReturn(TRUE);
    $container->set('cache_contexts_manager', $cacheContextsManager);
    \Drupal::setContainer($container);
  }

  /**
   * Anonymous callers and unknown jurisdictions receive forbidden access.
   */
  public function testAnonymousAndUnknownJurisdictionAreForbidden(): void {
    $anon = $this->createAccount(0, FALSE, ['anonymous']);
    $controller = $this->createController($anon, [], []);
    $this->assertTrue($controller->accessCheck($anon, '4')->isForbidden());

    $staff = $this->createAccount(5, TRUE, ['authenticated', 'moderator']);
    $controllerMissing = $this->createController($staff, [], [], [4]);
    $this->assertTrue($controllerMissing->accessCheck($staff, '999')->isForbidden());
  }

  /**
   * Elevated staff covering the jurisdiction are allowed; foreign/citizens denied.
   */
  public function testAccessCheckEnforcesStaffScopeAndAdminBypass(): void {
    $groups = [
      1 => $this->createJurGroup(1, 'root'),
      4 => $this->createJurGroup(4, 'child'),
      9 => $this->createJurGroup(9, 'foreign'),
    ];
    $resolver = $this->createMock(JurisdictionHierarchyResolverInterface::class);
    $resolver->method('getRootJurisdictionId')->willReturnMap([
      [1, 1],
      [4, 1],
      [9, 9],
    ]);
    $resolver->method('getScopeJurisdictionIds')->willReturnMap([
      [1, [1, 4]],
      [4, [4]],
      [9, [9]],
    ]);

    // Root staff can inspect child scope.
    $rootStaff = $this->createAccount(5, TRUE, ['authenticated', 'moderator']);
    $rootController = $this->createController($rootStaff, $groups, [], [1], $resolver);
    $this->assertTrue($rootController->accessCheck($rootStaff, '4')->isAllowed());
    $this->assertTrue($rootController->accessCheck($rootStaff, '9')->isForbidden());

    // Child staff can inspect own child scope, not root or foreign.
    $childStaff = $this->createAccount(6, TRUE, ['authenticated', 'editorial_board']);
    $childController = $this->createController($childStaff, $groups, [], [4], $resolver);
    $this->assertTrue($childController->accessCheck($childStaff, '4')->isAllowed());
    $this->assertTrue($childController->accessCheck($childStaff, '1')->isForbidden());
    $this->assertTrue($childController->accessCheck($childStaff, '9')->isForbidden());

    // Citizen / contractor / drifted staff with no elevated jur IDs -> forbidden.
    $citizen = $this->createAccount(7, TRUE, ['authenticated', 'contractor']);
    $citizenController = $this->createController($citizen, $groups, [], [], $resolver);
    $this->assertTrue($citizenController->accessCheck($citizen, '4')->isForbidden());

    // Site administrator bypasses membership requirement.
    $admin = $this->createAccount(2, TRUE, ['authenticated', 'administrator']);
    $adminController = $this->createController($admin, $groups, [], [], $resolver);
    $this->assertTrue($adminController->accessCheck($admin, '4')->isAllowed());
  }

  /**
   * Unrestricted jurisdiction returns restricted=false and allowed_tids=null.
   */
  public function testGetScopeUnrestrictedJurisdiction(): void {
    $groups = [1 => $this->createJurGroup(1, 'root')];
    $resolver = $this->createMock(JurisdictionHierarchyResolverInterface::class);
    $resolver->method('getRootJurisdictionId')->with(1)->willReturn(1);
    $resolver->method('getAllowedCategoryIds')->with(1)->willReturn(NULL);

    $staff = $this->createAccount(5, TRUE, ['authenticated', 'moderator']);
    $controller = $this->createController($staff, $groups, [], [1], $resolver);

    $response = $controller->getScope('1');
    $this->assertSame(200, $response->getStatusCode());
    $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
    $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    $this->assertSame([
      'jurisdiction_id' => 1,
      'taxonomy_jurisdiction_id' => 1,
      'restricted' => FALSE,
      'allowed_tids' => NULL,
    ], json_decode((string) $response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR));
  }

  /**
   * Restricted child includes published, unpublished, and ancestor parents.
   */
  public function testGetScopeRestrictedChildIncludesUnpublishedAndAncestors(): void {
    $groups = [
      1 => $this->createJurGroup(1, 'root'),
      4 => $this->createJurGroup(4, 'child'),
    ];
    $resolver = $this->createMock(JurisdictionHierarchyResolverInterface::class);
    $resolver->method('getRootJurisdictionId')->with(4)->willReturn(1);
    $resolver->method('getAllowedCategoryIds')->with(4)->willReturn([30, 31, 999]);

    $grandparent = $this->createTermMock(5, 0, TRUE);
    $parent = $this->createTermMock(10, 5, TRUE);
    $publishedChild = $this->createTermMock(30, 10, TRUE);
    $unpublishedChild = $this->createTermMock(31, 0, TRUE);
    $unlistedTerm = $this->createTermMock(40, 0, TRUE);

    $staff = $this->createAccount(5, TRUE, ['authenticated', 'moderator']);
    $controller = $this->createController(
      $staff,
      $groups,
      [
        5 => $grandparent,
        10 => $parent,
        30 => $publishedChild,
        31 => $unpublishedChild,
        40 => $unlistedTerm,
      ],
      [4],
      $resolver,
    );

    $response = $controller->getScope('4');
    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame([
      'jurisdiction_id' => 4,
      'taxonomy_jurisdiction_id' => 1,
      'restricted' => TRUE,
      'allowed_tids' => [5, 10, 30, 31],
    ], json_decode((string) $response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR));
  }

  /**
   * Corrupt hierarchy fails closed with forbidden access.
   */
  public function testCorruptHierarchyFailsClosed(): void {
    $groups = [4 => $this->createJurGroup(4, 'broken')];
    $resolver = $this->createMock(JurisdictionHierarchyResolverInterface::class);
    $resolver->method('getRootJurisdictionId')->with(4)->willReturn(NULL);

    $admin = $this->createAccount(1, TRUE, ['authenticated', 'administrator']);
    $controller = $this->createController($admin, $groups, [], [4], $resolver);

    $this->assertTrue($controller->accessCheck($admin, '4')->isForbidden());
    $this->assertSame(403, $controller->getScope('4')->getStatusCode());
  }

  /**
   * Builds a test double for DashboardCategoryScopeController.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The current user account.
   * @param array<int, \Drupal\group\Entity\GroupInterface> $groups
   *   Groups indexed by ID.
   * @param array<int, \Drupal\taxonomy\TermInterface> $terms
   *   Root category terms indexed by TID.
   * @param int[] $staffJurIds
   *   Direct elevated jurisdiction IDs for the account.
   * @param \Drupal\markaspot_group\Service\JurisdictionHierarchyResolverInterface|null $resolver
   *   Optional preconfigured resolver mock.
   */
  private function createController(
    AccountInterface $account,
    array $groups,
    array $terms,
    array $staffJurIds = [],
    ?JurisdictionHierarchyResolverInterface $resolver = NULL,
  ): DashboardCategoryScopeController {
    $groupStorage = $this->createMock(EntityStorageInterface::class);
    $groupStorage->method('load')->willReturnCallback(
      static fn(int|string $id): ?GroupInterface => $groups[(int) $id] ?? NULL,
    );
    $groupStorage->method('loadByProperties')->willReturn([]);

    $termStorage = $this->createMock(EntityStorageInterface::class);
    $termStorage->method('loadByProperties')->willReturn($terms);

    $entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $entityTypeManager->method('getStorage')->willReturnMap([
      ['group', $groupStorage],
      ['taxonomy_term', $termStorage],
    ]);

    $open311Config = $this->createMock(ImmutableConfig::class);
    $open311Config->method('get')->with('jurisdiction_group_type')->willReturn('jur');
    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('get')->with('markaspot_open311.settings')->willReturn($open311Config);

    $fieldManager = $this->createMock(EntityFieldManagerInterface::class);
    $fieldManager->method('getFieldStorageDefinitions')->with('taxonomy_term')->willReturn([
      'field_jurisdiction' => $this->createMock(FieldStorageDefinitionInterface::class),
    ]);

    $resolver ??= $this->createMock(JurisdictionHierarchyResolverInterface::class);

    return new class(
      $entityTypeManager,
      $resolver,
      $configFactory,
      $account,
      $fieldManager,
      $staffJurIds,
    ) extends DashboardCategoryScopeController {

      /**
       * Constructs the testable controller.
       */
      public function __construct(
        EntityTypeManagerInterface $entity_type_manager,
        JurisdictionHierarchyResolverInterface $hierarchy_resolver,
        ConfigFactoryInterface $config_factory,
        AccountInterface $current_user,
        EntityFieldManagerInterface $entity_field_manager,
        private readonly array $staffJurIds,
      ) {
        parent::__construct(
          $entity_type_manager,
          $hierarchy_resolver,
          $config_factory,
          $current_user,
          $entity_field_manager,
        );
      }

      /**
       * {@inheritdoc}
       */
      protected function getUserStaffJurisdictionIds(AccountInterface $account): array {
        return $this->staffJurIds;
      }

    };
  }

  /**
   * Creates a mocked user account.
   *
   * @param int $uid
   *   User ID.
   * @param bool $authenticated
   *   Whether authenticated.
   * @param string[] $roles
   *   Drupal role IDs.
   */
  private function createAccount(int $uid, bool $authenticated, array $roles): AccountInterface {
    $account = $this->createMock(AccountInterface::class);
    $account->method('id')->willReturn($uid);
    $account->method('isAuthenticated')->willReturn($authenticated);
    $account->method('isAnonymous')->willReturn(!$authenticated);
    $account->method('getRoles')->willReturn($roles);
    $account->method('hasPermission')->willReturn(FALSE);
    return $account;
  }

  /**
   * Creates a mocked published jurisdiction group.
   */
  private function createJurGroup(int $id, string $label): GroupInterface {
    $group = $this->createMock(GroupInterface::class);
    $group->method('id')->willReturn($id);
    $group->method('bundle')->willReturn('jur');
    $group->method('isPublished')->willReturn(TRUE);
    $group->method('label')->willReturn($label);
    return $group;
  }

  /**
   * Creates a mocked taxonomy term with parent pointer and view access result.
   */
  private function createTermMock(int $tid, int $parentTid, bool $canView): TermInterface {
    $parentField = $this->createMock(FieldItemListInterface::class);
    $parentField->method('isEmpty')->willReturn($parentTid <= 0);
    $parentField->method('__get')->willReturnCallback(
      static fn(string $prop): mixed => $prop === 'target_id' ? $parentTid : NULL,
    );

    $term = $this->createMock(TermInterface::class);
    $term->method('id')->willReturn($tid);
    $term->method('hasField')->with('parent')->willReturn(TRUE);
    $term->method('get')->with('parent')->willReturn($parentField);
    $term->method('access')->willReturnCallback(
      static fn(string $op, ?AccountInterface $acc = NULL, bool $returnAsObject = FALSE): bool|AccessResultInterface => $canView,
    );
    return $term;
  }

}
