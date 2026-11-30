<?php

declare(strict_types=1);

namespace Drupal\Tests\markaspot_group\Kernel;

use Drupal\Core\Config\FileStorage;
use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Form\FormState;
use Drupal\group\Entity\Group;
use Drupal\group\Entity\GroupInterface;
use Drupal\group\Entity\GroupType;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group as TestGroup;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Tests the workspace visibility widget and save guard without FastMap.
 */
#[TestGroup('markaspot_group')]
#[RunTestsInSeparateProcesses]
final class WorkspaceVisibilityFormKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'field_permissions',
    'options',
    'file',
    'filter',
    'text',
    'node',
    'taxonomy',
    'entity',
    'flexible_permissions',
    'group',
    'markaspot_group',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('group');
    $this->installEntitySchema('group_relationship');
    $this->installEntitySchema('group_config_wrapper');
    $this->installConfig(['system', 'user', 'field', 'group']);
    GroupType::create(['id' => 'jur', 'label' => 'Jurisdiction', 'creator_membership' => FALSE])->save();

    $config = new FileStorage(dirname(__DIR__, 3) . '/config/install');
    $entityTypes = $this->container->get('entity_type.manager');
    foreach ([
      'field.storage.group.field_visibility' => 'field_storage_config',
      'field.field.group.jur.field_visibility' => 'field_config',
      'field.storage.user.field_all_groups_member' => 'field_storage_config',
      'field.field.user.user.field_all_groups_member' => 'field_config',
    ] as $name => $type) {
      $entityTypes->getStorage($type)->createFromStorageRecord($config->read($name))->save();
    }

    $administrator = User::create(['uid' => 1, 'name' => 'administrator', 'status' => 1]);
    $administrator->save();
    $this->container->get('current_user')->setAccount($administrator);
  }

  /**
   * The group widget offers only the exact stored legacy mode in SaaS.
   */
  public function testVisibilityWidgetUsesStoredValue(): void {
    $this->setSetting('markaspot_operating_mode', 'saas');
    $group = Group::create(['type' => 'jur', 'label' => 'Workspace', 'field_visibility' => 'authenticated']);
    $options = $this->visibilityOptions($group);
    $this->assertArrayNotHasKey('authenticated', $options);
    $this->assertArrayNotHasKey('submission_only', $options);
    $this->assertArrayHasKey('public', $options);
    $this->assertArrayHasKey('form_only', $options);

    $this->setSetting('markaspot_operating_mode', 'self_hosted');
    $options = $this->visibilityOptions($group);
    $this->assertArrayHasKey('authenticated', $options);
    $this->assertArrayHasKey('submission_only', $options);

    foreach (['authenticated' => 'submission_only', 'submission_only' => 'authenticated'] as $stored => $other) {
      $this->setSetting('markaspot_operating_mode', 'self_hosted');
      $group->set('field_visibility', $stored)->save();
      $this->setSetting('markaspot_operating_mode', 'saas');
      $group->set('field_visibility', $other);
      $options = $this->visibilityOptions($group);
      $this->assertArrayHasKey($stored, $options);
      $this->assertArrayNotHasKey($other, $options);
    }
  }

  /**
   * A blocked workspace still rejects a restricted save without FastMap.
   */
  public function testBlockedWorkspaceWithoutFastMap(): void {
    $this->setSetting('markaspot_operating_mode', 'saas');
    $this->assertFalse($this->container->get('module_handler')->moduleExists('markaspot_fastmap'));
    $group = Group::create(['type' => 'jur', 'label' => 'Blocked workspace', 'field_visibility' => 'blocked']);
    $group->save();

    try {
      $group->set('field_visibility', 'authenticated')->save();
      $this->fail('The group guard accepted authenticated visibility without FastMap.');
    }
    catch (EntityStorageException $e) {
      $this->assertInstanceOf(UnprocessableEntityHttpException::class, $e->getPrevious());
    }
    $stored = $this->container->get('entity_type.manager')->getStorage('group')->loadUnchanged($group->id());
    $this->assertSame('blocked', $stored->get('field_visibility')->value);
  }

  /**
   * Builds the same options_select widget as the jurisdiction group form.
   */
  private function visibilityOptions(GroupInterface $group): array {
    $display = EntityFormDisplay::create(['targetEntityType' => 'group', 'bundle' => 'jur', 'mode' => 'default']);
    $display->setComponent('field_visibility', ['type' => 'options_select']);
    $form = [];
    $display->buildForm($group, $form, new FormState());
    $this->assertTrue($form['field_visibility']['#access']);
    return $form['field_visibility']['widget']['#options'];
  }

}
