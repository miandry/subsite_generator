<?php

namespace Drupal\subsite_generator;

use Drupal\Core\Config\ConfigFactoryInterface;

/**
 * Loads, saves, and deletes subsite profiles stored in module configuration.
 *
 * Profiles are kept in the `profiles` sequence of
 * `subsite_generator.settings`. This makes them exportable via Config Split /
 * config:export and editable through the admin UI without touching code.
 */
class ProfileRepository {

  private const CONFIG = 'subsite_generator.settings';
  private const ALLOWED_DRIVERS = ['mysql', 'sqlite'];
  private const MACHINE_PATTERN = '/^[a-z][a-z0-9_]*$/';

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
  ) {}

  // ── Read ───────────────────────────────────────────────────────────────────

  /**
   * Returns all profiles, keyed by machine name.
   *
   * @return array<string, array<string, mixed>>
   */
  public function getAll(): array {
    $raw = $this->configFactory->get(self::CONFIG)->get('profiles') ?: [];
    $out = [];
    foreach ($raw as $p) {
      $p    = $this->withDefaults($p);
      $id   = $p['id'];
      $out[$id] = $p;
    }
    return $out;
  }

  /**
   * Returns a single profile or NULL if not found.
   *
   * @return array<string, mixed>|null
   */
  public function get(string $id): ?array {
    foreach ($this->getAll() as $profile) {
      if ($profile['id'] === $id) {
        return $profile;
      }
    }
    return NULL;
  }

  public function exists(string $id): bool {
    return $this->get($id) !== NULL;
  }

  /**
   * Options array suitable for a select element.
   *
   * @return array<string, string>
   */
  public function options(): array {
    $opts = [];
    foreach ($this->getAll() as $id => $p) {
      $opts[$id] = $p['label'] ?: $id;
    }
    return $opts;
  }

  // ── Write ──────────────────────────────────────────────────────────────────

  /**
   * Inserts or replaces a profile.
   *
   * @param array<string, mixed> $data
   *
   * @throws \InvalidArgumentException
   */
  public function save(array $data): void {
    $data = $this->withDefaults($data);
    $id   = $data['id'];

    if (!preg_match(self::MACHINE_PATTERN, $id)) {
      throw new \InvalidArgumentException("Invalid profile machine name: '{$id}'. Use lowercase letters, digits, underscores only, starting with a letter.");
    }
    if (!in_array($data['db_driver'], self::ALLOWED_DRIVERS, TRUE)) {
      throw new \InvalidArgumentException("Invalid db_driver '{$data['db_driver']}'. Must be 'mysql' or 'sqlite'.");
    }

    $config   = $this->configFactory->getEditable(self::CONFIG);
    $profiles = $config->get('profiles') ?: [];

    $found = FALSE;
    foreach ($profiles as $k => $p) {
      if (($p['id'] ?? '') === $id) {
        $profiles[$k] = $data;
        $found        = TRUE;
        break;
      }
    }
    if (!$found) {
      $profiles[] = $data;
    }

    $config->set('profiles', array_values($profiles))->save(TRUE);
  }

  /**
   * Deletes a profile by machine name.
   */
  public function delete(string $id): void {
    $config   = $this->configFactory->getEditable(self::CONFIG);
    $profiles = $config->get('profiles') ?: [];
    $profiles = array_values(array_filter($profiles, static fn($p) => ($p['id'] ?? '') !== $id));
    $config->set('profiles', $profiles)->save(TRUE);
  }

  // ── Subsite registry ───────────────────────────────────────────────────────

  /**
   * Records a successfully provisioned subsite.
   *
   * @param array<string, mixed> $data
   */
  public function registerSubsite(array $data): void {
    $config   = $this->configFactory->getEditable(self::CONFIG);
    $subsites = $config->get('subsites') ?: [];

    $data['created'] ??= \Drupal::time()->getRequestTime();

    // Replace if already registered.
    $found = FALSE;
    foreach ($subsites as $k => $s) {
      if (($s['machine_name'] ?? '') === $data['machine_name']) {
        $subsites[$k] = $data;
        $found        = TRUE;
        break;
      }
    }
    if (!$found) {
      $subsites[] = $data;
    }

    $config->set('subsites', array_values($subsites))->save(TRUE);
  }

  /**
   * Returns all provisioned subsites.
   *
   * @return array<int, array<string, mixed>>
   */
  public function getSubsites(): array {
    return $this->configFactory->get(self::CONFIG)->get('subsites') ?: [];
  }

  // ── Helpers ────────────────────────────────────────────────────────────────

  /**
   * Merges default values into a raw profile array.
   *
   * @param array<string, mixed> $p
   *
   * @return array<string, mixed>
   */
  private function withDefaults(array $p): array {
    return $p + [
      'id'                 => '',
      'label'              => '',
      'description'        => '',
      'db_driver'          => 'mysql',
      'mysql_host'         => '',
      'mysql_user'         => '',
      'mysql_password'     => '',
      'mysql_clone_source' => '',
      'mysql_db_pattern'   => '{site_name}',
      'sqlite_path_pattern'=> 'sites/{site_name}/files/.ht.sqlite',
      'template_path'      => '',
      'modules'            => [],
    ];
  }

}
