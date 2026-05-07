<?php

namespace Drupal\subsite_generator\Form;

use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\subsite_generator\ModulePathTrait;

/**
 * Confirmation form for deleting a database backup file.
 */
class DatabaseBackupDeleteForm extends ConfirmFormBase {

  use ModulePathTrait;

  private string $filename = '';
  private string $absPath  = '';

  public function getFormId(): string {
    return 'subsite_generator_database_backup_delete';
  }

  public function getQuestion(): \Drupal\Core\StringTranslation\TranslatableMarkup {
    return $this->t('Delete backup file <em>@file</em>?', ['@file' => $this->filename]);
  }

  public function getDescription(): \Drupal\Core\StringTranslation\TranslatableMarkup {
    return $this->t('This will permanently delete <code>/@base/data/database/@file</code>. This action cannot be undone.', [
      '@base' => self::modulePath(),
      '@file' => $this->filename,
    ]);
  }

  public function getCancelUrl(): Url {
    return Url::fromRoute('subsite_generator.database_backups');
  }

  public function buildForm(array $form, FormStateInterface $form_state, ?string $filename = NULL): array {
    $this->filename = rawurldecode((string) $filename);
    $root           = defined('DRUPAL_ROOT') ? DRUPAL_ROOT : '';
    $this->absPath  = rtrim($root, '/') . '/' . self::modulePath() . '/data/database/' . basename($this->filename);
    return parent::buildForm($form, $form_state);
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    if (is_file($this->absPath) && unlink($this->absPath)) {
      $this->messenger()->addStatus($this->t('Deleted backup file @f.', ['@f' => $this->filename]));
    }
    else {
      $this->messenger()->addError($this->t('Could not delete @f — file not found or permission denied.', ['@f' => $this->filename]));
    }
    $form_state->setRedirectUrl(Url::fromRoute('subsite_generator.database_backups'));
  }

}
