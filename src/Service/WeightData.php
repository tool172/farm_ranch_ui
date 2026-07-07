<?php

declare(strict_types=1);

namespace Drupal\farm_ranch_ui\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Reads animal weights and derives average daily gain (ADG).
 *
 * Weights live as quantity entities (measure = weight, a fraction value + units
 * term) attached to logs via the `quantity` field. There is no weight log type
 * or helper service, so weight history = weight-quantities on logs that
 * reference the animal, newest first.
 *
 * ADG is computed from an animal's two most recent weigh-ins:
 *   (latest weight − previous weight) / days between.
 */
class WeightData {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected HerdFilter $herdFilter,
  ) {}

  /**
   * An animal's weigh-ins, newest first.
   *
   * @return array
   *   List of ['timestamp' => int, 'value' => float, 'units' => string].
   */
  public function getWeights(int $asset_id, int $limit = 20): array {
    $log_storage = $this->entityTypeManager->getStorage('log');
    $ids = $log_storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('asset', $asset_id)
      ->condition('status', 'done')
      ->condition('quantity.entity.measure', 'weight')
      ->sort('timestamp', 'DESC')
      ->range(0, $limit)
      ->execute();
    if (empty($ids)) {
      return [];
    }
    $weights = [];
    foreach ($log_storage->loadMultiple($ids) as $log) {
      foreach ($log->get('quantity')->referencedEntities() as $quantity) {
        if ($quantity->get('measure')->value !== 'weight' || $quantity->get('value')->isEmpty()) {
          continue;
        }
        $value = $quantity->get('value')->first()->getValue();
        $denominator = max(1, (float) ($value['denominator'] ?? 1));
        $weights[] = [
          'timestamp' => (int) $log->get('timestamp')->value,
          'value' => (float) ($value['numerator'] ?? 0) / $denominator,
          'units' => $quantity->get('units')->entity?->label() ?? '',
        ];
        // One weight per log is enough.
        break;
      }
    }
    return $weights;
  }

  /**
   * Latest weight, ADG and last-weighed date for an animal.
   *
   * @return array
   *   ['latest' => float|null, 'units' => string, 'adg' => float|null,
   *    'last_weighed' => int|null].
   */
  public function getAnimalSummary(int $asset_id): array {
    $weights = $this->getWeights($asset_id, 2);
    if (empty($weights)) {
      return ['latest' => NULL, 'units' => '', 'adg' => NULL, 'last_weighed' => NULL];
    }
    $latest = $weights[0];
    $adg = NULL;
    if (count($weights) >= 2) {
      $days = ($weights[0]['timestamp'] - $weights[1]['timestamp']) / 86400;
      if ($days > 0) {
        $adg = round(($weights[0]['value'] - $weights[1]['value']) / $days, 2);
      }
    }
    return [
      'latest' => round($latest['value'], 1),
      'units' => $latest['units'],
      'adg' => $adg,
      'last_weighed' => $latest['timestamp'],
    ];
  }

  /**
   * Herd-level weight summary for a species.
   *
   * @param array $type_tids
   *   Animal type term ids (species + breeds).
   *
   * @return array
   *   ['count_weighed' => int, 'avg_weight' => float|null,
   *    'avg_adg' => float|null, 'units' => string].
   */
  public function getHerdSummary(array $type_tids): array {
    $empty = ['count_weighed' => 0, 'avg_weight' => NULL, 'avg_adg' => NULL, 'units' => ''];
    if (empty($type_tids)) {
      return $empty;
    }
    $query = $this->entityTypeManager->getStorage('asset')->getQuery()
      ->accessCheck(TRUE)
      ->condition('type', 'animal')
      ->condition('archived', 0)
      ->condition('animal_type', $type_tids, 'IN');
    $this->herdFilter->applyOnFarm($query);
    $animal_ids = $query->execute();
    if (empty($animal_ids)) {
      return $empty;
    }
    $sum_weight = 0.0;
    $n_weight = 0;
    $sum_adg = 0.0;
    $n_adg = 0;
    $units = '';
    foreach ($animal_ids as $id) {
      $summary = $this->getAnimalSummary((int) $id);
      if ($summary['latest'] !== NULL) {
        $sum_weight += $summary['latest'];
        $n_weight++;
        $units = $units ?: $summary['units'];
      }
      if ($summary['adg'] !== NULL) {
        $sum_adg += $summary['adg'];
        $n_adg++;
      }
    }
    return [
      'count_weighed' => $n_weight,
      'avg_weight' => $n_weight ? round($sum_weight / $n_weight, 1) : NULL,
      'avg_adg' => $n_adg ? round($sum_adg / $n_adg, 2) : NULL,
      'units' => $units,
    ];
  }

}
