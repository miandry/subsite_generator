<?php

namespace Drupal\subsite_generator\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\subsite_generator\ModulePathTrait;

/**
 * Global settings: MySQL credentials, file-system paths.
 */
class SettingsForm extends ConfigFormBase {

  use ModulePathTrait;

  protected function getEditableConfigNames(): array {
    return ['subsite_generator.settings'];
  }

  public function getFormId(): string {
    return 'subsite_generator_settings';
  }

  public function buildForm(array $form, FormStateInterface $form_state): array {
    $cfg = $this->config('subsite_generator.settings');

    $form['db'] = [
      '#type'  => 'details',
      '#title' => $this->t('MySQL connection'),
      '#open'  => TRUE,
    ];
    $form['db']['mysql_host'] = [
      '#type'          => 'textfield',
      '#title'         => $this->t('Host'),
      '#default_value' => $cfg->get('mysql_host') ?? '127.0.0.1',
      '#required'      => TRUE,
    ];
    $form['db']['mysql_port'] = [
      '#type'          => 'textfield',
      '#title'         => $this->t('Port'),
      '#default_value' => $cfg->get('mysql_port') ?? '3306',
      '#size'          => 6,
    ];
    $form['db']['mysql_user'] = [
      '#type'          => 'textfield',
      '#title'         => $this->t('Username'),
      '#default_value' => $cfg->get('mysql_user') ?? 'root',
      '#required'      => TRUE,
    ];
    $form['db']['mysql_password'] = [
      '#type'          => 'password',
      '#title'         => $this->t('Password'),
      '#description'   => $this->t('Leave blank to keep the current password.'),
    ];

    $form['paths'] = [
      '#type'  => 'details',
      '#title' => $this->t('File-system paths'),
      '#open'  => TRUE,
    ];
    $form['paths']['drupal_root'] = [
      '#type'          => 'textfield',
      '#title'         => $this->t('Drupal root'),
      '#default_value' => $cfg->get('drupal_root') ?? '',
      '#description'   => $this->t('Absolute path. Leave blank to use <code>DRUPAL_ROOT</code> (<code>%root</code>).', ['%root' => DRUPAL_ROOT]),
    ];
    $form['paths']['default_template_path'] = [
      '#type'          => 'textfield',
      '#title'         => $this->t('Default site template path'),
      '#default_value' => $cfg->get('default_template_path') ?? self::modulePath() . '/data/site',
      '#description'   => $this->t('Relative to Drupal root. The folder is copied to <code>sites/&lt;machine_name&gt;/</code>.'),
    ];

    return parent::buildForm($form, $form_state);
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $cfg = $this->configFactory->getEditable('subsite_generator.settings');
    $cfg->set('mysql_host', trim($form_state->getValue('mysql_host')));
    $cfg->set('mysql_port', trim($form_state->getValue('mysql_port')) ?: '3306');
    $cfg->set('mysql_user', trim($form_state->getValue('mysql_user')));

    $pass = $form_state->getValue('mysql_password');
    if ($pass !== '') {
      $cfg->set('mysql_password', $pass);
    }

    $cfg->set('drupal_root', trim($form_state->getValue('drupal_root')));
    $cfg->set('default_template_path', trim($form_state->getValue('default_template_path')));
    $cfg->save(TRUE);

    parent::submitForm($form, $form_state);
  }

}
