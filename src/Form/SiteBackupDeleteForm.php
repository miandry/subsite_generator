<?php

namespace Drupal\subsite_generator\Form;

use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\subsite_generator\ModulePathTrait;

/**
 * Confirmation form for deleting a site backup folder.
 */
class SiteBackupDeleteForm extends ConfirmFormBase {

  use ModulePathTrait;

  private string $siteName   = '';
  private string $folderName = '';
  private string $absPath    = '';

  public function getFormId(): string {
    return 'subsite_generator_site_backup_delete';
  }

  public function getQuestion(): \Drupal\Core\StringTranslation\TranslatableMarkup {
    return $this->t('Delete site backup folder <em>@folder</em>?', ['@folder' => $this->folderName]);
  }

  public function getDescription(): \Drupal\Core\StringTranslation\TranslatableMarkup {
    return $this->t(
      'This will permanently delete the folder <code>@path</code> and all its contents. This action cannot be undone.',
      ['@path' => self::modulePath() . '/data/sites/' . $this->siteName . '/' . $this->folderName]
    );
  }

  public function getCancelUrl(): Url {
    return Url::fromRoute('subsite_generator.site_backups');
  }

  public function buildForm(
    array $form,
    FormStateInterface $form_state,
    ?string $site_name = NULL,
    ?string $filename = NULL,
  ): array {
    $root              = defined('DRUPAL_ROOT') ? DRUPAL_ROOT : '';
    $this->siteName    = $site_name ?? '';
    $this->folderName  = rawurldecode((string) $filename);
    $this->absPath     = $root . '/' . self::modulePath() . '/data/sites/' . $this->siteName . '/' . basename($this->folderName);
    return parent::buildForm($form, $form_state);
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    if (is_dir($this->absPath) && $this->deleteDirectory($this->absPath)) {
      $this->messenger()->addStatus($this->t('Deleted backup folder @f.', ['@f' => $this->folderName]));
    }
    else {
      $this->messenger()->addError($this->t(
        'Could not delete @f — folder not found or permission denied.', ['@f' => $this->folderName]
      ));
    }
    $form_state->setRedirectUrl(Url::fromRoute('subsite_generator.site_backups'));
  }

  // ── Helpers ────────────────────────────────────────────────────────────────

  /**
   * Recursively deletes a directory and all its contents.
   */
  private function deleteDirectory(string $dir): bool {
    foreach (scandir($dir) ?: [] as $item) {
      if ($item === '.' || $item === '..') {
        continue;
      }
      $path = $dir . '/' . $item;
      is_dir($path) ? $this->deleteDirectory($path) : unlink($path);
    }
    return rmdir($dir);
  }

}
