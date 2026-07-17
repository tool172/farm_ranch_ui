<?php

declare(strict_types=1);

namespace Drupal\farm_ranch_ui\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * Computes server-side data for the species dashboard (summary cards).
 *
 * Every value comes from a real entity query. When a data source is not
 * available, the card renders the em-dash placeholder rather than a fabricated
 * number (per SPEC).
 *
 * Notes for this install:
 *  - Assets have no `status` field; "active" is `archived = 0`.
 *  - There are no weight quantities yet, and animals carry no due-date field,
 *    so Avg daily gain and Expected births render "—". Avg daily gain in
 *    particular is the domain of Phase 5 (Weight & Growth), where it will be
 *    built and validated against real weight data; surfacing an unvalidated
 *    number now would risk being wrong, so Phase 1 shows "—".
 */
class DashboardData {

  use StringTranslationTrait;

  /**
   * Placeholder for an unavailable metric.
   */
  protected const NA = '—';

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected HerdFilter $herdFilter,
  ) {}

  /**
   * Builds the Phase 1 summary cards for a species.
   *
   * @param array $type_tids
   *   Species term ID + child breed term IDs.
   * @param array $labels
   *   The species label row (from SpeciesResolver) for species-correct titles.
   *
   * @return array
   *   A list of cards, each with id, label, value, and optional sub + dot
   *   (status dot color: green|amber|red|blue, or NULL for none).
   */
  public function getCards(array $type_tids, array $labels): array {
    $animal_ids = $this->getActiveAnimalIds($type_tids);

    $birth_event = $labels['birth_event'] ?? 'birth';
    $alerts = $this->getHealthAlertCount($animal_ids);

    return [
      [
        'id' => 'total_head',
        'label' => $this->t('Total head'),
        'value' => count($animal_ids),
        'sub' => $this->t('Active animals'),
        'dot' => 'green',
      ],
      [
        'id' => 'health_alerts',
        'label' => $this->t('Health alerts'),
        'value' => $alerts,
        'sub' => $alerts > 0 ? $this->t('Need attention') : $this->t('All clear'),
        'dot' => $alerts > 0 ? 'red' : 'green',
      ],
      // Avg daily gain is appended by DashboardController::view() from live
      // weight data (WeightData), so no placeholder card here.
      [
        'id' => 'expected_births',
        'label' => $this->t('Expected @events', ['@events' => $birth_event . 's']),
        'value' => $this->getExpectedBirths($animal_ids),
        'sub' => NULL,
        'dot' => NULL,
      ],
    ];
  }

  /**
   * Returns the IDs of active animals in the given species/breed term set.
   *
   * @param array $type_tids
   *   Species + breed term IDs.
   *
   * @return array
   *   Animal asset IDs.
   */
  protected function getActiveAnimalIds(array $type_tids): array {
    if (empty($type_tids)) {
      return [];
    }
    $query = $this->entityTypeManager->getStorage('asset')->getQuery()
      ->condition('type', 'animal')
      ->condition('archived', 0)
      ->condition('animal_type', $type_tids, 'IN')
      ->accessCheck(TRUE);
    $this->herdFilter->applyOnFarm($query);
    return $query->execute();
  }

  /**
   * Builds the active herd composition box (bulls / cows / calves).
   *
   * Cow breeding status comes from each cow's most recent breeding log
   * (breeding_lifecycle_status): pregnant = "pregnant"; exposed = "bred" or
   * "pending_check"; open = "open"/"calved"/"aborted" or no breeding log. If no
   * breeding logs exist (e.g. farm_breeding absent), cows fall through to open.
   *
   * @param array $type_tids
   *   Species + breed term IDs.
   * @param array $labels
   *   The species label row (for species-correct, pluralized wording).
   *
   * @return array
   *   Counts and display labels for the composition box.
   */
  public function getComposition(array $type_tids, array $labels): array {
    $cow_ids = $this->animalIdsByStage($type_tids, 'mature_female');

    $pregnant = $open = $exposed = 0;
    foreach ($cow_ids as $cow_id) {
      $status = $this->latestBreedingStatus((int) $cow_id);
      if ($status === 'pregnant') {
        $pregnant++;
      }
      elseif ($status === 'bred' || $status === 'pending_check') {
        $exposed++;
      }
      else {
        $open++;
      }
    }

    return [
      'bull_label' => ucfirst($this->plural($labels['adult_male'] ?? 'male')),
      'bulls' => count($this->animalIdsByStage($type_tids, 'intact_male')),
      'cow_label' => ucfirst($this->plural($labels['adult_female'] ?? 'female')),
      'cows' => count($cow_ids),
      'pregnant' => $pregnant,
      'open' => $open,
      'exposed' => $exposed,
      'calf_label' => ucfirst($this->plural($labels['young'] ?? 'young')),
      'calves' => count($this->animalIdsByStage($type_tids, 'juvenile')),
    ];
  }

  /**
   * Returns active animal IDs in the species matching a given animal_stage.
   */
  protected function animalIdsByStage(array $type_tids, string $stage): array {
    if (empty($type_tids)) {
      return [];
    }
    $query = $this->entityTypeManager->getStorage('asset')->getQuery()
      ->condition('type', 'animal')
      ->condition('archived', 0)
      ->condition('animal_type', $type_tids, 'IN')
      ->condition('animal_stage', $stage)
      ->accessCheck(TRUE);
    $this->herdFilter->applyOnFarm($query);
    return $query->execute();
  }

  /**
   * Returns a cow's most recent breeding lifecycle status, or NULL.
   */
  protected function latestBreedingStatus(int $cow_id): ?string {
    $ids = $this->entityTypeManager->getStorage('log')->getQuery()
      ->condition('type', 'breeding')
      ->condition('asset', $cow_id)
      ->sort('timestamp', 'DESC')
      ->range(0, 1)
      ->accessCheck(TRUE)
      ->execute();
    if (empty($ids)) {
      return NULL;
    }
    $log = $this->entityTypeManager->getStorage('log')->load(reset($ids));
    return ($log && $log->hasField('breeding_lifecycle_status'))
      ? $log->get('breeding_lifecycle_status')->value
      : NULL;
  }

  /**
   * Simple pluralizer for life-stage labels (calf → calves, else +s).
   */
  protected function plural(string $word): string {
    return str_ends_with($word, 'f') ? substr($word, 0, -1) . 'ves' : $word . 's';
  }

  /**
   * Builds the fields & pastures panel: active location land assets with the
   * current head count of this species at each.
   *
   * Counts come from each animal's current `location` (which farmOS derives
   * from movement logs); animals with no location are tallied as "unassigned".
   *
   * @param array $type_tids
   *   Species + breed term IDs.
   *
   * @return array
   *   ['pastures' => [['id','name','land_type','count'], ...], 'unassigned' => int].
   */
  public function getFields(array $type_tids): array {
    $asset_storage = $this->entityTypeManager->getStorage('asset');

    $land_ids = $asset_storage->getQuery()
      ->condition('type', 'land')
      ->condition('archived', 0)
      ->condition('is_location', 1)
      ->accessCheck(TRUE)
      ->sort('name')
      ->execute();

    $pastures = [];
    foreach ($asset_storage->loadMultiple($land_ids) as $land) {
      $wkt = $land->get('intrinsic_geometry')->isEmpty() ? NULL : $land->get('intrinsic_geometry')->value;
      $pastures[$land->id()] = [
        'id' => $land->id(),
        'name' => $land->label(),
        'land_type' => $land->get('land_type')->value ?? '',
        'count' => 0,
        'bulls' => 0,
        'cows' => 0,
        'calves' => 0,
        'acres' => $this->acres($wkt),
        'wkt' => $wkt,
      ];
    }

    $unassigned = 0;
    $animal_ids = $this->getActiveAnimalIds($type_tids);
    if (!empty($animal_ids)) {
      $stage_bucket = [
        'intact_male' => 'bulls',
        'mature_female' => 'cows',
        'juvenile' => 'calves',
      ];
      foreach ($asset_storage->loadMultiple($animal_ids) as $animal) {
        $stage = $animal->hasField('animal_stage') ? $animal->get('animal_stage')->value : NULL;
        $bucket = $stage_bucket[$stage] ?? NULL;
        $located = FALSE;
        foreach ($animal->get('location') as $ref) {
          if (isset($pastures[$ref->target_id])) {
            $pastures[$ref->target_id]['count']++;
            if ($bucket !== NULL) {
              $pastures[$ref->target_id][$bucket]++;
            }
            $located = TRUE;
          }
        }
        if (!$located) {
          $unassigned++;
        }
      }
    }

    return [
      'pastures' => array_values($pastures),
      'unassigned' => $unassigned,
    ];
  }

  /**
   * Loads this species' active animals that have no current location.
   *
   * Mirrors the "unassigned" tally in getFields(): an animal counts as located
   * only when one of its current `location` references is an active location
   * land asset. Keyed by asset id for convenient form use.
   *
   * @param array $type_tids
   *   Species + breed term IDs.
   *
   * @return \Drupal\asset\Entity\AssetInterface[]
   *   Unlocated animal assets, keyed by id.
   */
  public function getUnlocatedAnimals(array $type_tids): array {
    $asset_storage = $this->entityTypeManager->getStorage('asset');
    $location_ids = $asset_storage->getQuery()
      ->condition('type', 'land')
      ->condition('archived', 0)
      ->condition('is_location', 1)
      ->accessCheck(TRUE)
      ->execute();
    $location_set = array_flip($location_ids);

    $unlocated = [];
    $animal_ids = $this->getActiveAnimalIds($type_tids);
    foreach ($asset_storage->loadMultiple($animal_ids) as $animal) {
      $located = FALSE;
      foreach ($animal->get('location') as $ref) {
        if (isset($location_set[$ref->target_id])) {
          $located = TRUE;
          break;
        }
      }
      if (!$located) {
        $unlocated[(int) $animal->id()] = $animal;
      }
    }
    return $unlocated;
  }

  /**
   * Lists the herd (group) assets this species' active animals belong to.
   *
   * A "herd" is a farmOS group asset; membership comes from each animal's
   * current `group` field. Used to offer a herd-aware move: moving the group
   * moves every member in one movement log.
   *
   * @param array $type_tids
   *   Species + breed term IDs.
   *
   * @return array<int, array{id:int,name:string,head:int}>
   *   Herd groups with this species' head count, most-populous first.
   */
  public function getHerdGroups(array $type_tids): array {
    $asset_storage = $this->entityTypeManager->getStorage('asset');
    $groups = [];
    foreach ($asset_storage->loadMultiple($this->getActiveAnimalIds($type_tids)) as $animal) {
      if (!$animal->hasField('group')) {
        continue;
      }
      foreach ($animal->get('group') as $ref) {
        $group = $ref->entity;
        if (!$group || !$group->get('archived')->isEmpty() && $group->get('archived')->value) {
          continue;
        }
        $gid = (int) $group->id();
        $groups[$gid] ??= ['id' => $gid, 'name' => $group->label(), 'head' => 0];
        $groups[$gid]['head']++;
      }
    }
    uasort($groups, fn($a, $b) => $b['head'] <=> $a['head']);
    return array_values($groups);
  }

  /**
   * Computes the geodesic area of a WKT geometry in acres.
   *
   * Uses the spherical-excess formula on the polygon's lat/lon rings (farmOS
   * stores geometry in EPSG:4326). Returns NULL for non-area geometries (points,
   * lines) — those render as "—".
   *
   * @param string|null $wkt
   *   The geometry WKT, or NULL.
   *
   * @return float|null
   *   Area in acres, or NULL if the geometry has no area.
   */
  protected function acres(?string $wkt): ?float {
    if (empty($wkt)) {
      return NULL;
    }
    $geom = \Drupal::service('geofield.geophp')->load($wkt);
    if (!$geom) {
      return NULL;
    }
    $type = $geom->geometryType();
    $sqm = 0.0;
    if ($type === 'Polygon') {
      $sqm = $this->polygonAreaSqM($geom);
    }
    elseif ($type === 'MultiPolygon') {
      foreach ($geom->getComponents() as $poly) {
        $sqm += $this->polygonAreaSqM($poly);
      }
    }
    else {
      return NULL;
    }
    return $sqm > 0 ? round($sqm / 4046.8564224, 1) : NULL;
  }

  /**
   * Geodesic area of a polygon (exterior ring minus holes), in square metres.
   */
  protected function polygonAreaSqM($polygon): float {
    $rings = $polygon->getComponents();
    if (empty($rings)) {
      return 0.0;
    }
    $area = abs($this->ringAreaSqM($rings[0]));
    for ($i = 1, $n = count($rings); $i < $n; $i++) {
      $area -= abs($this->ringAreaSqM($rings[$i]));
    }
    return max(0.0, $area);
  }

  /**
   * Spherical-excess area of a single lat/lon ring, in square metres.
   */
  protected function ringAreaSqM($ring): float {
    $points = $ring->getComponents();
    $count = count($points);
    if ($count < 3) {
      return 0.0;
    }
    $radius = 6378137.0;
    $area = 0.0;
    for ($i = 0; $i < $count; $i++) {
      $p1 = $points[$i];
      $p2 = $points[($i + 1) % $count];
      $area += deg2rad($p2->x() - $p1->x())
        * (2 + sin(deg2rad($p1->y())) + sin(deg2rad($p2->y())));
    }
    return $area * $radius * $radius / 2.0;
  }

  /**
   * Counts open (pending) medical/observation logs for the given animals.
   *
   * @param array $animal_ids
   *   Animal asset IDs.
   *
   * @return int
   *   Number of pending health logs referencing these animals.
   */
  protected function getHealthAlertCount(array $animal_ids): int {
    if (empty($animal_ids)) {
      return 0;
    }
    return (int) $this->entityTypeManager->getStorage('log')->getQuery()
      ->condition('type', ['medical', 'observation'], 'IN')
      ->condition('status', 'pending')
      ->condition('asset', array_values($animal_ids), 'IN')
      ->accessCheck(TRUE)
      ->count()
      ->execute();
  }

  /**
   * Expected upcoming births for the herd.
   *
   * Animals carry no due-date/pregnancy field on this install, so there is no
   * source for this metric in Phase 1. (It could later be derived from
   * farm_breeding breeding logs.) Returns "—".
   *
   * @param array $animal_ids
   *   Animal asset IDs.
   *
   * @return string
   *   The em-dash placeholder.
   */
  protected function getExpectedBirths(array $animal_ids): string {
    return self::NA;
  }

}
