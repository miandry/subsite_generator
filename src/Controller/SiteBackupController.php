<?php

namespace Drupal\subsite_generator\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\subsite_generator\ModulePathTrait;
use Drupal\subsite_generator\ProfileRepository;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Lists all site file backups in a single flat table.
 *
 * Backups are stored at:
 *   DRUPAL_ROOT/modules/custom/subsite_generator/data/sites/{site_name}/
 *
 * Sources are all directories found under DRUPAL_ROOT/sites/.
 */
class SiteBackupController extends ControllerBase {

  use ModulePathTrait;

  private const SKIP = ['default', 'simpletest', 'all'];

  public function __construct(
    protected ProfileRepository $repository,
  ) {}

  public static function create(ContainerInterface $container): static {
    return new static($container->get('subsite_generator.profile_repository'));
  }

  public function listing(): array {
    $root  = defined('DRUPAL_ROOT') ? DRUPAL_ROOT : '';
    $build = [];

    // ── Action button ────────────────────────────────────────────────────────
    $build['create_link'] = [
      '#type'       => 'link',
      '#title'      => $this->t('+ Create a site backup'),
      '#url'        => Url::fromRoute('subsite_generator.site_backup_create'),
      '#attributes' => ['class' => ['button', 'button--primary']],
      '#suffix'     => '<br><br>',
    ];

    // ── Flat backups table ───────────────────────────────────────────────────
    $build['files_heading'] = [
      '#markup' => '<h3>' . $this->t('Site backup folders') . '</h3>',
    ];

    // Collect all backup folders across all sites.
    $rows       = [];
    $backupBase = $root . '/' . self::modulePath() . '/data/sites';

    if (is_dir($backupBase)) {
      foreach (scandir($backupBase) ?: [] as $siteName) {
        if ($siteName === '.' || $siteName === '..') {
          continue;
        }
        $siteBackupDir = $backupBase . '/' . $siteName;
        if (!is_dir($siteBackupDir)) {
          continue;
        }
        foreach (scandir($siteBackupDir) ?: [] as $folder) {
          if ($folder === '.' || $folder === '..') {
            continue;
          }
          $fullPath = $siteBackupDir . '/' . $folder;
          if (!is_dir($fullPath)) {
            continue;
          }
          $rows[] = [
            'site'     => $siteName,
            'name'     => $folder,
            'count'    => $this->countFiles($fullPath),
            'modified' => (int) filemtime($fullPath),
          ];
        }
      }
    }

    // Sort newest first.
    usort($rows, static fn($a, $b) => $b['modified'] - $a['modified']);

    $tableRows = [];
    foreach ($rows as $r) {
      $tableRows[] = [
        ['data' => ['#markup' => '<code>' . htmlspecialchars($r['site']) . '</code>']],
        ['data' => ['#markup' => '<code>' . htmlspecialchars($r['name']) . '</code>']],
        $r['count'],
        date('Y-m-d H:i:s', $r['modified']),
        [
          'data' => [
            '#type'       => 'link',
            '#title'      => $this->t('Delete'),
            '#url'        => Url::fromRoute('subsite_generator.site_backup_delete', [
              'site_name' => $r['site'],
              'filename'  => rawurlencode($r['name']),
            ]),
            '#attributes' => ['class' => ['button', 'button--danger', 'button--small']],
          ],
        ],
      ];
    }

    $build['backups_table'] = [
      '#type'   => 'table',
      '#header' => [
        $this->t('Site'),
        $this->t('Backup folder'),
        $this->t('Files'),
        $this->t('Created'),
        $this->t('Actions'),
      ],
      '#rows'  => $tableRows,
      '#empty' => $this->t('No site backups found.'),
    ];

    // ── Available sites table ────────────────────────────────────────────────
    $build['sites_heading'] = [
      '#markup' => '<h3>' . $this->t('Available sites') . '</h3>',
    ];

    $registered = [];
    foreach ($this->repository->getSubsites() as $s) {
      $registered[$s['machine_name'] ?? ''] = TRUE;
    }

    $siteNames = [];
    $sitesDir  = $root . '/sites';
    foreach (scandir($sitesDir) ?: [] as $entry) {
      if ($entry === '.' || $entry === '..' || in_array($entry, self::SKIP, TRUE)) {
        continue;
      }
      if (is_dir($sitesDir . '/' . $entry)) {
        $siteNames[] = $entry;
      }
    }
    sort($siteNames);

    $siteRows = [];
    foreach ($siteNames as $name) {
      $badge = isset($registered[$name])
        ? '<span style="background:#e8f5e9;color:#2e7d32;padding:1px 6px;border-radius:3px;font-size:.8em">subsite</span>'
        : '<span style="background:#f5f5f5;color:#777;padding:1px 6px;border-radius:3px;font-size:.8em">unregistered</span>';

      $siteRows[] = [
        ['data' => ['#markup' => '<code>' . htmlspecialchars($name) . '</code> ' . $badge]],
        [
          'data' => [
            '#type'       => 'link',
            '#title'      => $this->t('Backup this site'),
            '#url'        => Url::fromRoute('subsite_generator.site_backup_create', [], [
              'query' => ['site' => $name],
            ]),
            '#attributes' => ['class' => ['button', 'button--small']],
          ],
        ],
      ];
    }

    $build['sites_table'] = [
      '#type'   => 'table',
      '#header' => [$this->t('Site folder'), $this->t('Actions')],
      '#rows'   => $siteRows,
      '#empty'  => $this->t('No site directories found under <code>sites/</code>.'),
    ];

    return $build;
  }

  // ── Helpers ────────────────────────────────────────────────────────────────

  private function countFiles(string $dir): int {
    $count = 0;
    foreach (scandir($dir) ?: [] as $item) {
      if ($item === '.' || $item === '..') {
        continue;
      }
      $path   = $dir . '/' . $item;
      $count += is_dir($path) ? $this->countFiles($path) : 1;
    }
    return $count;
  }

}
