<?php

namespace Drupal\subsite_generator;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslationInterface;

/**
 * Orchestrates the full subsite provisioning workflow.
 *
 * Provisioning steps
 * ------------------
 *  1. Resolve profile and connection parameters.
 *  2. Create the target MySQL database (or SQLite file).
 *  3. Copy the site template folder to sites/<machine_name>/.
 *  4. Token-replace settings.php.
 *  5. Register the domain in sites/sites.php.
 *  6. (MySQL) Clone the template database if mysql_clone_source is set.
 *  7. (Optional) Enable extra Drupal modules via Drush.
 *  8. Record the subsite in config registry.
 */
class SubsiteProvisioner {

  use StringTranslationTrait;

  private const MACHINE_PATTERN = '/^[a-z][a-z0-9_]*$/';

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected FileSystemInterface $fileSystem,
    protected LoggerChannelFactoryInterface $loggerFactory,
    TranslationInterface $stringTranslation,
    protected DatabaseCloner $cloner,
    protected ProfileRepository $profiles,
    protected ModuleHandlerInterface $moduleHandler,
  ) {
    $this->stringTranslation = $stringTranslation;
  }

  // ── Main entry point ───────────────────────────────────────────────────────

  /**
   * Provisions a new subsite from a named profile.
   *
   * @param string $machineName
   *   Unique machine name for the subsite (lowercase, letters/digits/underscores).
   * @param string $profileId
   *   Profile machine name as stored in config.
   * @param string $domainUrl
   *   Full URL, e.g. "http://mysite.local:8888". Used for sites.php mapping.
   * @param array<string, mixed> $overrides
   *   Optional per-call overrides:
   *     - mysql_database  : explicit database name (default: resolved from profile pattern)
   *     - mysql_host / mysql_user / mysql_password : connection overrides
   *     - site_label, site_description, site_theme, … : settings.php tokens
   *
   * @return array{success: bool, messages: string[]}
   */
  public function provision(string $machineName, string $profileId, string $domainUrl, array $overrides = []): array {
    $messages = [];

    // ── Validation ──────────────────────────────────────────────────────────
    if (!preg_match(self::MACHINE_PATTERN, $machineName)) {
      return $this->fail('Invalid machine name "@n". Use lowercase letters, digits, and underscores, starting with a letter.', ['@n' => $machineName]);
    }

    $profile = $this->profiles->get($profileId);
    if ($profile === NULL) {
      return $this->fail('Profile "@id" not found.', ['@id' => $profileId]);
    }

    $driver = $profile['db_driver'] === 'sqlite' ? 'sqlite' : 'mysql';
    $conn   = $this->resolveConn($profile, $overrides);

    // ── Step 1 – Create database ────────────────────────────────────────────
    if ($driver === 'mysql') {
      $dbName = $this->resolveDatabaseName($machineName, $profile, $overrides);
      if (!preg_match(self::MACHINE_PATTERN, $dbName)) {
        return $this->fail('Resolved MySQL database name "@db" is not valid.', ['@db' => $dbName]);
      }

      $result   = $this->cloner->createDatabase($dbName, $conn);
      $messages = array_merge($messages, $result['messages']);
      if (!$result['success']) {
        return ['success' => FALSE, 'messages' => $messages];
      }
    }
    else {
      $dbName = '';
      $result = $this->createSqliteDatabase($machineName, $profile);
      $messages = array_merge($messages, $result['messages']);
      if (!$result['success']) {
        return ['success' => FALSE, 'messages' => $messages];
      }
    }

    // ── Step 2 – Copy site template folder ──────────────────────────────────
    $result   = $this->copySiteFolder($machineName, $profile);
    $messages = array_merge($messages, $result['messages']);
    if (!$result['success']) {
      return ['success' => FALSE, 'messages' => $messages];
    }

    // ── Step 3 – Token-replace settings.php ─────────────────────────────────
    $tokens = array_merge(
      [
        'site_label'       => $overrides['site_label']       ?? $machineName,
        'site_description' => $overrides['site_description'] ?? '',
        'site_logo'        => $overrides['site_logo']        ?? '',
        'site_theme'       => $overrides['site_theme']       ?? 'template_1',
        'parent_site'      => $overrides['parent_site']      ?? '',
        'site_id'          => $overrides['site_id']          ?? '0',
        'uid'              => $overrides['uid']              ?? '0',
        'email'            => $overrides['email']            ?? '',
        'username'         => $overrides['username']         ?? '',
      ],
      $overrides
    );
    $result   = $this->writeSiteSettings($machineName, $tokens, $driver, $profile, $dbName, $conn);
    $messages = array_merge($messages, $result['messages']);
    if (!$result['success']) {
      return ['success' => FALSE, 'messages' => $messages];
    }

    // ── Step 4 – Register in sites.php ──────────────────────────────────────
    $result   = $this->registerInSitesPhp($domainUrl, $machineName);
    $messages = array_merge($messages, $result['messages']);
    if (!$result['success']) {
      return ['success' => FALSE, 'messages' => $messages];
    }

    // ── Step 5 – Clone template database (MySQL only) ───────────────────────
    if ($driver === 'mysql') {
      $cloneSource = trim((string) ($overrides['mysql_clone_source'] ?? $profile['mysql_clone_source'] ?? ''));
      if ($cloneSource !== '') {
        if ($cloneSource === $dbName) {
          return ['success' => FALSE, 'messages' => array_merge($messages, [
            (string) $this->t('Template database cannot be the same as the new subsite database (@db).', ['@db' => $dbName]),
          ])];
        }
        // File path (starts with "/") → import SQL dump; otherwise live clone.
        if (str_starts_with($cloneSource, '/')) {
          $this->loggerFactory->get('subsite_generator')->notice(
            'Provisioner: importing SQL file "@f" into database "@db".',
            ['@f' => $cloneSource, '@db' => $dbName]
          );
          $result = $this->cloner->importSqlFile($cloneSource, $dbName, $conn);
        }
        else {
          $result = $this->cloner->cloneDatabase($cloneSource, $dbName, $conn);
        }
        $messages = array_merge($messages, $result['messages']);
        if (!$result['success']) {
          return ['success' => FALSE, 'messages' => $messages];
        }
      }
    }

    // ── Step 6 – Enable extra modules via Drush ──────────────────────────────
    $modules = $profile['modules'] ?? [];
    if ($modules !== []) {
      $result   = $this->enableModules($modules, $domainUrl);
      $messages = array_merge($messages, $result['messages']);
      if (!$result['success']) {
        return ['success' => FALSE, 'messages' => $messages];
      }
    }

    // ── Step 7 – Register subsite ────────────────────────────────────────────
    $this->profiles->registerSubsite([
      'machine_name' => $machineName,
      'profile_id'   => $profileId,
      'domain'       => $domainUrl,
      'database'     => $dbName,
    ]);

    $messages[] = (string) $this->t('Subsite @name provisioned successfully.', ['@name' => $machineName]);
    $this->loggerFactory->get('subsite_generator')->notice('Provisioned subsite @n.', ['@n' => $machineName]);
    return ['success' => TRUE, 'messages' => $messages];
  }

  // ── Individual steps ───────────────────────────────────────────────────────

  private function createSqliteDatabase(string $machineName, array $profile): array {
    if (!extension_loaded('pdo_sqlite')) {
      return $this->fail('PHP extension pdo_sqlite is required for SQLite databases.');
    }
    $path = $this->sqliteAbsPath($machineName, $profile);
    $dir  = dirname($path);
    if (!is_dir($dir) && $this->fileSystem->mkdir($dir, 0775, TRUE) === FALSE) {
      return $this->fail('Could not create directory: @d', ['@d' => $dir]);
    }
    if (file_exists($path) && filesize($path) > 0) {
      return $this->fail('SQLite file already exists: @p', ['@p' => $path]);
    }
    try {
      $pdo = new \PDO('sqlite:' . $path);
      $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
      $pdo = NULL;
    }
    catch (\Exception $e) {
      return $this->fail('Could not create SQLite file: @e', ['@e' => $e->getMessage()]);
    }
    return ['success' => TRUE, 'messages' => [(string) $this->t('Created SQLite database for @s.', ['@s' => $machineName])]];
  }

  private function copySiteFolder(string $machineName, array $profile): array {
    $root = $this->drupalRoot();
    $src  = $this->templatePath($profile);
    $dst  = $root . '/sites/' . $machineName;

    if (!is_dir($src)) {
      return $this->fail('Template directory not found: @p', ['@p' => $src]);
    }
    if (!$this->recurseCopy($src, $dst)) {
      return $this->fail('Failed to copy template to @p.', ['@p' => $dst]);
    }
    return ['success' => TRUE, 'messages' => [(string) $this->t('Copied template to sites/@s.', ['@s' => $machineName])]];
  }

  private function writeSiteSettings(string $machineName, array $tokens, string $driver, array $profile, string $dbName, array $conn): array {
    // Always source settings.php from the canonical template, regardless of
    // which site-backup folder was used as the file template.
    $sourcePath = $this->drupalRoot() . '/' . $this->moduleHandler->getModule('subsite_generator')->getPath() . '/data/site/settings.php';
    $destPath   = $this->drupalRoot() . '/sites/' . $machineName . '/settings.php';

    if (!is_readable($sourcePath)) {
      return $this->fail('Canonical settings.php not found at @p', ['@p' => $sourcePath]);
    }
    $content = file_get_contents($sourcePath);
    if ($content === FALSE) {
      return $this->fail('Could not read canonical settings.php.');
    }
    // Destination file must already exist (created by copySiteFolder).
    if (!file_exists($destPath)) {
      return $this->fail('Destination settings.php missing at @p — copySiteFolder may have failed.', ['@p' => $destPath]);
    }

    $cfg     = $this->configFactory->get('subsite_generator.settings');
    $mysqlDb = $dbName ?: $machineName;
    $user    = $conn['user'] ?: (string) $cfg->get('mysql_user');
    $pass    = $conn['password'] ?: (string) $cfg->get('mysql_password');
    $host    = $conn['host'] ?: (string) $cfg->get('mysql_host');

    $replacements = [
      '{{site_name}}'       => $machineName,
      '{{default_config}}'  => $machineName,
      '{{site_label}}'      => (string) ($tokens['site_label'] ?? $machineName),
      '{{site_description}}'=> (string) ($tokens['site_description'] ?? ''),
      '{{site_logo}}'       => (string) ($tokens['site_logo'] ?? ''),
      '{{site_theme}}'      => (string) ($tokens['site_theme'] ?? 'template_1'),
      '{{parent_site}}'     => (string) ($tokens['parent_site'] ?? ''),
      '{{site_id}}'         => (string) ($tokens['site_id'] ?? '0'),
      '{{uid}}'             => (string) ($tokens['uid'] ?? '0'),
      '{{email}}'           => (string) ($tokens['email'] ?? ''),
      '{{username}}'        => (string) ($tokens['username'] ?? ''),
      '{{user_database}}'   => $user,
      '{{pass_database}}'   => $pass,
      '{{name_database}}'   => $mysqlDb,
    ];
    foreach ($replacements as $needle => $value) {
      $content = str_replace($needle, $value, $content);
    }

    if ($driver === 'sqlite') {
      $rel    = $this->sqliteRelPath($machineName, $profile);
      $relEsc = str_replace(['\\', "'"], ['\\\\', "\\'"], $rel);
      $block  = "\$databases['default']['default'] = [\n  'database' => '{$relEsc}',\n  'prefix' => '',\n  'namespace' => 'Drupal\\\\Core\\\\Database\\\\Driver\\\\sqlite',\n  'driver' => 'sqlite',\n];";
      $content = $this->replaceDatabasesBlock($content, $block);
    }
    elseif ($driver === 'mysql') {
      $block = "\$databases['default']['default'] = [\n"
        . "  'database' => " . var_export($mysqlDb, TRUE) . ",\n"
        . "  'username' => " . var_export($user, TRUE) . ",\n"
        . "  'password' => " . var_export($pass, TRUE) . ",\n"
        . "  'host'     => " . var_export($host, TRUE) . ",\n"
        . "  'port'     => '" . ($conn['port'] ?: (string) $cfg->get('mysql_port') ?: '3306') . "',\n"
        . "  'driver'   => 'mysql',\n"
        . "  'prefix'   => '',\n"
        . "];";
      $content = $this->replaceDatabasesBlock($content, $block);
    }

    if (file_put_contents($destPath, $content) === FALSE) {
      return $this->fail('Failed to write settings.php.');
    }
    return ['success' => TRUE, 'messages' => [(string) $this->t('Updated sites/@s/settings.php.', ['@s' => $machineName])]];
  }

  private function registerInSitesPhp(string $domainUrl, string $machineName): array {
    $key = $this->sitesPhpKey($domainUrl);
    if ($key === NULL) {
      return $this->fail('Could not parse domain URL "@u".', ['@u' => $domainUrl]);
    }
    $file = $this->drupalRoot() . '/sites/sites.php';
    if (!file_exists($file)) {
      file_put_contents($file, "<?php\n");
    }
    $content = file_get_contents($file);
    if ($content === FALSE) {
      return $this->fail('Could not read sites.php.');
    }
    $line = "\n\$sites['" . $key . "'] = '" . $machineName . "';";
    if (strpos($content, $line) !== FALSE) {
      return ['success' => TRUE, 'messages' => [(string) $this->t('Domain @h already mapped in sites.php.', ['@h' => $key])]];
    }
    if (file_put_contents($file, $content . $line) === FALSE) {
      return $this->fail('Could not write sites.php.');
    }
    return ['success' => TRUE, 'messages' => [(string) $this->t('Registered @h → @s in sites.php.', ['@h' => $key, '@s' => $machineName])]];
  }

  private function enableModules(array $moduleNames, string $domainUrl): array {
    $drush = $this->drupalRoot() . '/vendor/bin/drush';
    if (!is_file($drush)) {
      return $this->fail('Drush not found at @p; cannot enable modules.', ['@p' => $drush]);
    }
    $uri   = $this->normalizeUrl($domainUrl);
    $parts = [escapeshellarg($drush), 'pm:enable'];
    foreach ($moduleNames as $name) {
      $parts[] = escapeshellarg($name);
    }
    $parts[]  = '-y';
    $parts[]  = escapeshellarg('--uri=' . $uri);
    $output   = [];
    $exitCode = 0;
    exec(implode(' ', $parts) . ' 2>&1', $output, $exitCode);

    if ($exitCode !== 0) {
      return $this->fail('Drush pm:enable failed (exit @c): @d', [
        '@c' => (string) $exitCode,
        '@d' => implode("\n", $output) ?: '(no output)',
      ]);
    }
    return ['success' => TRUE, 'messages' => [(string) $this->t('Enabled modules: @m.', ['@m' => implode(', ', $moduleNames)])]];
  }

  // ── Path / connection helpers ──────────────────────────────────────────────

  public function drupalRoot(): string {
    $r = trim((string) $this->configFactory->get('subsite_generator.settings')->get('drupal_root'));
    return $r !== '' ? $r : DRUPAL_ROOT;
  }

  public function templatePath(array $profile): string {
    $rel = trim((string) ($profile['template_path'] ?? ''));
    if ($rel === '') {
      $rel = trim((string) $this->configFactory->get('subsite_generator.settings')->get('default_template_path'));
    }
    if ($rel === '') {
      $rel = $this->moduleHandler->getModule('subsite_generator')->getPath() . '/data/site';
    }
    return $this->drupalRoot() . '/' . ltrim($rel, '/');
  }

  public function resolveDatabaseName(string $machineName, array $profile, array $overrides = []): string {
    $explicit = trim((string) ($overrides['mysql_database'] ?? ''));
    if ($explicit !== '') {
      return str_replace('{site_name}', $machineName, $explicit);
    }
    $pattern = trim((string) ($profile['mysql_db_pattern'] ?? ''));
    if ($pattern === '') {
      return $machineName;
    }
    return str_replace('{site_name}', $machineName, $pattern);
  }

  private function resolveConn(array $profile, array $overrides): array {
    $cfg = $this->configFactory->get('subsite_generator.settings');
    return [
      'host'     => trim((string) ($overrides['mysql_host']     ?? $profile['mysql_host']     ?? '')) ?: (string) $cfg->get('mysql_host'),
      'port'     => trim((string) ($overrides['mysql_port']     ?? ''))                               ?: (string) $cfg->get('mysql_port') ?: '3306',
      'user'     => trim((string) ($overrides['mysql_user']     ?? $profile['mysql_user']     ?? '')) ?: (string) $cfg->get('mysql_user'),
      'password' =>       (string) ($overrides['mysql_password'] ?? $profile['mysql_password'] ?? '')  ?: (string) $cfg->get('mysql_password'),
    ];
  }

  private function sqliteRelPath(string $machineName, array $profile): string {
    $pattern = trim((string) ($profile['sqlite_path_pattern'] ?? ''));
    if ($pattern === '') {
      $pattern = 'sites/{site_name}/files/.ht.sqlite';
    }
    return str_replace('{site_name}', $machineName, $pattern);
  }

  private function sqliteAbsPath(string $machineName, array $profile): string {
    return $this->drupalRoot() . '/' . ltrim($this->sqliteRelPath($machineName, $profile), '/');
  }

  private function sitesPhpKey(string $url): ?string {
    if (!preg_match('#^[a-z][a-z0-9+\-.]*:#i', $url)) {
      $url = 'http://' . $url;
    }
    $parts = parse_url($url);
    if (empty($parts['host'])) {
      return NULL;
    }
    $key = $parts['host'];
    if (!empty($parts['port'])) {
      $key = $parts['port'] . '.' . $key;
    }
    return $key;
  }

  private function normalizeUrl(string $url): string {
    if ($url !== '' && !preg_match('#^[a-z][a-z0-9+\-.]*:#i', $url)) {
      $url = 'http://' . $url;
    }
    return $url;
  }

  private function replaceDatabasesBlock(string $content, string $replacement): string {
    foreach ([
      '/\$databases\[\s*[\'"]default[\'"]\s*\]\s*\[\s*[\'"]default[\'"]\s*\]\s*=\s*array\s*\([\s\S]*?\)\s*;/',
      '/\$databases\[\s*[\'"]default[\'"]\s*\]\s*\[\s*[\'"]default[\'"]\s*\]\s*=\s*\[[\s\S]*?\]\s*;/',
    ] as $pattern) {
      $out = preg_replace($pattern, $replacement, $content, 1);
      if ($out !== NULL && $out !== $content) {
        return $out;
      }
    }
    $this->loggerFactory->get('subsite_generator')->warning('Could not replace $databases block in settings.php; check template format.');
    return $content;
  }

  private function recurseCopy(string $src, string $dst): bool {
    if (!is_dir($dst) && $this->fileSystem->mkdir($dst, 0775, TRUE) === FALSE) {
      return FALSE;
    }
    $dir = opendir($src);
    if ($dir === FALSE) {
      return FALSE;
    }
    while (($file = readdir($dir)) !== FALSE) {
      if ($file === '.' || $file === '..') {
        continue;
      }
      $from = $src . '/' . $file;
      $to   = $dst . '/' . $file;
      if (is_dir($from)) {
        if ($this->fileSystem->mkdir($to, 0775, TRUE) === FALSE && !is_dir($to)) {
          closedir($dir);
          return FALSE;
        }
        if (!$this->recurseCopy($from, $to)) {
          closedir($dir);
          return FALSE;
        }
      }
      elseif (!copy($from, $to)) {
        closedir($dir);
        return FALSE;
      }
    }
    closedir($dir);
    return TRUE;
  }

  /** @return array{success: false, messages: string[]} */
  private function fail(string $msg, array $args = []): array {
    $text = (string) $this->t($msg, $args);
    $this->loggerFactory->get('subsite_generator')->error($text);
    return ['success' => FALSE, 'messages' => [$text]];
  }

}
