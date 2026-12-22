<?php

namespace Drupal\Tests\markaspot_tenant_admin\Unit;

use Drupal\jsonapi\JsonApiFilter;
use Drupal\jsonapi\Query\EntityCondition;
use Drupal\markaspot_nuxt\JsonApi\ManagedContentQueryGuard;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Cache\Context\CacheContextsManager;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Database\Query\ConditionInterface;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DrupalKernelInterface;
use Drupal\Core\Entity\EntityPublishedInterface;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\EntityTypeRepositoryInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Render\Markup;
use Drupal\Core\Render\RendererInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\group\Entity\GroupInterface;
use Drupal\group\Entity\GroupRelationshipInterface;
use Drupal\markaspot\Access\SystemWriteContext;
use Drupal\markaspot_group\Service\JurisdictionHierarchyResolverInterface;
use Drupal\markaspot_group\Service\TenantAdminHelper;
use Drupal\taxonomy\TermInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\user\UserInterface;

require_once dirname(__DIR__, 5) . '/src/Access/SystemWriteContext.php';

require_once dirname(__DIR__, 4) . '/markaspot_group/src/Service/TenantAdminHelper.php';

/**
 * Tests taxonomy term access query alter for tenant admins.
 *
 * Ensures child jurisdiction admins see taxonomy terms from parent
 * jurisdictions by resolving the full hierarchy tree. This prevents the
 * regression where a child admin (e.g., Queens Park Ward, group 10)
 * couldn't see root parent's terms (e.g., BCP Council, group 8) because
 * the query filter only used direct jurisdiction IDs.
 *
 * @group markaspot_tenant_admin
 */
class TenantAdminTaxonomyAccessTest extends UnitTestCase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    require_once __DIR__ . '/../../../markaspot_tenant_admin.module';
    // Reset drupal_static cache to prevent test ordering dependencies.
    // Membership and publish-capability helpers use drupal_static().
    drupal_static_reset();
  }

  /**
   * Sets up the Drupal container with a given current user.
   *
   * @param \Drupal\Core\Session\AccountInterface $currentUser
   *   The mocked current user.
   * @param string $jurisdictionGroupType
   *   The configured jurisdiction group type.
   *
   * @return \Drupal\Core\DependencyInjection\ContainerBuilder
   *   The container for further service registration.
   */
  protected function setUpContainer(
    AccountInterface $currentUser,
    string $jurisdictionGroupType = 'jur',
  ): ContainerBuilder {
    $container = new ContainerBuilder();
    $container->set('current_user', $currentUser);

    $cacheContextsManager = $this->createMock(CacheContextsManager::class);
    $cacheContextsManager->method('assertValidTokens')->willReturn(TRUE);
    $container->set('cache_contexts_manager', $cacheContextsManager);

    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')
      ->with('jurisdiction_group_type')
      ->willReturn($jurisdictionGroupType);
    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('get')
      ->with('markaspot_open311.settings')
      ->willReturn($config);
    $container->set('config.factory', $configFactory);
    \Drupal::setContainer($container);
    return $container;
  }

  /**
   * Sets up the mock chain for TenantAdminHelper jurisdiction membership IDs.
   *
   * Mocks User::load(), GroupMembership::loadByUser() (via cache hit),
   * and the entity storages needed by both static method chains.
   *
   * @param \Drupal\Core\DependencyInjection\ContainerBuilder $container
   *   The container to register services in.
   * @param int $uid
   *   The user ID.
   * @param int[] $groupIds
   *   The jurisdiction group IDs returned for all membership lookups (or for
   *   unscoped lookups when $staffGroupIds is supplied).
   * @param int[]|null $staffGroupIds
   *   Optional distinct jurisdiction IDs returned for role-filtered lookups.
   */
  protected function setUpMembershipMocks(
    ContainerBuilder $container,
    int $uid,
    array $groupIds,
    ?array $staffGroupIds = NULL,
  ): void {
    // Mock User::load() chain via entity_type.manager.
    $userEntity = $this->createMock(UserInterface::class);
    $userEntity->method('id')->willReturn($uid);

    $userStorage = $this->createMock(EntityStorageInterface::class);
    $userStorage->method('load')->with($uid)->willReturn($userEntity);

    // Build mock group relationships for GroupMembership::loadByUser().
    $allGroupIds = array_values(array_unique(array_merge($groupIds, $staffGroupIds ?? [])));
    $relationships = [];
    $relIdByGroup = [];
    foreach ($allGroupIds as $i => $groupId) {
      $relId = 100 + $i;
      $relIdByGroup[$groupId] = $relId;

      $group = $this->createMock(GroupInterface::class);
      $group->method('id')->willReturn($groupId);
      $group->method('bundle')->willReturn('jur');

      $rel = $this->createMock(GroupRelationshipInterface::class);
      $rel->method('getGroup')->willReturn($group);
      $rel->method('getGroupId')->willReturn($groupId);

      $relationships[$relId] = $rel;
    }

    $groupRelStorage = $this->createMock(EntityStorageInterface::class);
    $groupRelStorage->method('loadMultiple')
      ->willReturnCallback(static function (?array $ids = NULL) use ($relationships): array {
        if ($ids === NULL) {
          return $relationships;
        }
        return array_intersect_key($relationships, array_flip($ids));
      });

    $entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $entityTypeManager->method('getStorage')->willReturnCallback(
      fn(string $type) => match ($type) {
        'user' => $userStorage,
        'group_relationship' => $groupRelStorage,
        default => $this->createMock(EntityStorageInterface::class),
      }
    );
    $container->set('entity_type.manager', $entityTypeManager);

    // Drupal 11 uses entity_type.repository in EntityBase::load() to
    // resolve the entity type ID from the class name.
    $entityTypeRepository = $this->createMock(EntityTypeRepositoryInterface::class);
    $entityTypeRepository->method('getEntityTypeFromClass')
      ->willReturnCallback(fn(string $class) => match (TRUE) {
        str_contains($class, 'User') => 'user',
        default => 'group_relationship',
      });
    $container->set('entity_type.repository', $entityTypeRepository);

    // Mock the group membership cache. Unscoped loadByUser($user) uses
    // 'any-roles' in the cache ID; role-filtered calls include the role IDs.
    $anyRelIds = array_values(array_map(static fn(int $gid): int => $relIdByGroup[$gid], $groupIds));
    $staffSource = $staffGroupIds ?? $groupIds;
    $staffRelIds = array_values(array_map(static fn(int $gid): int => $relIdByGroup[$gid], $staffSource));
    $cache = $this->createMock(CacheBackendInterface::class);
    $cache->method('get')->willReturnCallback(
      static fn(string $cid): object => (object) [
        'data' => str_contains($cid, 'any-roles') ? $anyRelIds : $staffRelIds,
      ]
    );
    $container->set('cache.group_memberships_chained', $cache);
  }

  /**
   * Registers a hierarchy resolver returning the provided ID map.
   *
   * @param \Drupal\Core\DependencyInjection\ContainerBuilder $container
   *   The container to register the resolver in.
   * @param array<int,int[]> $map
   *   Map of direct jurisdiction IDs to expanded term jurisdiction IDs.
   */
  protected function setUpHierarchyResolver(ContainerBuilder $container, array $map): void {
    $resolver = $this->createMock(JurisdictionHierarchyResolverInterface::class);
    $resolver->method('getTermJurisdictionIds')
      ->willReturnCallback(static fn(int $groupId): array => $map[$groupId] ?? [$groupId]);
    $container->set('markaspot_group.hierarchy_resolver', $resolver);
  }

  /**
   * Registers a renderer that captures bubbled query cacheability.
   *
   * @param \Drupal\Core\DependencyInjection\ContainerBuilder $container
   *   The container to register the renderer in.
   * @param array|null $capturedBuild
   *   Captured render array.
   */
  protected function setUpRenderContextCapture(ContainerBuilder $container, ?array &$capturedBuild): void {
    $renderer = $this->createMock(RendererInterface::class);
    $renderer->method('hasRenderContext')->willReturn(TRUE);
    $renderer->method('render')
      ->willReturnCallback(static function (array &$build) use (&$capturedBuild): Markup {
        $capturedBuild = $build;
        return Markup::create(' ');
      });
    $container->set('renderer', $renderer);
  }

  /**
   * Builds a managed taxonomy term mock.
   *
   * @param bool $published
   *   Whether the term is published.
   * @param int|null $jurisdictionId
   *   Optional jurisdiction target ID.
   * @param \Drupal\group\Entity\GroupInterface|null $jurisdiction
   *   Optional loaded jurisdiction entity.
   * @param string $bundle
   *   Taxonomy vocabulary machine name.
   *
   * @return \Drupal\Core\Entity\EntityPublishedInterface|\PHPUnit\Framework\MockObject\MockObject
   *   The mocked taxonomy term.
   */
  protected function createManagedTerm(
    bool $published,
    ?int $jurisdictionId,
    ?GroupInterface $jurisdiction = NULL,
    string $bundle = 'service_status',
  ): EntityPublishedInterface {
    $term = $this->createMock(TermInterface::class);
    $term->method('bundle')->willReturn($bundle);
    $term->method('isPublished')->willReturn($published);
    $term->method('hasField')->with('field_jurisdiction')->willReturn(TRUE);
    $term->method('get')
      ->with('field_jurisdiction')
      ->willReturn($this->createJurisdictionField($jurisdictionId, $jurisdiction));
    $term->method('getCacheContexts')->willReturn([]);
    $term->method('getCacheTags')->willReturn(['taxonomy_term:7']);
    $term->method('getCacheMaxAge')->willReturn(-1);
    return $term;
  }

  /**
   * Builds a field_jurisdiction item list mock.
   *
   * @param int|null $jurisdictionId
   *   Optional jurisdiction target ID.
   * @param \Drupal\group\Entity\GroupInterface|null $jurisdiction
   *   Optional loaded jurisdiction entity.
   *
   * @return \Drupal\Core\Field\FieldItemListInterface|\PHPUnit\Framework\MockObject\MockObject
   *   The mocked field item list.
   */
  protected function createJurisdictionField(?int $jurisdictionId, ?GroupInterface $jurisdiction): FieldItemListInterface {
    $field = $this->createMock(FieldItemListInterface::class);
    $field->method('isEmpty')->willReturn($jurisdictionId === NULL);
    $field->method('__get')
      ->willReturnCallback(static fn(string $name): mixed => match ($name) {
        'target_id' => $jurisdictionId,
        'entity' => $jurisdiction,
        default => NULL,
      });
    return $field;
  }

  /**
   * Builds a jurisdiction group mock.
   *
   * @param int $groupId
   *   The group ID.
   *
   * @return \Drupal\group\Entity\GroupInterface|\PHPUnit\Framework\MockObject\MockObject
   *   The mocked jurisdiction group.
   */
  protected function createJurisdictionGroup(int $groupId): GroupInterface {
    $group = $this->createMock(GroupInterface::class);
    $group->method('id')->willReturn($groupId);
    $group->method('bundle')->willReturn('jur');
    $group->method('getCacheContexts')->willReturn([]);
    $group->method('getCacheTags')->willReturn(['group:' . $groupId]);
    $group->method('getCacheMaxAge')->willReturn(-1);
    return $group;
  }

  /**
   * Tests configured tenant-admin role IDs include legacy compatibility.
   */
  public function testConfiguredTenantAdminRoleIdsIncludeLegacyRole(): void {
    $currentUser = $this->createMock(AccountInterface::class);
    $this->setUpContainer($currentUser, 'jurisdiction');

    $this->assertSame(
      ['jurisdiction-tenant_admin', 'jur-tenant_admin'],
      TenantAdminHelper::getTenantAdminRoleIds()
    );
  }

  /**
   * Any jurisdiction group membership counts for read visibility.
   */
  public function testMemberJurisdictionIdsUseAnyJurisdictionMembership(): void {
    $currentUser = $this->createMock(AccountInterface::class);
    $currentUser->method('id')->willReturn(5);

    $container = $this->setUpContainer($currentUser);
    $this->setUpMembershipMocks($container, 5, [10, 12]);
    \Drupal::setContainer($container);

    $this->assertSame([10, 12], TenantAdminHelper::getUserMemberJurisdictionIds($currentUser));
  }

  /**
   * Internal status is part of the managed tenant taxonomy contract.
   */
  public function testInternalStatusIsManagedTenantTaxonomy(): void {
    $moduleRoot = dirname(__DIR__, 3);
    $moduleSource = file_get_contents($moduleRoot . '/markaspot_tenant_admin.module');
    $this->assertIsString($moduleSource);

    $this->assertStringContainsString("'taxonomy_term_internal_status_form'", $moduleSource);
    $this->assertStringContainsString("['service_category', 'service_status', 'internal_status']", $moduleSource);
    $this->assertStringContainsString("foreach (['service_category', 'service_status', 'internal_status'] as \$vocabulary)", $moduleSource);

    $roleConfig = file_get_contents($moduleRoot . '/config/install/user.role.tenant_admin.yml');
    $this->assertIsString($roleConfig);
    $this->assertStringContainsString('create terms in internal_status', $roleConfig);
    $this->assertStringContainsString('edit terms in internal_status', $roleConfig);
    $this->assertStringContainsString('delete terms in internal_status', $roleConfig);
    $this->assertStringContainsString('translate internal_status taxonomy_term', $roleConfig);
  }

  /**
   * Tests that users with 'administer taxonomy' bypass the filter.
   */
  public function testFullAdminBypassesFilter(): void {
    $currentUser = $this->createMock(AccountInterface::class);
    $currentUser->method('hasPermission')
      ->with('administer taxonomy')
      ->willReturn(TRUE);

    $this->setUpContainer($currentUser);

    $query = $this->createMock(SelectInterface::class);
    $query->expects($this->never())->method('leftJoin');
    $query->expects($this->never())->method('where');

    markaspot_tenant_admin_query_taxonomy_term_access_alter($query);
  }

  /**
   * Tests that citizens without jurisdiction memberships bypass the filter.
   */
  public function testCitizenWithoutMembershipBypassesFilter(): void {
    $currentUser = $this->createMock(AccountInterface::class);
    $currentUser->method('hasPermission')->willReturn(FALSE);
    $currentUser->method('getRoles')->willReturn(['authenticated']);
    $currentUser->method('id')->willReturn(5);

    $container = $this->setUpContainer($currentUser);
    $this->setUpMembershipMocks($container, 5, []);
    $capturedBuild = NULL;
    $this->setUpRenderContextCapture($container, $capturedBuild);
    \Drupal::setContainer($container);

    $query = $this->createMock(SelectInterface::class);
    $query->expects($this->never())->method('leftJoin');
    $query->expects($this->never())->method('where');

    markaspot_tenant_admin_query_taxonomy_term_access_alter($query);

    $this->assertIsArray(
      $capturedBuild,
      'Authenticated non-member bypass cacheability must bubble.'
    );
    $this->assertContains('user', $capturedBuild['#cache']['contexts']);
    $this->assertContains('user.roles', $capturedBuild['#cache']['contexts']);
    $this->assertContains('user.group_permissions', $capturedBuild['#cache']['contexts']);
    $this->assertContains(
      'group_relationship_list:plugin:group_membership:entity:5',
      $capturedBuild['#cache']['tags']
    );
    $this->assertSame(
      [],
      array_values(array_filter(
        $capturedBuild['#cache']['contexts'],
        static fn(string $context): bool => str_starts_with($context, 'user.is_group_member:')
      )),
      'Authenticated non-member bypass must not add specific group membership contexts.'
    );
  }

  /**
   * Tests that anonymous users bypass the filter.
   */
  public function testAnonymousUserBypassesFilter(): void {
    $currentUser = $this->createMock(AccountInterface::class);
    $currentUser->method('hasPermission')->willReturn(FALSE);
    $currentUser->method('getRoles')->willReturn(['anonymous']);
    $currentUser->method('id')->willReturn(0);

    $container = $this->setUpContainer($currentUser);
    $capturedBuild = NULL;
    $this->setUpRenderContextCapture($container, $capturedBuild);

    $query = $this->createMock(SelectInterface::class);
    $query->expects($this->never())->method('leftJoin');
    $query->expects($this->never())->method('where');

    markaspot_tenant_admin_query_taxonomy_term_access_alter($query);

    $this->assertNull(
      $capturedBuild,
      'Anonymous bypass must not add user cache context to public term listings.'
    );
  }

  /**
   * Tests that tenant admin with no jurisdictions gets an impossible condition.
   */
  public function testNoJurisdictionsBlocksAllTerms(): void {
    $currentUser = $this->createMock(AccountInterface::class);
    $currentUser->method('hasPermission')->willReturn(FALSE);
    $currentUser->method('getRoles')->willReturn(['authenticated', 'tenant_admin']);
    $currentUser->method('id')->willReturn(5);

    $container = $this->setUpContainer($currentUser);
    $this->setUpMembershipMocks($container, 5, []);
    \Drupal::setContainer($container);

    $query = $this->createMock(SelectInterface::class);
    $query->expects($this->once())->method('where')->with('1 = 0');
    $query->expects($this->never())->method('leftJoin');

    markaspot_tenant_admin_query_taxonomy_term_access_alter($query);
  }

  /**
   * Tests hierarchy resolution for child jurisdiction staff.
   *
   * A QPW staff member (group 10, child of BCP Council group 8) must see terms
   * from the full hierarchy [8, 9, 10], not just their direct group [10].
   * Without the hierarchy resolver, child staff get 0 results from
   * JSON:API because taxonomy terms are assigned to the root parent.
   */
  public function testChildJurisdictionResolvesFullHierarchy(): void {
    $currentUser = $this->createMock(AccountInterface::class);
    $currentUser->method('hasPermission')->willReturn(FALSE);
    $currentUser->method('getRoles')->willReturn(['authenticated', 'moderator']);
    $currentUser->method('id')->willReturn(5);

    $container = $this->setUpContainer($currentUser);
    $this->setUpMembershipMocks($container, 5, [10]);

    // The hierarchy resolver must expand child group [10] to full tree.
    // BCP Council (8) -> Bournemouth (9) -> Queens Park Ward (10).
    $resolver = $this->createMock(JurisdictionHierarchyResolverInterface::class);
    $resolver->expects($this->once())
      ->method('getTermJurisdictionIds')
      ->with(10)
      ->willReturn([8, 9, 10]);
    $container->set('markaspot_group.hierarchy_resolver', $resolver);
    $capturedBuild = NULL;
    $this->setUpRenderContextCapture($container, $capturedBuild);
    \Drupal::setContainer($container);

    // Mock the query with a taxonomy_term_field_data table.
    $query = $this->createMock(SelectInterface::class);
    $query->method('getTables')->willReturn([
      'td' => ['table' => 'taxonomy_term_field_data', 'alias' => 'td'],
    ]);

    // Capture the jurisdiction IDs passed to the IN condition.
    $capturedJurIds = NULL;
    $orGroup = $this->createMock(ConditionInterface::class);
    $orGroup->method('condition')
      ->willReturnCallback(function ($field, $value = NULL, $operator = NULL) use ($orGroup, &$capturedJurIds) {
        if ($field === 'fj.field_jurisdiction_target_id') {
          $capturedJurIds = $value;
        }
        return $orGroup;
      });
    $orGroup->method('isNull')->willReturnSelf();

    $query->method('orConditionGroup')->willReturn($orGroup);
    $query->expects($this->once())->method('leftJoin');
    $query->method('condition')->willReturnSelf();

    markaspot_tenant_admin_query_taxonomy_term_access_alter($query);

    // The critical assertion: filter must include the full hierarchy tree.
    $this->assertNotNull($capturedJurIds, 'Jurisdiction filter condition must be set.');
    sort($capturedJurIds);
    $this->assertEquals([8, 9, 10], $capturedJurIds,
      'Child jurisdiction staff must see terms from full hierarchy tree, not just direct group.');
    $this->assertIsArray($capturedBuild, 'Query access cacheability must bubble to the render context.');
    $this->assertContains('user', $capturedBuild['#cache']['contexts']);
    $this->assertContains('user.is_group_member:10', $capturedBuild['#cache']['contexts']);
    $this->assertContains('group_relationship_list:plugin:group_membership:group:10', $capturedBuild['#cache']['tags']);
    $this->assertContains('group_relationship_list:plugin:group_membership:entity:5', $capturedBuild['#cache']['tags']);
    $this->assertContains('group:10', $capturedBuild['#cache']['tags']);
    $this->assertContains('group_list', $capturedBuild['#cache']['tags']);
  }

  /**
   * Tests query is not altered without taxonomy_term_field_data.
   */
  public function testNoBaseTableSkipsAlter(): void {
    $currentUser = $this->createMock(AccountInterface::class);
    $currentUser->method('hasPermission')->willReturn(FALSE);
    $currentUser->method('getRoles')->willReturn(['authenticated', 'tenant_admin']);
    $currentUser->method('id')->willReturn(5);

    $container = $this->setUpContainer($currentUser);
    $this->setUpMembershipMocks($container, 5, [10]);

    $resolver = $this->createMock(JurisdictionHierarchyResolverInterface::class);
    $resolver->method('getTermJurisdictionIds')->willReturn([8, 9, 10]);
    $container->set('markaspot_group.hierarchy_resolver', $resolver);
    \Drupal::setContainer($container);

    // Query without taxonomy_term_field_data table.
    $query = $this->createMock(SelectInterface::class);
    $query->method('getTables')->willReturn([
      'n' => ['table' => 'node_field_data', 'alias' => 'n'],
    ]);
    $query->expects($this->never())->method('leftJoin');

    markaspot_tenant_admin_query_taxonomy_term_access_alter($query);
  }

  /**
   * Jurisdiction staff can view unpublished terms in their own scope.
   */
  public function testJurisdictionMemberCanViewOwnUnpublishedTerm(): void {
    $account = $this->createMock(AccountInterface::class);
    $account->method('id')->willReturn(5);
    $account->method('getRoles')->willReturn(['authenticated', 'moderator']);

    $container = $this->setUpContainer($account);
    $this->setUpMembershipMocks($container, 5, [42]);
    $this->setUpHierarchyResolver($container, [42 => [42]]);
    \Drupal::setContainer($container);

    $result = markaspot_tenant_admin_taxonomy_term_access(
      $this->createManagedTerm(FALSE, 42, $this->createJurisdictionGroup(42)),
      'view',
      $account
    );

    $this->assertTrue($result->isAllowed(), 'Jurisdiction staff can view unpublished terms in their own jurisdiction.');
    $this->assertContains('user', $result->getCacheContexts());
    $this->assertContains('user.is_group_member:42', $result->getCacheContexts());
    $this->assertContains('taxonomy_term:7', $result->getCacheTags());
    $this->assertContains('group:42', $result->getCacheTags());
    $this->assertContains('group_list', $result->getCacheTags());
    $this->assertContains('group_relationship_list:plugin:group_membership:group:42', $result->getCacheTags());
    $this->assertContains('group_relationship_list:plugin:group_membership:entity:5', $result->getCacheTags());
  }

  /**
   * Plain jurisdiction membership stays neutral for unpublished service_category.
   */
  public function testPlainJurisdictionMembershipCannotViewUnpublishedServiceCategory(): void {
    $account = $this->createMock(AccountInterface::class);
    $account->method('id')->willReturn(5);
    $account->method('getRoles')->willReturn(['authenticated']);

    $container = $this->setUpContainer($account);
    // User is a plain jur-member of group 42, but holds no staff group role.
    $this->setUpMembershipMocks($container, 5, [42], []);
    $this->setUpHierarchyResolver($container, [42 => [42]]);
    \Drupal::setContainer($container);

    $categoryResult = markaspot_tenant_admin_taxonomy_term_access(
      $this->createManagedTerm(FALSE, 42, $this->createJurisdictionGroup(42), 'service_category'),
      'view',
      $account
    );
    $this->assertTrue(
      $categoryResult->isNeutral(),
      'Plain jur-member without an elevated staff role must not gain unpublished service_category view access.',
    );

    // Pre-existing membership read policy for service_status stays intact.
    $statusResult = markaspot_tenant_admin_taxonomy_term_access(
      $this->createManagedTerm(FALSE, 42, $this->createJurisdictionGroup(42), 'service_status'),
      'view',
      $account
    );
    $this->assertTrue(
      $statusResult->isAllowed(),
      'Pre-existing service_status membership read policy must remain unchanged.',
    );
  }

  /**
   * Jurisdiction staff get neutral access for another jurisdiction's term.
   */
  public function testJurisdictionMemberGetsNeutralForForeignUnpublishedTerm(): void {
    $account = $this->createMock(AccountInterface::class);
    $account->method('id')->willReturn(5);
    $account->method('getRoles')->willReturn(['authenticated', 'moderator']);

    $container = $this->setUpContainer($account);
    $this->setUpMembershipMocks($container, 5, [99]);
    $this->setUpHierarchyResolver($container, [99 => [99]]);
    \Drupal::setContainer($container);

    $result = markaspot_tenant_admin_taxonomy_term_access(
      $this->createManagedTerm(FALSE, 42, $this->createJurisdictionGroup(42)),
      'view',
      $account
    );

    $this->assertTrue($result->isNeutral(), 'Foreign jurisdiction terms are left to normal taxonomy access.');
    $this->assertContains('user.is_group_member:42', $result->getCacheContexts());
    $this->assertContains('user.is_group_member:99', $result->getCacheContexts());
    $this->assertContains('group:42', $result->getCacheTags());
    $this->assertContains('group:99', $result->getCacheTags());
    $this->assertContains('group_list', $result->getCacheTags());
    $this->assertContains('group_relationship_list:plugin:group_membership:group:42', $result->getCacheTags());
    $this->assertContains('group_relationship_list:plugin:group_membership:group:99', $result->getCacheTags());
    $this->assertContains('group_relationship_list:plugin:group_membership:entity:5', $result->getCacheTags());
  }

  /**
   * Unloadable term jurisdictions do not emit group-member cache contexts.
   */
  public function testUnloadableTermJurisdictionOmitsSpecificMembershipContext(): void {
    $account = $this->createMock(AccountInterface::class);
    $account->method('id')->willReturn(5);
    $account->method('getRoles')->willReturn(['authenticated', 'moderator']);

    $container = $this->setUpContainer($account);
    $this->setUpMembershipMocks($container, 5, [99]);
    $this->setUpHierarchyResolver($container, [99 => [99]]);
    \Drupal::setContainer($container);

    $result = markaspot_tenant_admin_taxonomy_term_access(
      $this->createManagedTerm(FALSE, 42, NULL),
      'view',
      $account
    );

    $this->assertTrue(
      $result->isNeutral(),
      'Terms pointing at missing jurisdictions are not directly granted.'
    );
    $this->assertContains('user', $result->getCacheContexts());
    $this->assertContains('user.is_group_member:99', $result->getCacheContexts());
    $this->assertNotContains('user.is_group_member:42', $result->getCacheContexts());
  }

  /**
   * Global unpublished terms remain viewable to jurisdiction staff.
   */
  public function testJurisdictionMemberCanViewGlobalUnpublishedTerm(): void {
    $account = $this->createMock(AccountInterface::class);
    $account->method('id')->willReturn(5);
    $account->method('getRoles')->willReturn(['authenticated', 'moderator']);

    $container = $this->setUpContainer($account);
    $this->setUpMembershipMocks($container, 5, [42]);
    \Drupal::setContainer($container);

    $result = markaspot_tenant_admin_taxonomy_term_access(
      $this->createManagedTerm(FALSE, NULL),
      'view',
      $account
    );

    $this->assertTrue($result->isAllowed(), 'Jurisdiction staff can view shared unpublished terms.');
    $this->assertContains('user.is_group_member:42', $result->getCacheContexts());
    $this->assertContains('group:42', $result->getCacheTags());
    $this->assertContains('group_list', $result->getCacheTags());
    $this->assertContains('group_relationship_list:plugin:group_membership:group:42', $result->getCacheTags());
    $this->assertContains('group_relationship_list:plugin:group_membership:entity:5', $result->getCacheTags());
  }

  /**
   * Child jurisdiction staff can view inherited root terms.
   */
  public function testJurisdictionMemberCanViewHierarchyExpandedUnpublishedTerm(): void {
    $account = $this->createMock(AccountInterface::class);
    $account->method('id')->willReturn(5);
    $account->method('getRoles')->willReturn(['authenticated', 'moderator']);

    $container = $this->setUpContainer($account);
    $this->setUpMembershipMocks($container, 5, [10]);
    $this->setUpHierarchyResolver($container, [10 => [8, 9, 10]]);
    \Drupal::setContainer($container);

    $result = markaspot_tenant_admin_taxonomy_term_access(
      $this->createManagedTerm(FALSE, 8, $this->createJurisdictionGroup(8)),
      'view',
      $account
    );

    $this->assertTrue($result->isAllowed(), 'Child jurisdiction staff can view inherited root terms.');
    $this->assertContains('user.is_group_member:8', $result->getCacheContexts());
    $this->assertContains('user.is_group_member:10', $result->getCacheContexts());
    $this->assertContains('group:8', $result->getCacheTags());
    $this->assertContains('group:10', $result->getCacheTags());
    $this->assertContains('group_list', $result->getCacheTags());
  }

  /**
   * Citizens without jurisdiction memberships are unaffected.
   */
  public function testCitizenWithoutMembershipGetsNeutralForUnpublishedTerm(): void {
    $account = $this->createMock(AccountInterface::class);
    $account->method('id')->willReturn(5);
    $account->method('getRoles')->willReturn(['authenticated']);

    $container = $this->setUpContainer($account);
    $this->setUpMembershipMocks($container, 5, []);
    \Drupal::setContainer($container);

    $result = markaspot_tenant_admin_taxonomy_term_access(
      $this->createManagedTerm(FALSE, 42, $this->createJurisdictionGroup(42)),
      'view',
      $account
    );

    $this->assertTrue($result->isNeutral(), 'Citizens without memberships are left to normal taxonomy access.');
  }

  /**
   * Drifted tenant_admin users without memberships are not directly granted.
   */
  public function testTenantAdminWithoutMembershipGetsNeutralForGlobalUnpublishedTerm(): void {
    $account = $this->createMock(AccountInterface::class);
    $account->method('id')->willReturn(5);
    $account->method('getRoles')->willReturn(['authenticated', 'tenant_admin']);

    $container = $this->setUpContainer($account);
    $this->setUpMembershipMocks($container, 5, []);
    \Drupal::setContainer($container);

    $result = markaspot_tenant_admin_taxonomy_term_access(
      $this->createManagedTerm(FALSE, NULL),
      'view',
      $account
    );

    $this->assertTrue($result->isNeutral(), 'Tenant admins without memberships follow the same fail-closed membership rule.');
  }

  /**
   * Published terms remain untouched by the unpublished-term grant.
   */
  public function testPublishedTermViewStaysNeutral(): void {
    $account = $this->createMock(AccountInterface::class);
    $account->method('id')->willReturn(5);
    $account->method('getRoles')->willReturn(['authenticated', 'moderator']);

    $container = $this->setUpContainer($account);
    $this->setUpMembershipMocks($container, 5, [42]);
    \Drupal::setContainer($container);

    $result = markaspot_tenant_admin_taxonomy_term_access(
      $this->createManagedTerm(TRUE, 42, $this->createJurisdictionGroup(42)),
      'view',
      $account
    );

    $this->assertTrue($result->isNeutral(), 'Published terms are handled by normal taxonomy access.');
  }

  /**
   * The write scope binds tenant staff in web requests, not system runs.
   *
   * Anonymous accounts hold no managed taxonomy permission, so the scope never
   * applied to them. A drush process acting as a tenant admin (an update hook
   * that switches accounts) is trusted like a site administrator.
   */
  public function testTaxonomyWriteScopeSkipsTrustedSystemContext(): void {
    $account = $this->createMock(AccountInterface::class);
    $account->method('id')->willReturn(5);
    $account->method('hasPermission')->willReturn(FALSE);
    $account->method('getRoles')->willReturn(['authenticated', 'tenant_admin']);
    $container = $this->setUpContainer($account);
    $this->setUpMembershipMocks($container, 5, [42]);
    $kernel = $this->createMock(DrupalKernelInterface::class);
    $container->set('markaspot.system_write_context', new SystemWriteContext($kernel, 'fpm-fcgi'));
    \Drupal::setContainer($container);

    $own = $this->createManagedTerm(TRUE, 42);
    $own->method('isNew')->willReturn(TRUE);
    markaspot_tenant_admin_taxonomy_term_presave($own);
    $foreign = $this->createManagedTerm(TRUE, 99);
    $foreign->method('isNew')->willReturn(TRUE);
    try {
      markaspot_tenant_admin_taxonomy_term_presave($foreign);
      $this->fail('A tenant admin saved a term of a foreign jurisdiction.');
    }
    catch (EntityStorageException $exception) {
      $this->assertSame('Taxonomy term belongs to a different jurisdiction.', $exception->getMessage());
    }
    $category = $this->createMock(TermInterface::class);
    $category->method('bundle')->willReturn('service_category');
    $category->method('hasField')->with('field_jurisdiction')->willReturn(TRUE);
    $category->method('get')->with('field_jurisdiction')->willReturn($this->createJurisdictionField(99, NULL));
    try {
      markaspot_tenant_admin_taxonomy_term_predelete($category);
      $this->fail('A tenant admin deleted a term of a foreign jurisdiction.');
    }
    catch (EntityStorageException) {
      $this->addToAssertionCount(1);
    }

    $container->set('markaspot.system_write_context', new SystemWriteContext($kernel, 'cli'));
    markaspot_tenant_admin_taxonomy_term_presave($foreign);
    markaspot_tenant_admin_taxonomy_term_predelete($category);
    $this->addToAssertionCount(2);
  }

  /**
   * Filtered drafts match per-vocabulary policies with and without tenant_admin.
   */
  #[\PHPUnit\Framework\Attributes\DataProvider('draftFilterScopes')]
  public function testFilteredDraftSubsetMatchesInheritedTaxonomyScope(
    bool $tenant_admin_enabled,
    array $member_ids,
    array $staff_ids,
    array $expected_subsets,
    bool $veto,
    array $drupal_roles = ['authenticated', 'moderator'],
  ): void {
    $account = $this->createMock(AccountInterface::class);
    $account->method('id')->willReturn(5);
    $account->method('isAuthenticated')->willReturn(TRUE);
    $account->method('getRoles')->willReturn($drupal_roles);
    $container = $this->setUpContainer($account);
    $this->setUpMembershipMocks($container, 5, $member_ids, $staff_ids);
    $this->setUpHierarchyResolver($container, [10 => [8, 9, 10]]);
    $handler = $this->createMock(ModuleHandlerInterface::class);
    $handler->method('moduleExists')->willReturnCallback(static fn($module) => $module === 'markaspot_group' || ($tenant_admin_enabled && $module === 'markaspot_tenant_admin'));
    $handler->method('invokeAllWith')->willReturnCallback(static function ($hook, $callback) use ($veto): void {
      $callback(static fn() => [
        JsonApiFilter::AMONG_PUBLISHED => AccessResult::allowed(),
        JsonApiFilter::AMONG_ALL => $veto ? AccessResult::forbidden() : AccessResult::neutral(),
      ], 'test_core');
    });
    $container->set('module_handler', $handler);
    \Drupal::setContainer($container);
    $definition = $this->createMock(EntityTypeInterface::class);
    $definition->method('id')->willReturn('taxonomy_term');
    $definition->method('getKey')->willReturnCallback(static fn($key) => $key === 'published' ? 'status' : NULL);
    $definition->method('getListCacheTags')->willReturn(['taxonomy_term_list']);
    ManagedContentQueryGuard::setModuleHandler($handler);
    $method = new \ReflectionMethod(ManagedContentQueryGuard::class, 'getAccessConditionForKnownSubsets');
    $cache = new CacheableMetadata();
    $condition = $method->invoke(NULL, $definition, $account, $cache);
    if ($expected_subsets === [] || $veto) {
      $this->assertEquals(new EntityCondition('status', 1), $condition);
      return;
    }
    $this->assertSame('OR', $condition->conjunction());
    [$published, $drafts] = array_values($condition->members());
    $this->assertEquals(new EntityCondition('status', 1), $published);

    $actual_branches = $drafts->conjunction() === 'OR'
      ? array_values($drafts->members())
      : [$drafts];
    $this->assertCount(count($expected_subsets), $actual_branches);

    foreach ($expected_subsets as $index => [$expected_vocabs, $expected_ids]) {
      [$vocabularies, $scope] = array_values($actual_branches[$index]->members());
      $this->assertEquals(new EntityCondition('vid', $expected_vocabs, 'IN'), $vocabularies);
      $this->assertEquals([
        new EntityCondition('field_jurisdiction.target_id', $expected_ids, 'IN'),
        new EntityCondition('field_jurisdiction.target_id', NULL, 'IS NULL'),
      ], array_values($scope->members()));
    }
    $this->assertSame(0, $cache->getCacheMaxAge());
    $this->assertContains('user', $cache->getCacheContexts());
  }

  /**
   * Provides per-vocabulary taxonomy policies and denial boundaries.
   */
  public static function draftFilterScopes(): array {
    return [
      'tenant_admin on, moderator staff' => [
        TRUE,
        [10],
        [10],
        [
          [['service_category'], [8, 9, 10]],
          [['service_status', 'internal_status'], [8, 9, 10]],
        ],
        FALSE,
        ['authenticated', 'moderator'],
      ],
      'tenant_admin on, plain jur-member keeps status only' => [
        TRUE,
        [10],
        [],
        [
          [['service_status', 'internal_status'], [8, 9, 10]],
        ],
        FALSE,
        ['authenticated'],
      ],
      'group-only mode, moderator gets service_category only' => [
        FALSE,
        [10],
        [10],
        [
          [['service_category'], [8, 9, 10]],
        ],
        FALSE,
        ['authenticated', 'moderator'],
      ],
      'group-only mode, editorial gets service_category only' => [
        FALSE,
        [10],
        [10],
        [
          [['service_category'], [8, 9, 10]],
        ],
        FALSE,
        ['authenticated', 'editorial_board'],
      ],
      'group-only mode, tenant_admin gets inherited category and direct status' => [
        FALSE,
        [10],
        [10],
        [
          [['service_category'], [8, 9, 10]],
          [['service_status'], [10]],
        ],
        FALSE,
        ['authenticated', 'tenant_admin'],
      ],
      'group-only mode, plain jur-member excluded' => [
        FALSE,
        [10],
        [],
        [],
        FALSE,
        ['authenticated'],
      ],
      'no membership' => [
        TRUE,
        [],
        [],
        [],
        FALSE,
        ['authenticated', 'moderator'],
      ],
      'explicit veto' => [
        TRUE,
        [10],
        [10],
        [[['service_category'], [8, 9, 10]]],
        TRUE,
        ['authenticated', 'moderator'],
      ],
    ];
  }

}
