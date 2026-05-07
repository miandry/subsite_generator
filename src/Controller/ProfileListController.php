<?php

namespace Drupal\subsite_generator\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\subsite_generator\ProfileRepository;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Renders the list of application profiles.
 */
class ProfileListController extends ControllerBase {

  public function __construct(
    protected ProfileRepository $repository,
  ) {}

  public static function create(ContainerInterface $container): static {
    return new static($container->get('subsite_generator.profile_repository'));
  }

  public function listing(): array {
    $profiles = $this->repository->getAll();

    $header = [
      $this->t('Label'),
      $this->t('Machine name'),
      $this->t('Driver'),
      $this->t('Clone source'),
      $this->t('Description'),
      $this->t('Operations'),
    ];

    $rows = [];
    foreach ($profiles as $id => $p) {
      $rows[] = [
        $p['label'] ?: $id,
        ['data' => ['#markup' => '<code>' . htmlspecialchars($id) . '</code>']],
        strtoupper($p['db_driver'] ?? 'mysql'),
        $p['mysql_clone_source'] ? ['data' => ['#markup' => '<code>' . htmlspecialchars($p['mysql_clone_source']) . '</code>']] : '—',
        $p['description'] ?? '',
        [
          'data' => [
            '#type'  => 'operations',
            '#links' => [
              'edit'   => [
                'title' => $this->t('Edit'),
                'url'   => Url::fromRoute('subsite_generator.profile_edit', ['profile_id' => $id]),
              ],
              'delete' => [
                'title' => $this->t('Delete'),
                'url'   => Url::fromRoute('subsite_generator.profile_delete', ['profile_id' => $id]),
              ],
            ],
          ],
        ],
      ];
    }

    $build['add'] = [
      '#type'  => 'link',
      '#title' => $this->t('+ Add profile'),
      '#url'   => Url::fromRoute('subsite_generator.profile_add'),
      '#attributes' => ['class' => ['button', 'button--primary']],
    ];

    $build['table'] = [
      '#type'   => 'table',
      '#header' => $header,
      '#rows'   => $rows,
      '#empty'  => $this->t('No profiles defined. <a href=":url">Add one</a>.', [
        ':url' => Url::fromRoute('subsite_generator.profile_add')->toString(),
      ]),
      '#prefix' => '<br>',
    ];

    return $build;
  }

}
