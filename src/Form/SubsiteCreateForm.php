<?php

namespace Drupal\subsite_generator\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\subsite_generator\ModulePathTrait;
use Drupal\subsite_generator\ProfileRepository;
use Drupal\subsite_generator\SubsiteProvisioner;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Creates a new subsite from a selected application profile.
 */
class SubsiteCreateForm extends FormBase {

  use ModulePathTrait;

  public function __construct(
    protected ProfileRepository $repository,
    protected SubsiteProvisioner $provisioner,
  ) {}

  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('subsite_generator.profile_repository'),
      $container->get('subsite_generator.provisioner'),
    );
  }

  public function getFormId(): string {
    return 'subsite_generator_subsite_create';
  }

  public function buildForm(array $form, FormStateInterface $form_state): array {
    $profiles = $this->repository->options();

    if (empty($profiles)) {
      $form['no_profiles'] = [
        '#markup' => '<p>' . $this->t('No profiles defined yet. <a href=":url">Add a profile</a> first.', [
          ':url' => \Drupal\Core\Url::fromRoute('subsite_generator.profile_add')->toString(),
        ]) . '</p>',
      ];
      return $form;
    }

    // ── Profile selection ─────────────────────────────────────────────────────
    $form['profile_id'] = [
      '#type'          => 'select',
      '#title'         => $this->t('Application profile'),
      '#options'       => $profiles,
      '#required'      => TRUE,
      '#description'   => $this->t('Each profile defines the database driver, template folder, and optional seed database.'),
      '#ajax'          => [
        'callback' => '::profileSelected',
        'wrapper'  => 'profile-details-wrapper',
        'event'    => 'change',
      ],
    ];

    // Dynamic profile info panel.
    $form['profile_info'] = [
      '#type'       => 'container',
      '#attributes' => ['id' => 'profile-details-wrapper'],
    ];
    $selectedId = $form_state->getValue('profile_id') ?? array_key_first($profiles);
    $profile    = $this->repository->get($selectedId ?? '');
    if ($profile) {
      $driver = $profile['db_driver'] === 'sqlite' ? 'SQLite' : 'MySQL';
      $clone  = $profile['mysql_clone_source'] ?? '';
      $desc   = $profile['description'] ?? '';
      $info   = "<strong>{$profile['label']}</strong> &mdash; {$driver}";
      if ($clone !== '') {
        $info .= ' | ' . $this->t('Clones template DB: <code>@db</code>', ['@db' => $clone]);
      }
      if ($desc !== '') {
        $info .= '<br><em>' . htmlspecialchars($desc) . '</em>';
      }
      $form['profile_info']['summary'] = ['#markup' => "<p>{$info}</p>"];
    }

    // ── Subsite identity ──────────────────────────────────────────────────────
    $form['label'] = [
      '#type'          => 'textfield',
      '#title'         => $this->t('Subsite label'),
      '#required'      => TRUE,
      '#description'   => $this->t('Human-readable name (stored in settings.php token <code>{{site_label}}</code>).'),
    ];

    $form['machine_name'] = [
      '#type'   => 'machine_name',
      '#title'  => $this->t('Machine name'),
      '#source' => ['label'],
      '#machine_name' => [
        'exists'   => [$this, 'subsiteExists'],
        'source'   => ['label'],
      ],
      '#description' => $this->t('Used as the <code>sites/&lt;machine_name&gt;</code> folder and as the default database name.'),
    ];

    $form['domain'] = [
      '#type'        => 'textfield',
      '#title'       => $this->t('Domain URL'),
      '#required'    => TRUE,
      '#description' => $this->t('Full URL including port, e.g. <code>http://mysite.local:8888</code>. Used to map the domain in <code>sites/sites.php</code>.'),
    ];

    // ── MySQL overrides ───────────────────────────────────────────────────────
    $form['mysql_overrides'] = [
      '#type'  => 'details',
      '#title' => $this->t('MySQL overrides (optional)'),
      '#open'  => FALSE,
    ];
    $form['mysql_overrides']['mysql_database'] = [
      '#type'        => 'textfield',
      '#title'       => $this->t('Database name'),
      '#description' => $this->t('Leave blank to derive from the pattern defined on the profile (default: machine name). Supports <code>{site_name}</code>.'),
    ];
    $form['mysql_overrides']['mysql_clone_source'] = [
      '#type'          => 'select',
      '#title'         => $this->t('Template database to clone (override)'),
      '#options'       => $this->buildDbBackupOptions(),
      '#default_value' => '',
      '#description'   => $this->t('Overrides the profile\'s template database for this subsite only. Leave blank to use the profile setting.'),
    ];

    // ── Extra tokens ─────────────────────────────────────────────────────────
    $form['extra'] = [
      '#type'  => 'details',
      '#title' => $this->t('Extra settings.php tokens (optional)'),
      '#open'  => FALSE,
    ];
    $form['extra']['site_description'] = [
      '#type'  => 'textfield',
      '#title' => $this->t('Site description'),
    ];
    $form['extra']['site_theme'] = [
      '#type'          => 'textfield',
      '#title'         => $this->t('Theme machine name'),
      '#default_value' => 'template_1',
    ];

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type'  => 'submit',
      '#value' => $this->t('Provision subsite'),
    ];

    return $form;
  }

  /**
   * AJAX callback — refreshes the profile info panel.
   */
  public function profileSelected(array &$form, FormStateInterface $form_state): array {
    return $form['profile_info'];
  }

  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $profileId = $form_state->getValue('profile_id');
    $profile   = $this->repository->get($profileId ?? '');

    if ($profile === NULL) {
      $form_state->setErrorByName('profile_id', $this->t('Selected profile does not exist.'));
      return;
    }

    // Validate custom database name pattern.
    $dbOverride = trim($form_state->getValue('mysql_database') ?? '');
    if ($dbOverride !== '') {
      $resolved = str_replace('{site_name}', $form_state->getValue('machine_name') ?? '', $dbOverride);
      if (!preg_match('/^[a-z][a-z0-9_]*$/', $resolved)) {
        $form_state->setErrorByName('mysql_database', $this->t('Resolved database name "@db" is not valid. Use lowercase letters, digits, and underscores only.', ['@db' => $resolved]));
      }
    }

    // mysql_clone_source is now a select of real backup files — no extra validation needed.
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $machineName = $form_state->getValue('machine_name');
    $profileId   = $form_state->getValue('profile_id');
    $domain      = trim($form_state->getValue('domain'));

    // Build overrides.
    $current = \Drupal::currentUser();
    $overrides = [
      'site_label'         => trim($form_state->getValue('label')),
      'site_description'   => trim($form_state->getValue('site_description') ?? ''),
      'site_theme'         => trim($form_state->getValue('site_theme') ?? 'template_1'),
      'uid'                => (string) $current->id(),
      'email'              => $current->getEmail(),
      'username'           => $current->getAccountName(),
    ];

    $dbOverride    = trim($form_state->getValue('mysql_database') ?? '');
    $cloneOverride = trim($form_state->getValue('mysql_clone_source') ?? '');
    if ($dbOverride !== '') {
      $overrides['mysql_database'] = $dbOverride;
    }
    if ($cloneOverride !== '') {
      $overrides['mysql_clone_source'] = $cloneOverride;
    }

    $result = $this->provisioner->provision($machineName, $profileId, $domain, $overrides);

    foreach ($result['messages'] as $msg) {
      if ($result['success']) {
        $this->messenger()->addStatus($msg);
      }
      else {
        $this->messenger()->addError($msg);
      }
    }

    if ($result['success']) {
      $form_state->setRedirect('subsite_generator.subsites');
    }
  }

  /**
   * Builds select options from backup files in data/database (same as ProfileForm).
   *
   * @return array<string, string>
   */
  private function buildDbBackupOptions(): array {
    $root    = defined('DRUPAL_ROOT') ? DRUPAL_ROOT : '';
    $dir     = $root . '/' . self::modulePath() . '/data/database';
    $options = ['' => $this->t('— Use profile setting —')];
    $files   = [];

    if (is_dir($dir)) {
      foreach (scandir($dir) ?: [] as $filename) {
        if (!preg_match('/\.(mysql|sql|gz)$/i', $filename)) {
          continue;
        }
        $absPath = $dir . '/' . $filename;
        $path    = '/' . self::modulePath() . '/data/database/' . $filename;
        $size    = $this->formatBytes((int) filesize($absPath));
        $dbName  = $this->extractDbName($absPath);
        $label   = ($dbName !== '' ? '[' . $dbName . '] ' : '') . $filename . ' (' . $size . ')';
        $files[$path] = $label;
      }
      ksort($files);
    }

    return $options + $files;
  }

  /**
   * Reads the database name from the Subsite Generator dump header (first 10 lines).
   */
  private function extractDbName(string $absPath): string {
    $handle = @fopen($absPath, 'r');
    if ($handle === FALSE) {
      return '';
    }
    $db = '';
    $i  = 0;
    while ($i++ < 10 && ($line = fgets($handle)) !== FALSE) {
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

  /**
   * Machine-name #exists callback — checks against provisioned subsite registry.
   */
  public function subsiteExists(string $value): bool {
    foreach ($this->repository->getSubsites() as $s) {
      if (($s['machine_name'] ?? '') === $value) {
        return TRUE;
      }
    }
    // Also check if the sites/ directory already exists.
    $root = $this->provisioner->drupalRoot();
    return is_dir($root . '/sites/' . $value);
  }

}
