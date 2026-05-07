<?php

namespace Drupal\subsite_generator\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\subsite_generator\DatabaseCloner;
use Drupal\subsite_generator\ModulePathTrait;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Dumps a MySQL database to a .mysql file inside the module's data/database folder.
 */
class DatabaseDumpForm extends FormBase {

  use ModulePathTrait;

  public function __construct(
    protected DatabaseCloner $cloner,
  ) {}

  public static function create(ContainerInterface $container): static {
    return new static($container->get('subsite_generator.database_cloner'));
  }

  public function getFormId(): string {
    return 'subsite_generator_database_dump';
  }

  public function buildForm(array $form, FormStateInterface $form_state): array {
    // Pre-select database from query string (e.g. from the list page).
    $preselect = \Drupal::request()->query->get('db', '');

    $dbs = $this->cloner->listDatabases();
    if (empty($dbs)) {
      $form['error'] = [
        '#markup' => '<p class="messages messages--error">'
          . $this->t('Could not connect to MySQL or no databases found. Check the credentials in <a href=":url">Settings</a>.', [
            ':url' => Url::fromRoute('subsite_generator.settings')->toString(),
          ])
          . '</p>',
      ];
      return $form;
    }

    $options = array_combine($dbs, $dbs);

    $form['database'] = [
      '#type'          => 'select',
      '#title'         => $this->t('Database to dump'),
      '#options'       => $options,
      '#default_value' => $preselect !== '' && isset($options[$preselect]) ? $preselect : '',
      '#required'      => TRUE,
      '#description'   => $this->t('Select the MySQL database you want to export.'),
    ];

    $default_filename = 'backup-' . date('Y-m-d\TH-i-s') . '.mysql';
    $form['filename'] = [
      '#type'          => 'textfield',
      '#title'         => $this->t('Output filename'),
      '#default_value' => $default_filename,
      '#required'      => TRUE,
      '#description'   => $this->t('File will be saved to <code>/@base/data/database/&lt;filename&gt;</code>. Use <code>.mysql</code>, <code>.sql</code>, or <code>.gz</code> extension.', ['@base' => self::modulePath()]),
      '#field_prefix'  => '/' . self::modulePath() . '/data/database/',
    ];

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type'        => 'submit',
      '#value'       => $this->t('Dump database'),
      '#button_type' => 'primary',
    ];
    $form['actions']['cancel'] = [
      '#type'  => 'link',
      '#title' => $this->t('Cancel'),
      '#url'   => Url::fromRoute('subsite_generator.database_backups'),
      '#attributes' => ['class' => ['button']],
    ];

    return $form;
  }

  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $filename = trim($form_state->getValue('filename'));
    if (!preg_match('/^[a-zA-Z0-9._\-]+\.(mysql|sql|gz)$/', $filename)) {
      $form_state->setErrorByName('filename', $this->t(
        'Filename must contain only letters, digits, dots, dashes, or underscores, and end with .mysql, .sql, or .gz.'
      ));
    }
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $database = $form_state->getValue('database');
    $filename = trim($form_state->getValue('filename'));
    $root     = defined('DRUPAL_ROOT') ? DRUPAL_ROOT : '';
    $dir      = rtrim($root, '/') . '/' . self::modulePath() . '/data/database';
    $outFile  = $dir . '/' . $filename;

    $result = $this->cloner->dumpDatabase($database, $outFile);

    if ($result['success']) {
      foreach ($result['messages'] as $msg) {
        $this->messenger()->addStatus($msg);
      }
      $form_state->setRedirectUrl(Url::fromRoute('subsite_generator.database_backups'));
    }
    else {
      foreach ($result['messages'] as $msg) {
        $this->messenger()->addError($msg);
      }
    }
  }

}
