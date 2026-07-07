<?php

declare(strict_types=1);

namespace Drupal\farm_ranch_ui\Form;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\farm_ranch_ui\Service\BreedingData;
use Drupal\farm_ranch_ui\Service\SpeciesResolver;
use Drupal\farm_ranch_ui\Service\WeaningManager;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Weans every calf currently due for weaning in one species, optionally moving
 * them all into a contemporary group.
 */
class WeanBatchForm extends FormBase {

  protected ?string $animalType = NULL;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected SpeciesResolver $speciesResolver,
    protected BreedingData $breedingData,
    protected WeaningManager $weaningManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('farm_ranch_ui.species_resolver'),
      $container->get('farm_ranch_ui.breeding_data'),
      $container->get('farm_ranch_ui.weaning_manager'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'farm_ranch_ui_wean_batch';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?string $animal_type = NULL): array {
    $this->animalType = $animal_type;
    $assets = $this->weaningAssets();

    if (empty($assets)) {
      $form['empty'] = ['#markup' => '<p>' . $this->t('No calves are due for weaning right now.') . '</p>'];
      return $form;
    }

    $names = array_map(fn($a) => $a->label(), $assets);
    $form['intro'] = [
      '#markup' => '<p>' . $this->t('Wean these @count calves — promotes each off the juvenile stage (heifer / bull / steer) and moves them out of their cow-calf group:', ['@count' => count($assets)]) . '</p>'
        . '<p><strong>' . implode(', ', $names) . '</strong></p>',
    ];

    $form['contemporary_group'] = [
      '#type' => 'entity_autocomplete',
      '#title' => $this->t('Contemporary group (optional)'),
      '#description' => $this->t('Move the weaned calves into this group. Leave blank to just remove them from their current group.'),
      '#target_type' => 'asset',
      '#selection_settings' => ['target_bundles' => ['group' => 'group']],
      '#required' => FALSE,
    ];
    $form['new_group'] = [
      '#type' => 'textfield',
      '#title' => $this->t('…or create a new contemporary group'),
      '#description' => $this->t('Type a name to create a new group (e.g. "2026 Weaned Heifers") and move the calves into it.'),
      '#size' => 40,
    ];

    $form['actions']['#type'] = 'actions';
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Wean @count calves', ['@count' => count($assets)]),
      '#button_type' => 'primary',
    ];
    $form['actions']['cancel'] = [
      '#type' => 'link',
      '#title' => $this->t('Cancel'),
      '#url' => $this->backUrl(),
      '#attributes' => ['class' => ['button']],
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $assets = $this->weaningAssets();
    if (empty($assets)) {
      return;
    }

    $target_group_id = NULL;
    $new_group = trim((string) $form_state->getValue('new_group'));
    if ($new_group !== '') {
      $target_group_id = $this->weaningManager->ensureGroup($new_group);
    }
    elseif ($form_state->getValue('contemporary_group')) {
      $target_group_id = (int) $form_state->getValue('contemporary_group');
    }

    $count = $this->weaningManager->wean($assets, $target_group_id, TRUE);
    $this->messenger()->addStatus($this->t('Weaned @count calves@group.', [
      '@count' => $count,
      '@group' => $target_group_id ? ' ' . $this->t('into the contemporary group') : '',
    ]));
    $form_state->setRedirectUrl($this->backUrl());
  }

  /**
   * Loads the species' calves currently due for weaning.
   */
  protected function weaningAssets(): array {
    $context = $this->speciesResolver->resolve($this->animalType);
    if ($context === NULL || $context['is_child']) {
      throw new NotFoundHttpException();
    }
    $species_key = $this->speciesKey($context);
    $ids = $this->breedingData->getBoxes($context['type_tids'], $species_key)['weaning']['ids'] ?? [];
    return $ids ? $this->entityTypeManager->getStorage('asset')->loadMultiple($ids) : [];
  }

  /**
   * Back/cancel URL: the weaning box on the breeding page.
   */
  protected function backUrl(): Url {
    return Url::fromRoute('farm_ranch_ui.breeding', ['animal_type' => $this->animalType], ['query' => ['box' => 'weaning']]);
  }

  /**
   * Normalises the species to a breeding key.
   */
  protected function speciesKey(array $context): string {
    $name = strtolower($context['name'] ?? '');
    return match (TRUE) {
      str_contains($name, 'dairy') => 'dairy_cattle',
      str_contains($name, 'cattle') || str_contains($name, 'cow') => 'cattle',
      str_contains($name, 'sheep') => 'sheep',
      str_contains($name, 'goat') => 'goat',
      str_contains($name, 'pig') || str_contains($name, 'hog') => 'pig',
      str_contains($name, 'horse') => 'horse',
      default => 'cattle',
    };
  }

}
