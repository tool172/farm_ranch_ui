<?php

declare(strict_types=1);

namespace Drupal\farm_ranch_ui\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\asset\Entity\AssetInterface;

/**
 * Computes the breeding workflow boxes for a species.
 *
 * Five boxes, species-generic (reads farm_breeding's already-computed log
 * data). All operate over the animal assets of one species (+ its breeds):
 *
 *  - ready_to_breed : immature females old enough, never bred (first-calf
 *                     heifers; flagged "breeding ready" by age).
 *  - breeding       : everyone currently bred but not yet checked.
 *  - preg_checking  : bred animals whose preg-check date has arrived (optional).
 *  - calving        : bred/pregnant animals inside their due-date window.
 *  - weaning        : juveniles old enough to wean.
 *
 * Counts/lists are returned as animal asset ids (the dams), so the table below
 * the boxes is uniform.
 */
class BreedingData {

  /**
   * Default breeding-eligible age per normalised species (days).
   */
  protected const BREEDING_AGE_DAYS = [
    'cattle' => 420,
    'dairy_cattle' => 390,
    'sheep' => 240,
    'goat' => 270,
    'pig' => 220,
    'horse' => 730,
    '_default' => 420,
  ];

  /**
   * Default weaning age per normalised species (days).
   */
  protected const WEANING_AGE_DAYS = [
    'cattle' => 205,
    'dairy_cattle' => 60,
    'sheep' => 60,
    'goat' => 75,
    'pig' => 21,
    'horse' => 150,
    '_default' => 205,
  ];

  /**
   * Breeding lifecycle states that mean "bred, outcome not yet resolved".
   */
  protected const BRED_UNRESOLVED = ['bred', 'pending_check'];

  /**
   * Breeding lifecycle states from which a birth can still happen.
   */
  protected const PRE_BIRTH = ['bred', 'pending_check', 'pregnant'];

  /**
   * Days before the expected due date that an animal enters the calving box.
   */
  protected const CALVING_WINDOW_DAYS = 21;

  /**
   * Default and allowed look-ahead windows for the Expected calvings card.
   */
  public const CALVING_HORIZON_DEFAULT = 30;
  public const CALVING_HORIZON_OPTIONS = [21, 30, 45, 60];

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected TimeInterface $time,
    protected ModuleHandlerInterface $moduleHandler,
    protected ConfigFactoryInterface $configFactory,
    protected HerdFilter $herdFilter,
  ) {}

  /**
   * Builds the five workflow boxes for a species.
   *
   * @param array $type_tids
   *   Animal type term ids (species + child breeds).
   * @param string $species_key
   *   Normalised species key (e.g. 'cattle') for the age thresholds.
   *
   * @return array
   *   Keyed by box id => ['count' => int, 'ids' => int[] of animal asset ids].
   */
  public function getBoxes(array $type_tids, string $species_key = 'cattle'): array {
    $empty = ['count' => 0, 'ids' => []];
    $boxes = [
      'ready_to_breed' => $empty,
      'breeding' => $empty,
      'preg_checking' => $empty,
      'calving' => $empty,
      'weaning' => $empty,
    ];
    if (empty($type_tids) || !$this->moduleHandler->moduleExists('farm_breeding')) {
      return $boxes;
    }

    $now = $this->time->getRequestTime();
    $asset_storage = $this->entityTypeManager->getStorage('asset');
    $log_storage = $this->entityTypeManager->getStorage('log');

    // All active animals of this species (+ breeds) still in the herd.
    $animal_query = $asset_storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('type', 'animal')
      ->condition('archived', 0)
      ->condition('animal_type', $type_tids, 'IN');
    $this->herdFilter->applyOnFarm($animal_query);
    $animal_ids = $animal_query->execute();
    if (empty($animal_ids)) {
      return $boxes;
    }
    $animal_ids = array_map('intval', array_values($animal_ids));

    // Animals that already have a breeding log (so heifers that have been bred
    // are excluded from "ready to breed").
    $bred_animal_ids = $this->animalsWithBreedingLog($log_storage, $animal_ids);

    // --- Age-gated boxes (over the animals directly) --------------------- //
    $breeding_age = $this->getBreedingAgeDays($species_key);
    $weaning_age = $this->getWeaningAgeDays($species_key);

    // Ready to breed: immature_female, old enough, never bred.
    $ready_query = $asset_storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('type', 'animal')
      ->condition('archived', 0)
      ->condition('animal_type', $type_tids, 'IN')
      ->condition('animal_stage', 'immature_female')
      ->exists('birthdate')
      ->condition('birthdate', $now - $breeding_age * 86400, '<=')
      ->sort('birthdate', 'ASC');
    $this->herdFilter->applyOnFarm($ready_query);
    $ready = $ready_query->execute();
    $ready = array_diff(array_map('intval', array_values($ready)), $bred_animal_ids);
    $boxes['ready_to_breed'] = $this->box(array_values($ready));

    // Weaning: juveniles old enough.
    $weaning_query = $asset_storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('type', 'animal')
      ->condition('archived', 0)
      ->condition('animal_type', $type_tids, 'IN')
      ->condition('animal_stage', 'juvenile')
      ->exists('birthdate')
      ->condition('birthdate', $now - $weaning_age * 86400, '<=')
      ->sort('birthdate', 'ASC');
    $this->herdFilter->applyOnFarm($weaning_query);
    $weaning = $weaning_query->execute();
    $boxes['weaning'] = $this->box(array_map('intval', array_values($weaning)));

    // --- Breeding-log boxes --------------------------------------------- //
    // Breeding: bred, not yet resolved.
    $breeding_logs = $log_storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('type', 'breeding')
      ->condition('breeding_lifecycle_status', self::BRED_UNRESOLVED, 'IN')
      ->condition('asset', $animal_ids, 'IN')
      ->execute();
    $boxes['breeding'] = $this->box($this->damIds($log_storage, $breeding_logs, $animal_ids));

    // Preg checking: bred + check date arrived (optional step).
    $check_logs = $log_storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('type', 'breeding')
      ->condition('breeding_lifecycle_status', self::BRED_UNRESOLVED, 'IN')
      ->exists('breeding_check_due_date')
      ->condition('breeding_check_due_date', $now, '<=')
      ->condition('asset', $animal_ids, 'IN')
      ->execute();
    $boxes['preg_checking'] = $this->box($this->damIds($log_storage, $check_logs, $animal_ids));

    // Calving: pre-birth states inside the due window.
    $calving_logs = $log_storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('type', 'breeding')
      ->condition('breeding_lifecycle_status', self::PRE_BIRTH, 'IN')
      ->exists('breeding_due_date')
      ->condition('breeding_due_date', $now + self::CALVING_WINDOW_DAYS * 86400, '<=')
      ->condition('asset', $animal_ids, 'IN')
      ->execute();
    $boxes['calving'] = $this->box($this->damIds($log_storage, $calving_logs, $animal_ids));

    return $boxes;
  }

  /**
   * Expected calvings: pre-birth dams that carry a projected due date.
   *
   * Same source as the Calving workflow box, but forward-looking (no 21-day
   * window) and carrying each dam's due date so the caller can show the ear tag
   * and days-until-due. One row per dam, soonest due first; negative days means
   * the projected date has passed with no birth recorded yet (overdue).
   *
   * @param array $type_tids
   *   Animal type term ids (species + child breeds).
   * @param int|null $horizon_days
   *   Only include dams due within this many days (overdue dams are always
   *   included). NULL uses the configured look-ahead window.
   *
   * @return array<int, array{id:int,tag:?string,name:string,label:string,url:string,due:int,days:int}>
   */
  public function expectedCalvings(array $type_tids, ?int $horizon_days = NULL): array {
    if (empty($type_tids) || !$this->moduleHandler->moduleExists('farm_breeding')) {
      return [];
    }
    $horizon_days ??= $this->getCalvingHorizonDays();
    $now = $this->time->getRequestTime();
    $asset_storage = $this->entityTypeManager->getStorage('asset');
    $log_storage = $this->entityTypeManager->getStorage('log');

    $animal_query = $asset_storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('type', 'animal')
      ->condition('archived', 0)
      ->condition('animal_type', $type_tids, 'IN');
    $this->herdFilter->applyOnFarm($animal_query);
    $animal_ids = array_map('intval', array_values($animal_query->execute()));
    if (empty($animal_ids)) {
      return [];
    }
    $allowed = array_flip($animal_ids);

    $log_ids = $log_storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('type', 'breeding')
      ->condition('breeding_lifecycle_status', self::PRE_BIRTH, 'IN')
      ->exists('breeding_due_date')
      ->condition('breeding_due_date', $now + $horizon_days * 86400, '<=')
      ->condition('asset', $animal_ids, 'IN')
      ->sort('breeding_due_date', 'ASC')
      ->execute();
    if (empty($log_ids)) {
      return [];
    }

    $rows = [];
    foreach ($log_storage->loadMultiple($log_ids) as $log) {
      $due = (int) $log->get('breeding_due_date')->value;
      foreach ($log->get('asset')->referencedEntities() as $asset) {
        $aid = (int) $asset->id();
        // One row per dam; logs are sorted soonest-first, so keep the earliest.
        if ($asset->bundle() !== 'animal' || !isset($allowed[$aid]) || isset($rows[$aid])) {
          continue;
        }
        $tag = $this->earTag($asset);
        $name = (string) $asset->label();
        $rows[$aid] = [
          'id' => $aid,
          'tag' => $tag,
          'name' => $name,
          'label' => $tag ?? $name,
          'url' => $asset->toUrl()->toString(),
          'due' => $due,
          'days' => (int) ceil(($due - $now) / 86400),
        ];
      }
    }
    return array_values($rows);
  }

  /**
   * The configured Expected calvings look-ahead window (days).
   *
   * Falls back to the default when unset or not one of the allowed options.
   */
  public function getCalvingHorizonDays(): int {
    $value = (int) ($this->configFactory->get('farm_ranch_ui.settings')->get('calving_horizon_days') ?? 0);
    return in_array($value, self::CALVING_HORIZON_OPTIONS, TRUE) ? $value : self::CALVING_HORIZON_DEFAULT;
  }

  /**
   * The animal's primary ear-tag id, or NULL.
   */
  protected function earTag($asset): ?string {
    if ($asset->hasField('id_tag') && !$asset->get('id_tag')->isEmpty()) {
      $item = $asset->get('id_tag')->first();
      $id = $item ? trim((string) $item->id) : '';
      return $id !== '' ? $id : NULL;
    }
    return NULL;
  }

  /**
   * The age threshold (days) at which a heifer is flagged "breeding ready".
   *
   * Reads the per-site override from farm_ranch_ui.settings, falling back to the
   * built-in per-species default.
   */
  public function getBreedingAgeDays(string $species_key = 'cattle'): int {
    return $this->configuredAge('breeding_age_days', $species_key)
      ?? (self::BREEDING_AGE_DAYS[$species_key] ?? self::BREEDING_AGE_DAYS['_default']);
  }

  /**
   * The age threshold (days) at which a juvenile is old enough to wean.
   */
  public function getWeaningAgeDays(string $species_key = 'cattle'): int {
    return $this->configuredAge('weaning_age_days', $species_key)
      ?? (self::WEANING_AGE_DAYS[$species_key] ?? self::WEANING_AGE_DAYS['_default']);
  }

  /**
   * The configured age (days) for a species, or NULL if not set.
   */
  protected function configuredAge(string $setting, string $species_key): ?int {
    $map = $this->configFactory->get('farm_ranch_ui.settings')->get($setting) ?? [];
    return isset($map[$species_key]) ? (int) $map[$species_key] : NULL;
  }

  /**
   * Breeding-eligible age (days) for a given animal, resolved from its species.
   *
   * Used by the "Breeding ready" tag, which has only the animal in hand.
   */
  public function getBreedingAgeForAnimal(AssetInterface $asset): int {
    return $this->getBreedingAgeDays($this->speciesKeyForAnimal($asset));
  }

  /**
   * Resolves an animal's normalised species key from its animal_type term.
   */
  public function speciesKeyForAnimal(AssetInterface $asset): string {
    if (!$asset->hasField('animal_type') || $asset->get('animal_type')->isEmpty()) {
      return '_default';
    }
    $term = $asset->get('animal_type')->entity;
    if ($term === NULL) {
      return '_default';
    }
    // Prefer the top-level (species) parent term's name over a breed name.
    $name = $term->label();
    $term_storage = $this->entityTypeManager->getStorage('taxonomy_term');
    $parents = $term_storage->loadParents($term->id());
    if (!empty($parents)) {
      $name = reset($parents)->label();
    }
    return $this->normalizeSpeciesKey($name);
  }

  /**
   * Normalises a species/breed term name to a settings key (cattle, goat, ...).
   */
  public function normalizeSpeciesKey(string $name): string {
    $name = strtolower($name);
    return match (TRUE) {
      str_contains($name, 'dairy') => 'dairy_cattle',
      str_contains($name, 'cattle') || str_contains($name, 'cow') => 'cattle',
      str_contains($name, 'sheep') => 'sheep',
      str_contains($name, 'goat') => 'goat',
      str_contains($name, 'pig') || str_contains($name, 'hog') => 'pig',
      str_contains($name, 'horse') => 'horse',
      default => '_default',
    };
  }

  /**
   * Builds a box payload from a list of asset ids.
   */
  protected function box(array $ids): array {
    $ids = array_values(array_unique(array_map('intval', $ids)));
    return ['count' => count($ids), 'ids' => $ids];
  }

  /**
   * Animal ids referenced by any breeding log (any state).
   */
  protected function animalsWithBreedingLog($log_storage, array $animal_ids): array {
    $ids = $log_storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'breeding')
      ->condition('asset', $animal_ids, 'IN')
      ->execute();
    return $this->damIds($log_storage, $ids, $animal_ids);
  }

  /**
   * Resolves breeding log ids to their referenced animal (dam) asset ids,
   * limited to the given species animal id set.
   */
  protected function damIds($log_storage, array $log_ids, array $animal_ids): array {
    if (empty($log_ids)) {
      return [];
    }
    $allowed = array_flip(array_map('intval', $animal_ids));
    $dams = [];
    foreach ($log_storage->loadMultiple($log_ids) as $log) {
      foreach ($log->get('asset')->referencedEntities() as $asset) {
        if ($asset->bundle() === 'animal' && isset($allowed[(int) $asset->id()])) {
          $dams[(int) $asset->id()] = (int) $asset->id();
        }
      }
    }
    return array_values($dams);
  }

}
