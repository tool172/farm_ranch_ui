<?php

declare(strict_types=1);

namespace Drupal\farm_ranch_ui\Form;

use Drupal\asset\Entity\AssetInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Weans a calf: promotes its stage off "juvenile" and (optionally) removes it
 * from its current group so the cow-calf grazing AU updates.
 *
 * The stage promotion mirrors farm_breeding's AnimalStageManager rules but is
 * inlined to avoid a hard service dependency on that module.
 */
class WeanForm extends ConfirmFormBase {

  /**
   * The animal being weaned.
   *
   * @var \Drupal\asset\Entity\AssetInterface|null
   */
  protected ?AssetInterface $asset = NULL;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected TimeInterface $time,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('datetime.time'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'farm_ranch_ui_wean';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?AssetInterface $asset = NULL): array {
    $this->asset = $asset;
    $form = parent::buildForm($form, $form_state);
    $form['remove_from_group'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Also remove from current group'),
      '#description' => $this->t('Records a group change that takes the animal out of its cow-calf group, so grazing animal-unit totals stop folding it into its dam.'),
      '#default_value' => TRUE,
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion() {
    return $this->t('Wean %name?', ['%name' => $this->asset?->label() ?? '']);
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription() {
    return $this->t('Promotes the animal off the "juvenile" stage to its mature class (heifer / bull / steer) and, if checked, removes it from its current group.');
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText() {
    return $this->t('Wean');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    $destination = $this->getRequest()->query->get('destination');
    if ($destination) {
      return Url::fromUserInput($destination);
    }
    return $this->asset ? $this->asset->toUrl() : Url::fromRoute('<front>');
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $asset = $this->asset;
    if ($asset === NULL) {
      return;
    }

    // Promote the stage off "juvenile".
    $new_stage = $this->promotedStage($asset);
    if ($new_stage !== NULL && $asset->hasField('animal_stage')) {
      $asset->set('animal_stage', $new_stage);
      $asset->save();
    }

    // Optionally remove from the current group (empty group assignment log).
    if ($form_state->getValue('remove_from_group')) {
      $this->entityTypeManager->getStorage('log')->create([
        'type' => 'activity',
        'name' => $this->t('Weaned @name — removed from group', ['@name' => $asset->label()]),
        'status' => 'done',
        'timestamp' => $this->time->getRequestTime(),
        'is_group_assignment' => TRUE,
        'asset' => [$asset->id()],
        'group' => [],
      ])->save();
    }

    $this->messenger()->addStatus($this->t('Weaned @name@stage.', [
      '@name' => $asset->label(),
      '@stage' => $new_stage ? ' (' . str_replace('_', ' ', $new_stage) . ')' : '',
    ]));

    $destination = $this->getRequest()->query->get('destination');
    $form_state->setRedirectUrl($destination ? Url::fromUserInput($destination) : $asset->toUrl());
  }

  /**
   * The stage a juvenile should be promoted to, by sex / sterility.
   */
  protected function promotedStage(AssetInterface $asset): ?string {
    $sterile = FALSE;
    foreach (['is_sterile', 'is_castrated'] as $field) {
      if ($asset->hasField($field) && !$asset->get($field)->isEmpty() && $asset->get($field)->value) {
        $sterile = TRUE;
      }
    }
    if ($sterile) {
      return 'castrated_male';
    }
    $sex = $asset->hasField('sex') && !$asset->get('sex')->isEmpty() ? $asset->get('sex')->value : NULL;
    return match ($sex) {
      'F' => 'immature_female',
      'M' => 'intact_male',
      default => NULL,
    };
  }

}
