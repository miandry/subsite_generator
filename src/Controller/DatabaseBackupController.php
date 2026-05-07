<?php

namespace Drupal\subsite_generator\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\subsite_generator\ModulePathTrait;

/**
 * Lists SQL dump files stored in subsite_generator/data/database and shows available MySQL databases.
 */
class DatabaseBackupController extends ControllerBase {

  use ModulePathTrait;

  /**
   * Backup files page: lists .mysql / .sql / .gz files and live databases.
   */
  public function listing(): array {
    $root    = defined('DRUPAL_ROOT') ? DRUPAL_ROOT : '';
    $backupSubdir = self::modulePath() . '/data/database';
    $dir          = rtrim($root, '/') . '/' . $backupSubdir;
    $build   = [];

    // ── Action button ────────────────────────────────────────────────────────
    $build['dump_link'] = [
      '#type'       => 'link',
      '#title'      => $this->t('+ Dump a database to file'),
      '#url'        => Url::fromRoute('subsite_generator.database_dump'),
      '#attributes' => ['class' => ['button', 'button--primary']],
      '#suffix'     => '<br><br>',
    ];

    // ── Backup files table ───────────────────────────────────────────────────
    $build['files_heading'] = [
      '#markup' => '<h3>' . $this->t('Backup files in <code>/' . $backupSubdir . '</code>') . '</h3>',
    ];

    $files = [];
    if (is_dir($dir)) {
      foreach (scandir($dir) ?: [] as $filename) {
        if (!preg_match('/\.(mysql|sql|gz)$/i', $filename)) {
          continue;
        }
        $full    = $dir . '/' . $filename;
        $files[] = [
          'name'     => $filename,
          'database' => $this->extractDatabaseName($full),
          'size'     => filesize($full),
          'modified' => filemtime($full),
          'path'     => '/' . $backupSubdir . '/' . $filename,
        ];
      }
      usort($files, static fn($a, $b) => $b['modified'] - $a['modified']);
    }

    $rows = [];
    foreach ($files as $f) {
      $dbCell = $f['database'] !== ''
        ? ['data' => ['#markup' => '<code>' . htmlspecialchars($f['database']) . '</code>']]
        : ['data' => ['#markup' => '<span style="color:#aaa">—</span>']];

      $rows[] = [
        ['data' => ['#markup' => '<code>' . htmlspecialchars($f['name']) . '</code>']],
        $dbCell,
        $f['path'],
        $this->formatBytes($f['size']),
        date('Y-m-d H:i:s', $f['modified']),
        [
          'data' => [
            '#type'  => 'link',
            '#title' => $this->t('Delete'),
            '#url'   => Url::fromRoute('subsite_generator.database_backup_delete', [
              'filename' => rawurlencode($f['name']),
            ]),
            '#attributes' => ['class' => ['button', 'button--danger', 'button--small']],
          ],
        ],
      ];
    }

    $build['files_table'] = [
      '#type'   => 'table',
      '#header' => [
        $this->t('File'),
        $this->t('Database'),
        $this->t('Root path'),
        $this->t('Size'),
        $this->t('Modified'),
        $this->t('Actions'),
      ],
      '#rows'  => $rows,
      '#empty' => $this->t('No backup files found in <code>/' . $backupSubdir . '</code>.'),
    ];

    // ── Live databases table ─────────────────────────────────────────────────
    $build['db_heading'] = [
      '#markup' => '<h3>' . $this->t('Available MySQL databases') . '</h3>',
    ];

    /** @var \Drupal\subsite_generator\DatabaseCloner $cloner */
    $cloner = \Drupal::service('subsite_generator.database_cloner');
    $dbs    = $cloner->listDatabases();

    $dbRows = [];
    foreach ($dbs as $db) {
      $dbRows[] = [
        ['data' => ['#markup' => '<code>' . htmlspecialchars($db) . '</code>']],
        [
          'data' => [
            '#type'  => 'link',
            '#title' => $this->t('Dump to file'),
            '#url'   => Url::fromRoute('subsite_generator.database_dump', [], [
              'query' => ['db' => $db],
            ]),
            '#attributes' => ['class' => ['button', 'button--small']],
          ],
        ],
      ];
    }

    $build['db_table'] = [
      '#type'   => 'table',
      '#header' => [$this->t('Database'), $this->t('Actions')],
      '#rows'   => $dbRows,
      '#empty'  => $this->t('Could not retrieve databases — check MySQL credentials in Settings.'),
    ];

    return $build;
  }

  // ── Helpers ────────────────────────────────────────────────────────────────

  /**
   * Reads the first few lines of a SQL dump and extracts the source database
   * name from the header written by DatabaseCloner::dumpDatabase().
   *
   * Header format:  -- Subsite Generator dump of `{database}`
   *
   * Returns an empty string when the header is absent (e.g. external dumps).
   */
  private function extractDatabaseName(string $filePath): string {
    $handle = @fopen($filePath, 'r');
    if ($handle === FALSE) {
      return '';
    }
    $db    = '';
    $lines = 0;
    while ($lines < 10 && ($line = fgets($handle)) !== FALSE) {
      $lines++;
      if (preg_match('/^--\s+Subsite Generator dump of\s+`([^`]+)`/i', trim($line), $m)) {
        $db = $m[1];
        break;
      }
    }
    fclose($handle);
    return $db;
  }

  private function formatBytes(int $bytes): string {
    if ($bytes >= 1048576) {
      return round($bytes / 1048576, 2) . ' MB';
    }
    if ($bytes >= 1024) {
      return round($bytes / 1024, 1) . ' KB';
    }
    return $bytes . ' B';
  }

}
