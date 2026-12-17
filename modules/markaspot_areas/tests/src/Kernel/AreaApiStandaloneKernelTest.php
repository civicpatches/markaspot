<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_areas\Kernel;

use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Core\Site\Settings;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\group\Entity\Group;
use Drupal\group\Entity\GroupRole;
use Drupal\group\Entity\GroupType;
use Drupal\KernelTests\KernelTestBase;
use Drupal\markaspot_areas\Controller\AreaApiController;
use Drupal\markaspot_areas\Service\AreaAccessPolicy;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Verifies Areas HTTP API standalone OSS mode without markaspot_nuxt installed.
 */
#[PhpUnitGroup('markaspot_areas')]
#[RunTestsInSeparateProcesses]
final class AreaApiStandaloneKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'filter',
    'text',
    'node',
    'taxonomy',
    'entity',
    'flexible_permissions',
    'group',
    'markaspot_group',
    'markaspot_areas',
  ];

  /**
   * Disable uid 1 bypass.
   */
  protected bool $usesSuperUserAccessPolicy = FALSE;

  /**
   * Root jurisdiction.
   */
  private Group $rootGroup;

  /**
   * Authorized viewer account.
   */
  private User $viewer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    foreach ([
      'user',
      'node',
      'taxonomy_term',
      'group',
      'group_relationship',
      'group_config_wrapper',
      'markaspot_area_set',
    ] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('node', ['node_access']);
    $this->installSchema('markaspot_areas', ['markaspot_areas_decision']);
    $this->installConfig(['system', 'user', 'field', 'node', 'taxonomy', 'group']);

    FieldStorageConfig::create([
      'field_name' => 'field_all_groups_member',
      'entity_type' => 'user',
      'type' => 'boolean',
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_all_groups_member',
      'entity_type' => 'user',
      'bundle' => 'user',
      'label' => 'All',
    ])->save();
    User::create(['uid' => 0, 'name' => '', 'status' => 0])->save();
    User::create(['uid' => 1, 'name' => 'system_root', 'status' => 1])->save();

    GroupType::create(['id' => 'jur', 'label' => 'Jurisdiction', 'creator_membership' => FALSE])->save();
    GroupType::create(['id' => 'org', 'label' => 'Organisation', 'creator_membership' => FALSE])->save();
    $rel = $this->container->get('entity_type.manager')->getStorage('group_relationship_type');
    foreach (['jur', 'org'] as $gt) {
      if (!$rel->load($gt . '-group_membership')) {
        $rel->createFromPlugin(GroupType::load($gt), 'group_membership')->save();
      }
    }
    GroupRole::create([
      'id' => 'jur-tenant_admin',
      'label' => 'Tenant Admin',
      'group_type' => 'jur',
      'scope' => 'individual',
      'permissions' => ['view group'],
    ])->save();

    FieldStorageConfig::create([
      'field_name' => 'field_parent_jurisdiction',
      'entity_type' => 'group',
      'type' => 'entity_reference',
      'settings' => ['target_type' => 'group'],
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_parent_jurisdiction',
      'entity_type' => 'group',
      'bundle' => 'jur',
      'label' => 'Parent',
    ])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_jurisdiction',
      'entity_type' => 'group',
      'type' => 'entity_reference',
      'settings' => ['target_type' => 'group'],
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_jurisdiction',
      'entity_type' => 'group',
      'bundle' => 'org',
      'label' => 'Jurisdiction',
    ])->save();

    Vocabulary::create(['vid' => 'service_category', 'name' => 'Service Category'])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_jurisdiction',
      'entity_type' => 'taxonomy_term',
      'type' => 'entity_reference',
      'cardinality' => FieldStorageDefinitionInterface::CARDINALITY_UNLIMITED,
      'settings' => ['target_type' => 'group'],
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_jurisdiction',
      'entity_type' => 'taxonomy_term',
      'bundle' => 'service_category',
      'label' => 'Jurisdiction',
    ])->save();
    $this->container->get('entity_field.manager')->clearCachedFieldDefinitions();

    $this->rootGroup = Group::create(['type' => 'jur', 'label' => 'Example City', 'status' => 1]);
    $this->rootGroup->save();

    Role::create([
      'id' => 'viewer',
      'label' => 'Viewer',
      'permissions' => [AreaAccessPolicy::PERM_VIEW, 'access content'],
    ])->save();
    $this->viewer = User::create(['name' => 'viewer', 'status' => 1, 'roles' => ['viewer']]);
    $this->viewer->save();
    $this->rootGroup->addMember($this->viewer, ['group_roles' => ['jur-tenant_admin']]);
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * Tests standalone operating-mode fallback when markaspot_nuxt is absent.
   */
  public function testStandaloneOperatingModeFallback(): void {
    $this->assertFalse($this->container->get('module_handler')->moduleExists('markaspot_nuxt'));

    $base = Settings::getAll();
    try {
      // Unset without markaspot_fastmap -> 200.
      unset($base['markaspot_operating_mode']);
      new Settings($base);
      $this->assertSame(200, $this->sendGet('/api/areas/' . $this->rootGroup->id())->getStatusCode());

      // Explicit self_hosted -> 200.
      new Settings($base + ['markaspot_operating_mode' => 'self_hosted']);
      $this->assertSame(200, $this->sendGet('/api/areas/' . $this->rootGroup->id())->getStatusCode());

      // Explicit saas without markaspot_nuxt -> 403.
      new Settings($base + ['markaspot_operating_mode' => 'saas']);
      $res = $this->sendGet('/api/areas/' . $this->rootGroup->id());
      $this->assertSame(403, $res->getStatusCode());
      $this->assertSame('feature_disabled', json_decode((string) $res->getContent(), TRUE)['code']);

      // Unset mode with markaspot_fastmap present -> 403.
      new Settings($base);
      $origHandler = $this->container->get('module_handler');
      $proxyHandler = $this->createMock(ModuleHandlerInterface::class);
      $proxyHandler->method('moduleExists')->willReturnCallback(
        static fn(string $module): bool => $module === 'markaspot_fastmap' || $origHandler->moduleExists($module),
      );
      $this->container->set('module_handler', $proxyHandler);
      try {
        $this->container->get('current_user')->setAccount($this->viewer);
        $controller = AreaApiController::create($this->container);
        $fastmapRes = $controller->get((string) $this->rootGroup->id(), Request::create('http://localhost/api/areas/' . $this->rootGroup->id(), 'GET'));
        $this->assertSame(403, $fastmapRes->getStatusCode());
        $this->assertSame('feature_disabled', json_decode((string) $fastmapRes->getContent(), TRUE)['code']);
      }
      finally {
        $this->container->set('module_handler', $origHandler);
      }
    }
    finally {
      new Settings($base);
    }
  }

  /**
   * Tests AreaTargetValidator rejects unpublished service_category terms.
   */
  public function testTargetValidatorRejectsUnpublishedCategory(): void {
    $published = Term::create(['vid' => 'service_category', 'name' => 'Lighting', 'status' => 1]);
    $published->save();
    $unpublished = Term::create(['vid' => 'service_category', 'name' => 'Archived', 'status' => 0]);
    $unpublished->save();

    $validator = $this->container->get('markaspot_areas.target_validator');
    $errors = $validator->validateCategoryTerms([(int) $published->id(), (int) $unpublished->id()], (int) $this->rootGroup->id());
    $this->assertSame([(int) $unpublished->id() => 'category_unpublished'], $errors);

    $eligible = $validator->loadEligibleCategoriesForAdmin((int) $this->rootGroup->id(), $this->viewer);
    $this->assertArrayHasKey((int) $published->id(), $eligible);
    $this->assertArrayNotHasKey((int) $unpublished->id(), $eligible);
  }

  /**
   * Dispatches a cookie-authenticated GET request.
   */
  private function sendGet(string $path) {
    $session = new Session(new MockArraySessionStorage());
    $session->start();
    $session->set('uid', (int) $this->viewer->id());
    $request = Request::create('http://localhost' . $path, 'GET');
    $this->container->get('router.request_context')->fromRequest($request);
    $this->container->get('current_route_match')->resetRouteMatch();
    $request->setSession($session);
    $cookieName = $this->container->get('session_configuration')->getOptions($request)['name'];
    $request->cookies->set($cookieName, $session->getId());
    $request->headers->set('Accept', 'application/json');
    $this->container->get('current_user')->setAccount(new AnonymousUserSession());
    return $this->container->get('http_kernel')->handle($request);
  }

}
