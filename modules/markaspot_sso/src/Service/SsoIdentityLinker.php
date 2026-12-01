<?php

declare(strict_types=1);

namespace Drupal\markaspot_sso\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Site\Settings;
use Drupal\group\PermissionScopeInterface;
use Drupal\markaspot_group\MembershipRoleNormalizer;
use Drupal\markaspot_group\Service\WorkspaceVisibilityService;
use Drupal\user\Entity\User;
use Drupal\user\RoleInterface;
use Drupal\user\UserInterface;
use Psr\Log\LoggerInterface;

/**
 * Links validated SSO identities to Drupal users and tenant memberships.
 *
 * Not final, so login tests can replace it with a mock.
 */
class SsoIdentityLinker {
  private const PRIVILEGED_LINK_REFUSAL = 'Privileged users must be pre-linked before SSO email linking.';

  private const PRIVILEGED_ROLES = [
    'administrator',
    'tenant_admin',
    'editorial_board',
    'moderator',
    'api_editor',
  ];
  private const ALLOWED_PRIVILEGED_EMAIL_LINK_ROLES = [
    'authenticated',
    'member',
    'moderator',
    'editorial_board',
    'tenant_admin',
  ];
  private const ASSURANCE_RANKS = [
    'low' => 1,
    'normal' => 1,
    'substantial' => 2,
    'hoch' => 3,
    'high' => 3,
  ];

  /**
   * Constructs the SSO authenticator.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly SsoGroupMembershipService $groupMembership,
    private readonly LockBackendInterface $lock,
    private readonly LoggerInterface $logger,
  ) {
  }

  /**
   * Authenticates a validated SSO subject.
   *
   * @param string $provider_id
   *   Provider machine name.
   * @param array<string, mixed> $provider
   *   Provider configuration.
   * @param string $name_id
   *   SSO NameID.
   * @param array<string, array<int, mixed>> $attributes
   *   SSO attributes keyed by name.
   * @param array<string, array<int, mixed>> $friendly_attributes
   *   SSO attributes keyed by FriendlyName.
   * @param string|null $verified_oidc_email
   *   The verified email claim from the OIDC callback, if available.
   *
   * @return array<string, mixed>
   *   Authenticated user response.
   */
  public function authenticate(
    string $provider_id,
    array $provider,
    string $name_id,
    array $attributes,
    array $friendly_attributes,
    ?string $verified_oidc_email = NULL,
  ): array {
    $subject_hash = $this->subjectHash($provider_id, $name_id);
    $mapped = $this->mapAttributes($provider, $attributes, $friendly_attributes);
    $assurance_level = $mapped['assurance_level'] ?? NULL;
    $this->assertAssuranceLevel($provider, $assurance_level);

    $user = $this->loadUserForSubject($provider_id, $subject_hash);
    $existing_identity = $user instanceof UserInterface;
    $privileged_email_link = FALSE;
    if (!$user instanceof UserInterface) {
      [$user, $privileged_email_link] = $this->resolveOrCreateUser($provider_id, $subject_hash, $provider, $mapped, $verified_oidc_email);
    }

    // Serialize first-time privileged links for this provider and account.
    $lock_name = $privileged_email_link ? 'markaspot_sso.email_link:' . $provider_id . ':' . $user->id() : NULL;
    if ($lock_name !== NULL && !$this->lock->acquire($lock_name)) {
      throw new \RuntimeException(self::PRIVILEGED_LINK_REFUSAL);
    }

    try {
      if ($privileged_email_link && $this->hasProviderIdentity($provider_id, (int) $user->id())) {
        throw new \RuntimeException(self::PRIVILEGED_LINK_REFUSAL);
      }

      try {
        user_login_finalize($user);
        $groups = $this->groupMembership->apply($user, $provider, $existing_identity);
        if ($existing_identity) {
          $this->updateIdentity($provider_id, $subject_hash, $assurance_level);
        }
        else {
          $this->storeIdentity($provider_id, $subject_hash, (int) $user->id(), $assurance_level);
        }
      }
      catch (\Throwable $exception) {
        user_logout();
        throw $exception;
      }
    }
    finally {
      if ($lock_name !== NULL) {
        $this->lock->release($lock_name);
      }
    }

    $message = $privileged_email_link
      ? 'SSO linked privileged uid @uid by email for provider @provider.'
      : 'SSO login for provider @provider linked to uid @uid.';
    $this->logger->info($message, [
      '@provider' => $provider_id,
      '@uid' => $user->id(),
    ]);

    return [
      'uid' => (int) $user->id(),
      'name' => $user->getAccountName(),
      'email' => $user->getEmail(),
      'roles' => $user->getRoles(),
      'groups' => $groups,
      'auth_provider' => $provider_id,
      'assurance_level' => $assurance_level,
    ];
  }

  /**
   * Maps SSO attributes to canonical user keys.
   *
   * @param array<string, mixed> $provider
   *   Provider configuration.
   * @param array<string, array<int, mixed>> $attributes
   *   Attributes keyed by SSO attribute name.
   * @param array<string, array<int, mixed>> $friendly_attributes
   *   Attributes keyed by FriendlyName.
   *
   * @return array<string, string>
   *   Canonical mapped values.
   */
  public function mapAttributes(array $provider, array $attributes, array $friendly_attributes = []): array {
    $map = is_array($provider['attribute_map'] ?? NULL) ? $provider['attribute_map'] : [];
    $result = [];
    foreach ($map as $target => $names) {
      if (!is_array($names)) {
        continue;
      }
      $value = $this->firstAttributeValue($names, $attributes, $friendly_attributes);
      if ($value !== NULL && $value !== '') {
        $result[(string) $target] = $value;
      }
    }

    if (empty($result['full_name'])) {
      $full_name = trim(($result['first_name'] ?? '') . ' ' . ($result['last_name'] ?? ''));
      if ($full_name !== '') {
        $result['full_name'] = $full_name;
      }
    }

    if (!empty($result['email']) && !filter_var($result['email'], FILTER_VALIDATE_EMAIL)) {
      unset($result['email']);
    }

    return $result;
  }

  /**
   * Resolves an existing identity mapping.
   */
  private function loadUserForSubject(string $provider_id, string $subject_hash): ?UserInterface {
    $uid = $this->database->select('markaspot_sso_identities', 'i')
      ->fields('i', ['uid'])
      ->condition('provider', $provider_id)
      ->condition('subject_hash', $subject_hash)
      ->range(0, 1)
      ->execute()
      ->fetchField();
    if (!$uid) {
      return NULL;
    }

    $user = $this->entityTypeManager->getStorage('user')->load((int) $uid);
    return $user instanceof UserInterface && $user->isActive() ? $user : NULL;
  }

  /**
   * Resolves by email when allowed, otherwise creates an identity-scoped user.
   *
   * @param string $provider_id
   *   Provider machine name.
   * @param string $subject_hash
   *   Hashed external subject.
   * @param array<string, mixed> $provider
   *   Provider configuration.
   * @param array<string, string> $mapped
   *   Mapped attributes.
   * @param string|null $verified_oidc_email
   *   The verified email claim from the OIDC callback, if available.
   *
   * @return array{\Drupal\user\UserInterface, bool}
   *   The resolved user and whether a privileged email link was used.
   */
  private function resolveOrCreateUser(
    string $provider_id,
    string $subject_hash,
    array $provider,
    array $mapped,
    ?string $verified_oidc_email,
  ): array {
    $email = $mapped['email'] ?? NULL;
    $link_by_email = (bool) ($provider['link_by_email'] ?? FALSE);
    if ($link_by_email && $email !== NULL) {
      $existing = $this->loadUserByMail($email);
      if ($existing instanceof UserInterface && $existing->isActive()) {
        return [$existing, $this->assertEmailLinkAllowed($existing, $provider, $email, $verified_oidc_email)];
      }
    }

    if (array_key_exists('create_users', $provider) && empty($provider['create_users'])) {
      throw new \RuntimeException('SSO auto-registration is disabled for this provider.');
    }

    $username = 'sso.' . $provider_id . '.' . substr($subject_hash, 0, 16);
    $mail = $this->usableMail($provider_id, $subject_hash, $email, $link_by_email);
    $existing = $this->loadUserByName($username);
    if ($existing instanceof UserInterface && $existing->isActive()) {
      return [$existing, FALSE];
    }

    $user = User::create([
      'name' => $username,
      'mail' => $mail,
      'status' => 1,
      'roles' => ['authenticated'],
    ]);
    $user->save();

    return [$user, FALSE];
  }

  /**
   * Returns a mail address safe for a newly created SSO user.
   */
  private function usableMail(string $provider_id, string $subject_hash, ?string $email, bool $link_by_email): string {
    if ($email !== NULL) {
      $existing = $this->loadUserByMail($email);
      if (!$existing instanceof UserInterface || $link_by_email) {
        return $email;
      }
    }

    return sprintf('%s.%s@sso.local.invalid', $provider_id, substr($subject_hash, 0, 20));
  }

  /**
   * Checks first-login email linking and identifies privileged links.
   *
   * @param \Drupal\user\UserInterface $user
   *   The active account found by email.
   * @param array<string, mixed> $provider
   *   Provider configuration.
   * @param string $email
   *   The mapped email used to look up the account.
   * @param string|null $verified_oidc_email
   *   The verified email claim from the OIDC callback, if available.
   *
   * @return bool
   *   TRUE when the account qualifies for a privileged email link.
   */
  private function assertEmailLinkAllowed(UserInterface $user, array $provider, string $email, ?string $verified_oidc_email): bool {
    if ((int) $user->id() !== 1) {
      $roles = $user->getRoles();
      $opt_in = ($provider['link_privileged_by_email'] ?? FALSE) === TRUE;
      try {
        // Preserve legacy handling of api_user when the opt-in is disabled.
        if (array_intersect($roles, self::PRIVILEGED_ROLES) === []
          && !($opt_in && in_array('api_user', $roles, TRUE))
          && !$this->hasStaffGroupRole($user)
        ) {
          return FALSE;
        }
        if ($opt_in
          && ($provider['link_by_email'] ?? FALSE) === TRUE
          && ($provider['protocol'] ?? NULL) === 'oidc'
          && ($provider['oidc_idp_hint'] ?? '') === ''
          && $verified_oidc_email !== NULL
          && strcasecmp($email, $verified_oidc_email) === 0
          && array_diff($roles, self::ALLOWED_PRIVILEGED_EMAIL_LINK_ROLES) === []
          && $this->hasExclusiveJurisdictionMembership($user, $provider['jurisdiction_id'] ?? NULL)
        ) {
          return TRUE;
        }
      }
      catch (\Throwable) {
        // Failed group configuration or membership reads refuse linking.
      }
    }

    throw new \RuntimeException(self::PRIVILEGED_LINK_REFUSAL);
  }

  /**
   * Checks current staff group roles for the account being linked.
   */
  private function hasStaffGroupRole(UserInterface $user): bool {
    $jurisdiction_type = $this->groupMembership->jurisdictionGroupType();
    $group_type_ids = [$jurisdiction_type, 'org'];
    $group_types = $this->entityTypeManager->getStorage('group_type')->loadMultiple($group_type_ids);
    if (!isset($group_types[$jurisdiction_type], $group_types['org'])) {
      throw new \RuntimeException(self::PRIVILEGED_LINK_REFUSAL);
    }

    $global_roles = array_diff($user->getRoles(), [RoleInterface::AUTHENTICATED_ID, RoleInterface::ANONYMOUS_ID]);
    if ($global_roles !== [] && $this->entityTypeManager->getStorage('group_role')->loadByProperties([
      'group_type' => $group_type_ids,
      'scope' => PermissionScopeInterface::SYNCHRONIZED_IDS,
      'global_role' => $global_roles,
    ]) !== []) {
      return TRUE;
    }

    $role_ids = [];
    foreach (WorkspaceVisibilityService::ELEVATED_JURISDICTION_ROLE_SUFFIXES as $suffix) {
      $role_ids[] = $jurisdiction_type . '-' . $suffix;
      $role_ids[] = 'jur-' . $suffix;
    }

    // Read stored assignments before the account has an authenticated session.
    $query = $this->entityTypeManager->getStorage('group_relationship')->getQuery()
      ->accessCheck(FALSE)
      ->condition('entity_id', $user->id())
      ->condition('plugin_id', 'group_membership');
    $jurisdiction_staff = $query->andConditionGroup()
      ->condition('group_type', $jurisdiction_type)
      ->condition('group_roles', array_unique($role_ids), 'IN');
    $organisation_staff = $query->andConditionGroup()
      ->condition('group_type', 'org')
      ->condition('group_roles', MembershipRoleNormalizer::EDITORIAL_ORG_ROLE_ID);
    $staff = $query->orConditionGroup()
      ->condition($jurisdiction_staff)
      ->condition($organisation_staff);

    return $query->condition($staff)->range(0, 1)->execute() !== [];
  }

  /**
   * Checks that the provider's jurisdiction is the user's only jurisdiction.
   */
  private function hasExclusiveJurisdictionMembership(UserInterface $user, mixed $jurisdiction_id): bool {
    if ((!is_int($jurisdiction_id) && !is_string($jurisdiction_id)) ||
      ($group_id = filter_var($jurisdiction_id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) === FALSE) {
      return FALSE;
    }

    $memberships = $this->entityTypeManager->getStorage('group_relationship')->getAggregateQuery()
      ->accessCheck(FALSE)
      ->condition('entity_id', $user->id())
      ->condition('plugin_id', 'group_membership')
      ->condition('gid.entity.type', $this->groupMembership->jurisdictionGroupType())
      ->groupBy('gid')
      ->range(0, 2)
      ->execute();

    return array_map('intval', array_column($memberships, 'gid')) === [$group_id];
  }

  /**
   * Checks whether the provider already has any identity for this account.
   */
  private function hasProviderIdentity(string $provider_id, int $uid): bool {
    $query = $this->database->select('markaspot_sso_identities', 'i')
      ->condition('provider', $provider_id)
      ->condition('uid', $uid)
      ->range(0, 1);
    $query->addExpression('1');
    return $query->execute()->fetchField() !== FALSE;
  }

  /**
   * Enforces an optional provider minimum assurance level.
   *
   * @param array<string, mixed> $provider
   *   Provider configuration.
   * @param string|null $assurance_level
   *   Mapped assurance level from the SSO assertion.
   */
  private function assertAssuranceLevel(array $provider, ?string $assurance_level): void {
    $minimum = $provider['minimum_assurance_level'] ?? '';
    $minimum = is_scalar($minimum) ? strtolower(trim((string) $minimum)) : '';
    if ($minimum === '') {
      return;
    }

    $actual = $assurance_level !== NULL ? strtolower(trim($assurance_level)) : '';
    if ($actual === '') {
      throw new \RuntimeException('SSO assertion does not include the required assurance level.');
    }

    $minimum_rank = self::ASSURANCE_RANKS[$minimum] ?? NULL;
    $actual_rank = self::ASSURANCE_RANKS[$actual] ?? NULL;
    if ($minimum_rank !== NULL && $actual_rank !== NULL) {
      if ($actual_rank < $minimum_rank) {
        throw new \RuntimeException('SSO assurance level is too low.');
      }
      return;
    }

    if ($actual !== $minimum) {
      throw new \RuntimeException('SSO assurance level does not match the configured minimum.');
    }
  }

  /**
   * Stores a new identity mapping.
   */
  private function storeIdentity(string $provider_id, string $subject_hash, int $uid, ?string $assurance_level): void {
    $now = time();
    $this->database->merge('markaspot_sso_identities')
      ->keys([
        'provider' => $provider_id,
        'subject_hash' => $subject_hash,
      ])
      ->fields([
        'uid' => $uid,
        'assurance_level' => $assurance_level,
        'created' => $now,
        'changed' => $now,
      ])
      ->execute();
  }

  /**
   * Updates mutable identity metadata.
   */
  private function updateIdentity(string $provider_id, string $subject_hash, ?string $assurance_level): void {
    $this->database->update('markaspot_sso_identities')
      ->fields([
        'assurance_level' => $assurance_level,
        'changed' => time(),
      ])
      ->condition('provider', $provider_id)
      ->condition('subject_hash', $subject_hash)
      ->execute();
  }

  /**
   * Finds the first scalar attribute value by configured names.
   *
   * @param array<int, mixed> $names
   *   Candidate SSO attribute names.
   * @param array<string, array<int, mixed>> $attributes
   *   Attributes keyed by name.
   * @param array<string, array<int, mixed>> $friendly_attributes
   *   Attributes keyed by FriendlyName.
   */
  private function firstAttributeValue(array $names, array $attributes, array $friendly_attributes): ?string {
    foreach ($names as $name) {
      if (!is_scalar($name)) {
        continue;
      }
      $key = (string) $name;
      foreach ([$attributes[$key] ?? NULL, $friendly_attributes[$key] ?? NULL] as $values) {
        if (!is_array($values) || $values === []) {
          continue;
        }
        $value = reset($values);
        if (is_scalar($value) && trim((string) $value) !== '') {
          return trim((string) $value);
        }
      }
    }

    return NULL;
  }

  /**
   * Hashes the external subject without storing raw NameIDs.
   */
  private function subjectHash(string $provider_id, string $name_id): string {
    try {
      $hash_salt = Settings::getHashSalt();
    }
    catch (\RuntimeException $exception) {
      throw new \RuntimeException('SSO identity hashing requires a private Drupal hash salt.', 0, $exception);
    }
    if (!is_string($hash_salt) || trim($hash_salt) === '') {
      throw new \RuntimeException('SSO identity hashing requires a private Drupal hash salt.');
    }

    return hash_hmac(
      'sha256',
      $provider_id . "\n" . $name_id,
      $hash_salt,
    );
  }

  /**
   * Loads a user by email.
   */
  private function loadUserByMail(string $email): ?UserInterface {
    $users = $this->entityTypeManager->getStorage('user')->loadByProperties(['mail' => $email]);
    $user = reset($users);
    return $user instanceof UserInterface ? $user : NULL;
  }

  /**
   * Loads a user by account name.
   */
  private function loadUserByName(string $name): ?UserInterface {
    $users = $this->entityTypeManager->getStorage('user')->loadByProperties(['name' => $name]);
    $user = reset($users);
    return $user instanceof UserInterface ? $user : NULL;
  }

}
