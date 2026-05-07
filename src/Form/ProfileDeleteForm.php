<?php

namespace Drupal\subsite_generator\Form;

use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\subsite_generator\ProfileRepository;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Confirms deletion of a profile.
 */
class ProfileDeleteForm extends ConfirmFormBase {

  protected string $profileId = '';

  public function __construct(
    protected ProfileRepository $repository,
  ) {}

  public static function create(ContainerInterface $container): static {
    return new static($container->get('subsite_generator.profile_repository'));
  }

  public function getFormId(): string {
    return 'subsite_generator_profile_delete';
  }

  public function buildForm(array $form, FormStateInterface $form_state, ?string $profile_id = NULL): array {
    $this->profileId = $profile_id ?? '';
    return parent::buildForm($form, $form_state);
  }

  public function getQuestion(): \Drupal\Core\StringTranslation\TranslatableMarkup {
    $profile = $this->repository->get($this->profileId);
    $label   = $profile ? ($profile['label'] ?: $this->profileId) : $this->profileId;
    return $this->t('Delete profile "@label"?', ['@label' => $label]);
  }

  public function getDescription(): \Drupal\Core\StringTranslation\TranslatableMarkup {
    return $this->t('This only removes the profile definition. Existing subsites built from this profile are <strong>not</strong> affected.');
  }

  public function getCancelUrl(): Url {
    return Url::fromRoute('subsite_generator.profiles');
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $this->repository->delete($this->profileId);
    $this->messenger()->addStatus($this->t('Profile "@id" deleted.', ['@id' => $this->profileId]));
    $form_state->setRedirectUrl($this->getCancelUrl());
  }

}
