<?php

declare(strict_types=1);

namespace Drupal\farm_ranch_ui\Form;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\farm_ranch_ui\Service\DashboardData;
use Drupal\farm_ranch_ui\Service\SpeciesResolver;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Assigns a location to this species' animals that currently have none.
 *
 * Lists every unlocated animal with a checkbox (all pre-checked, so "apply to
 * all" is one click), lets the user pick a pasture, and creates one movement
 * activity log per selected animal — keeping each animal's location history
 * animal-specific rather than a single shared herd move.
 */
class AssignLocationForm extends FormBase {

  protected ?string $animalType = NULL;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected SpeciesResolver $speciesResolver,
    protected DashboardData $dashboardData,
    protected TimeInterface $time,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('farm_ranch_ui.species_resolver'),
      $container->get('farm_ranch_ui.dashboard_data'),
      $container->get('datetime.time'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'farm_ranch_ui_assign_location';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?string $animal_type = NULL): array {
    $this->animalType = $animal_type;
    $context = $this->speciesResolver->resolve($animal_type ?? '');
    if ($context === NULL || $context['is_child']) {
      throw new NotFoundHttpException();
    }

    $animals = $this->dashboardData->getUnlocatedAnimals($context['type_tids']);
    if (empty($animals)) {
      $form['empty'] = [
        '#markup' => '<p>' . $this->t('Every active animal already has a current location.') . '</p>',
      ];
      $form['back'] = [
        '#type' => 'link',
        '#title' => $this->t('Back to Fields & Pastures'),
        '#url' => $this->backUrl(),
        '#attributes' => ['class' => ['button']],
      ];
      return $form;
    }

    $labels = $context['labels'];
    $options = [];
    foreach ($animals as $id => $animal) {
      $tag = ($animal->hasField('id_tag') && !$animal->get('id_tag')->isEmpty())
        ? ($animal->get('id_tag')->first()->get('id')->getValue() ?? '') : '';
      $stage = ($animal->hasField('animal_stage') && !$animal->get('animal_stage')->isEmpty())
        ? $animal->get('animal_stage')->value : '';
      $options[$id] = [
        'tag' => $tag !== '' ? $tag : '—',
        'name' => $animal->label(),
        'stage' => $stage !== '' ? $this->speciesResolver->lifeStageLabel($stage, $labels) : '—',
      ];
    }

    $form['intro'] = [
      '#markup' => '<p>' . $this->t('These @count animals have no current location. Choose a pasture and pick which animals to move there.', ['@count' => count($options)]) . '</p>',
    ];

    $form['animals'] = [
      '#type' => 'tableselect',
      '#header' => [
        'tag' => $this->t('Tag'),
        'name' => $this->t('Animal'),
        'stage' => $this->t('Stage'),
      ],
      '#options' => $options,
      // Pre-check every animal so applying to all is a single submit.
      '#default_value' => array_fill_keys(array_keys($options), TRUE),
      '#empty' => $this->t('No unlocated animals.'),
    ];

    $form['location'] = [
      '#type' => 'entity_autocomplete',
      '#title' => $this->t('Move to pasture'),
      '#description' => $this->t('The land asset to place the selected animals in.'),
      '#target_type' => 'asset',
      '#selection_settings' => [
        'target_bundles' => ['land' => 'land'],
        'sort' => ['field' => 'name', 'direction' => 'ASC'],
      ],
      '#required' => TRUE,
    ];

    $form['actions']['#type'] = 'actions';
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Assign location'),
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
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $selected = array_filter($form_state->getValue('animals') ?? []);
    if (empty($selected)) {
      $form_state->setErrorByName('animals', $this->t('Select at least one animal to move.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $selected = array_keys(array_filter($form_state->getValue('animals')));
    $land_id = (int) $form_state->getValue('location');
    $land = $this->entityTypeManager->getStorage('asset')->load($land_id);
    if (!$land || empty($selected)) {
      return;
    }

    $log_storage = $this->entityTypeManager->getStorage('log');
    $timestamp = $this->time->getRequestTime();
    $animals = $this->entityTypeManager->getStorage('asset')->loadMultiple($selected);
    $count = 0;
    foreach ($animals as $animal) {
      $log = $log_storage->create([
        'type' => 'activity',
        'timestamp' => $timestamp,
        'asset' => [$animal->id()],
        'location' => [$land_id],
        'is_movement' => TRUE,
        'status' => 'done',
        'name' => $this->t('Move @animal to @pasture', [
          '@animal' => $animal->label(),
          '@pasture' => $land->label(),
        ]),
      ]);
      $log->save();
      $count++;
    }

    $this->messenger()->addStatus($this->t('Moved @count animals to @pasture.', [
      '@count' => $count,
      '@pasture' => $land->label(),
    ]));
    $form_state->setRedirectUrl($this->backUrl());
  }

  /**
   * Back/cancel URL: the Fields & Pastures page for this species.
   */
  protected function backUrl(): Url {
    return Url::fromRoute('farm_ranch_ui.fields', ['animal_type' => $this->animalType]);
  }

}
