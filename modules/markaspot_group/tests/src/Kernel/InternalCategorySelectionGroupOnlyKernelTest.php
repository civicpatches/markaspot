<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_group\Kernel;

use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\group\Entity\Group;
use Drupal\group\Entity\GroupRole;
use Drupal\group\Entity\GroupType;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\taxonomy\TermInterface;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Verifies internal category selection works without markaspot_tenant_admin.
 */
#[PhpUnitGroup('markaspot_group')]
#[RunTestsInSeparateProcesses]
final class InternalCategorySelectionGroupOnlyKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
    'filter',
    'text',
    'node',
    'taxonomy',
    'entity',
    'flexible_permissions',
    'group',
    'gnode',
    'markaspot_group',
  ];

  /**
   * Disable uid 1 bypass so every role exercises its real permissions.
   */
  protected bool $usesSuperUserAccessPolicy = FALSE;

  /**
   * Root jurisdiction A.
   */
  private Group $jurA;

  /**
   * Root jurisdiction B.
   */
  private Group $jurB;

  /**
   * Published category in jurisdiction A.
   */
  private TermInterface $publishedA;

  /**
   * Unpublished internal category in jurisdiction A.
   */
  private TermInterface $internalA;

  /**
   * Unpublished internal category in jurisdiction B.
   */
  private TermInterface $internalB;

  /**
   * Unpublished category without jurisdiction (global/shared).
   */
  private TermInterface $globalInternal;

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
    ] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'user', 'field', 'filter', 'node', 'taxonomy', 'group']);

    User::create(['uid' => 0, 'name' => '', 'status' => 0])->save();
    User::create(['uid' => 1, 'name' => 'root', 'status' => 1])->save();

    $anonymous = Role::load(RoleInterface::ANONYMOUS_ID) ?? Role::create([
      'id' => RoleInterface::ANONYMOUS_ID,
      'label' => 'Anonymous',
    ]);
    $anonymous->grantPermission('access content')->save();

    $authenticated = Role::load(RoleInterface::AUTHENTICATED_ID) ?? Role::create([
      'id' => RoleInterface::AUTHENTICATED_ID,
      'label' => 'Authenticated',
    ]);
    $authenticated->grantPermission('access content')->save();

    foreach (['moderator', 'editorial_board', 'tenant_admin'] as $roleId) {
      Role::create([
        'id' => $roleId,
        'label' => $roleId,
        'permissions' => ['access content'],
      ])->save();
    }
    Role::create([
      'id' => 'administrator',
      'label' => 'Administrator',
      'is_admin' => TRUE,
      'permissions' => ['administer taxonomy'],
    ])->save();

    NodeType::create([
      'type' => 'service_request',
      'name' => 'Service Request',
    ])->save();
    Vocabulary::create([
      'vid' => 'service_category',
      'name' => 'Service Category',
    ])->save();

    FieldStorageConfig::create([
      'field_name' => 'field_all_groups_member',
      'entity_type' => 'user',
      'type' => 'boolean',
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_all_groups_member',
      'entity_type' => 'user',
      'bundle' => 'user',
      'label' => 'All groups member',
    ])->save();

    $jurType = GroupType::create([
      'id' => 'jur',
      'label' => 'Jurisdiction',
    ]);
    $jurType->save();
    $relStorage = $this->container->get('entity_type.manager')
      ->getStorage('group_relationship_type');
    foreach (['group_membership', 'group_node:service_request'] as $pluginId) {
      $relType = $relStorage->createFromPlugin($jurType, $pluginId);
      if (!$relStorage->load($relType->id())) {
        $relType->save();
      }
    }
    foreach (['jur-moderator', 'jur-editorial', 'jur-tenant_admin', 'jur-member'] as $groupRoleId) {
      GroupRole::create([
        'id' => $groupRoleId,
        'label' => $groupRoleId,
        'group_type' => 'jur',
        'scope' => 'individual',
      ])->save();
    }

    FieldStorageConfig::create([
      'field_name' => 'field_jurisdiction',
      'entity_type' => 'group',
      'type' => 'entity_reference',
      'settings' => ['target_type' => 'group'],
    ])->save();

    FieldStorageConfig::create([
      'field_name' => 'field_jurisdiction',
      'entity_type' => 'taxonomy_term',
      'type' => 'entity_reference',
      'settings' => ['target_type' => 'group'],
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_jurisdiction',
      'entity_type' => 'taxonomy_term',
      'bundle' => 'service_category',
      'label' => 'Jurisdiction',
      'settings' => [
        'handler' => 'default:group',
        'handler_settings' => ['target_bundles' => ['jur' => 'jur']],
      ],
    ])->save();

    FieldStorageConfig::create([
      'field_name' => 'field_category',
      'entity_type' => 'node',
      'type' => 'entity_reference',
      'settings' => ['target_type' => 'taxonomy_term'],
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_category',
      'entity_type' => 'node',
      'bundle' => 'service_request',
      'label' => 'Category',
      'settings' => [
        'handler' => 'default:taxonomy_term',
        'handler_settings' => [
          'target_bundles' => ['service_category' => 'service_category'],
        ],
      ],
    ])->save();

    FieldStorageConfig::create([
      'field_name' => 'field_jurisdiction',
      'entity_type' => 'node',
      'type' => 'entity_reference',
      'cardinality' => FieldStorageDefinitionInterface::CARDINALITY_UNLIMITED,
      'settings' => ['target_type' => 'group'],
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_jurisdiction',
      'entity_type' => 'node',
      'bundle' => 'service_request',
      'label' => 'Jurisdiction',
      'settings' => [
        'handler' => 'default:group',
        'handler_settings' => ['target_bundles' => ['jur' => 'jur']],
      ],
    ])->save();

    $admin = User::create([
      'name' => 'admin_setup',
      'status' => 1,
      'roles' => ['administrator'],
    ]);
    $admin->save();
    $this->switchUser($admin);

    $this->jurA = Group::create([
      'type' => 'jur',
      'label' => 'Jurisdiction A',
    ]);
    $this->jurA->save();
    $this->jurB = Group::create([
      'type' => 'jur',
      'label' => 'Jurisdiction B',
    ]);
    $this->jurB->save();

    $this->publishedA = Term::create([
      'vid' => 'service_category',
      'name' => 'Public A',
      'status' => 1,
      'field_jurisdiction' => ['target_id' => $this->jurA->id()],
    ]);
    $this->publishedA->save();
    $this->internalA = Term::create([
      'vid' => 'service_category',
      'name' => 'Internal A',
      'status' => 0,
      'field_jurisdiction' => ['target_id' => $this->jurA->id()],
    ]);
    $this->internalA->save();
    $this->internalB = Term::create([
      'vid' => 'service_category',
      'name' => 'Internal B',
      'status' => 0,
      'field_jurisdiction' => ['target_id' => $this->jurB->id()],
    ]);
    $this->internalB->save();
    $this->globalInternal = Term::create([
      'vid' => 'service_category',
      'name' => 'Internal Global',
      'status' => 0,
    ]);
    $this->globalInternal->save();
  }

  /**
   * Selection scoping and drifted view access hold without tenant_admin module.
   */
  public function testGroupOnlyInstallEnforcesInternalCategoryScope(): void {
    $this->assertFalse(
      $this->container->get('module_handler')->moduleExists('markaspot_tenant_admin')
    );

    foreach ([
      'moderator' => 'jur-moderator',
      'editorial_board' => 'jur-editorial',
      'tenant_admin' => 'jur-tenant_admin',
    ] as $drupalRole => $groupRole) {
      $user = User::create([
        'name' => 'group_only_' . $drupalRole,
        'status' => 1,
        'roles' => [$drupalRole],
      ]);
      $user->save();
      $this->jurA->addMember($user, ['group_roles' => [$groupRole]]);
      $this->switchUser($user);

      $ownCreate = Node::create([
        'type' => 'service_request',
        'title' => 'Own internal',
        'uid' => $user->id(),
        'field_jurisdiction' => ['target_id' => $this->jurA->id()],
        'field_category' => ['target_id' => $this->internalA->id()],
      ]);
      $this->assertCount(
        0,
        $ownCreate->get('field_category')->validate(),
        $drupalRole . ' should assign own internal category.',
      );

      $foreignCreate = Node::create([
        'type' => 'service_request',
        'title' => 'Foreign internal',
        'uid' => $user->id(),
        'field_jurisdiction' => ['target_id' => $this->jurA->id()],
        'field_category' => ['target_id' => $this->internalB->id()],
      ]);
      $this->assertGreaterThan(
        0,
        count($foreignCreate->get('field_category')->validate()),
        $drupalRole . ' must reject foreign internal category.',
      );

      $existing = Node::create([
        'type' => 'service_request',
        'title' => 'Existing report',
        'uid' => $user->id(),
        'field_jurisdiction' => ['target_id' => $this->jurA->id()],
        'field_category' => ['target_id' => $this->publishedA->id()],
      ]);
      $existing->save();
      $existing->set('field_category', $this->internalA->id());
      $this->assertCount(
        0,
        $existing->get('field_category')->validate(),
        $drupalRole . ' should switch to own internal category on edit.',
      );
      $existing->set('field_category', $this->internalB->id());
      $this->assertGreaterThan(
        0,
        count($existing->get('field_category')->validate()),
        $drupalRole . ' must reject foreign internal category on edit.',
      );

      $this->assertTrue(
        $this->internalA->access('view', $user),
        $drupalRole . ' should view own unpublished internal category without markaspot_tenant_admin.',
      );
      $this->assertTrue(
        $this->globalInternal->access('view', $user),
        $drupalRole . ' should view shared unpublished internal category without markaspot_tenant_admin.',
      );
      $this->assertFalse(
        $this->internalB->access('view', $user),
        $drupalRole . ' must not view foreign unpublished internal category.',
      );
    }

    // Plain jur-member stays rejected without elevated group role.
    $plainMember = User::create([
      'name' => 'group_only_plain_member',
      'status' => 1,
    ]);
    $plainMember->save();
    $this->jurA->addMember($plainMember, ['group_roles' => ['jur-member']]);
    $this->switchUser($plainMember);
    $this->assertFalse($this->internalA->access('view', $plainMember));
    $this->assertFalse($this->globalInternal->access('view', $plainMember));
    $plainNode = Node::create([
      'type' => 'service_request',
      'title' => 'Plain member internal',
      'uid' => $plainMember->id(),
      'field_jurisdiction' => ['target_id' => $this->jurA->id()],
      'field_category' => ['target_id' => $this->internalA->id()],
    ]);
    $this->assertGreaterThan(0, count($plainNode->get('field_category')->validate()));

    // Drifted tenant_admin (no jurisdiction memberships) cannot view or assign
    // global internal categories.
    $driftedAdmin = User::create([
      'name' => 'group_only_drifted_tenant_admin',
      'status' => 1,
      'roles' => ['tenant_admin'],
    ]);
    $driftedAdmin->save();
    $this->switchUser($driftedAdmin);
    $this->assertFalse(
      $this->globalInternal->access('view', $driftedAdmin),
      'Drifted tenant_admin without memberships must not view global internal categories.',
    );
    $driftedNode = Node::create([
      'type' => 'service_request',
      'title' => 'Drifted tenant_admin global internal',
      'uid' => $driftedAdmin->id(),
      'field_jurisdiction' => ['target_id' => $this->jurA->id()],
      'field_category' => ['target_id' => $this->globalInternal->id()],
    ]);
    $this->assertGreaterThan(0, count($driftedNode->get('field_category')->validate()));

    // Anonymous remains blocked.
    $this->switchUser(User::getAnonymousUser());
    $anonNode = Node::create([
      'type' => 'service_request',
      'title' => 'Anonymous internal',
      'uid' => 0,
      'field_jurisdiction' => ['target_id' => $this->jurA->id()],
      'field_category' => ['target_id' => $this->internalA->id()],
    ]);
    $this->assertGreaterThan(0, count($anonNode->get('field_category')->validate()));
  }

  /**
   * Switches the active user and clears static caches.
   */
  private function switchUser(AccountInterface $account): void {
    $this->container->get('current_user')->setAccount($account);
    drupal_static_reset();
    $this->container->get('entity_type.manager')->getAccessControlHandler('taxonomy_term')->resetCache();
    $this->container->get('entity_type.manager')->getStorage('taxonomy_term')->resetCache();
    $this->container->get('markaspot_group.organisation_hierarchy_resolver')->resetCache();
  }

}
