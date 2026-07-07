<?php

declare(strict_types=1);

namespace Drupal\farm_ranch_ui\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * Configures the breeding/weaning age thresholds used by the ranch dashboards.
 *
 * Ages are stored per normalised species key (cattle, dairy_cattle, sheep,
 * goat, pig, horse). The form lets a rancher tune the Ready-to-Breed and
 * Weaning age gates without editing code. See
 * \Drupal\farm_ranch_ui\Service\BreedingData.
 */
class RanchSettingsForm extends ConfigFormBase {

  protected const SETTINGS = 'farm_ranch_ui.settings';

  /**
   * Human labels for the species keys we expose.
   */
  protected const SPECIES_LABELS = [
    'cattle' => 'Cattle',
    'dairy_cattle' => 'Dairy cattle',
    'sheep' => 'Sheep',
    'goat' => 'Goats',
    'pig' => 'Pigs',
    'horse' => 'Horses',
  ];

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'farm_ranch_ui_settings';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return [self::SETTINGS];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config(self::SETTINGS);
    $breeding = $config->get('breeding_age_days') ?? [];
    $weaning = $config->get('weaning_age_days') ?? [];

    $form['intro'] = [
      '#markup' => '<p>' . $this->t('Age thresholds (in days) that drive the breeding workflow boxes and the orange "Breeding ready" tag. Set per species.') . '</p>',
    ];

    $form['show_market_pricing'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Show market pricing on the cattle dashboard'),
      '#description' => $this->t('Adds projected market value and margin (current weight × USDA $/cwt from Cattle Prices) to the Weight & Growth page and the herd economics tile. Running cost is unaffected.'),
      '#default_value' => $config->get('show_market_pricing') ?? TRUE,
    ];

    foreach (self::SPECIES_LABELS as $key => $label) {
      $form[$key] = [
        '#type' => 'fieldset',
        '#title' => $label,
      ];
      $form[$key]['breeding_age_days__' . $key] = [
        '#type' => 'number',
        '#title' => $this->t('Breeding-eligible age (days)'),
        '#description' => $this->t('When an immature female reaches this age she is flagged "Breeding ready" and listed in Ready to Breed.'),
        '#min' => 0,
        '#default_value' => $breeding[$key] ?? NULL,
      ];
      $form[$key]['weaning_age_days__' . $key] = [
        '#type' => 'number',
        '#title' => $this->t('Weaning age (days)'),
        '#description' => $this->t('When a juvenile reaches this age it appears in the Weaning box.'),
        '#min' => 0,
        '#default_value' => $weaning[$key] ?? NULL,
      ];
    }

    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $breeding = [];
    $weaning = [];
    foreach (array_keys(self::SPECIES_LABELS) as $key) {
      $b = $form_state->getValue('breeding_age_days__' . $key);
      $w = $form_state->getValue('weaning_age_days__' . $key);
      if ($b !== '' && $b !== NULL) {
        $breeding[$key] = (int) $b;
      }
      if ($w !== '' && $w !== NULL) {
        $weaning[$key] = (int) $w;
      }
    }
    $this->config(self::SETTINGS)
      ->set('breeding_age_days', $breeding)
      ->set('weaning_age_days', $weaning)
      ->set('show_market_pricing', (bool) $form_state->getValue('show_market_pricing'))
      ->save();

    parent::submitForm($form, $form_state);
  }

}
