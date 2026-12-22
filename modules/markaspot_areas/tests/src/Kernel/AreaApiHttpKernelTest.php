<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_areas\Kernel;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\Lock\DatabaseLockBackend;
use Drupal\Core\Logger\RfcLoggerTrait;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Core\Site\Settings;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\group\Entity\Group;
use Drupal\group\Entity\GroupRole;
use Drupal\group\Entity\GroupType;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\markaspot_areas\Controller\AreaApiController;
use Drupal\markaspot_areas\Geometry\GeoJsonNormalizer;
use Drupal\markaspot_areas\Geometry\GeoLimits;
use Drupal\markaspot_areas\Model\AreaDefinition;
use Drupal\markaspot_areas\Model\AreaResolutionResult;
use Drupal\markaspot_areas\Model\AreaRule;
use Drupal\markaspot_areas\Model\AreaScope;
use Drupal\markaspot_areas\Model\AreaSetDocument;
use Drupal\markaspot_areas\Service\AreaAccessPolicy;
use Drupal\markaspot_areas\Service\AreaSetManager;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\services_api_key_auth\Entity\ApiKey;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Full-stack HTTP kernel tests for the Mark-a-Spot Areas JSON API.
 *
 * Exercises cookie-only authentication, CSRF header tokens, Page Cache and
 * Dynamic Page Cache isolation, entitlement matrix, strict JSON validation,
 * geometry_ref pinning, stateless HMAC GeoJSON imports, simulation,
 * decision audit responses, flood limits, and per-root locking.
 */
#[PhpUnitGroup('markaspot_areas')]
#[RunTestsInSeparateProcesses]
final class AreaApiHttpKernelTest extends KernelTestBase {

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
    'file',
    'image',
    'taxonomy',
    'options',
    'datetime',
    'language',
    'content_translation',
    'color_field',
    'geolocation',
    'entity',
    'entity_reference_revisions',
    'paragraphs',
    'flexible_permissions',
    'group',
    'gnode',
    'field_permissions',
    'serialization',
    'jsonapi',
    'jsonapi_extras',
    'jsonapi_resources',
    'page_cache',
    'dynamic_page_cache',
    'services_api_key_auth',
    'rest',
    'markaspot_validation',
    'markaspot_group',
    'markaspot_nuxt',
    'markaspot_areas',
  ];

  /**
   * Disable uid 1 bypass so every permission check is exercised strictly.
   */
  protected bool $usesSuperUserAccessPolicy = FALSE;

  /**
   * Saved Settings snapshot restored in tearDown().
   *
   * @var array<string, mixed>
   */
  private array $originalSettings = [];

  /**
   * Root jurisdiction A.
   */
  private Group $rootA;

  /**
   * Child jurisdiction under root A.
   */
  private Group $subA;

  /**
   * Root jurisdiction B.
   */
  private Group $rootB;

  /**
   * Jurisdiction with broken parent reference.
   */
  private Group $brokenJur;

  /**
   * Eligible organisation in root A.
   */
  private Group $orgWest;

  /**
   * Second eligible organisation in root A.
   */
  private Group $orgEast;

  /**
   * Eligible fallback organisation in root A.
   */
  private Group $orgFallback;

  /**
   * Organisation in root A without viewer access for standard staff.
   */
  private Group $orgHidden;

  /**
   * Organisation in root B.
   */
  private Group $orgForeign;

  /**
   * Eligible published category for root A.
   */
  private Term $catLitter;

  /**
   * Second eligible published category for root A.
   */
  private Term $catLighting;

  /**
   * Unpublished category for root A.
   */
  private Term $catUnpublished;

  /**
   * Category scoped to root B.
   */
  private Term $catForeign;

  /**
   * Category in an unrelated vocabulary.
   */
  private Term $catWrongVocab;

  /**
   * Viewer-only admin on root A.
   */
  private User $viewerA;

  /**
   * Editor-only admin on root A.
   */
  private User $editorA;

  /**
   * Publisher-only admin on root A.
   */
  private User $publisherA;

  /**
   * Decisions-only admin on root A.
   */
  private User $decisionsOnlyA;

  /**
   * Full admin on root A (all four permissions).
   */
  private User $fullAdminA;

  /**
   * Second full admin on root A (for cross-user import token checks).
   */
  private User $fullAdminA2;

  /**
   * Admin on sub-jurisdiction A.
   */
  private User $subAdminA;

  /**
   * Full admin on root B.
   */
  private User $fullAdminB;

  /**
   * Plain member on root A without explicit admin group role.
   */
  private User $plainMemberA;

  /**
   * Active sessions keyed by UID.
   *
   * @var array<int, \Symfony\Component\HttpFoundation\Session\Session>
   */
  private array $sessions = [];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->setParameter('install_profile', NULL);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->originalSettings = Settings::getAll();
    new Settings($this->originalSettings + ['markaspot_operating_mode' => 'self_hosted']);

    foreach ([
      'user',
      'node',
      'file',
      'taxonomy_term',
      'paragraph',
      'group',
      'group_relationship',
      'group_config_wrapper',
      'markaspot_area_set',
    ] as $entityType) {
      $this->installEntitySchema($entityType);
    }
    $this->installSchema('node', ['node_access']);
    $this->installSchema('file', ['file_usage']);
    $this->installSchema('markaspot_areas', ['markaspot_areas_decision']);
    $this->installConfig([
      'system',
      'user',
      'field',
      'filter',
      'node',
      'taxonomy',
      'group',
      'language',
      'services_api_key_auth',
    ]);

    ConfigurableLanguage::createFromLangcode('de')->save();

    $this->createField('user', 'user', 'field_all_groups_member', 'boolean');
    User::create(['uid' => 0, 'name' => '', 'status' => 0])->save();
    User::create(['uid' => 1, 'name' => 'system_root', 'status' => 1])->save();

    NodeType::create(['type' => 'service_request', 'name' => 'Service Request'])->save();
    $this->createField('node', 'service_request', 'field_jurisdiction', 'entity_reference', ['target_type' => 'group'], FieldStorageDefinitionInterface::CARDINALITY_UNLIMITED);
    $this->createField('node', 'service_request', 'field_organisation', 'entity_reference', ['target_type' => 'group'], FieldStorageDefinitionInterface::CARDINALITY_UNLIMITED);
    $this->createField('node', 'service_request', 'field_assignee', 'entity_reference', ['target_type' => 'user']);

    GroupType::create(['id' => 'jur', 'label' => 'Jurisdiction', 'creator_membership' => FALSE])->save();
    GroupType::create(['id' => 'org', 'label' => 'Organisation', 'creator_membership' => FALSE])->save();
    $relStorage = $this->container->get('entity_type.manager')->getStorage('group_relationship_type');
    foreach (['jur', 'org'] as $gt) {
      if (!$relStorage->load($gt . '-group_membership')) {
        $relStorage->createFromPlugin(GroupType::load($gt), 'group_membership')->save();
      }
      if (!$relStorage->load($gt . '-group_node-service_request')) {
        $relStorage->createFromPlugin(GroupType::load($gt), 'group_node:service_request')->save();
      }
    }

    GroupRole::create([
      'id' => 'jur-tenant_admin',
      'label' => 'Tenant Admin',
      'group_type' => 'jur',
      'scope' => 'individual',
      'permissions' => ['view group', 'view group_node:service_request entity'],
    ])->save();
    GroupRole::create([
      'id' => 'jur-org_member',
      'label' => 'Organisation Member',
      'group_type' => 'jur',
      'scope' => 'individual',
      'permissions' => ['view group'],
    ])->save();
    GroupRole::create([
      'id' => 'jur-member',
      'label' => 'Member',
      'group_type' => 'jur',
      'scope' => 'individual',
      'permissions' => ['view group'],
    ])->save();
    GroupRole::create([
      'id' => 'org-viewer',
      'label' => 'Org Viewer',
      'group_type' => 'org',
      'scope' => 'individual',
      'permissions' => ['view group', 'view unpublished group'],
    ])->save();

    $this->createField('group', 'jur', 'field_parent_jurisdiction', 'entity_reference', ['target_type' => 'group']);
    $this->createField('group', 'jur', 'field_nuxt_config', 'string_long', [], 1, TRUE);
    $this->createField('group', 'jur', 'field_tier', 'string');
    $this->createField('group', 'org', 'field_jurisdiction', 'entity_reference', ['target_type' => 'group']);

    Vocabulary::create(['vid' => 'service_category', 'name' => 'Service Category'])->save();
    Vocabulary::create(['vid' => 'other_vocab', 'name' => 'Other Vocabulary'])->save();
    $this->createField('taxonomy_term', 'service_category', 'field_jurisdiction', 'entity_reference', ['target_type' => 'group'], FieldStorageDefinitionInterface::CARDINALITY_UNLIMITED);
    $this->container->get('entity_field.manager')->clearCachedFieldDefinitions();

    $this->rootA = Group::create([
      'type' => 'jur',
      'label' => 'Example City',
      'status' => 1,
      'field_nuxt_config' => '{"features":{"organisations":true}}',
    ]);
    $this->rootA->save();
    $this->subA = Group::create([
      'type' => 'jur',
      'label' => 'District North',
      'status' => 1,
      'field_parent_jurisdiction' => $this->rootA->id(),
    ]);
    $this->subA->save();
    $this->rootB = Group::create([
      'type' => 'jur',
      'label' => 'Other City',
      'status' => 1,
      'field_nuxt_config' => '{"features":{"organisations":true}}',
    ]);
    $this->rootB->save();
    $this->brokenJur = Group::create([
      'type' => 'jur',
      'label' => 'Broken City',
      'status' => 1,
      'field_parent_jurisdiction' => 999999,
    ]);
    $this->brokenJur->save();

    $this->orgWest = $this->createOrg('West Team', $this->rootA);
    $this->orgEast = $this->createOrg('East Team', $this->rootA);
    $this->orgFallback = $this->createOrg('Fallback Team', $this->rootA);
    $this->orgHidden = $this->createOrg('Hidden Team', $this->rootA);
    $this->orgForeign = $this->createOrg('Foreign Team', $this->rootB);

    $this->catLitter = Term::create([
      'vid' => 'service_category',
      'name' => 'Litter',
      'status' => 1,
      'field_jurisdiction' => [$this->rootA->id()],
    ]);
    $this->catLitter->save();
    $this->catLighting = Term::create([
      'vid' => 'service_category',
      'name' => 'Lighting',
      'status' => 1,
      'field_jurisdiction' => [$this->rootA->id()],
    ]);
    $this->catLighting->save();
    $this->catUnpublished = Term::create([
      'vid' => 'service_category',
      'name' => 'Archived',
      'status' => 0,
      'field_jurisdiction' => [$this->rootA->id()],
    ]);
    $this->catUnpublished->save();
    $this->catForeign = Term::create([
      'vid' => 'service_category',
      'name' => 'Foreign Cat',
      'status' => 1,
      'field_jurisdiction' => [$this->rootB->id()],
    ]);
    $this->catForeign->save();
    $this->catWrongVocab = Term::create(['vid' => 'other_vocab', 'name' => 'Other', 'status' => 1]);
    $this->catWrongVocab->save();

    Role::create(['id' => 'r_view', 'label' => 'View', 'permissions' => [AreaAccessPolicy::PERM_VIEW, 'access content']])->save();
    Role::create(['id' => 'r_edit', 'label' => 'Edit', 'permissions' => [AreaAccessPolicy::PERM_EDIT, 'access content']])->save();
    Role::create([
      'id' => 'r_pub',
      'label' => 'Publish',
      'permissions' => [AreaAccessPolicy::PERM_PUBLISH, 'access content'],
    ])->save();
    Role::create([
      'id' => 'r_dec',
      'label' => 'Decisions',
      'permissions' => [
        AreaAccessPolicy::PERM_VIEW_DECISIONS,
        'access content',
        'view service_request revisions',
      ],
    ])->save();

    $this->viewerA = $this->createAccount('viewer_a', ['r_view']);
    $this->rootA->addMember($this->viewerA, ['group_roles' => ['jur-tenant_admin']]);
    $this->orgWest->addMember($this->viewerA, ['group_roles' => ['org-viewer']]);
    $this->orgFallback->addMember($this->viewerA, ['group_roles' => ['org-viewer']]);

    $this->editorA = $this->createAccount('editor_a', ['r_edit']);
    $this->rootA->addMember($this->editorA, ['group_roles' => ['jur-tenant_admin']]);
    $this->orgWest->addMember($this->editorA, ['group_roles' => ['org-viewer']]);
    $this->orgEast->addMember($this->editorA, ['group_roles' => ['org-viewer']]);
    $this->orgFallback->addMember($this->editorA, ['group_roles' => ['org-viewer']]);

    $this->publisherA = $this->createAccount('publisher_a', ['r_pub']);
    $this->rootA->addMember($this->publisherA, ['group_roles' => ['jur-tenant_admin']]);
    $this->orgWest->addMember($this->publisherA, ['group_roles' => ['org-viewer']]);
    $this->orgFallback->addMember($this->publisherA, ['group_roles' => ['org-viewer']]);

    $this->decisionsOnlyA = $this->createAccount('decisions_a', ['r_dec']);
    $this->rootA->addMember($this->decisionsOnlyA, ['group_roles' => ['jur-tenant_admin']]);
    $this->orgWest->addMember($this->decisionsOnlyA, ['group_roles' => ['org-viewer']]);

    $this->fullAdminA = $this->createAccount('full_a', ['r_view', 'r_edit', 'r_pub', 'r_dec']);
    $this->rootA->addMember($this->fullAdminA, ['group_roles' => ['jur-tenant_admin']]);
    $this->orgWest->addMember($this->fullAdminA, ['group_roles' => ['org-viewer']]);
    $this->orgEast->addMember($this->fullAdminA, ['group_roles' => ['org-viewer']]);
    $this->orgFallback->addMember($this->fullAdminA, ['group_roles' => ['org-viewer']]);

    $this->fullAdminA2 = $this->createAccount('full_a2', ['r_view', 'r_edit', 'r_pub', 'r_dec']);
    $this->rootA->addMember($this->fullAdminA2, ['group_roles' => ['jur-tenant_admin']]);
    $this->orgWest->addMember($this->fullAdminA2, ['group_roles' => ['org-viewer']]);

    $this->subAdminA = $this->createAccount('sub_a', ['r_view', 'r_edit', 'r_pub']);
    $this->subA->addMember($this->subAdminA, ['group_roles' => ['jur-tenant_admin']]);

    $this->fullAdminB = $this->createAccount('full_b', ['r_view', 'r_edit', 'r_pub', 'r_dec']);
    $this->rootB->addMember($this->fullAdminB, ['group_roles' => ['jur-tenant_admin']]);
    $this->orgForeign->addMember($this->fullAdminB, ['group_roles' => ['org-viewer']]);

    $this->plainMemberA = $this->createAccount('plain_a', ['r_view', 'r_edit', 'r_pub', 'r_dec']);
    $this->rootA->addMember($this->plainMemberA, ['group_roles' => ['jur-member']]);

    $this->brokenJur->addMember($this->fullAdminA, ['group_roles' => ['jur-tenant_admin']]);

    $this->config('markaspot_nuxt.settings')->set('enterprise_showcase', '')->save();
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    new Settings($this->originalSettings);
    parent::tearDown();
  }

  /**
   * Tests cookie-only auth, CSRF, pre-controller JSON errors, and caching.
   */
  public function testAuthCsrfHeadersAndCacheIsolation(): void {
    $url = '/api/areas/' . $this->rootA->id();

    // Anonymous -> 403/401 curated JSON with strict no-store headers.
    $anon = $this->request('GET', $url, NULL);
    $this->assertContains($anon->getStatusCode(), [401, 403]);
    $this->assertSecurityHeaders($anon);
    $anonData = $this->decodeJson($anon);
    $this->assertArrayHasKey('error', $anonData);
    $this->assertArrayHasKey('code', $anonData);

    // API key alone -> 403.
    ApiKey::create([
      'id' => 'test_key',
      'label' => 'Test Key',
      'key' => 'secret-test-key',
      'user_uuid' => $this->fullAdminA->uuid(),
    ])->save();
    $apiOnly = $this->request('GET', $url, NULL, headers: ['api_key' => 'secret-test-key']);
    $this->assertSame(403, $apiOnly->getStatusCode());
    $this->assertSecurityHeaders($apiOnly);

    // Mixed cookie + API key -> the session alone decides.
    $mixed = $this->request('GET', $url, $this->fullAdminA, headers: ['api_key' => 'secret-test-key']);
    $this->assertSame(200, $mixed->getStatusCode(), (string) $mixed->getContent());
    $this->assertSecurityHeaders($mixed);

    // The key of an authorized account never lifts a foreign session.
    $foreignMixed = $this->request('GET', $url, $this->fullAdminB, headers: ['api_key' => 'secret-test-key']);
    $this->assertSame(403, $foreignMixed->getStatusCode());
    $this->assertSecurityHeaders($foreignMixed);

    // The key does not replace the CSRF token on writes either.
    $mixedWrite = $this->request('POST', $url . '/validate', $this->fullAdminA, '{}', ['api_key' => 'secret-test-key'], csrf: FALSE);
    $this->assertSame(403, $mixedWrite->getStatusCode());
    // With the token the same write passes the access gate and fails only on
    // its empty body.
    $mixedWrite = $this->request('POST', $url . '/validate', $this->fullAdminA, '{}', ['api_key' => 'secret-test-key']);
    $this->assertSame(400, $mixedWrite->getStatusCode());

    // Authorized cookie -> 200.
    $ok = $this->request('GET', $url, $this->fullAdminA);
    $this->assertSame(200, $ok->getStatusCode(), (string) $ok->getContent());
    $this->assertSecurityHeaders($ok);

    // Same URL immediately requested by anonymous and foreign -> never cached.
    $this->assertContains($this->request('GET', $url, NULL)->getStatusCode(), [401, 403]);
    $this->assertSame(403, $this->request('GET', $url, $this->fullAdminB)->getStatusCode());

    // Revoke membership role -> same URL immediately returns 403.
    $this->rootA->removeMember($this->fullAdminA);
    $this->container->get('cache.group_memberships_chained')->deleteAll();
    $this->assertSame(403, $this->request('GET', $url, $this->fullAdminA)->getStatusCode());
    $this->rootA->addMember($this->fullAdminA, ['group_roles' => ['jur-tenant_admin']]);
    $this->container->get('cache.group_memberships_chained')->deleteAll();

    // Missing CSRF header on POST/PUT (including validate, import, simulate).
    foreach ([
      ['PUT', $url . '/draft', '{}', 'application/json'],
      ['POST', $url . '/validate', '{}', 'application/json'],
      ['POST', $url . '/publish', '{}', 'application/json'],
      ['POST', $url . '/simulate', '{}', 'application/json'],
      ['POST', $url . '/revisions/1/restore', '{}', 'application/json'],
      ['POST', $url . '/import/validate', '{}', 'application/geo+json'],
      ['POST', $url . '/import/apply', '{}', 'application/geo+json'],
    ] as [$method, $path, $body, $ct]) {
      $res = $this->request($method, $path, $this->fullAdminA, $body, ['Content-Type' => $ct], csrf: FALSE);
      $this->assertSame(403, $res->getStatusCode(), "$method $path must reject missing CSRF");
      $this->assertSecurityHeaders($res);
      $this->assertSame('forbidden', $this->decodeJson($res)['code']);
    }

    // Pre-controller JSON errors: 404 (bad param, prefixed), 405, 406.
    foreach (['/api/areas/0', '/index.php/api/areas/0', '/de/api/areas/0'] as $badPath) {
      $notFound = $this->request('GET', $badPath, $this->fullAdminA);
      $this->assertSame(404, $notFound->getStatusCode(), $badPath);
      $this->assertSecurityHeaders($notFound);
      $this->assertSame('not_found', $this->decodeJson($notFound)['code']);
    }

    $methodNotAllowed = $this->request('DELETE', $url, $this->fullAdminA);
    $this->assertSame(405, $methodNotAllowed->getStatusCode());
    $this->assertSecurityHeaders($methodNotAllowed);
    $this->assertSame('method_not_allowed', $this->decodeJson($methodNotAllowed)['code']);

    $notAcceptable = $this->request('GET', $url . '?_format=html', $this->fullAdminA);
    $this->assertSame(406, $notAcceptable->getStatusCode());
    $this->assertSecurityHeaders($notAcceptable);
    $this->assertSame('not_acceptable', $this->decodeJson($notAcceptable)['code']);

    // Maintenance mode -> 503 JSON without raw maintenance message.
    $this->container->get('state')->set('system.maintenance_mode', TRUE);
    $this->config('system.maintenance')->set('message', 'SECRET_MAINT_TEXT')->save();
    $maint = $this->request('GET', $url, $this->viewerA);
    $this->container->get('state')->set('system.maintenance_mode', FALSE);
    $this->assertSame(503, $maint->getStatusCode());
    $this->assertSecurityHeaders($maint);
    $this->assertStringNotContainsString('SECRET_MAINT_TEXT', (string) $maint->getContent());
    $this->assertSame('service_unavailable', $this->decodeJson($maint)['code']);
  }

  /**
   * Tests strict separation of the four permissions and root-admin scoping.
   */
  public function testPermissionAndScopeSeparation(): void {
    $rootId = (int) $this->rootA->id();
    $url = '/api/areas/' . $rootId;
    $emptyDraft = json_encode([
      'expected_active_revision_id' => NULL,
      'expected_draft_revision_id' => NULL,
      'areas' => [],
      'rules' => [],
    ], JSON_THROW_ON_ERROR);
    $simBody = json_encode([
      'lat' => 50.95,
      'lng' => 6.95,
      'category_tid' => NULL,
      'revision_id' => NULL,
      'compare_active' => FALSE,
    ], JSON_THROW_ON_ERROR);
    $pairBody = json_encode([
      'expected_active_revision_id' => NULL,
      'expected_draft_revision_id' => NULL,
    ], JSON_THROW_ON_ERROR);
    $metaHeader = $this->encodeMeta([
      'source_key_property' => 'code',
      'label_property' => NULL,
      'remove_missing' => FALSE,
      'base_revision_id' => NULL,
    ]);

    // Sub-jurisdiction admin, plain member, foreign admin -> 403.
    $this->assertSame(403, $this->request('GET', '/api/areas/' . $this->subA->id(), $this->subAdminA)->getStatusCode());
    $this->assertSame(403, $this->request('GET', $url, $this->subAdminA)->getStatusCode());
    $this->assertSame(403, $this->request('GET', $url, $this->plainMemberA)->getStatusCode());
    $this->assertSame(403, $this->request('GET', $url, $this->fullAdminB)->getStatusCode());

    // Viewer-only: GET, validate, simulate, revisions; mutations denied.
    $importHeaders = [
      'Content-Type' => 'application/geo+json',
      'X-Areas-Import-Meta' => $metaHeader,
    ];
    $this->assertSame(200, $this->request('GET', $url, $this->viewerA)->getStatusCode());
    $this->assertSame(200, $this->request('POST', $url . '/validate', $this->viewerA, $pairBody)->getStatusCode());
    $this->assertSame(200, $this->request('POST', $url . '/simulate', $this->viewerA, $simBody)->getStatusCode());
    $this->assertSame(200, $this->request('GET', $url . '/revisions', $this->viewerA)->getStatusCode());
    $this->assertSame(403, $this->request('PUT', $url . '/draft', $this->viewerA, $emptyDraft)->getStatusCode());
    $this->assertSame(403, $this->request('POST', $url . '/publish', $this->viewerA, $pairBody)->getStatusCode());
    $this->assertSame(403, $this->request('POST', $url . '/revisions/1/restore', $this->viewerA, $pairBody)->getStatusCode());
    $this->assertSame(403, $this->request('POST', $url . '/import/validate', $this->viewerA, '{}', $importHeaders)->getStatusCode());
    $this->assertSame(403, $this->request('GET', '/api/areas/decisions/11111111-1111-4111-8111-111111111111', $this->viewerA)->getStatusCode());

    // Publisher-only: GET/publish/restore (422 on null draft, not 403).
    $this->assertSame(200, $this->request('GET', $url, $this->publisherA)->getStatusCode());
    $this->assertSame(422, $this->request('POST', $url . '/publish', $this->publisherA, $pairBody)->getStatusCode());
    $this->assertSame(403, $this->request('PUT', $url . '/draft', $this->publisherA, $emptyDraft)->getStatusCode());
    $this->assertSame(403, $this->request('POST', $url . '/simulate', $this->publisherA, $simBody)->getStatusCode());
    $this->assertSame(403, $this->request('POST', $url . '/import/validate', $this->publisherA, '{}', $importHeaders)->getStatusCode());

    // Editor-only: draft/import allowed; simulate/publish/restore denied.
    $this->assertSame(200, $this->request('PUT', $url . '/draft', $this->editorA, $emptyDraft)->getStatusCode());
    $this->assertSame(403, $this->request('POST', $url . '/simulate', $this->editorA, $simBody)->getStatusCode());
    $this->assertSame(403, $this->request('POST', $url . '/publish', $this->editorA, $pairBody)->getStatusCode());
    $this->assertSame(403, $this->request('POST', $url . '/revisions/1/restore', $this->editorA, $pairBody)->getStatusCode());
    $this->assertSame(403, $this->request('GET', '/api/areas/decisions/11111111-1111-4111-8111-111111111111', $this->editorA)->getStatusCode());

    // Decisions-only: admin endpoints denied, decision passes route check.
    $this->assertSame(403, $this->request('GET', $url, $this->decisionsOnlyA)->getStatusCode());
    $this->assertSame(403, $this->request('GET', $url . '/revisions', $this->decisionsOnlyA)->getStatusCode());
    $this->assertSame(404, $this->request('GET', '/api/areas/decisions/11111111-1111-4111-8111-111111111111', $this->decisionsOnlyA)->getStatusCode());
  }

  /**
   * Tests the full root entitlement matrix via HTTP.
   */
  public function testEntitlementMatrix(): void {
    $url = '/api/areas/' . $this->rootA->id();

    // {"features":{"organisations":true}} without areas key -> 200.
    $this->assertSame(200, $this->request('GET', $url, $this->viewerA)->getStatusCode());

    // organisations: false -> 403.
    $this->setRootConfig($this->rootA, '{"features":{"organisations":false}}');
    $this->assertSame(403, $this->request('GET', $url, $this->viewerA)->getStatusCode());

    // Root opt-out false and {enabled: false} -> 403.
    $this->setRootConfig($this->rootA, '{"features":{"areas":false}}');
    $this->assertSame(403, $this->request('GET', $url, $this->viewerA)->getStatusCode());
    $this->setRootConfig($this->rootA, '{"features":{"areas":{"enabled":false}}}');
    $this->assertSame(403, $this->request('GET', $url, $this->viewerA)->getStatusCode());

    // Malformed field_nuxt_config -> 403.
    $this->setRootConfig($this->rootA, '{malformed');
    $this->assertSame(403, $this->request('GET', $url, $this->viewerA)->getStatusCode());

    // Translated config enabling areas is ignored when default disables it.
    $this->setRootConfig($this->rootA, '{"features":{"areas":false}}');
    $de = $this->rootA->hasTranslation('de')
      ? $this->rootA->getTranslation('de')
      : $this->rootA->addTranslation('de', ['label' => 'Example City (DE)']);
    $de->set('field_nuxt_config', '{"features":{"areas":true}}')->save();
    $this->assertSame(403, $this->request('GET', $url, $this->viewerA)->getStatusCode());

    // Shared SaaS (including heart tier) -> 403; showcase -> 200.
    $this->setRootConfig($this->rootA, '{"features":{"areas":true}}');
    $this->rootA->set('field_tier', 'heart')->save();
    new Settings($this->originalSettings + ['markaspot_operating_mode' => 'saas']);
    $this->assertSame(403, $this->request('GET', $url, $this->viewerA)->getStatusCode());

    $this->config('markaspot_nuxt.settings')->set('enterprise_showcase', 'enabled')->save();
    $this->assertSame(200, $this->request('GET', $url, $this->viewerA)->getStatusCode());
    $this->config('markaspot_nuxt.settings')->set('enterprise_showcase', '')->save();
    new Settings($this->originalSettings + ['markaspot_operating_mode' => 'self_hosted']);

    // Broken parent reference -> 403.
    $this->assertSame(403, $this->request('GET', '/api/areas/' . $this->brokenJur->id(), $this->fullAdminA)->getStatusCode());

    // Missing feature_scope_resolver while markaspot_nuxt is active -> 403.
    $baseContainer = $this->container;
    $wrapped = $this->createMock(ContainerInterface::class);
    $wrapped->method('has')->willReturnCallback(
      static fn(string $id): bool => $id !== 'markaspot_nuxt.feature_scope_resolver' && $baseContainer->has($id),
    );
    $wrapped->method('get')->willReturnCallback(
      static fn(string $id): mixed => $baseContainer->get($id),
    );
    $this->container->get('current_user')->setAccount($this->viewerA);
    $missingRes = AreaApiController::create($wrapped)->get((string) $this->rootA->id(), Request::create('http://localhost/api/areas/' . $this->rootA->id(), 'GET'));
    $this->assertSame(403, $missingRes->getStatusCode());
    $this->assertSame('feature_disabled', $this->decodeJson($missingRes)['code']);
  }

  /**
   * Tests draft geometry_ref, inline polygons, UUIDs, source_key, and limits.
   */
  public function testDraftGeometryAndIdentityValidation(): void {
    $url = '/api/areas/' . $this->rootA->id();
    $squareA = [[[6.90, 50.90], [6.95, 50.90], [6.95, 50.95], [6.90, 50.90]]];
    $squareB = [[[6.96, 50.90], [7.00, 50.90], [7.00, 50.95], [6.96, 50.90]]];
    $uuidA = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
    $uuidB = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';

    // geometry_ref on empty set -> 422.
    $res = $this->putDraft($this->editorA, NULL, NULL, [[
      'uuid' => $uuidA,
      'source_key' => NULL,
      'label' => 'North',
      'geometry_ref' => ['revision_id' => 1, 'geometry_hash' => str_repeat('a', 64)],
    ]], []);
    $this->assertSame(422, $res->getStatusCode());

    // Empty document -> 200 (0 normalizer calls); null log_message normalized.
    $res = $this->putDraft($this->editorA, NULL, NULL, [], [], NULL);
    $this->assertSame(200, $res->getStatusCode(), (string) $res->getContent());
    $state = $this->decodeJson($res);
    $rev1 = $state['draft_revision_id'];
    $this->assertNotNull($rev1);

    // Non-canonical UUID ("0" and uppercase) rejected.
    foreach (['0', strtoupper($uuidA)] as $badUuid) {
      $res = $this->putDraft($this->editorA, NULL, $rev1, [[
        'uuid' => $badUuid,
        'source_key' => NULL,
        'label' => 'Bad',
        'geometry' => ['type' => 'Polygon', 'coordinates' => $squareA],
      ]], []);
      $this->assertSame(422, $res->getStatusCode());
    }

    // Control character in log_message rejected with 422.
    $this->assertSame(422, $this->putDraft($this->editorA, NULL, $rev1, [], [], "bad\x07log")->getStatusCode());

    // 3D coordinate, hole, CRS property, MultiPolygon rejected.
    $square3d = [[[6.90, 50.90, 10], [6.95, 50.90, 10], [6.95, 50.95, 10], [6.90, 50.90, 10]]];
    $this->assertSame(422, $this->putDraft($this->editorA, NULL, $rev1, [[
      'uuid' => $uuidA,
      'source_key' => NULL,
      'label' => 'Bad3D',
      'geometry' => ['type' => 'Polygon', 'coordinates' => $square3d],
    ]], [])->getStatusCode());

    $hole = [
      [[6.90, 50.90], [7.00, 50.90], [7.00, 51.00], [6.90, 51.00], [6.90, 50.90]],
      [[6.92, 50.92], [6.94, 50.92], [6.94, 50.94], [6.92, 50.92]],
    ];
    $this->assertSame(422, $this->putDraft($this->editorA, NULL, $rev1, [[
      'uuid' => $uuidA,
      'source_key' => NULL,
      'label' => 'BadHole',
      'geometry' => ['type' => 'Polygon', 'coordinates' => $hole],
    ]], [])->getStatusCode());

    $this->assertSame(422, $this->putDraft($this->editorA, NULL, $rev1, [[
      'uuid' => $uuidA,
      'source_key' => NULL,
      'label' => 'BadCrs',
      'geometry' => ['type' => 'Polygon', 'coordinates' => $squareA, 'crs' => ['type' => 'name']],
    ]], [])->getStatusCode());

    $this->assertSame(422, $this->putDraft($this->editorA, NULL, $rev1, [[
      'uuid' => $uuidA,
      'source_key' => NULL,
      'label' => 'BadMulti',
      'geometry' => ['type' => 'MultiPolygon', 'coordinates' => [$squareA]],
    ]], [])->getStatusCode());

    // Non-null source_key on new area in PUT /draft -> 422.
    $this->assertSame(422, $this->putDraft($this->editorA, NULL, $rev1, [[
      'uuid' => $uuidA,
      'source_key' => 'ext-1',
      'label' => 'BadKey',
      'geometry' => ['type' => 'Polygon', 'coordinates' => $squareA],
    ]], [])->getStatusCode());

    // Both geometry and geometry_ref or neither -> 422.
    $this->assertSame(422, $this->putDraft($this->editorA, NULL, $rev1, [[
      'uuid' => $uuidA,
      'source_key' => NULL,
      'label' => 'Neither',
    ]], [])->getStatusCode());

    // Strict int/type checks and unknown_field.
    $badType = $this->request('PUT', $url . '/draft', $this->editorA, json_encode([
      'expected_active_revision_id' => NULL,
      'expected_draft_revision_id' => (string) $rev1,
      'areas' => [],
      'rules' => [],
    ], JSON_THROW_ON_ERROR));
    $this->assertSame(400, $badType->getStatusCode());

    $badFloat = $this->request('PUT', $url . '/draft', $this->editorA, json_encode([
      'expected_active_revision_id' => NULL,
      'expected_draft_revision_id' => 1.5,
      'areas' => [],
      'rules' => [],
    ], JSON_THROW_ON_ERROR));
    $this->assertSame(400, $badFloat->getStatusCode());

    $missingKey = $this->request('PUT', $url . '/draft', $this->editorA, json_encode([
      'expected_draft_revision_id' => $rev1,
      'areas' => [],
      'rules' => [],
    ], JSON_THROW_ON_ERROR));
    $this->assertSame(400, $missingKey->getStatusCode());

    $unknownTop = $this->request('PUT', $url . '/draft', $this->editorA, json_encode([
      'expected_active_revision_id' => NULL,
      'expected_draft_revision_id' => $rev1,
      'areas' => [],
      'rules' => [],
      'extra' => 1,
    ], JSON_THROW_ON_ERROR));
    $this->assertSame(422, $unknownTop->getStatusCode());
    $this->assertSame('unknown_field', $this->decodeJson($unknownTop)['code']);

    // Save two valid inline areas in one request.
    $res = $this->putDraft($this->editorA, NULL, $rev1, [
      [
        'uuid' => $uuidA,
        'source_key' => NULL,
        'label' => 'Area A',
        'geometry' => ['type' => 'Polygon', 'coordinates' => $squareA],
      ],
      [
        'uuid' => $uuidB,
        'source_key' => NULL,
        'label' => 'Area B',
        'geometry' => ['type' => 'Polygon', 'coordinates' => $squareB],
      ],
    ], []);
    $this->assertSame(200, $res->getStatusCode(), (string) $res->getContent());
    $state = $this->decodeJson($res);
    $rev2 = $state['draft_revision_id'];
    $hashA = $state['document']['areas'][0]['geometry_hash'];
    $this->assertTrue($state['document']['areas'][0]['editable_geometry']);

    // Seed a legacy MultiPolygon area with a legacy non-UUID ID and a control
    // character inside source_key directly via AreaSetManager (simulating an
    // existing record).
    $manager = $this->container->get('markaspot_areas.set_manager');
    $normalizer = $this->container->get('markaspot_areas.geojson_normalizer');
    $multiParsed = $normalizer->normalizeFeatureCollection(json_encode([
      'type' => 'FeatureCollection',
      'features' => [[
        'type' => 'Feature',
        'properties' => [],
        'geometry' => ['type' => 'MultiPolygon', 'coordinates' => [$squareA, $squareB]],
      ]],
    ], JSON_THROW_ON_ERROR));
    $legacyMulti = new AreaDefinition('legacy-area-1', 'Legacy Multi', $multiParsed['features'][0]['geometry'], "legacy\x07key");
    $seeded = $manager->saveDraft(new AreaScope((int) $this->rootA->id()), new AreaSetDocument([$legacyMulti], []), $rev2, NULL, $this->editorA);
    $rev3 = $seeded->getDraftRevisionId();

    $getRes = $this->request('GET', $url, $this->viewerA);
    $getState = $this->decodeJson($getRes);
    $this->assertFalse($getState['document']['areas'][0]['editable_geometry']);

    // Publish rev3, then save a draft to test older-revision geometry_ref.
    $pub = $manager->publish(new AreaScope((int) $this->rootA->id()), $rev3, NULL, $this->publisherA);
    $activeRev = $pub->getActiveRevisionId();
    $draftAfter = $manager->saveDraft(new AreaScope((int) $this->rootA->id()), new AreaSetDocument([$legacyMulti], []), NULL, $activeRev, $this->editorA);
    $draftRev = $draftAfter->getDraftRevisionId();
    $legacyHash = $legacyMulti->geometry->hash;

    // Reference-only round-trip preserves legacy ID and raw source_key.
    $res = $this->putDraft($this->editorA, $activeRev, $draftRev, [[
      'uuid' => 'legacy-area-1',
      'source_key' => "legacy\x07key",
      'label' => 'Legacy Multi Renamed',
      'geometry_ref' => ['revision_id' => $draftRev, 'geometry_hash' => $legacyHash],
    ]], []);
    $this->assertSame(200, $res->getStatusCode(), (string) $res->getContent());
    $draftRev2 = $this->decodeJson($res)['draft_revision_id'];
    $this->assertSame($legacyHash, $this->decodeJson($res)['document']['areas'][0]['geometry_hash']);

    // Mutating source_key -> 422.
    $this->assertSame(422, $this->putDraft($this->editorA, $activeRev, $draftRev2, [[
      'uuid' => 'legacy-area-1',
      'source_key' => 'changed-key',
      'label' => 'Legacy Multi',
      'geometry_ref' => ['revision_id' => $draftRev2, 'geometry_hash' => $legacyHash],
    ]], [])->getStatusCode());

    // Inline geometry on protected MultiPolygon -> 422 protected_geometry.
    $prot = $this->putDraft($this->editorA, $activeRev, $draftRev2, [[
      'uuid' => 'legacy-area-1',
      'source_key' => "legacy\x07key",
      'label' => 'Legacy Multi',
      'geometry' => ['type' => 'Polygon', 'coordinates' => $squareA],
    ]], []);
    $this->assertSame(422, $prot->getStatusCode());
    $this->assertSame('protected_geometry', $this->decodeJson($prot)['code']);

    // Older revision geometry_ref (activeRev instead of draftRev2) -> 409.
    $oldRef = $this->putDraft($this->editorA, $activeRev, $draftRev2, [[
      'uuid' => 'legacy-area-1',
      'source_key' => "legacy\x07key",
      'label' => 'Legacy Multi',
      'geometry_ref' => ['revision_id' => $activeRev, 'geometry_hash' => $legacyHash],
    ]], []);
    $this->assertSame(409, $oldRef->getStatusCode());
    $this->assertSame($draftRev2, $this->decodeJson($oldRef)['current_state']['draft_revision_id']);

    // Hash mismatch -> 409.
    $badHash = $this->putDraft($this->editorA, $activeRev, $draftRev2, [[
      'uuid' => 'legacy-area-1',
      'source_key' => "legacy\x07key",
      'label' => 'Legacy Multi',
      'geometry_ref' => ['revision_id' => $draftRev2, 'geometry_hash' => $hashA],
    ]], []);
    $this->assertSame(409, $badHash->getStatusCode());

    // Shared normalizer comparison budget across 2 inline polygons in 1 call.
    $origNormalizer = $this->container->get('markaspot_areas.geojson_normalizer');
    $tightNormalizer = new GeoJsonNormalizer(NULL, NULL, new GeoLimits(maxSegmentComparisons: 8));
    $this->container->set('markaspot_areas.geojson_normalizer', $tightNormalizer);
    try {
      // One pentagon fits in budget; two pentagons combined exceed 8.
      $hex1 = [[[6.90, 50.90], [6.91, 50.89], [6.93, 50.89], [6.94, 50.90], [6.92, 50.92], [6.90, 50.90]]];
      $hex2 = [[[6.95, 50.90], [6.96, 50.89], [6.98, 50.89], [6.99, 50.90], [6.97, 50.92], [6.95, 50.90]]];
      $item1 = [
        'uuid' => $uuidA,
        'source_key' => NULL,
        'label' => 'H1',
        'geometry' => ['type' => 'Polygon', 'coordinates' => $hex1],
      ];
      $item2 = [
        'uuid' => $uuidB,
        'source_key' => NULL,
        'label' => 'H2',
        'geometry' => ['type' => 'Polygon', 'coordinates' => $hex2],
      ];
      $singleRes = $this->putDraft($this->editorA, $activeRev, $draftRev2, [$item1], []);
      $this->assertSame(200, $singleRes->getStatusCode(), (string) $singleRes->getContent());
      $draftRev2 = $this->decodeJson($singleRes)['draft_revision_id'];
      $budgetRes = $this->putDraft($this->editorA, $activeRev, $draftRev2, [$item1, $item2], []);
      $this->assertSame(422, $budgetRes->getStatusCode());
      $this->assertSame('comparison_budget_exceeded', $this->decodeJson($budgetRes)['code']);
    }
    finally {
      $this->container->set('markaspot_areas.geojson_normalizer', $origNormalizer);
    }

    // Separate 4 MiB transport limit (413) vs serialized cap (422).
    $oversizeTransport = str_repeat(' ', 4194305);
    $res413 = $this->request('PUT', $url . '/draft', $this->editorA, $oversizeTransport);
    $this->assertSame(413, $res413->getStatusCode());

    // Lower manager maxBytes to verify 422 payload_too_large cleanly.
    $origManager = $this->container->get('markaspot_areas.set_manager');
    $runtimeLoader = (new \ReflectionProperty(AreaSetManager::class, 'runtimeLoader'))->getValue($origManager);
    $smallManager = new AreaSetManager(
      $this->container->get('entity_type.manager'),
      $this->container->get('database'),
      $runtimeLoader,
      $this->container->get('datetime.time'),
      $this->container->get('markaspot_areas.access_policy'),
      $this->container->get('markaspot_areas.target_validator'),
      $this->container->get('markaspot_areas.topology_engine'),
      $this->container->get('current_user'),
      $this->container->get('account_switcher'),
      new GeoLimits(maxBytes: 200),
      $this->container->get('markaspot_areas.decision_recorder'),
    );
    $this->container->set('markaspot_areas.set_manager', $smallManager);
    try {
      $res422 = $this->putDraft($this->editorA, $activeRev, $draftRev2, [[
        'uuid' => $uuidA,
        'source_key' => NULL,
        'label' => 'Area Exceeding Serialized Cap',
        'geometry' => ['type' => 'Polygon', 'coordinates' => $squareA],
      ]], []);
      $this->assertSame(422, $res422->getStatusCode());
      $this->assertSame('payload_too_large', $this->decodeJson($res422)['code']);
    }
    finally {
      $this->container->set('markaspot_areas.set_manager', $origManager);
    }

    // Wrong Content-Type -> 415.
    $this->assertSame(415, $this->request('PUT', $url . '/draft', $this->editorA, '{}', ['Content-Type' => 'text/plain'])->getStatusCode());
  }

  /**
   * Tests rules, target_org_status, legacy rule exception, and diagnostics.
   */
  public function testRulesLegacyExceptionAndSanitizedDiagnostics(): void {
    $rootId = (int) $this->rootA->id();
    $url = '/api/areas/' . $rootId;
    $square = [[[6.90, 50.90], [6.95, 50.90], [6.95, 50.95], [6.90, 50.90]]];
    $areaUuid = '11111111-1111-4111-8111-111111111111';
    $rule1 = '22222222-2222-4222-8222-222222222222';
    $rule2 = '33333333-3333-4333-8333-333333333333';
    $rule3 = '44444444-4444-4444-8444-444444444444';
    $rule4 = '55555555-5555-4555-8555-555555555555';

    // target_org_gid supplied by client -> 422 unknown_field.
    $res = $this->putDraft($this->editorA, NULL, NULL, [], [[
      'uuid' => $rule1,
      'effect' => 'assign_org',
      'area_uuid' => NULL,
      'target_org_uuid' => $this->orgWest->uuid(),
      'target_org_gid' => (int) $this->orgWest->id(),
      'category_tids' => [],
      'rank' => 1,
    ]]);
    $this->assertSame(422, $res->getStatusCode());
    $this->assertSame('unknown_field', $this->decodeJson($res)['code']);

    // category_tids > 100 -> 422.
    $tooManyCats = range(1, 101);
    $this->assertSame(422, $this->putDraft($this->editorA, NULL, NULL, [], [[
      'uuid' => $rule1,
      'effect' => 'assign_org',
      'area_uuid' => NULL,
      'target_org_uuid' => $this->orgWest->uuid(),
      'category_tids' => $tooManyCats,
      'rank' => 1,
    ]])->getStatusCode());

    // Total category_tids > 5000 across the document -> 422.
    $hundredCats = range(1, 100);
    $manyRules = [];
    for ($i = 0; $i < 51; $i++) {
      $manyRules[] = [
        'uuid' => sprintf('66666666-6666-4666-8666-%012d', $i + 1),
        'effect' => 'assign_org',
        'area_uuid' => NULL,
        'target_org_uuid' => $this->orgWest->uuid(),
        'category_tids' => $hundredCats,
        'rank' => $i + 1,
      ];
    }
    $this->assertSame(422, $this->putDraft($this->editorA, NULL, NULL, [], $manyRules)->getStatusCode());

    // Uniform ineligible_category for missing, wrong vocab, foreign, unpub.
    $badTids = [
      999999,
      (int) $this->catWrongVocab->id(),
      (int) $this->catForeign->id(),
      (int) $this->catUnpublished->id(),
    ];
    foreach ($badTids as $badTid) {
      $r = $this->putDraft($this->editorA, NULL, NULL, [], [[
        'uuid' => $rule1,
        'effect' => 'assign_org',
        'area_uuid' => NULL,
        'target_org_uuid' => $this->orgWest->uuid(),
        'category_tids' => [$badTid],
        'rank' => 1,
      ]]);
      $this->assertSame(422, $r->getStatusCode());
      $this->assertSame('ineligible_category', $this->decodeJson($r)['code']);
    }

    // Seed eligible, soon-unpublished, hidden unpublished, and deleted ORGs.
    $orgToDelete = $this->createOrg('Temp Team', $this->rootA);
    $orgToDelete->addMember($this->editorA, ['group_roles' => ['org-viewer']]);
    $orgToDeleteUuid = $orgToDelete->uuid();

    $normalizer = $this->container->get('markaspot_areas.geojson_normalizer');
    $geom = $normalizer->normalizeFeatureCollection(json_encode([
      'type' => 'FeatureCollection',
      'features' => [[
        'type' => 'Feature',
        'properties' => [],
        'geometry' => ['type' => 'Polygon', 'coordinates' => $square],
      ]],
    ], JSON_THROW_ON_ERROR))['features'][0]['geometry'];
    $areaDef = new AreaDefinition($areaUuid, 'Zone 1', $geom, 'z1');

    $manager = $this->container->get('markaspot_areas.set_manager');
    $doc = new AreaSetDocument([$areaDef], [
      new AreaRule($rule1, 'assign_org', NULL, $this->orgWest->uuid(), (int) $this->orgWest->id(), [(int) $this->catLitter->id()], 1),
      new AreaRule($rule2, 'assign_org', $areaUuid, $this->orgEast->uuid(), (int) $this->orgEast->id(), [(int) $this->catLighting->id()], 2),
      new AreaRule($rule3, 'assign_org', $areaUuid, $this->orgHidden->uuid(), (int) $this->orgHidden->id(), [], 3),
      new AreaRule($rule4, 'assign_org', $areaUuid, $orgToDeleteUuid, (int) $orgToDelete->id(), [], 4),
    ]);
    $rev = $manager->saveDraft(new AreaScope($rootId), $doc, NULL, NULL, $this->editorA)->getDraftRevisionId();

    // Unpublish orgEast (visible), keep orgHidden inaccessible (published,
    // non-member), and delete orgToDelete.
    $this->orgEast->setUnpublished()->save();
    $orgToDelete->delete();
    $this->catLighting->setUnpublished()->save();

    $state = $this->decodeJson($this->request('GET', $url, $this->editorA));
    $byUuid = [];
    foreach ($state['document']['rules'] as $r) {
      $byUuid[$r['uuid']] = $r;
    }
    $this->assertSame('eligible', $byUuid[$rule1]['target_org_status']);
    $this->assertSame('inactive', $byUuid[$rule2]['target_org_status']);
    $this->assertSame('East Team', $byUuid[$rule2]['target_org_label']);
    $this->assertSame('unavailable', $byUuid[$rule3]['target_org_status']);
    $this->assertNull($byUuid[$rule3]['target_org_label']);
    $this->assertSame('unavailable', $byUuid[$rule4]['target_org_status']);
    $this->assertNull($byUuid[$rule4]['target_org_label']);

    // Unpublished foreign-root ORG also reports unavailable without label.
    $this->moveOrgToRoot($this->orgHidden, (int) $this->rootB->id(), TRUE);
    $stateForeignOrg = $this->decodeJson($this->request('GET', $url, $this->editorA));
    $foreignRule = NULL;
    foreach ($stateForeignOrg['document']['rules'] as $r) {
      if ($r['uuid'] === $rule3) {
        $foreignRule = $r;
      }
    }
    $this->assertSame('unavailable', $foreignRule['target_org_status']);
    $this->assertNull($foreignRule['target_org_label']);

    // Sanitized diagnostics across GET, POST /validate, and POST /publish 422.
    $valRes = $this->request('POST', $url . '/validate', $this->editorA, json_encode([
      'expected_active_revision_id' => NULL,
      'expected_draft_revision_id' => $rev,
    ], JSON_THROW_ON_ERROR));
    $this->assertSame(200, $valRes->getStatusCode());
    $pubRes = $this->request('POST', $url . '/publish', $this->fullAdminA, json_encode([
      'expected_active_revision_id' => NULL,
      'expected_draft_revision_id' => $rev,
      'log_message' => NULL,
    ], JSON_THROW_ON_ERROR));
    $this->assertSame(422, $pubRes->getStatusCode());

    $errorLists = [
      $state['quick_validation']['errors'],
      $this->decodeJson($valRes)['errors'],
      $this->decodeJson($pubRes)['errors'],
    ];
    foreach ($errorLists as $errList) {
      $codes = array_column($errList, 'code');
      $this->assertContains('ineligible_target_organisation', $codes);
      $this->assertContains('ineligible_category', $codes);
      $this->assertNotContains('target_org_unpublished', $codes);
      $this->assertNotContains('target_org_missing', $codes);
      $this->assertNotContains('category_unpublished', $codes);
    }

    // Canonically unchanged inactive/deleted rules may remain in PUT /draft.
    $areaRef = [[
      'uuid' => $areaUuid,
      'source_key' => 'z1',
      'label' => 'Zone 1 Updated',
      'geometry_ref' => ['revision_id' => $rev, 'geometry_hash' => $geom->hash],
    ]];
    $keptRules = [
      [
        'uuid' => $rule1,
        'effect' => 'assign_org',
        'area_uuid' => NULL,
        'target_org_uuid' => $this->orgWest->uuid(),
        'category_tids' => [(int) $this->catLitter->id()],
        'rank' => 1,
      ],
      [
        'uuid' => $rule2,
        'effect' => 'assign_org',
        'area_uuid' => $areaUuid,
        'target_org_uuid' => $this->orgEast->uuid(),
        'category_tids' => [(int) $this->catLighting->id()],
        'rank' => 2,
      ],
      [
        'uuid' => $rule4,
        'effect' => 'assign_org',
        'area_uuid' => $areaUuid,
        'target_org_uuid' => $orgToDeleteUuid,
        'category_tids' => [],
        'rank' => 4,
      ],
    ];
    $saveOk = $this->putDraft($this->editorA, NULL, $rev, $areaRef, $keptRules);
    $this->assertSame(200, $saveOk->getStatusCode(), (string) $saveOk->getContent());
    $rev2 = $this->decodeJson($saveOk)['draft_revision_id'];

    // Mutating the rank of the inactive legacy rule -> 422.
    $mutatedRules = $keptRules;
    $mutatedRules[1]['rank'] = 9;
    $areaRef[0]['geometry_ref']['revision_id'] = $rev2;
    $saveMut = $this->putDraft($this->editorA, NULL, $rev2, $areaRef, $mutatedRules);
    $this->assertSame(422, $saveMut->getStatusCode());
    $this->assertSame('ineligible_target_organisation', $this->decodeJson($saveMut)['code']);

    // Moving orgEast to a foreign root breaks the unchanged exception -> 422.
    $this->moveOrgToRoot($this->orgEast, (int) $this->rootB->id());
    $saveForeign = $this->putDraft($this->editorA, NULL, $rev2, $areaRef, $keptRules);
    $this->assertSame(422, $saveForeign->getStatusCode());
    $this->assertSame('ineligible_target_organisation', $this->decodeJson($saveForeign)['code']);
  }

  /**
   * Tests publish, revisions pagination, restore (active, draft), and simulate.
   */
  public function testPublishRevisionsRestoreAndSimulate(): void {
    $rootId = (int) $this->rootA->id();
    $url = '/api/areas/' . $rootId;
    $square = [[[6.90, 50.90], [6.95, 50.90], [6.95, 50.95], [6.90, 50.95], [6.90, 50.90]]];
    $areaUuid = '11111111-1111-4111-8111-111111111111';
    $ruleArea = '22222222-2222-4222-8222-222222222222';
    $ruleFb = '33333333-3333-4333-8333-333333333333';

    $d1 = $this->decodeJson($this->putDraft($this->editorA, NULL, NULL, [
      [
        'uuid' => $areaUuid,
        'source_key' => NULL,
        'label' => 'Central',
        'geometry' => ['type' => 'Polygon', 'coordinates' => $square],
      ],
    ], [
      [
        'uuid' => $ruleArea,
        'effect' => 'assign_org',
        'area_uuid' => $areaUuid,
        'target_org_uuid' => $this->orgWest->uuid(),
        'category_tids' => [],
        'rank' => 1,
      ],
      [
        'uuid' => $ruleFb,
        'effect' => 'assign_org',
        'area_uuid' => NULL,
        'target_org_uuid' => $this->orgFallback->uuid(),
        'category_tids' => [],
        'rank' => 1,
      ],
    ]));
    $draft1 = $d1['draft_revision_id'];
    $areaHash = $d1['document']['areas'][0]['geometry_hash'];

    // Validate with CAS mismatch -> 409 with current_state.
    $valConflict = $this->request('POST', $url . '/validate', $this->viewerA, json_encode([
      'expected_active_revision_id' => 999,
      'expected_draft_revision_id' => $draft1,
    ], JSON_THROW_ON_ERROR));
    $this->assertSame(409, $valConflict->getStatusCode());
    $this->assertSame($draft1, $this->decodeJson($valConflict)['current_state']['draft_revision_id']);

    // Publish with CAS mismatch -> 409 with current_state.
    $conflict = $this->request('POST', $url . '/publish', $this->publisherA, json_encode([
      'expected_active_revision_id' => 999,
      'expected_draft_revision_id' => $draft1,
    ], JSON_THROW_ON_ERROR));
    $this->assertSame(409, $conflict->getStatusCode());
    $this->assertSame($draft1, $this->decodeJson($conflict)['current_state']['draft_revision_id']);

    // Publish with log_message: null -> 200.
    $pub = $this->decodeJson($this->request('POST', $url . '/publish', $this->publisherA, json_encode([
      'expected_active_revision_id' => NULL,
      'expected_draft_revision_id' => $draft1,
      'log_message' => NULL,
    ], JSON_THROW_ON_ERROR)));
    $active1 = $pub['active_revision_id'];
    $this->assertNotNull($active1);
    $this->assertNull($pub['draft_revision_id']);
    $this->assertSame($active1, $pub['active_summary']['revision_id']);
    $this->assertSame(1, $pub['active_summary']['area_count']);
    $this->assertSame(2, $pub['active_summary']['rule_count']);
    $this->assertCount(1, $pub['active_summary']['areas']);
    $this->assertSame($areaUuid, $pub['active_summary']['areas'][0]['uuid']);
    $this->assertArrayNotHasKey('geometry', $pub['active_summary']['areas'][0]);
    $this->assertCount(2, $pub['active_summary']['rules']);

    // Create a second draft routing the same area to orgEast.
    $d2 = $this->decodeJson($this->putDraft($this->editorA, $active1, NULL, [
      [
        'uuid' => $areaUuid,
        'source_key' => NULL,
        'label' => 'Central',
        'geometry_ref' => ['revision_id' => $active1, 'geometry_hash' => $areaHash],
      ],
    ], [
      [
        'uuid' => $ruleArea,
        'effect' => 'assign_org',
        'area_uuid' => $areaUuid,
        'target_org_uuid' => $this->orgEast->uuid(),
        'category_tids' => [],
        'rank' => 1,
      ],
      [
        'uuid' => $ruleFb,
        'effect' => 'assign_org',
        'area_uuid' => NULL,
        'target_org_uuid' => $this->orgFallback->uuid(),
        'category_tids' => [],
        'rank' => 1,
      ],
    ]));
    $draft2 = $d2['draft_revision_id'];

    // Simulate draft2 vs active1 as viewerA (orgEast hidden -> all NULL).
    $logger = new class() implements LoggerInterface {

      use RfcLoggerTrait;

      /**
       * Recorded log messages.
       *
       * @var string[]
       */
      public array $messages = [];

      /**
       * {@inheritdoc}
       */
      public function log($level, string|\Stringable $message, array $context = []): void {
        $this->messages[] = (string) $message . ' ' . json_encode($context);
      }

    };
    $this->container->get('logger.factory')->addLogger($logger);

    $sim = $this->request('POST', $url . '/simulate', $this->viewerA, json_encode([
      'lat' => 50.923456,
      'lng' => 6.923456,
      'category_tid' => NULL,
      'revision_id' => $draft2,
      'compare_active' => TRUE,
    ], JSON_THROW_ON_ERROR));
    $this->assertSame(200, $sim->getStatusCode(), (string) $sim->getContent());
    $simData = $this->decodeJson($sim);
    $this->assertSame('assigned', $simData['result']['outcome']);
    $this->assertNull($simData['result']['target_org_gid']);
    $this->assertNull($simData['result']['target_org_label']);
    $this->assertNull($simData['result']['target_org_uuid']);
    $this->assertSame('West Team', $simData['active_result']['target_org_label']);
    $this->assertNotEmpty($simData['active_result']['winning_area_uuid']);
    $this->assertSame('Central', $simData['active_result']['winning_area_label']);

    // Ensure coordinates never entered watchdog logs.
    $joinedLogs = implode("\n", $logger->messages);
    $this->assertStringNotContainsString('50.923456', $joinedLogs);
    $this->assertStringNotContainsString('6.923456', $joinedLogs);

    // Simulate foreign revision -> 404; ineligible category -> 422.
    $this->assertSame(404, $this->request('POST', $url . '/simulate', $this->viewerA, json_encode([
      'lat' => 50.92,
      'lng' => 6.92,
      'category_tid' => NULL,
      'revision_id' => 99999,
      'compare_active' => FALSE,
    ], JSON_THROW_ON_ERROR))->getStatusCode());
    $this->assertSame(422, $this->request('POST', $url . '/simulate', $this->viewerA, json_encode([
      'lat' => 50.92,
      'lng' => 6.92,
      'category_tid' => (int) $this->catForeign->id(),
      'revision_id' => NULL,
      'compare_active' => FALSE,
    ], JSON_THROW_ON_ERROR))->getStatusCode());

    // Ensure raw resolver errorMessage is never leaked in simulation output.
    $controller = AreaApiController::create($this->container);
    $errResult = new AreaResolutionResult(
      AreaResolutionResult::OUTCOME_ERROR,
      $rootId,
      NULL,
      $draft2,
      [],
      NULL,
      'evaluation_error',
      'RAW_INTERNAL_GEOM_ERR',
    );
    $serializedErr = (new \ReflectionMethod($controller, 'serializeSimulationResult'))->invoke($controller, $errResult, []);
    $this->assertStringNotContainsString('RAW_INTERNAL_GEOM_ERR', json_encode($serializedErr, JSON_THROW_ON_ERROR));

    // Revisions pagination + no raw uid.
    $page1 = $this->decodeJson($this->request('GET', $url . '/revisions?limit=2&offset=0', $this->viewerA));
    $this->assertSame(3, $page1['total']);
    $this->assertCount(2, $page1['items']);
    $this->assertArrayNotHasKey('uid', $page1['items'][0]);

    $page2 = $this->decodeJson($this->request('GET', $url . '/revisions?limit=2&offset=2', $this->viewerA));
    $this->assertCount(1, $page2['items']);

    // Foreign revision GET -> 404.
    $revB = $this->container->get('markaspot_areas.set_manager')
      ->saveDraft(new AreaScope((int) $this->rootB->id()), AreaSetDocument::empty(), NULL, NULL, $this->fullAdminB)
      ->getDraftRevisionId();
    $this->assertSame(404, $this->request('GET', $url . '/revisions/' . $revB, $this->viewerA)->getStatusCode());
    $this->assertSame(200, $this->request('GET', $url . '/revisions/' . $active1, $this->viewerA)->getStatusCode());

    // Restore CAS mismatch -> 409; swapped order must also reject.
    $restoreConflict = $this->request('POST', $url . '/revisions/' . $draft1 . '/restore', $this->publisherA, json_encode([
      'expected_active_revision_id' => $draft2,
      'expected_draft_revision_id' => $active1,
    ], JSON_THROW_ON_ERROR));
    $this->assertSame(409, $restoreConflict->getStatusCode());

    // Restore historical revision with (active, draft); active stays active1.
    $restore = $this->request('POST', $url . '/revisions/' . $draft1 . '/restore', $this->publisherA, json_encode([
      'expected_active_revision_id' => $active1,
      'expected_draft_revision_id' => $draft2,
    ], JSON_THROW_ON_ERROR));
    $this->assertSame(200, $restore->getStatusCode(), (string) $restore->getContent());
    $restoreData = $this->decodeJson($restore);
    $this->assertSame($active1, $restoreData['active_revision_id']);
    $this->assertNotSame($draft2, $restoreData['draft_revision_id']);

    // Restore foreign revision -> 404.
    $this->assertSame(404, $this->request('POST', $url . '/revisions/' . $revB . '/restore', $this->publisherA, json_encode([
      'expected_active_revision_id' => $active1,
      'expected_draft_revision_id' => $restoreData['draft_revision_id'],
    ], JSON_THROW_ON_ERROR))->getStatusCode());
  }

  /**
   * Tests stateless HMAC GeoJSON import validate/apply and header security.
   */
  public function testImportValidateAndApply(): void {
    $url = '/api/areas/' . $this->rootA->id();
    // Property names whose JSON base64url contains both '-' and '_'.
    $geojson = json_encode([
      'type' => 'FeatureCollection',
      'features' => [[
        'type' => 'Feature',
        'properties' => [
          'Ortsteil?>' => 'zone-north',
          '區域' => 'District North',
        ],
        'geometry' => [
          'type' => 'Polygon',
          'coordinates' => [[[6.90, 50.90], [6.95, 50.90], [6.95, 50.95], [6.90, 50.90]]],
        ],
      ]],
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

    $meta = $this->encodeMeta([
      'source_key_property' => 'Ortsteil?>',
      'label_property' => '區域',
      'remove_missing' => FALSE,
      'base_revision_id' => NULL,
    ]);
    $this->assertTrue(str_contains($meta, '_') && str_contains($meta, '-'));

    // multipart/form-data rejected with 415.
    $this->assertSame(415, $this->request('POST', $url . '/import/validate', $this->fullAdminA, $geojson, [
      'Content-Type' => 'multipart/form-data; boundary=abc',
      'X-Areas-Import-Meta' => $meta,
    ])->getStatusCode());

    // Header errors: padded '=', > 4096 bytes, duplicate header, dup JSON key.
    $this->assertSame(400, $this->request('POST', $url . '/import/validate', $this->fullAdminA, $geojson, [
      'Content-Type' => 'application/geo+json',
      'X-Areas-Import-Meta' => $meta . '=',
    ])->getStatusCode());
    $this->assertSame(413, $this->request('POST', $url . '/import/validate', $this->fullAdminA, $geojson, [
      'Content-Type' => 'application/geo+json',
      'X-Areas-Import-Meta' => str_repeat('A', 4097),
    ])->getStatusCode());
    $dupJsonMeta = rtrim(strtr(base64_encode('{"source_key_property":"a","source_key_property":"b","label_property":null,"remove_missing":false,"base_revision_id":null}'), '+/', '-_'), '=');
    $this->assertSame(400, $this->request('POST', $url . '/import/validate', $this->fullAdminA, $geojson, [
      'Content-Type' => 'application/geo+json',
      'X-Areas-Import-Meta' => $dupJsonMeta,
    ])->getStatusCode());
    $dupEscapedMeta = rtrim(strtr(base64_encode('{"source_key_property":"a","source_key_propert\\u0079":"b","label_property":null,"remove_missing":false,"base_revision_id":null}'), '+/', '-_'), '=');
    $this->assertSame(400, $this->request('POST', $url . '/import/validate', $this->fullAdminA, $geojson, [
      'Content-Type' => 'application/geo+json',
      'X-Areas-Import-Meta' => $dupEscapedMeta,
    ])->getStatusCode());
    $dupHeaderReq = $this->buildRequest('POST', $url . '/import/validate', $this->fullAdminA, $geojson, ['Content-Type' => 'application/geo+json']);
    $dupHeaderReq->headers->set('X-Areas-Import-Meta', [$meta, $meta]);
    $this->assertSame(400, $this->container->get('http_kernel')->handle($dupHeaderReq)->getStatusCode());

    // Missing Content-Length -> 411; under-declared > 2 MiB -> 413 via cap.
    $this->assertSame(411, $this->request('POST', $url . '/import/validate', $this->fullAdminA, $geojson, [
      'Content-Type' => 'application/geo+json',
      'X-Areas-Import-Meta' => $meta,
      'Content-Length' => NULL,
    ])->getStatusCode());
    $this->assertSame(411, $this->request('POST', $url . '/import/validate', $this->fullAdminA, $geojson, [
      'Content-Type' => 'application/geo+json',
      'X-Areas-Import-Meta' => $meta,
      'Transfer-Encoding' => 'chunked',
    ])->getStatusCode());
    $this->assertSame(413, $this->request('POST', $url . '/import/validate', $this->fullAdminA, str_repeat('x', 2097153), [
      'Content-Type' => 'application/geo+json',
      'X-Areas-Import-Meta' => $meta,
      'Content-Length' => '10',
    ])->getStatusCode());
    $this->assertSame(400, $this->request('POST', $url . '/import/validate', $this->fullAdminA, '{}', [
      'Content-Type' => 'application/geo+json',
      'X-Areas-Import-Meta' => $meta,
      'Content-Length' => '10',
    ])->getStatusCode());
    $this->assertSame(400, $this->request('POST', $url . '/import/validate', $this->fullAdminA, '{}', [
      'Content-Type' => 'application/geo+json',
      'X-Areas-Import-Meta' => $meta,
      'Content-Length' => '02',
    ])->getStatusCode());

    // base_revision_id mismatch before token issuance -> 409.
    $wrongBase = $this->encodeMeta([
      'source_key_property' => 'Ortsteil?>',
      'label_property' => '區域',
      'remove_missing' => FALSE,
      'base_revision_id' => 99,
    ]);
    $this->assertSame(409, $this->request('POST', $url . '/import/validate', $this->fullAdminA, $geojson, [
      'Content-Type' => 'application/geo+json',
      'X-Areas-Import-Meta' => $wrongBase,
    ])->getStatusCode());

    // Control char in imported source_key rejected.
    $ctrlCoords = [[[6.90, 50.90], [6.95, 50.90], [6.95, 50.95], [6.90, 50.90]]];
    $badCtrl = json_encode([
      'type' => 'FeatureCollection',
      'features' => [[
        'type' => 'Feature',
        'properties' => ['code' => "bad\x07key"],
        'geometry' => ['type' => 'Polygon', 'coordinates' => $ctrlCoords],
      ]],
    ], JSON_THROW_ON_ERROR);
    $badCtrlRes = $this->decodeJson($this->request('POST', $url . '/import/validate', $this->fullAdminA, $badCtrl, [
      'Content-Type' => 'application/geo+json',
      'X-Areas-Import-Meta' => $this->encodeMeta([
        'source_key_property' => 'code',
        'label_property' => NULL,
        'remove_missing' => FALSE,
        'base_revision_id' => NULL,
      ]),
    ]));
    $this->assertFalse($badCtrlRes['valid']);
    $this->assertNull($badCtrlRes['preview_token']);

    // Valid import/validate -> returns signed preview_token.
    $valRes = $this->request('POST', $url . '/import/validate', $this->fullAdminA, $geojson, [
      'Content-Type' => 'application/geo+json',
      'X-Areas-Import-Meta' => $meta,
    ]);
    $this->assertSame(200, $valRes->getStatusCode(), (string) $valRes->getContent());
    $valData = $this->decodeJson($valRes);
    $this->assertTrue($valData['valid']);
    $token = $valData['preview_token'];
    $this->assertMatchesRegularExpression('/^v1\.[1-9]\d{0,11}\.[0-9a-f]{64}$/', $token);
    $this->assertCount(1, $valData['new']);
    $this->assertSame('District North', $valData['new'][0]['label']);

    $applyMeta = $this->encodeMeta([
      'source_key_property' => 'Ortsteil?>',
      'label_property' => '區域',
      'remove_missing' => FALSE,
      'base_revision_id' => NULL,
      'expected_active_revision_id' => NULL,
      'expected_draft_revision_id' => NULL,
      'preview_token' => $token,
      'log_message' => NULL,
    ]);

    // Cross-user -> 409 preview_mismatch.
    $this->assertSame(409, $this->request('POST', $url . '/import/apply', $this->fullAdminA2, $geojson, [
      'Content-Type' => 'application/geo+json',
      'X-Areas-Import-Meta' => $applyMeta,
    ])->getStatusCode());

    // Cross-root -> 409 preview_mismatch.
    $this->assertSame(409, $this->request('POST', '/api/areas/' . $this->rootB->id() . '/import/apply', $this->fullAdminB, $geojson, [
      'Content-Type' => 'application/geo+json',
      'X-Areas-Import-Meta' => $applyMeta,
    ])->getStatusCode());

    // Changed file -> 409 preview_mismatch.
    $this->assertSame(409, $this->request('POST', $url . '/import/apply', $this->fullAdminA, $geojson . ' ', [
      'Content-Type' => 'application/geo+json',
      'X-Areas-Import-Meta' => $applyMeta,
    ])->getStatusCode());

    // Expired TTL -> 409 preview_expired.
    $origTime = $this->container->get('datetime.time');
    $futureTime = $this->createMock(TimeInterface::class);
    $futureTime->method('getRequestTime')->willReturn($origTime->getRequestTime() + 3600);
    $this->container->set('datetime.time', $futureTime);
    try {
      $expRes = $this->request('POST', $url . '/import/apply', $this->fullAdminA, $geojson, [
        'Content-Type' => 'application/geo+json',
        'X-Areas-Import-Meta' => $applyMeta,
      ]);
      $this->assertSame(409, $expRes->getStatusCode());
      $this->assertSame('preview_expired', $this->decodeJson($expRes)['code']);
    }
    finally {
      $this->container->set('datetime.time', $origTime);
    }

    // Valid apply -> 200 + created_areas mapping.
    $applyRes = $this->request('POST', $url . '/import/apply', $this->fullAdminA, $geojson, [
      'Content-Type' => 'application/geo+json',
      'X-Areas-Import-Meta' => $applyMeta,
    ]);
    $this->assertSame(200, $applyRes->getStatusCode(), (string) $applyRes->getContent());
    $applyData = $this->decodeJson($applyRes);
    $this->assertCount(1, $applyData['created_areas']);
    $this->assertSame('zone-north', $applyData['created_areas'][0]['source_key']);

    // Shared structural limit check: 100 existing + 1 new -> too_many_features.
    $normalizer = $this->container->get('markaspot_areas.geojson_normalizer');
    $existing100 = [];
    for ($i = 0; $i < 100; $i++) {
      $dx = ($i % 10) * 0.01;
      $dy = intdiv($i, 10) * 0.01;
      $ring = [
        [6.0 + $dx, 50.0 + $dy],
        [6.005 + $dx, 50.0 + $dy],
        [6.005 + $dx, 50.005 + $dy],
        [6.0 + $dx, 50.0 + $dy],
      ];
      $g = $normalizer->normalizeFeatureCollection(json_encode([
        'type' => 'FeatureCollection',
        'features' => [[
          'type' => 'Feature',
          'properties' => [],
          'geometry' => ['type' => 'Polygon', 'coordinates' => [$ring]],
        ]],
      ], JSON_THROW_ON_ERROR))['features'][0]['geometry'];
      $existing100[] = new AreaDefinition(
        sprintf('00000000-0000-4000-8000-%012d', $i + 1),
        'Area ' . $i,
        $g,
        $i === 0 ? NULL : 'k-' . $i,
      );
    }
    $rev100 = $this->container->get('markaspot_areas.set_manager')
      ->saveDraft(new AreaScope((int) $this->rootA->id()), new AreaSetDocument($existing100, []), $applyData['draft_revision_id'], NULL, $this->fullAdminA)
      ->getDraftRevisionId();

    $oneMore = json_encode([
      'type' => 'FeatureCollection',
      'features' => [[
        'type' => 'Feature',
        'properties' => ['code' => 'k-101'],
        'geometry' => ['type' => 'Polygon', 'coordinates' => [[[7.0, 51.0], [7.01, 51.0], [7.01, 51.01], [7.0, 51.0]]]],
      ]],
    ], JSON_THROW_ON_ERROR);
    $overflow = $this->decodeJson($this->request('POST', $url . '/import/validate', $this->fullAdminA, $oneMore, [
      'Content-Type' => 'application/geo+json',
      'X-Areas-Import-Meta' => $this->encodeMeta([
        'source_key_property' => 'code',
        'label_property' => NULL,
        'remove_missing' => FALSE,
        'base_revision_id' => $rev100,
      ]),
    ]));
    $this->assertFalse($overflow['valid']);
    $this->assertContains('too_many_features', array_column($overflow['errors'], 'code'));
    $this->assertNull($overflow['preview_token']);

    // With remove_missing: true the merged count drops below 100 -> valid,
    // and missing[] marks the manual-drawn area vs imported areas accurately.
    $replace = $this->decodeJson($this->request('POST', $url . '/import/validate', $this->fullAdminA, $oneMore, [
      'Content-Type' => 'application/geo+json',
      'X-Areas-Import-Meta' => $this->encodeMeta([
        'source_key_property' => 'code',
        'label_property' => NULL,
        'remove_missing' => TRUE,
        'base_revision_id' => $rev100,
      ]),
    ]));
    $this->assertTrue($replace['valid']);
    $this->assertNotNull($replace['preview_token']);
    $missingByUuid = [];
    foreach ($replace['missing'] as $m) {
      $missingByUuid[$m['uuid']] = $m;
    }
    $this->assertTrue($missingByUuid['00000000-0000-4000-8000-000000000001']['is_manual_drawn']);
    $this->assertFalse($missingByUuid['00000000-0000-4000-8000-000000000002']['is_manual_drawn']);
  }

  /**
   * Tests decisions endpoint uniform 404 oracle and ORG UUID verification.
   */
  public function testDecisionEndpointOracleAndVerification(): void {
    $rootId = (int) $this->rootA->id();
    $areaUuid = '11111111-1111-4111-8111-111111111111';
    $ruleUuid = '22222222-2222-4222-8222-222222222222';
    $normalizer = $this->container->get('markaspot_areas.geojson_normalizer');
    $decCoords = [[[6.90, 50.90], [6.95, 50.90], [6.95, 50.95], [6.90, 50.90]]];
    $geom = $normalizer->normalizeFeatureCollection(json_encode([
      'type' => 'FeatureCollection',
      'features' => [[
        'type' => 'Feature',
        'properties' => [],
        'geometry' => ['type' => 'Polygon', 'coordinates' => $decCoords],
      ]],
    ], JSON_THROW_ON_ERROR))['features'][0]['geometry'];
    $manager = $this->container->get('markaspot_areas.set_manager');
    $revId = $manager->saveDraft(
      new AreaScope($rootId),
      new AreaSetDocument(
        [new AreaDefinition($areaUuid, 'Secret Zone Label', $geom, 'z1')],
        [new AreaRule($ruleUuid, 'assign_org', $areaUuid, $this->orgWest->uuid(), (int) $this->orgWest->id(), [], 1)],
      ),
      NULL,
      NULL,
      $this->fullAdminA,
    )->getDraftRevisionId();

    $nodeNoDecision = Node::create([
      'type' => 'service_request',
      'title' => 'No Decision',
      'status' => 1,
      'field_jurisdiction' => [$rootId],
    ]);
    $nodeNoDecision->save();
    $this->rootA->addRelationship($nodeNoDecision, 'group_node:service_request');

    $nodeA = Node::create([
      'type' => 'service_request',
      'title' => 'Report A',
      'status' => 1,
      'field_jurisdiction' => [$rootId],
    ]);
    $nodeA->save();
    $this->rootA->addRelationship($nodeA, 'group_node:service_request');

    $nodeForeign = Node::create([
      'type' => 'service_request',
      'title' => 'Report B',
      'status' => 1,
      'field_jurisdiction' => [$this->rootB->id()],
    ]);
    $nodeForeign->save();
    $this->rootB->addRelationship($nodeForeign, 'group_node:service_request');

    $nodeMixed = Node::create([
      'type' => 'service_request',
      'title' => 'Mixed',
      'status' => 1,
      'field_jurisdiction' => [$rootId, $this->rootB->id()],
    ]);
    $nodeMixed->save();

    $this->container->get('markaspot_areas.decision_recorder')->recordDecision(
      (int) $nodeA->id(),
      (int) $nodeA->getRevisionId(),
      new AreaResolutionResult(AreaResolutionResult::OUTCOME_ASSIGNED, $rootId, (int) $this->orgWest->id(), $revId, [$ruleUuid], $ruleUuid, 'area_match'),
    );

    // Uniform 404 oracle: unknown, foreign, mixed-root, entitlement-denied.
    $expected404 = '{"error":"Report not found.","code":"not_found"}';
    foreach ([
      '99999999-9999-4999-8999-999999999999',
      $nodeForeign->uuid(),
      $nodeMixed->uuid(),
    ] as $uuid) {
      $r = $this->request('GET', '/api/areas/decisions/' . $uuid, $this->decisionsOnlyA);
      $this->assertSame(404, $r->getStatusCode());
      $this->assertSame($expected404, (string) $r->getContent());
      $this->assertSecurityHeaders($r);
    }

    // Entitlement denied on rootA -> identical 404.
    $this->setRootConfig($this->rootA, '{"features":{"areas":false}}');
    $denied = $this->request('GET', '/api/areas/decisions/' . $nodeA->uuid(), $this->decisionsOnlyA);
    $this->assertSame(404, $denied->getStatusCode());
    $this->assertSame($expected404, (string) $denied->getContent());
    $this->setRootConfig($this->rootA, '{"features":{"organisations":true}}');

    // No decision recorded -> 200 { decision: null }.
    $none = $this->request('GET', '/api/areas/decisions/' . $nodeNoDecision->uuid(), $this->decisionsOnlyA);
    $this->assertSame(200, $none->getStatusCode());
    $this->assertSame(['decision' => NULL], $this->decodeJson($none));

    // Full admin gets winning_area_label + assigned_org_*; no id or nid.
    $fullRes = $this->request('GET', '/api/areas/decisions/' . $nodeA->uuid(), $this->fullAdminA);
    $this->assertSame(200, $fullRes->getStatusCode(), (string) $fullRes->getContent());
    $full = $this->decodeJson($fullRes)['decision'];
    $this->assertIsArray($full, (string) $fullRes->getContent());
    $this->assertArrayNotHasKey('id', $full);
    $this->assertArrayNotHasKey('nid', $full);
    $this->assertSame('Secret Zone Label', $full['winning_area_label']);
    $this->assertSame($this->orgWest->uuid(), $full['assigned_org_uuid']);
    $this->assertSame((int) $this->orgWest->id(), $full['assigned_org_gid']);
    $this->assertSame('West Team', $full['assigned_org_label']);

    // Decisions-only gets winning_area_label: null + verified assigned_org_*.
    $decOnly = $this->decodeJson($this->request('GET', '/api/areas/decisions/' . $nodeA->uuid(), $this->decisionsOnlyA))['decision'];
    $this->assertNull($decOnly['winning_area_label']);
    $this->assertSame($this->orgWest->uuid(), $decOnly['assigned_org_uuid']);
    $this->assertSame('West Team', $decOnly['assigned_org_label']);

    // Move ORG to foreign root -> assigned_org_* all null for decisions-only.
    $this->moveOrgToRoot($this->orgWest, (int) $this->rootB->id());
    $afterMove = $this->decodeJson($this->request('GET', '/api/areas/decisions/' . $nodeA->uuid(), $this->decisionsOnlyA))['decision'];
    $this->assertNull($afterMove['assigned_org_uuid']);
    $this->assertNull($afterMove['assigned_org_gid']);
    $this->assertNull($afterMove['assigned_org_label']);
    $this->moveOrgToRoot($this->orgWest, $rootId);

    // Recycled GID (UUID mismatch) -> assigned_org_* all null for both.
    $this->container->get('database')->update('groups')
      ->fields(['uuid' => 'cccccccc-cccc-4ccc-8ccc-cccccccccccc'])
      ->condition('id', (int) $this->orgWest->id())
      ->execute();
    $this->container->get('entity_type.manager')->getStorage('group')->resetCache([(int) $this->orgWest->id()]);
    foreach ([$this->decisionsOnlyA, $this->fullAdminA] as $acct) {
      $afterRecycled = $this->decodeJson($this->request('GET', '/api/areas/decisions/' . $nodeA->uuid(), $acct))['decision'];
      $this->assertNull($afterRecycled['assigned_org_uuid']);
      $this->assertNull($afterRecycled['assigned_org_gid']);
      $this->assertNull($afterRecycled['assigned_org_label']);
    }
  }

  /**
   * Tests flood 429 and non-blocking per-root lock 429 + Retry-After: 2.
   */
  public function testFloodAndLockReturn429(): void {
    $rootId = (int) $this->rootA->id();
    $url = '/api/areas/' . $rootId;
    $pairBody = json_encode(['expected_active_revision_id' => NULL, 'expected_draft_revision_id' => NULL], JSON_THROW_ON_ERROR);

    // Pre-acquire lock via a separate DatabaseLockBackend (KernelTestBase uses
    // NullLockBackend by default, so wire a real DB lock service here).
    $origLock = $this->container->get('lock');
    $db = $this->container->get('database');
    $this->container->set('lock', new DatabaseLockBackend($db));
    $otherLock = new DatabaseLockBackend($db);
    $this->assertTrue($otherLock->acquire('markaspot_areas_op:' . $rootId, 60.0));
    try {
      $locked = $this->request('POST', $url . '/validate', $this->viewerA, $pairBody);
      $this->assertSame(429, $locked->getStatusCode());
      $this->assertSame('2', $locked->headers->get('Retry-After'));
      $this->assertSame('operation_in_progress', $this->decodeJson($locked)['code']);
    }
    finally {
      $otherLock->release('markaspot_areas_op:' . $rootId);
      $this->container->set('lock', $origLock);
    }

    // Saturate expensive flood bucket for viewerA (30/60s) -> 429.
    $flood = $this->container->get('flood');
    $uidKey = 'uid:' . (int) $this->viewerA->id();
    for ($i = 0; $i < 30; $i++) {
      $flood->register('markaspot_areas.expensive', 60, $uidKey);
    }
    $limited = $this->request('POST', $url . '/validate', $this->viewerA, $pairBody);
    $this->assertSame(429, $limited->getStatusCode());
    $this->assertNotEmpty($limited->headers->get('Retry-After'));
    $this->assertSame('rate_limited', $this->decodeJson($limited)['code']);

    // Saturate per-root expensive bucket (60/60s) -> blocks fresh editorA too.
    $rootKey = 'root:' . $rootId;
    for ($i = 0; $i < 60; $i++) {
      $flood->register('markaspot_areas.expensive', 60, $rootKey);
    }
    $rootLimited = $this->request('POST', $url . '/validate', $this->editorA, $pairBody);
    $this->assertSame(429, $rootLimited->getStatusCode());
    $this->assertSame('rate_limited', $this->decodeJson($rootLimited)['code']);
  }

  /**
   * Helper: sends a PUT /draft request.
   */
  private function putDraft(User $user, ?int $active, ?int $draft, array $areas, array $rules, ?string $logMessage = ''): Response {
    $payload = [
      'expected_active_revision_id' => $active,
      'expected_draft_revision_id' => $draft,
      'areas' => $areas,
      'rules' => $rules,
    ];
    if ($logMessage !== '') {
      $payload['log_message'] = $logMessage;
    }
    return $this->request('PUT', '/api/areas/' . $this->rootA->id() . '/draft', $user, json_encode($payload, JSON_THROW_ON_ERROR));
  }

  /**
   * Tests standalone request framing parity and README Nginx snippet alignment.
   */
  public function testStandaloneFramingAndReadmeNginxParity(): void {
    $url = '/api/areas/' . $this->rootA->id();
    $decisionUrl = '/api/areas/decisions/11111111-1111-4111-8111-111111111111';

    $this->assertSame(200, $this->request('GET', $url, $this->viewerA, NULL, ['Content-Length' => '0'])->getStatusCode());
    foreach ([$url, $url . '/revisions', $url . '/revisions/1', $decisionUrl] as $readPath) {
      $account = $readPath === $decisionUrl ? $this->decisionsOnlyA : $this->viewerA;
      $this->assertSame(400, $this->request('GET', $readPath, $account, NULL, ['Content-Length' => '1'])->getStatusCode());
      $this->assertSame(400, $this->request('GET', $readPath, $account, NULL, ['Content-Length' => '00'])->getStatusCode());
      $this->assertSame(400, $this->request('GET', $readPath, $account, NULL, ['Transfer-Encoding' => 'chunked'])->getStatusCode());
      $this->assertSame(400, $this->request('GET', $readPath, $account, 'x')->getStatusCode());
    }

    $this->assertSame(415, $this->request('POST', $url . '/simulate', $this->viewerA, '{}', [
      'Content-Type' => 'application/json; charset="utf-8"',
    ])->getStatusCode());
    $this->assertSame(415, $this->request('POST', $url . '/simulate', $this->viewerA, '{}', [
      'Content-Type' => 'application/json;',
    ])->getStatusCode());
    $this->assertSame(415, $this->request('POST', $url . '/simulate', $this->viewerA, '{}', [
      'Content-Type' => 'application/json; charset = utf-8',
    ])->getStatusCode());

    $readme = file_get_contents(dirname(__DIR__, 3) . '/README.md');
    $this->assertIsString($readme);
    foreach ([
      'error_page 489 =415 @areas_415;',
      'error_page 490 =400 @areas_400;',
      'error_page 491 =405 @areas_405;',
      'error_page 492 =411 @areas_411;',
      'error_page 493 =413 @areas_413;',
      '"~^(?:GET|HEAD)\\z" read;',
      '"~^(?:POST|PUT)\\z" write;',
      'fastcgi_no_cache $no_cache $http_x_no_cache;',
    ] as $needle) {
      $this->assertStringContainsString($needle, $readme);
    }
    $this->assertStringNotContainsString('error_page 494', $readme);
    $this->assertSame(5, substr_count($readme, 'types { }'));
  }

  /**
   * Helper: builds and dispatches a full HTTP kernel request.
   */
  private function request(string $method, string $path, ?User $user, ?string $content = NULL, array $headers = [], bool $csrf = TRUE): Response {
    $request = $this->buildRequest($method, $path, $user, $content, $headers, $csrf);
    return $this->container->get('http_kernel')->handle($request);
  }

  /**
   * Helper: constructs a Symfony Request wired for Drupal's cookie auth & CSRF.
   */
  private function buildRequest(string $method, string $path, ?User $user, ?string $content = NULL, array $headers = [], bool $csrf = TRUE): Request {
    $request = Request::create('http://localhost' . $path, $method, [], [], [], [], $content);
    $this->container->get('router.request_context')->fromRequest($request);
    $this->container->get('current_route_match')->resetRouteMatch();
    $headers += ['Accept' => 'application/json'];
    if ($content !== NULL && !isset($headers['Content-Type'])) {
      $headers['Content-Type'] = 'application/json';
    }
    $hasContentLength = FALSE;
    $omitContentLength = FALSE;
    foreach ($headers as $name => $value) {
      if (strtolower($name) === 'content-length') {
        if ($value === NULL) {
          $omitContentLength = TRUE;
          unset($headers[$name]);
        }
        else {
          $hasContentLength = TRUE;
        }
      }
    }
    if (!$hasContentLength && !$omitContentLength && in_array($method, ['POST', 'PUT'], TRUE)) {
      $headers['Content-Length'] = (string) strlen($content ?? '');
    }
    if ($user !== NULL) {
      $uid = (int) $user->id();
      if (!isset($this->sessions[$uid])) {
        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $session->set('uid', $uid);
        $this->sessions[$uid] = $session;
      }
      $session = $this->sessions[$uid];
      $request->setSession($session);
      $cookieName = $this->container->get('session_configuration')->getOptions($request)['name'];
      $request->cookies->set($cookieName, $session->getId());
      $this->container->get('session_manager.metadata_bag')->setCsrfTokenSeed('test-seed');
      if ($csrf && in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], TRUE)) {
        $headers += ['X-CSRF-Token' => $this->container->get('csrf_token')->get('X-CSRF-Token request header')];
      }
    }
    $request->headers->add($headers);
    $this->container->get('current_user')->setAccount(new AnonymousUserSession());
    return $request;
  }

  /**
   * Asserts mandatory non-cacheable JSON security headers on a response.
   */
  private function assertSecurityHeaders(Response $response): void {
    $this->assertStringStartsWith('application/json', strtolower((string) $response->headers->get('Content-Type')));
    $this->assertTrue($response->headers->hasCacheControlDirective('private'));
    $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
    $this->assertSame('0', (string) $response->headers->getCacheControlDirective('max-age'));
    $this->assertSame('no-cache', $response->headers->get('Pragma'));
    $this->assertSame('Cookie', $response->headers->get('Vary'));
    $this->assertSame('0', $response->headers->get('X-Accel-Expires'));
    $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
  }

  /**
   * Decodes a JSON response body.
   */
  private function decodeJson(Response $response): array {
    $decoded = json_decode((string) $response->getContent(), TRUE);
    $this->assertIsArray($decoded, (string) $response->getContent());
    return $decoded;
  }

  /**
   * Encodes import metadata as unpadded base64url UTF-8 JSON.
   */
  private function encodeMeta(array $meta): string {
    return rtrim(strtr(base64_encode(json_encode($meta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)), '+/', '-_'), '=');
  }

  /**
   * Updates a root jurisdiction's field_nuxt_config and resets group cache.
   */
  private function setRootConfig(Group $group, string $json): void {
    $group->set('field_nuxt_config', $json)->save();
    $this->container->get('entity_type.manager')->getStorage('group')->resetCache([(int) $group->id()]);
    $this->rootA = Group::load($this->rootA->id());
  }

  /**
   * Creates a published organisation group scoped to a jurisdiction.
   */
  private function createOrg(string $label, Group $jurisdiction): Group {
    $org = Group::create([
      'type' => 'org',
      'label' => $label,
      'status' => 1,
      'field_jurisdiction' => $jurisdiction->id(),
    ]);
    $org->save();
    return $org;
  }

  /**
   * Moves an organisation to another root under the system (uid 0) context.
   */
  private function moveOrgToRoot(Group $org, int $targetRootId, bool $unpublish = FALSE): void {
    $switcher = $this->container->get('account_switcher');
    $switcher->switchTo(new AnonymousUserSession());
    try {
      $org->set('field_jurisdiction', $targetRootId);
      if ($unpublish) {
        $org->setUnpublished();
      }
      $org->save();
    }
    finally {
      $switcher->switchBack();
    }
    $this->container->get('entity_type.manager')->getStorage('group')->resetCache([(int) $org->id()]);
  }

  /**
   * Creates an active user account.
   */
  private function createAccount(string $name, array $roles): User {
    $user = User::create(['name' => $name, 'mail' => $name . '@example.test', 'status' => 1, 'roles' => $roles]);
    $user->save();
    return $user;
  }

  /**
   * Creates a field storage and bundle field config.
   */
  private function createField(string $entity, string $bundle, string $name, string $type, array $settings = [], int $cardinality = 1, bool $translatable = FALSE): void {
    if (!FieldStorageConfig::loadByName($entity, $name)) {
      FieldStorageConfig::create([
        'entity_type' => $entity,
        'field_name' => $name,
        'type' => $type,
        'settings' => $settings,
        'cardinality' => $cardinality,
      ])->save();
    }
    if (!FieldConfig::loadByName($entity, $bundle, $name)) {
      FieldConfig::create([
        'entity_type' => $entity,
        'bundle' => $bundle,
        'field_name' => $name,
        'label' => $name,
        'translatable' => $translatable,
      ])->save();
    }
  }

}
