<?php

declare(strict_types=1);

namespace Drupal\farm_ranch_ui\Plugin\views\field;

use Drupal\farm_ranch_ui\Service\SpeciesResolver;
use Drupal\views\Attribute\ViewsField;
use Drupal\views\Plugin\views\field\FieldPluginBase;
use Drupal\views\ResultRow;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Displays an animal's life stage with species-specific wording.
 *
 * Reads the animal's `animal_stage` value (managed by another module, e.g.
 * farm_breeding) and renders the species-correct label — Calf/Heifer/Cow/Bull/
 * Steer for cattle, Kid/Doeling/Doe/Buck/Wether for goats, etc. The value is
 * not derived here; an empty stage renders blank. Degrades gracefully when the
 * animal_stage field is not present.
 */
#[ViewsField("ranch_life_stage")]
class LifeStage extends FieldPluginBase {

  /**
   * The species resolver.
   */
  protected SpeciesResolver $speciesResolver;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->speciesResolver = $container->get('farm_ranch_ui.species_resolver');
    return $instance;
  }

  /**
   * {@inheritdoc}
   *
   * Computed from the loaded entity — no database column to add.
   */
  public function query() {}

  /**
   * {@inheritdoc}
   */
  public function render(ResultRow $values) {
    $entity = $this->getEntity($values);
    if (!$entity || !$entity->hasField('animal_stage') || $entity->get('animal_stage')->isEmpty()) {
      return '';
    }

    $stage = (string) $entity->get('animal_stage')->value;

    // Resolve the species label row from the animal's breed term (falls back to
    // neutral labels if absent/unresolved).
    $type = '';
    if ($entity->hasField('animal_type') && !$entity->get('animal_type')->isEmpty()) {
      $type = (string) $entity->get('animal_type')->first()->target_id;
    }
    $labels = $this->speciesResolver->getLabelsForType($type);

    $label = $this->speciesResolver->lifeStageLabel($stage, $labels);
    return $label === '' ? '' : ucfirst($label);
  }

}
