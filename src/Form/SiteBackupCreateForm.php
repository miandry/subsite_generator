<?php

namespace Drupal\subsite_generator\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\subsite_generator\ModulePathTrait;
use Drupal\subsite_generator\ProfileRepository;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Creates a folder-copy backup of a subsite's files directory.
 *
 * Source:  DRUPAL_ROOT/sites/{site_name}/
 * Output:  DRUPAL_ROOT/modules/custom/subsite_generator/data/sites/{site_name}/{folder_name}/
 */
class SiteBackupCreateForm extends FormBase {

  use ModulePathTrait;

  public function __construct(
    protected ProfileRepository $repository,
  ) {}

  public static function create(ContainerInterface $container): static {
    return new static($container->get('subsite_generator.profile_repository'));
  }

  public function getFormId(): string {
    return 'subsite_generator_site_backup_create';
  }

  private const SKIP = ['default', 'simpletest', 'all'];

  public function buildForm(array $form, FormStateInterface $form_state): array {
    $root      = defined('DRUPAL_ROOT') ? DRUPAL_ROOT : '';
    $sitesDir  = $root . '/sites';
    $options   = [];
    $preselect = \Drupal::request()->query->get('site', '');

    foreach (scandir($sitesDir) ?: [] as $entry) {
      if ($entry === '.' || $entry === '..') {
        continue;
      }
      if (in_array($entry, self::SKIP, TRUE)) {
        continue;
      }
      if (!is_dir($sitesDir . '/' . $entry)) {
        continue;
      }
      $options[$entry] = $entry;
    }
    ksort($options);

    if (empty($options)) {
      $form['empty'] = [
        '#markup' => '<p class="messages messages--warning">'
          . $this->t('No site directories found under <code>sites/</code>.')
          . '</p>',
      ];
      return $form;
    }

    $form['site_name'] = [
      '#type'          => 'select',
      '#title'         => $this->t('Subsite to back up'),
      '#options'       => $options,
      '#default_value' => isset($options[$preselect]) ? $preselect : '',
      '#required'      => TRUE,
      '#description'   => $this->t('All folders found under <code>sites/</code> are listed. The selected folder will be copied recursively.'),
    ];

    $form['folder_name'] = [
      '#type'          => 'textfield',
      '#title'         => $this->t('Backup folder name'),
      '#default_value' => 'backup-' . date('Y-m-d\TH-i-s'),
      '#required'      => TRUE,
      '#description'   => $this->t(
        'A folder with this name will be created inside <code>@base/data/sites/{site_name}/</code>. Use only letters, digits, dashes, or underscores.',
        ['@base' => self::modulePath()]
      ),
    ];

    $form['note'] = [
      '#markup' => '<p class="messages messages--warning">'
        . $this->t('Large sites may time out. Ensure your PHP <code>max_execution_time</code> is sufficient.')
        . '</p>',
    ];

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type'        => 'submit',
      '#value'       => $this->t('Create backup'),
      '#button_type' => 'primary',
    ];
    $form['actions']['cancel'] = [
      '#type'       => 'link',
      '#title'      => $this->t('Cancel'),
      '#url'        => Url::fromRoute('subsite_generator.site_backups'),
      '#attributes' => ['class' => ['button']],
    ];

    return $form;
  }

  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $folderName = trim($form_state->getValue('folder_name') ?? '');
    if (!preg_match('/^[a-zA-Z0-9_\-]+$/', $folderName)) {
      $form_state->setErrorByName('folder_name', $this->t(
        'Folder name may only contain letters, digits, dashes, and underscores.'
      ));
      return;
    }

    $root      = defined('DRUPAL_ROOT') ? DRUPAL_ROOT : '';
    $siteName  = $form_state->getValue('site_name');
    $sourceDir = $root . '/sites/' . $siteName;

    if (!is_dir($sourceDir)) {
      $form_state->setErrorByName('site_name', $this->t(
        'Directory <code>sites/@name</code> does not exist on disk.', ['@name' => $siteName]
      ));
      return;
    }

    $destDir = $root . '/' . self::modulePath() . '/data/sites/' . $siteName . '/' . $folderName;
    if (is_dir($destDir)) {
      $form_state->setErrorByName('folder_name', $this->t(
        'A backup folder named <em>@name</em> already exists for this site.', ['@name' => $folderName]
      ));
    }
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $siteName   = $form_state->getValue('site_name');
    $folderName = trim($form_state->getValue('folder_name'));
    $root       = defined('DRUPAL_ROOT') ? DRUPAL_ROOT : '';

    $sourceDir = $root . '/sites/' . $siteName;
    $destDir   = $root . '/' . self::modulePath() . '/data/sites/' . $siteName . '/' . $folderName;

    if (!mkdir($destDir, 0775, TRUE) && !is_dir($destDir)) {
      $this->messenger()->addError($this->t('Could not create backup folder: @d', ['@d' => $destDir]));
      return;
    }

    $count = $this->copyDirectory($sourceDir, $destDir);

    $this->messenger()->addStatus($this->t(
      'Backup created: <code>@path</code> (@n files copied).',
      [
        '@path' => self::modulePath() . '/data/sites/' . $siteName . '/' . $folderName,
        '@n'    => $count,
      ]
    ));

    $form_state->setRedirectUrl(Url::fromRoute('subsite_generator.site_backups'));
  }

  // ── Helpers ────────────────────────────────────────────────────────────────

  /**
   * Recursively copies $source into $dest.
   *
   * @return int Number of files copied.
   */
  private function copyDirectory(string $source, string $dest): int {
    $count = 0;
    foreach (scandir($source) ?: [] as $item) {
      if ($item === '.' || $item === '..') {
        continue;
      }
      $srcPath  = $source . '/' . $item;
      $destPath = $dest   . '/' . $item;

      if (is_dir($srcPath)) {
        if (!is_dir($destPath)) {
          mkdir($destPath, 0775, TRUE);
        }
        $count += $this->copyDirectory($srcPath, $destPath);
      }
      elseif (is_file($srcPath)) {
        copy($srcPath, $destPath);
        $count++;
      }
    }
    return $count;
  }

}
