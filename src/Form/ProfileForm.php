<?php

namespace Drupal\subsite_generator\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\subsite_generator\ModulePathTrait;
use Drupal\subsite_generator\ProfileRepository;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Add / edit an application profile.
 *
 * The "Template database" and "Site template path" selects filter each other
 * via AJAX: picking a database backup limits site backups to the matching
 * site name (extracted from the dump header), and vice-versa.
 */
class ProfileForm extends FormBase {

  use ModulePathTrait;

  public function __construct(
    protected ProfileRepository $repository,
  ) {}

  public static function create(ContainerInterface $container): static {
    return new static($container->get('subsite_generator.profile_repository'));
  }

  public function getFormId(): string {
    return 'subsite_generator_profile';
  }

  public function buildForm(array $form, FormStateInterface $form_state, ?string $profile_id = NULL): array {
    $existing = $profile_id ? $this->repository->get($profile_id) : NULL;
    $isEdit   = $existing !== NULL;
    $p        = $existing ?? [];

    // Current values (form rebuild after AJAX takes precedence over saved data).
    $cloneSource  = $form_state->getValue('mysql_clone_source')  ?? ($p['mysql_clone_source'] ?? '');
    $templatePath = $form_state->getValue('template_path')       ?? ($p['template_path']      ?? '');

    // Derive filter keys from the current selections.
    $filterSiteFromDb = $cloneSource  !== '' ? $this->dbNameFromFile($cloneSource)       : '';
    $filterDbFromSite = $templatePath !== '' ? $this->siteNameFromPath($templatePath)    : '';

    // ── Identity ─────────────────────────────────────────────────────────────
    $form['label'] = [
      '#type'          => 'textfield',
      '#title'         => $this->t('Label'),
      '#default_value' => $p['label'] ?? '',
      '#required'      => TRUE,
    ];

    if ($isEdit) {
      $form['id'] = [
        '#type'          => 'textfield',
        '#title'         => $this->t('Machine name'),
        '#default_value' => $p['id'],
        '#disabled'      => TRUE,
        '#description'   => $this->t('Machine name cannot be changed after creation.'),
      ];
    }
    else {
      $form['id'] = [
        '#type'         => 'machine_name',
        '#title'        => $this->t('Machine name'),
        '#source'       => ['label'],
        '#machine_name' => [
          'exists' => [$this, 'profileExists'],
          'source' => ['label'],
        ],
      ];
    }

    $form['description'] = [
      '#type'          => 'textarea',
      '#title'         => $this->t('Description'),
      '#default_value' => $p['description'] ?? '',
      '#rows'          => 2,
    ];

    // ── Database driver ──────────────────────────────────────────────────────
    $form['db_driver'] = [
      '#type'          => 'radios',
      '#title'         => $this->t('Database driver'),
      '#options'       => ['mysql' => $this->t('MySQL'), 'sqlite' => $this->t('SQLite')],
      '#default_value' => $p['db_driver'] ?? 'mysql',
      '#required'      => TRUE,
    ];

    // ── MySQL options ─────────────────────────────────────────────────────────
    $form['mysql'] = [
      '#type'   => 'fieldset',
      '#title'  => $this->t('MySQL options'),
      '#states' => [
        'visible' => [':input[name="db_driver"]' => ['value' => 'mysql']],
      ],
    ];
    $form['mysql']['mysql_host'] = [
      '#type'          => 'textfield',
      '#title'         => $this->t('Host override'),
      '#default_value' => $p['mysql_host'] ?? '',
      '#description'   => $this->t('Leave blank to use the global host from Settings.'),
    ];
    $form['mysql']['mysql_user'] = [
      '#type'          => 'textfield',
      '#title'         => $this->t('User override'),
      '#default_value' => $p['mysql_user'] ?? '',
      '#description'   => $this->t('Leave blank to use the global user from Settings.'),
    ];
    $form['mysql']['mysql_password'] = [
      '#type'        => 'password',
      '#title'       => $this->t('Password override'),
      '#description' => $this->t('Leave blank to use the global password from Settings (or keep existing).'),
    ];

    // Template database select — filters site-backup select on change.
    $form['mysql']['mysql_clone_source'] = [
      '#type'          => 'select',
      '#title'         => $this->t('Template database to clone'),
      '#options'       => $this->buildDbOptions($cloneSource, $filterDbFromSite),
      '#default_value' => $cloneSource,
      '#description'   => $this->t(
        'Choose a backup from <a href=":url">Database backups</a>. Selecting one filters the site template list to the matching site.',
        [':url' => Url::fromRoute('subsite_generator.database_backups')->toString()]
      ),
      '#prefix'        => '<div id="clone-source-wrapper">',
      '#suffix'        => '</div>',
      '#ajax'          => [
        'callback' => '::ajaxUpdateTemplatePath',
        'wrapper'  => 'template-path-wrapper',
        'event'    => 'change',
      ],
    ];

    $form['mysql']['mysql_db_pattern'] = [
      '#type'          => 'textfield',
      '#title'         => $this->t('Database name pattern'),
      '#default_value' => $p['mysql_db_pattern'] ?? '{site_name}',
      '#description'   => $this->t('Supports the <code>{site_name}</code> token. Example: <code>app_{site_name}</code>.'),
    ];

    // ── SQLite options ────────────────────────────────────────────────────────
    $form['sqlite'] = [
      '#type'   => 'fieldset',
      '#title'  => $this->t('SQLite options'),
      '#states' => [
        'visible' => [':input[name="db_driver"]' => ['value' => 'sqlite']],
      ],
    ];
    $form['sqlite']['sqlite_path_pattern'] = [
      '#type'          => 'textfield',
      '#title'         => $this->t('Database file path pattern'),
      '#default_value' => $p['sqlite_path_pattern'] ?? 'sites/{site_name}/files/.ht.sqlite',
      '#description'   => $this->t('Relative to Drupal root. Supports <code>{site_name}</code>.'),
    ];

    // Site template path select — filters database-backup select on change.
    $form['template_path'] = [
      '#type'          => 'select',
      '#title'         => $this->t('Site template path override'),
      '#options'       => $this->buildSiteOptions($templatePath, $filterSiteFromDb),
      '#default_value' => $templatePath,
      '#description'   => $this->t(
        'Choose a site backup folder as the template. Selecting one filters the database list to the matching site. Manage backups on the <a href=":url">Site file backups</a> page.',
        [':url' => Url::fromRoute('subsite_generator.site_backups')->toString()]
      ),
      '#prefix'        => '<div id="template-path-wrapper">',
      '#suffix'        => '</div>',
      '#ajax'          => [
        'callback' => '::ajaxUpdateCloneSource',
        'wrapper'  => 'clone-source-wrapper',
        'event'    => 'change',
      ],
    ];

    // ── Extra modules ─────────────────────────────────────────────────────────
    $form['modules'] = [
      '#type'          => 'textfield',
      '#title'         => $this->t('Modules to enable after provisioning'),
      '#default_value' => implode(', ', $p['modules'] ?? []),
      '#description'   => $this->t('Comma-separated Drupal module machine names. Requires Drush in <code>vendor/bin/drush</code>.'),
    ];

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type'  => 'submit',
      '#value' => $isEdit ? $this->t('Update profile') : $this->t('Add profile'),
    ];

    return $form;
  }

  // ── AJAX callbacks ────────────────────────────────────────────────────────

  /**
   * Rebuilds the "Site template path" select filtered to the chosen db backup.
   */
  public function ajaxUpdateTemplatePath(array &$form, FormStateInterface $form_state): array {
    return $form['template_path'];
  }

  /**
   * Rebuilds the "Template database" select filtered to the chosen site backup.
   */
  public function ajaxUpdateCloneSource(array &$form, FormStateInterface $form_state): array {
    return $form['mysql']['mysql_clone_source'];
  }

  // ── Form API ──────────────────────────────────────────────────────────────

  public function validateForm(array &$form, FormStateInterface $form_state): void {}

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $id = $form_state->getValue('id');

    $modules = array_values(array_filter(array_map(
      'trim',
      explode(',', $form_state->getValue('modules') ?? '')
    )));

    $existing = $this->repository->get($id);
    $pass     = $form_state->getValue('mysql_password');
    if ($pass === '' && $existing !== NULL) {
      $pass = $existing['mysql_password'] ?? '';
    }

    $data = [
      'id'                  => $id,
      'label'               => trim($form_state->getValue('label')),
      'description'         => trim($form_state->getValue('description')),
      'db_driver'           => $form_state->getValue('db_driver'),
      'mysql_host'          => trim($form_state->getValue('mysql_host') ?? ''),
      'mysql_user'          => trim($form_state->getValue('mysql_user') ?? ''),
      'mysql_password'      => $pass,
      'mysql_clone_source'  => trim($form_state->getValue('mysql_clone_source') ?? ''),
      'mysql_db_pattern'    => trim($form_state->getValue('mysql_db_pattern') ?? '{site_name}') ?: '{site_name}',
      'sqlite_path_pattern' => trim($form_state->getValue('sqlite_path_pattern') ?? ''),
      'template_path'       => trim($form_state->getValue('template_path') ?? ''),
      'modules'             => $modules,
    ];

    try {
      $this->repository->save($data);
      $this->messenger()->addStatus($this->t('Profile "@id" saved.', ['@id' => $id]));
    }
    catch (\InvalidArgumentException $e) {
      $this->messenger()->addError($e->getMessage());
    }

    $form_state->setRedirect('subsite_generator.profiles');
  }

  public function profileExists(string $value): bool {
    return $this->repository->exists($value);
  }

  // ── Option builders ───────────────────────────────────────────────────────

  /**
   * Options for the database backup select.
   *
   * @param string $current       Currently-saved value (preserves missing files).
   * @param string $filterBySite  When non-empty, only includes backups whose
   *                              embedded database name matches this site name.
   *
   * @return array<string, string>
   */
  private function buildDbOptions(string $current, string $filterBySite = ''): array {
    $root  = defined('DRUPAL_ROOT') ? DRUPAL_ROOT : '';
    $dir   = $root . '/' . self::modulePath() . '/data/database';
    $none  = $filterBySite === ''
      ? (string) $this->t('— None (empty database) —')
      : (string) $this->t('— None — (showing backups for site "@s")', ['@s' => $filterBySite]);

    $options = ['' => $none];
    $files   = [];

    if (is_dir($dir)) {
      foreach (scandir($dir) ?: [] as $filename) {
        if (!preg_match('/\.(mysql|sql|gz)$/i', $filename)) {
          continue;
        }
        $absPath = $dir . '/' . $filename;
        $dbName  = $this->dbNameFromFile('/' . self::modulePath() . '/data/database/' . $filename);

        if ($filterBySite !== '' && $dbName !== $filterBySite) {
          continue;
        }

        $path         = '/' . self::modulePath() . '/data/database/' . $filename;
        $sizeLabel    = $this->formatBytes((int) filesize($absPath));
        $dbLabel      = $dbName !== '' ? '[' . $dbName . '] ' : '';
        $files[$path] = $dbLabel . $filename . ' (' . $sizeLabel . ')';
      }
      ksort($files);
    }

    $options += $files;

    if ($current !== '' && !isset($options[$current])) {
      $options[$current] = basename($current) . ' ' . $this->t('(file missing)');
    }

    return $options;
  }

  /**
   * Options for the site backup select, grouped by site name.
   *
   * @param string $current      Currently-saved value (preserves missing folders).
   * @param string $filterByDb   When non-empty, only includes the matching site group.
   *
   * @return array<string, string|array<string, string>>
   */
  private function buildSiteOptions(string $current, string $filterByDb = ''): array {
    $root  = defined('DRUPAL_ROOT') ? DRUPAL_ROOT : '';
    $base  = $root . '/' . self::modulePath() . '/data/sites';
    $none  = $filterByDb === ''
      ? (string) $this->t('— None (use global default) —')
      : (string) $this->t('— None — (showing backups for site "@s")', ['@s' => $filterByDb]);

    $options = ['' => $none];

    if (is_dir($base)) {
      foreach (scandir($base) ?: [] as $siteName) {
        if ($siteName === '.' || $siteName === '..') {
          continue;
        }
        if ($filterByDb !== '' && $siteName !== $filterByDb) {
          continue;
        }
        $siteDir = $base . '/' . $siteName;
        if (!is_dir($siteDir)) {
          continue;
        }
        $group = [];
        foreach (scandir($siteDir) ?: [] as $folder) {
          if ($folder === '.' || $folder === '..') {
            continue;
          }
          $fullPath = $siteDir . '/' . $folder;
          if (!is_dir($fullPath)) {
            continue;
          }
          $relPath         = self::modulePath() . '/data/sites/' . $siteName . '/' . $folder;
          $group[$relPath] = $folder;
        }
        if (!empty($group)) {
          ksort($group);
          $options[$siteName] = $group;
        }
      }
    }

    if ($current !== '' && !$this->inNestedOptions($options, $current)) {
      $options[$current] = basename($current) . ' ' . $this->t('(folder missing)');
    }

    return $options;
  }

  // ── Private helpers ───────────────────────────────────────────────────────

  /**
   * Extracts the database name from the Subsite Generator dump header.
   *
   * Accepts root-relative paths (starting with "/") or absolute paths.
   * Returns '' if the header is absent (external dump files).
   *
   * Header line:  -- Subsite Generator dump of `{database_name}`
   */
  private function dbNameFromFile(string $rootRelativePath): string {
    $root    = defined('DRUPAL_ROOT') ? DRUPAL_ROOT : '';
    $absPath = $root . '/' . ltrim($rootRelativePath, '/');

    if (!is_file($absPath)) {
      return '';
    }
    $handle = @fopen($absPath, 'r');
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

  /**
   * Extracts the site name from a site-backup root-relative path.
   *
   * Path format: modules/custom/subsite_generator/data/sites/{site_name}/{folder}
   */
  private function siteNameFromPath(string $relPath): string {
    $prefix = self::modulePath() . '/data/sites/';
    if (!str_starts_with($relPath, $prefix)) {
      return '';
    }
    $rest  = substr($relPath, strlen($prefix));
    $parts = explode('/', $rest, 2);
    return $parts[0] ?? '';
  }

  /**
   * Checks whether $value appears anywhere in a (possibly grouped) options array.
   */
  private function inNestedOptions(array $options, string $value): bool {
    foreach ($options as $k => $v) {
      if (is_array($v)) {
        if ($this->inNestedOptions($v, $value)) {
          return TRUE;
        }
      }
      elseif ($k === $value) {
        return TRUE;
      }
    }
    return FALSE;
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
