<?php

namespace Drupal\subsite_generator\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\subsite_generator\ProfileRepository;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Renders the list of provisioned subsites.
 */
class SubsiteListController extends ControllerBase {

  public function __construct(
    protected ProfileRepository $repository,
  ) {}

  public static function create(ContainerInterface $container): static {
    return new static($container->get('subsite_generator.profile_repository'));
  }

  public function listing(): array {
    $subsites = $this->repository->getSubsites();

    $header = [
      $this->t('Machine name'),
      $this->t('Profile'),
      $this->t('Database'),
      $this->t('Domain'),
      $this->t('Created'),
      $this->t('Folder'),
      $this->t('Visit'),
    ];

    $rows = [];
    foreach ($subsites as $s) {
      $name    = $s['machine_name'] ?? '?';
      $profile = $this->repository->get($s['profile_id'] ?? '');
      $label   = $profile ? ($profile['label'] ?: $s['profile_id']) : ($s['profile_id'] ?? '?');
      $created = isset($s['created']) ? \Drupal::service('date.formatter')->format($s['created'], 'short') : '?';
      $root    = \Drupal::service('subsite_generator.provisioner')->drupalRoot();
      $exists  = is_dir($root . '/sites/' . $name);

      $rows[] = [
        ['data' => ['#markup' => '<code>' . htmlspecialchars($name) . '</code>']],
        $label,
        $s['database'] ?? '—',
        $s['domain'] ? [
          'data' => [
            '#markup' => '<a href="' . htmlspecialchars($this->absoluteUrl($s['domain'])) . '" target="_blank" rel="noopener noreferrer">' . htmlspecialchars($s['domain']) . '</a>',
          ],
        ] : '—',
        $created,
        $exists ? $this->t('✔ exists') : $this->t('✘ missing'),
        $s['domain'] ? [
          'data' => [
            '#markup' => '<a href="' . htmlspecialchars($this->absoluteUrl($s['domain'])) . '" target="_blank" rel="noopener noreferrer" class="button button--small">'
              . $this->t('Visit') . ' ↗</a>',
          ],
        ] : '—',
      ];
    }

    $build['add'] = [
      '#type'       => 'link',
      '#title'      => $this->t('+ Add subsite'),
      '#url'        => Url::fromRoute('subsite_generator.subsite_add'),
      '#attributes' => ['class' => ['button', 'button--primary']],
    ];

    $build['table'] = [
      '#type'   => 'table',
      '#header' => $header,
      '#rows'   => $rows,
      '#empty'  => $this->t('No subsites provisioned yet. <a href=":url">Add one</a>.', [
        ':url' => Url::fromRoute('subsite_generator.subsite_add')->toString(),
      ]),
      '#prefix' => '<br>',
    ];

    return $build;
  }

  /**
   * Ensures a URL has an absolute scheme so browsers open it correctly.
   *
   * Stored domains may be bare hosts like "mysite.local:8888"; without a
   * scheme the browser treats the href as a relative path on the current site.
   */
  private function absoluteUrl(string $url): string {
    if ($url === '') {
      return '';
    }
    if (!preg_match('#^[a-z][a-z0-9+\-.]*://#i', $url)) {
      return 'http://' . $url;
    }
    return $url;
  }

}
