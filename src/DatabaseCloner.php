<?php

namespace Drupal\subsite_generator;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslationInterface;

/**
 * Clones a MySQL database using pure PHP MySQLi — no CLI tools required.
 *
 * This replaces the traditional mysqldump | mysql pipe approach and therefore
 * works in any PHP environment regardless of whether the mysql / mysqldump
 * executables are on the web-server PATH (MAMP, Docker, shared hosting, …).
 *
 * Process
 * -------
 *  1. Open two MySQLi connections: one to source, one to target.
 *  2. Disable foreign-key checks on the target connection.
 *  3. For every table in the source:
 *     a. Fetch CREATE TABLE DDL via SHOW CREATE TABLE.
 *     b. Execute it on the target.
 *     c. Stream rows in configurable batches and INSERT them.
 *  4. Clone views, stored procedures, and functions.
 *  5. Re-enable foreign-key checks.
 *
 * The method also supports creating the target database if it does not exist.
 */
class DatabaseCloner {

  use StringTranslationTrait;

  private const BATCH_SIZE = 500;

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected LoggerChannelFactoryInterface $loggerFactory,
    TranslationInterface $stringTranslation,
  ) {
    $this->stringTranslation = $stringTranslation;
  }

  // ── Public API ─────────────────────────────────────────────────────────────

  /**
   * Creates an empty MySQL database.
   *
   * @return array{success: bool, messages: string[]}
   */
  public function createDatabase(string $database, array $conn): array {
    [$host, $port, $user, $pass] = $this->resolveConnection($conn);

    mysqli_report(MYSQLI_REPORT_OFF);
    $mysqli = @new \mysqli($host, $user, $pass, '', (int) $port);
    if ($mysqli->connect_error) {
      return $this->fail('MySQL connection failed: @e', ['@e' => $mysqli->connect_error]);
    }

    $db = $mysqli->real_escape_string($database);
    $res = $mysqli->query("SELECT SCHEMA_NAME FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = '$db'");
    if ($res && $res->num_rows > 0) {
      $mysqli->close();
      return $this->fail("Database '@db' already exists.", ['@db' => $database], existed: TRUE);
    }

    $safe = '`' . str_replace('`', '', $database) . '`';
    if (!$mysqli->query("CREATE DATABASE {$safe} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci")) {
      $err = $mysqli->error;
      $mysqli->close();
      return $this->fail('Could not create database: @e', ['@e' => $err]);
    }

    $mysqli->close();
    $this->log('Created database @db.', ['@db' => $database]);
    return $this->ok("Database '@db' created.", ['@db' => $database]);
  }

  /**
   * Checks whether a database exists.
   */
  public function databaseExists(string $database, array $conn): bool {
    [$host, $port, $user, $pass] = $this->resolveConnection($conn);
    mysqli_report(MYSQLI_REPORT_OFF);
    $mysqli = @new \mysqli($host, $user, $pass, '', (int) $port);
    if ($mysqli->connect_error) {
      return FALSE;
    }
    $db  = $mysqli->real_escape_string($database);
    $res = $mysqli->query("SELECT SCHEMA_NAME FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = '$db'");
    $exists = ($res && $res->num_rows > 0);
    $mysqli->close();
    return $exists;
  }

  /**
   * Drops a database.
   *
   * @return array{success: bool, messages: string[]}
   */
  public function dropDatabase(string $database, array $conn): array {
    [$host, $port, $user, $pass] = $this->resolveConnection($conn);
    mysqli_report(MYSQLI_REPORT_OFF);
    $mysqli = @new \mysqli($host, $user, $pass, '', (int) $port);
    if ($mysqli->connect_error) {
      return $this->fail('MySQL connection failed: @e', ['@e' => $mysqli->connect_error]);
    }
    $safe = '`' . str_replace('`', '', $database) . '`';
    if (!$mysqli->query("DROP DATABASE IF EXISTS {$safe}")) {
      $err = $mysqli->error;
      $mysqli->close();
      return $this->fail('Could not drop database: @e', ['@e' => $err]);
    }
    $mysqli->close();
    $this->log('Dropped database @db.', ['@db' => $database]);
    return $this->ok("Database '@db' dropped.", ['@db' => $database]);
  }

  /**
   * Clones $sourceDatabase into $targetDatabase (which must already exist).
   *
   * Internally opens two separate MySQLi connections so source and target
   * can be on different servers if needed.
   *
   * @return array{success: bool, messages: string[]}
   */
  public function cloneDatabase(string $source, string $target, array $conn, array $targetConn = []): array {
    if ($source === $target) {
      return $this->fail('Source and target database must be different.');
    }

    [$srcHost, $srcPort, $srcUser, $srcPass] = $this->resolveConnection($conn);
    [$tgtHost, $tgtPort, $tgtUser, $tgtPass] = $this->resolveConnection($targetConn ?: $conn);

    mysqli_report(MYSQLI_REPORT_OFF);

    $src = @new \mysqli($srcHost, $srcUser, $srcPass, $source, (int) $srcPort);
    if ($src->connect_error) {
      return $this->fail('Cannot connect to source database: @e', ['@e' => $src->connect_error]);
    }
    $src->set_charset('utf8mb4');

    $tgt = @new \mysqli($tgtHost, $tgtUser, $tgtPass, $target, (int) $tgtPort);
    if ($tgt->connect_error) {
      $src->close();
      return $this->fail('Cannot connect to target database: @e', ['@e' => $tgt->connect_error]);
    }
    $tgt->set_charset('utf8mb4');

    $messages = [];

    // Disable checks so tables with FK constraints can be created in any order.
    $tgt->query('SET FOREIGN_KEY_CHECKS = 0');
    $tgt->query('SET UNIQUE_CHECKS = 0');
    $tgt->query("SET SESSION sql_mode = ''");

    try {
      $tableMessages = $this->cloneTables($src, $tgt, $source, $target);
      $messages      = array_merge($messages, $tableMessages);

      $viewMessages  = $this->cloneViews($src, $tgt, $source, $target);
      $messages      = array_merge($messages, $viewMessages);

      $this->cloneRoutines($src, $tgt, 'PROCEDURE');
      $this->cloneRoutines($src, $tgt, 'FUNCTION');
    }
    catch (\Throwable $e) {
      $tgt->query('SET FOREIGN_KEY_CHECKS = 1');
      $tgt->close();
      $src->close();
      return $this->fail('Clone failed: @e', ['@e' => $e->getMessage()]);
    }

    $tgt->query('SET FOREIGN_KEY_CHECKS = 1');
    $tgt->query('SET UNIQUE_CHECKS = 1');

    $tgt->close();
    $src->close();

    $this->log('Cloned @src → @tgt.', ['@src' => $source, '@tgt' => $target]);
    $messages[] = (string) $this->t('Cloned @src into @tgt.', ['@src' => $source, '@tgt' => $target]);
    return ['success' => TRUE, 'messages' => $messages];
  }

  // ── Database listing ───────────────────────────────────────────────────────

  /**
   * Returns a list of database names available on the configured MySQL server.
   *
   * System databases (information_schema, performance_schema, mysql, sys) are
   * excluded by default.
   *
   * @return string[]
   */
  public function listDatabases(array $conn = [], bool $includeSystem = FALSE): array {
    [$host, $port, $user, $pass] = $this->resolveConnection($conn);
    mysqli_report(MYSQLI_REPORT_OFF);
    $mysqli = @new \mysqli($host, $user, $pass, '', (int) $port);
    if ($mysqli->connect_error) {
      return [];
    }
    $res = $mysqli->query('SHOW DATABASES');
    if (!$res) {
      $mysqli->close();
      return [];
    }
    $system = ['information_schema', 'performance_schema', 'mysql', 'sys'];
    $dbs    = [];
    while ($row = $res->fetch_row()) {
      $db = $row[0];
      if (!$includeSystem && in_array($db, $system, TRUE)) {
        continue;
      }
      $dbs[] = $db;
    }
    $mysqli->close();
    return $dbs;
  }

  // ── SQL dump (export) ──────────────────────────────────────────────────────

  /**
   * Dumps a MySQL database to a .mysql file (pure PHP, no mysqldump CLI).
   *
   * @param string $database   Source database name.
   * @param string $outputFile Absolute path to the output file.
   * @param array  $conn       Connection overrides.
   *
   * @return array{success: bool, messages: string[]}
   */
  public function dumpDatabase(string $database, string $outputFile, array $conn = []): array {
    [$host, $port, $user, $pass] = $this->resolveConnection($conn);

    mysqli_report(MYSQLI_REPORT_OFF);
    $mysqli = @new \mysqli($host, $user, $pass, $database, (int) $port);
    if ($mysqli->connect_error) {
      return $this->fail('Cannot connect to database "@db": @e', ['@db' => $database, '@e' => $mysqli->connect_error]);
    }
    $mysqli->set_charset('utf8mb4');

    $dir = dirname($outputFile);
    if (!is_dir($dir) && !mkdir($dir, 0775, TRUE) && !is_dir($dir)) {
      $mysqli->close();
      return $this->fail('Cannot create directory: @d', ['@d' => $dir]);
    }

    $handle = fopen($outputFile, 'w');
    if ($handle === FALSE) {
      $mysqli->close();
      return $this->fail('Cannot write to file: @f', ['@f' => $outputFile]);
    }

    $now = date('Y-m-d H:i:s');
    fwrite($handle, "-- Subsite Generator dump of `{$database}`\n");
    fwrite($handle, "-- Generated: {$now}\n");
    fwrite($handle, "-- Host: {$host}:{$port}\n\n");
    fwrite($handle, "SET NAMES utf8mb4;\n");
    fwrite($handle, "SET FOREIGN_KEY_CHECKS = 0;\n\n");

    // ── Tables ────────────────────────────────────────────────────────────────
    $tablesRes = $mysqli->query("SHOW FULL TABLES IN `{$database}` WHERE TABLE_TYPE = 'BASE TABLE'");
    if ($tablesRes) {
      while ($row = $tablesRes->fetch_row()) {
        $table = $row[0];
        $safe  = '`' . str_replace('`', '', $table) . '`';

        // Structure.
        $ddlRes = $mysqli->query("SHOW CREATE TABLE {$safe}");
        if (!$ddlRes) {
          continue;
        }
        $ddlRow = $ddlRes->fetch_row();
        fwrite($handle, "DROP TABLE IF EXISTS {$safe};\n");
        fwrite($handle, $ddlRow[1] . ";\n\n");

        // Data.
        $offset = 0;
        do {
          $dataRes = $mysqli->query("SELECT * FROM {$safe} LIMIT " . self::BATCH_SIZE . " OFFSET {$offset}");
          if (!$dataRes || $dataRes->num_rows === 0) {
            break;
          }
          $fields = array_map(static fn($f) => '`' . $f->name . '`', $dataRes->fetch_fields());
          $cols   = implode(', ', $fields);
          $rows   = [];
          while ($dataRow = $dataRes->fetch_row()) {
            $values = array_map(
              static fn($v) => $v === NULL ? 'NULL' : "'" . $mysqli->real_escape_string((string) $v) . "'",
              $dataRow
            );
            $rows[] = '(' . implode(', ', $values) . ')';
          }
          if ($rows !== []) {
            fwrite($handle, "INSERT INTO {$safe} ({$cols}) VALUES\n" . implode(",\n", $rows) . ";\n");
          }
          $offset += self::BATCH_SIZE;
        } while (($dataRes->num_rows ?? 0) === self::BATCH_SIZE);

        fwrite($handle, "\n");
      }
    }

    // ── Views ─────────────────────────────────────────────────────────────────
    $viewsRes = $mysqli->query("SHOW FULL TABLES IN `{$database}` WHERE TABLE_TYPE = 'VIEW'");
    if ($viewsRes) {
      while ($row = $viewsRes->fetch_row()) {
        $view   = $row[0];
        $safe   = '`' . str_replace('`', '', $view) . '`';
        $ddlRes = $mysqli->query("SHOW CREATE VIEW {$safe}");
        if (!$ddlRes) {
          continue;
        }
        $ddlRow = $ddlRes->fetch_assoc();
        $ddl    = $ddlRow['Create View'] ?? '';
        if ($ddl !== '') {
          fwrite($handle, "DROP VIEW IF EXISTS {$safe};\n");
          fwrite($handle, $ddl . ";\n\n");
        }
      }
    }

    fwrite($handle, "SET FOREIGN_KEY_CHECKS = 1;\n");
    fclose($handle);
    $mysqli->close();

    $this->log('Dumped @db to @f.', ['@db' => $database, '@f' => $outputFile]);
    return $this->ok('Database @db dumped to @f.', ['@db' => $database, '@f' => basename($outputFile)]);
  }

  // ── SQL file import ────────────────────────────────────────────────────────

  /**
   * Imports a plain SQL dump file into an existing target database.
   *
   * The $filePath must be an absolute path or a root-relative path (starting
   * with "/") resolved against DRUPAL_ROOT.
   *
   * @return array{success: bool, messages: string[]}
   */
  public function importSqlFile(string $filePath, string $target, array $conn): array {
    // Resolve path: root-relative (starts with "/") → prepend DRUPAL_ROOT.
    $root    = defined('DRUPAL_ROOT') ? rtrim(DRUPAL_ROOT, '/') : '';
    $absPath = str_starts_with($filePath, $root . '/')
      ? $filePath
      : $root . '/' . ltrim($filePath, '/');

    $this->log('importSqlFile: resolved "@f" → "@abs" (target: @db)', [
      '@f'   => $filePath,
      '@abs' => $absPath,
      '@db'  => $target,
    ]);

    if (!is_file($absPath)) {
      return $this->fail('SQL file not found: @p', ['@p' => $absPath]);
    }
    if (!is_readable($absPath)) {
      return $this->fail('SQL file not readable (check permissions): @p', ['@p' => $absPath]);
    }

    // Read entire file and strip lines that would corrupt the import.
    $raw = file_get_contents($absPath);
    if ($raw === FALSE || trim($raw) === '') {
      return $this->fail('SQL file is empty or could not be read: @p', ['@p' => $absPath]);
    }

    // Filter line by line: remove blank lines, single-line comments, and
    // USE statements that would switch the active database context.
    $lines    = explode("\n", $raw);
    $filtered = [];
    foreach ($lines as $line) {
      $t = ltrim($line);
      if ($t === '' || str_starts_with($t, '--') || str_starts_with($t, '#')) {
        continue;
      }
      if (preg_match('/^\s*USE\s+/i', $t)) {
        continue;
      }
      $filtered[] = $line;
    }
    $sql = implode("\n", $filtered);

    if (trim($sql) === '') {
      return $this->fail('SQL file "@p" contains no executable statements after filtering.', ['@p' => basename($absPath)]);
    }

    [$host, $port, $user, $pass] = $this->resolveConnection($conn);

    mysqli_report(MYSQLI_REPORT_OFF);
    $mysqli = @new \mysqli($host, $user, $pass, $target, (int) $port);
    if ($mysqli->connect_error) {
      return $this->fail('Cannot connect to target database "@db": @e', [
        '@db' => $target,
        '@e'  => $mysqli->connect_error,
      ]);
    }
    $mysqli->set_charset('utf8mb4');

    // Prepend session setup so the import runs in a clean, permissive state.
    $preamble = "SET NAMES utf8mb4;\n"
      . "SET FOREIGN_KEY_CHECKS = 0;\n"
      . "SET UNIQUE_CHECKS = 0;\n"
      . "SET SESSION sql_mode = '';\n";

    $errors = [];

    // Use multi_query so MySQL parses and executes all statements natively —
    // far more reliable than a PHP-side statement splitter.
    if (!$mysqli->multi_query($preamble . $sql)) {
      $mysqli->close();
      return $this->fail('Import of "@f" failed to start: @e', [
        '@f' => basename($absPath),
        '@e' => $mysqli->error,
      ]);
    }

    // Drain all result sets; collect any per-statement errors.
    do {
      if ($res = $mysqli->store_result()) {
        $res->free();
      }
      if ($mysqli->errno) {
        $errors[] = 'Error ' . $mysqli->errno . ': ' . $mysqli->error;
      }
    } while ($mysqli->more_results() && $mysqli->next_result());

    $mysqli->query('SET FOREIGN_KEY_CHECKS = 1');
    $mysqli->query('SET UNIQUE_CHECKS = 1');
    $mysqli->close();

    if ($errors) {
      return $this->fail(
        'Import of "@f" finished with @n error(s): @e',
        [
          '@f' => basename($absPath),
          '@n' => count($errors),
          '@e' => implode(' | ', array_slice($errors, 0, 5)),
        ]
      );
    }

    $this->log('Imported @f into @db.', ['@f' => $filePath, '@db' => $target]);
    return $this->ok('Database "@db" populated from @f.', [
      '@db' => $target,
      '@f'  => basename($absPath),
    ]);
  }

  // ── Internal clone helpers ─────────────────────────────────────────────────

  /**
   * @return string[]
   */
  private function cloneTables(\mysqli $src, \mysqli $tgt, string $srcDb, string $tgtDb): array {
    $messages = [];

    // Fetch tables only (not views — handled separately).
    $res = $src->query("SHOW FULL TABLES IN `{$srcDb}` WHERE TABLE_TYPE = 'BASE TABLE'");
    if (!$res) {
      return [];
    }

    while ($row = $res->fetch_row()) {
      $table = $row[0];
      $safe  = '`' . str_replace('`', '', $table) . '`';

      // Recreate structure.
      $ddlRes = $src->query("SHOW CREATE TABLE {$safe}");
      if (!$ddlRes) {
        continue;
      }
      $ddlRow = $ddlRes->fetch_row();
      $ddl    = $ddlRow[1];

      $tgt->query("DROP TABLE IF EXISTS {$safe}");
      if (!$tgt->query($ddl)) {
        throw new \RuntimeException("Failed to CREATE TABLE {$table}: " . $tgt->error);
      }

      // Stream rows in batches.
      $count  = 0;
      $offset = 0;
      do {
        $dataRes = $src->query("SELECT * FROM {$safe} LIMIT " . self::BATCH_SIZE . " OFFSET {$offset}");
        if (!$dataRes || $dataRes->num_rows === 0) {
          break;
        }
        $rows = [];
        while ($dataRow = $dataRes->fetch_assoc()) {
          $values = array_map(
            static fn($v) => $v === NULL ? 'NULL' : "'" . $tgt->real_escape_string((string) $v) . "'",
            $dataRow
          );
          $rows[] = '(' . implode(',', $values) . ')';
        }
        if ($rows !== []) {
          $cols = '`' . implode('`, `', array_keys($dataRes->fetch_assoc() ?? array_keys($dataRow))) . '`';
          // Re-fetch column names from the result set metadata.
          $fields = $dataRes->fetch_fields();
          if ($fields) {
            $cols = implode(', ', array_map(static fn($f) => '`' . $f->name . '`', $fields));
          }
          $sql = "INSERT INTO {$safe} ({$cols}) VALUES " . implode(',', $rows);
          if (!$tgt->query($sql)) {
            throw new \RuntimeException("Failed to INSERT into {$table}: " . $tgt->error);
          }
        }
        $count  += count($rows);
        $offset += self::BATCH_SIZE;
      } while ($dataRes->num_rows === self::BATCH_SIZE);

      $messages[] = (string) $this->t('Cloned table @t (@n rows).', ['@t' => $table, '@n' => $count]);
    }

    return $messages;
  }

  /**
   * @return string[]
   */
  private function cloneViews(\mysqli $src, \mysqli $tgt, string $srcDb, string $tgtDb): array {
    $messages = [];

    $res = $src->query("SHOW FULL TABLES IN `{$srcDb}` WHERE TABLE_TYPE = 'VIEW'");
    if (!$res) {
      return [];
    }

    while ($row = $res->fetch_row()) {
      $view = $row[0];
      $safe = '`' . str_replace('`', '', $view) . '`';

      $ddlRes = $src->query("SHOW CREATE VIEW {$safe}");
      if (!$ddlRes) {
        continue;
      }
      $ddlRow = $ddlRes->fetch_assoc();
      $ddl    = $ddlRow['Create View'] ?? '';
      if ($ddl === '') {
        continue;
      }

      $tgt->query("DROP VIEW IF EXISTS {$safe}");
      if (!$tgt->query($ddl)) {
        $this->loggerFactory->get('subsite_generator')->warning('Could not clone view @v: @e', ['@v' => $view, '@e' => $tgt->error]);
        continue;
      }
      $messages[] = (string) $this->t('Cloned view @v.', ['@v' => $view]);
    }

    return $messages;
  }

  private function cloneRoutines(\mysqli $src, \mysqli $tgt, string $type): void {
    $res = $src->query("SHOW {$type} STATUS WHERE Db = DATABASE()");
    if (!$res) {
      return;
    }
    while ($row = $res->fetch_assoc()) {
      $name   = $row['Name'];
      $safe   = '`' . str_replace('`', '', $name) . '`';
      $ddlRes = $src->query("SHOW CREATE {$type} {$safe}");
      if (!$ddlRes) {
        continue;
      }
      $ddlRow = $ddlRes->fetch_assoc();
      $key    = 'Create ' . ucfirst(strtolower($type));
      $ddl    = $ddlRow[$key] ?? '';
      if ($ddl === '') {
        continue;
      }
      $tgt->query("DROP {$type} IF EXISTS {$safe}");
      if (!$tgt->query($ddl)) {
        $this->loggerFactory->get('subsite_generator')->warning(
          'Could not clone @type @name: @e',
          ['@type' => $type, '@name' => $name, '@e' => $tgt->error]
        );
      }
    }
  }

  // ── Helpers ────────────────────────────────────────────────────────────────

  /**
   * Resolves connection parameters, falling back to global config.
   *
   * @return array{0: string, 1: string, 2: string, 3: string}
   *   [$host, $port, $user, $password]
   */
  private function resolveConnection(array $conn): array {
    $cfg  = $this->configFactory->get('subsite_generator.settings');
    $host = trim((string) ($conn['host'] ?? ''));
    $port = trim((string) ($conn['port'] ?? ''));
    $user = trim((string) ($conn['user'] ?? ''));
    $pass = (string) ($conn['password'] ?? '');

    if ($host === '') {
      $host = (string) $cfg->get('mysql_host');
    }
    if ($port === '') {
      $port = (string) $cfg->get('mysql_port');
    }
    if ($user === '') {
      $user = (string) $cfg->get('mysql_user');
    }
    if ($pass === '') {
      $pass = (string) $cfg->get('mysql_password');
    }
    if ($port === '') {
      $port = '3306';
    }

    return [$host, $port, $user, $pass];
  }

  /** @return array{success: false, messages: string[], existed?: bool} */
  private function fail(string $message, array $args = [], bool $existed = FALSE): array {
    $msg = (string) $this->t($message, $args);
    $this->loggerFactory->get('subsite_generator')->error($msg);
    return ['success' => FALSE, 'messages' => [$msg], 'existed' => $existed];
  }

  /** @return array{success: true, messages: string[]} */
  private function ok(string $message, array $args = []): array {
    return ['success' => TRUE, 'messages' => [(string) $this->t($message, $args)]];
  }

  private function log(string $message, array $args = []): void {
    $this->loggerFactory->get('subsite_generator')->notice($message, $args);
  }

}
