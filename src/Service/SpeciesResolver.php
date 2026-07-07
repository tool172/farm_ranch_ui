<?php

declare(strict_types=1);

namespace Drupal\farm_ranch_ui\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\taxonomy\TermInterface;

/**
 * Resolves a route {animal_type} into a species context.
 *
 * The animal_type vocabulary is a two-level hierarchy: species (parent term) →
 * breed (child terms). The route parameter targets a species-level term, but
 * individual animals are tagged with their breed. This service turns the
 * parameter into the full set of taxonomy term IDs to query (species + breeds)
 * plus the species-appropriate display label row.
 *
 * Label tokens (calving, herd, cow, …) are plain data; callers wrap composed,
 * user-facing strings in t() at display time.
 */
class SpeciesResolver {

  /**
   * The animal type vocabulary ID.
   */
  protected const VOCABULARY = 'animal_type';

  /**
   * Species-specific label rows, keyed by canonical species key.
   */
  protected const LABELS = [
    'cattle' => ['birth_event' => 'calving',   'group' => 'herd',  'adult_female' => 'cow', 'adult_male' => 'bull', 'young' => 'calf',   'immature_female' => 'heifer',   'castrated_male' => 'steer'],
    'goats'  => ['birth_event' => 'kidding',   'group' => 'herd',  'adult_female' => 'doe', 'adult_male' => 'buck', 'young' => 'kid',    'immature_female' => 'doeling',  'castrated_male' => 'wether'],
    'sheep'  => ['birth_event' => 'lambing',   'group' => 'flock', 'adult_female' => 'ewe', 'adult_male' => 'ram',  'young' => 'lamb',   'immature_female' => 'ewe lamb', 'castrated_male' => 'wether'],
    'pigs'   => ['birth_event' => 'farrowing', 'group' => 'drove', 'adult_female' => 'sow', 'adult_male' => 'boar', 'young' => 'piglet', 'immature_female' => 'gilt',     'castrated_male' => 'barrow'],
  ];

  /**
   * Neutral fallback label row for unrecognized species.
   */
  protected const FALLBACK_LABELS = [
    'birth_event' => 'birth',
    'group' => 'group',
    'adult_female' => 'female',
    'adult_male' => 'male',
    'young' => 'young',
    'immature_female' => 'young female',
    'castrated_male' => 'castrated male',
  ];

  /**
   * Maps animal_stage values (farm_breeding vocabulary) to label-row keys.
   */
  protected const STAGE_TO_LABEL_KEY = [
    'juvenile' => 'young',
    'immature_female' => 'immature_female',
    'mature_female' => 'adult_female',
    'intact_male' => 'adult_male',
    'castrated_male' => 'castrated_male',
  ];

  /**
   * Maps normalized species term names to a canonical label key.
   */
  protected const SPECIES_ALIASES = [
    'cattle' => 'cattle', 'cow' => 'cattle', 'cows' => 'cattle', 'bovine' => 'cattle',
    'beef' => 'cattle', 'beef cattle' => 'cattle', 'dairy' => 'cattle', 'dairy cattle' => 'cattle',
    'goat' => 'goats', 'goats' => 'goats', 'caprine' => 'goats',
    'sheep' => 'sheep', 'ovine' => 'sheep',
    'pig' => 'pigs', 'pigs' => 'pigs', 'swine' => 'pigs', 'hog' => 'pigs', 'hogs' => 'pigs',
  ];

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Resolves a route parameter into a species context array.
   *
   * Accepts a numeric term ID or a species name/slug. If given a breed (child)
   * term, resolves up to its parent species and flags it via `is_child`.
   *
   * @param string $animal_type
   *   The route {animal_type} parameter.
   *
   * @return array|null
   *   A context array, or NULL if the parameter does not resolve to an
   *   animal_type term. Keys: term, species_tid, child_tids, type_tids, labels,
   *   machine_name, name, is_child.
   */
  public function resolve(string $animal_type): ?array {
    $term = $this->findTerm($animal_type);
    if (!$term) {
      return NULL;
    }

    // Walk up to the top-level species term if a breed was given.
    $species = $term;
    $is_child = FALSE;
    $storage = $this->termStorage();
    while ($parents = $storage->loadParents($species->id())) {
      $species = reset($parents);
      $is_child = TRUE;
    }

    $species_tid = (int) $species->id();
    $child_tids = array_map('intval', array_keys($storage->loadChildren($species_tid)));
    $type_tids = array_merge([$species_tid], $child_tids);

    return [
      'term' => $species,
      'species_tid' => $species_tid,
      'child_tids' => $child_tids,
      'type_tids' => $type_tids,
      'labels' => $this->labelsFor($species->label()),
      'machine_name' => $this->slug($species->label()),
      'name' => $species->label(),
      'is_child' => $is_child,
    ];
  }

  /**
   * Returns TRUE if the parameter resolves to a top-level species term.
   *
   * A breed (child) term returns FALSE — it is not a species dashboard target.
   *
   * @param string $animal_type
   *   The route {animal_type} parameter.
   *
   * @return bool
   *   TRUE if it is a valid top-level animal_type term.
   */
  public function isValidSpecies(string $animal_type): bool {
    $term = $this->findTerm($animal_type);
    if (!$term) {
      return FALSE;
    }
    return empty($this->termStorage()->loadParents($term->id()));
  }

  /**
   * Returns the species label row for an animal_type term, lightweight.
   *
   * Resolves a breed up to its species and returns just the label row (no child
   * term loading), suitable for per-row use in a View. Falls back to the neutral
   * label row when the type cannot be resolved.
   *
   * @param string $animal_type
   *   Numeric term ID or species name/slug.
   *
   * @return array
   *   The species label row.
   */
  public function getLabelsForType(string $animal_type): array {
    $term = $this->findTerm($animal_type);
    if (!$term) {
      return self::FALLBACK_LABELS;
    }
    $species = $term;
    while ($parents = $this->termStorage()->loadParents($species->id())) {
      $species = reset($parents);
    }
    return $this->labelsFor($species->label());
  }

  /**
   * Maps an animal_stage value to the species-specific life-stage label.
   *
   * @param string $stage
   *   An animal_stage value (juvenile, immature_female, mature_female,
   *   intact_male, castrated_male).
   * @param array $labels
   *   A species label row (from resolve() or getLabelsForType()).
   *
   * @return string
   *   The species-specific label (e.g. "cow", "bull", "heifer"), or '' if the
   *   stage is empty/unrecognized.
   */
  public function lifeStageLabel(string $stage, array $labels): string {
    $key = self::STAGE_TO_LABEL_KEY[$stage] ?? NULL;
    return $key !== NULL ? ($labels[$key] ?? '') : '';
  }

  /**
   * Finds an animal_type term by numeric ID or by (normalized) name/slug.
   *
   * @param string $animal_type
   *   Numeric term ID, or a species name/slug (e.g. "cattle", "beef-cattle").
   *
   * @return \Drupal\taxonomy\TermInterface|null
   *   The matching term, or NULL.
   */
  protected function findTerm(string $animal_type): ?TermInterface {
    $storage = $this->termStorage();

    // Numeric: load directly and confirm it is in the animal_type vocabulary.
    if (ctype_digit($animal_type)) {
      /** @var \Drupal\taxonomy\TermInterface|null $term */
      $term = $storage->load($animal_type);
      return ($term && $term->bundle() === self::VOCABULARY) ? $term : NULL;
    }

    // Name/slug: compare normalized names across the vocabulary.
    $target = $this->normalize($animal_type);
    /** @var \Drupal\taxonomy\TermInterface $term */
    foreach ($storage->loadByProperties(['vid' => self::VOCABULARY]) as $term) {
      if ($this->normalize($term->label()) === $target) {
        return $term;
      }
    }
    return NULL;
  }

  /**
   * Returns the species label row for a species term name.
   */
  protected function labelsFor(string $species_name): array {
    $key = self::SPECIES_ALIASES[$this->normalize($species_name)] ?? NULL;
    return $key !== NULL ? self::LABELS[$key] : self::FALLBACK_LABELS;
  }

  /**
   * Normalizes a name for matching: lowercase, separators → spaces, collapsed.
   */
  protected function normalize(string $value): string {
    $value = strtolower(trim($value));
    $value = preg_replace('/[\-_]+/', ' ', $value);
    return preg_replace('/\s+/', ' ', $value);
  }

  /**
   * Builds a URL-friendly slug from a species name (e.g. "Beef Cattle" → "beef-cattle").
   */
  protected function slug(string $value): string {
    return str_replace(' ', '-', $this->normalize($value));
  }

  /**
   * Returns the taxonomy term storage.
   */
  protected function termStorage() {
    return $this->entityTypeManager->getStorage('taxonomy_term');
  }

}
