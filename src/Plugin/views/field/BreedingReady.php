<?php

declare(strict_types=1);

namespace Drupal\farm_ranch_ui\Plugin\views\field;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Render\Markup;
use Drupal\farm_ranch_ui\Service\BreedingData;
use Drupal\views\Attribute\ViewsField;
use Drupal\views\Plugin\views\field\FieldPluginBase;
use Drupal\views\ResultRow;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Renders an orange "Breeding ready" tag for young females old enough to breed.
 *
 * Shows for animals whose animal_stage is immature_female (a heifer) and whose
 * age has reached the breeding-eligible threshold (per-species, configurable at
 * /farm/settings/ranch). Placed next to the name on the species dashboard
 * animal list. Blank for everything else.
 */
#[ViewsField("ranch_breeding_ready")]
class BreedingReady extends FieldPluginBase {

  protected TimeInterface $time;

  protected BreedingData $breedingData;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->time = $container->get('datetime.time');
    $instance->breedingData = $container->get('farm_ranch_ui.breeding_data');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function query() {}

  /**
   * {@inheritdoc}
   */
  public function render(ResultRow $values) {
    $entity = $this->getEntity($values);
    if (!$entity || !$entity->hasField('animal_stage') || $entity->get('animal_stage')->value !== 'immature_female') {
      return '';
    }
    if (!$entity->hasField('birthdate') || $entity->get('birthdate')->isEmpty()) {
      return '';
    }
    $age = $this->time->getRequestTime() - (int) $entity->get('birthdate')->value;
    if ($age < $this->breedingData->getBreedingAgeForAnimal($entity) * 86400) {
      return '';
    }
    return Markup::create('<span class="rb-tag-ready">' . $this->t('Breeding ready') . '</span>');
  }

}
