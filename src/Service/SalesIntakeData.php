<?php

declare(strict_types=1);

namespace Drupal\farm_ranch_ui\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;

/**
 * Sales & Intake data (farm_ranch_ui Phase 6).
 *
 * The animal/headcount layer over farmOS disposition + logs. Money stays in
 * farm_financial_mgmt; for each sale/purchase this looks *across* via the
 * financial_line.asset link (Option B, bridged) to show the dollars or flag it
 * as unpriced. All bridge access is guarded by moduleExists — the panel works
 * standalone, the $ columns just degrade.
 *
 * Date authority (ratified fork 8d): a sale/purchase is dated by its linked
 * financial transaction when one exists; otherwise the best available fallback
 * (death log timestamp, birth date, or the asset's changed/created time), and
 * those rows are marked approximate.
 */
class SalesIntakeData {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected TimeInterface $time,
    protected ModuleHandlerInterface $moduleHandler,
    protected ConfigFactoryInterface $configFactory,
    protected HerdFilter $herdFilter,
  ) {}

  /**
   * The herd-change reconciliation for a year.
   *
   * opening + born + purchased − sold − died = closing. Closing is the current
   * on-farm head (for the current year); opening is derived from closing and
   * the year's flows so the reconciliation always balances. Leased in/out are
   * reported separately (no ownership change).
   */
  public function summary(?array $type_tids, int $year): array {
    $born = count($this->births($type_tids, $year));
    $purchased = $this->intake($type_tids, $year);
    $sold = $this->sales($type_tids, $year);
    $died = count($this->deaths($type_tids, $year));
    $closing = $this->onFarmCount($type_tids);

    $purchased_n = count($purchased);
    $sold_n = count($sold);
    $opening = $closing - $born - $purchased_n + $sold_n + $died;
    $unpriced = count(array_filter($sold, fn($r) => !$r['priced']))
      + count(array_filter($purchased, fn($r) => !$r['priced']));

    return [
      'year' => $year,
      'opening' => $opening,
      'born' => $born,
      'purchased' => $purchased_n,
      'sold' => $sold_n,
      'died' => $died,
      'closing' => $closing,
      'net' => $closing - $opening,
      'leased_in' => $this->dispositionCount($type_tids, 'leased_in'),
      'leased_out' => $this->dispositionCount($type_tids, 'leased_out'),
      'unpriced' => $unpriced,
    ];
  }

  /**
   * Animals sold in the year (disposition = sold, sale date in range).
   *
   * @return array<int, array{id:int,label:string,tag:?string,url:string,date:string,priced:bool,amount:?string,approx:bool}>
   */
  public function sales(?array $type_tids, int $year, bool $with_margin = FALSE): array {
    [$start, $end] = $this->yearBounds($year);
    $storage = $this->entityTypeManager->getStorage('asset');
    $query = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'animal')
      ->condition('disposition', 'sold');
    if (!empty($type_tids)) {
      $query->condition('animal_type', $type_tids, 'IN');
    }
    $rows = [];
    foreach ($storage->loadMultiple($query->execute()) as $animal) {
      $aid = (int) $animal->id();
      $fin = $this->financialLine($aid, 'income');
      $date = $fin['date'] ?? date('Y-m-d', (int) $animal->get('changed')->value);
      $ts = strtotime((string) $date);
      if ($ts < $start || $ts > $end) {
        continue;
      }
      $row = [
        'id' => $aid,
        'label' => $animal->label(),
        'tag' => $this->tag($animal),
        'url' => $animal->toUrl()->toString(),
        'date' => substr((string) $date, 0, 10),
        'priced' => $fin !== NULL,
        'amount' => $fin ? number_format($fin['amount'], 2) : NULL,
        'approx' => $fin === NULL,
        'margin' => NULL,
        'margin_negative' => FALSE,
      ];
      // Margin = sale income − running cost to date (only for priced sales, and
      // only when the financial running-cost service is available).
      if ($with_margin && $fin !== NULL) {
        $cost = $this->runningCost($aid, $start, min($ts, $end), $type_tids);
        if ($cost !== NULL) {
          $margin = $fin['amount'] - $cost;
          $row['margin'] = number_format($margin, 2);
          $row['margin_negative'] = $margin < 0;
        }
      }
      $rows[] = $row;
    }
    usort($rows, fn($a, $b) => strcmp($b['date'], $a['date']));
    return $rows;
  }

  /**
   * Per-animal running cost over a period, via farm_financial_mgmt (or NULL).
   */
  protected function runningCost(int $aid, int $start, int $end, ?array $type_tids): ?float {
    if (!$this->moduleHandler->moduleExists('farm_financial_mgmt')) {
      return NULL;
    }
    try {
      $rc = \Drupal::service('farm_financial_mgmt.running_cost_calculator')
        ->getRunningCost($aid, $start, $end, NULL, $type_tids);
      return (float) ($rc['running_cost'] ?? 0);
    }
    catch (\Throwable $e) {
      return NULL;
    }
  }

  /**
   * Animals brought in (purchased/acquired) in the year.
   *
   * Intake = animals created in the year that were NOT born on farm (no birth
   * log). Priced when a financial expense line references the animal.
   *
   * @return array<int, array{id:int,label:string,tag:?string,url:string,date:string,priced:bool,amount:?string,approx:bool}>
   */
  public function intake(?array $type_tids, int $year): array {
    [$start, $end] = $this->yearBounds($year);
    $storage = $this->entityTypeManager->getStorage('asset');
    $query = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'animal')
      ->condition('created', $start, '>=')
      ->condition('created', $end, '<=');
    if (!empty($type_tids)) {
      $query->condition('animal_type', $type_tids, 'IN');
    }
    $born_ids = $this->bornAnimalIds($type_tids, $year);
    $rows = [];
    foreach ($storage->loadMultiple($query->execute()) as $animal) {
      $aid = (int) $animal->id();
      if (isset($born_ids[$aid])) {
        continue;
      }
      $fin = $this->financialLine($aid, 'expense');
      $date = $fin['date'] ?? date('Y-m-d', (int) $animal->get('created')->value);
      $rows[] = [
        'id' => $aid,
        'label' => $animal->label(),
        'tag' => $this->tag($animal),
        'url' => $animal->toUrl()->toString(),
        'date' => substr((string) $date, 0, 10),
        'priced' => $fin !== NULL,
        'amount' => $fin ? number_format($fin['amount'], 2) : NULL,
        'approx' => $fin === NULL,
      ];
    }
    usort($rows, fn($a, $b) => strcmp($b['date'], $a['date']));
    return $rows;
  }

  /**
   * Death losses in the year (from death logs).
   *
   * @return array<int, array{id:int,animal:string,date:string,cause:?string}>
   */
  public function deaths(?array $type_tids, int $year): array {
    if ($this->entityTypeManager->getStorage('log_type')->load('death') === NULL) {
      return [];
    }
    [$start, $end] = $this->yearBounds($year);
    $storage = $this->entityTypeManager->getStorage('log');
    $query = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'death')
      ->condition('status', 'done')
      ->condition('timestamp', $start, '>=')
      ->condition('timestamp', $end, '<=')
      ->sort('timestamp', 'DESC');
    if (!empty($type_tids)) {
      $query->condition('asset.entity.animal_type', $type_tids, 'IN');
    }
    $rows = [];
    foreach ($storage->loadMultiple($query->execute()) as $log) {
      $animal = $log->get('asset')->referencedEntities()[0] ?? NULL;
      $rows[] = [
        'id' => (int) $log->id(),
        'animal' => $animal?->label() ?? '—',
        'date' => date('Y-m-d', (int) $log->get('timestamp')->value),
        'cause' => $log->hasField('death_cause') && !$log->get('death_cause')->isEmpty() ? $log->get('death_cause')->value : NULL,
      ];
    }
    return $rows;
  }

  /**
   * Births in the year (from birth logs) — the born-on-farm intake.
   *
   * @return array<int, array{id:int,animal:string,date:string}>
   */
  public function births(?array $type_tids, int $year): array {
    if ($this->entityTypeManager->getStorage('log_type')->load('birth') === NULL) {
      return [];
    }
    [$start, $end] = $this->yearBounds($year);
    $storage = $this->entityTypeManager->getStorage('log');
    $query = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'birth')
      ->condition('status', 'done')
      ->condition('timestamp', $start, '>=')
      ->condition('timestamp', $end, '<=')
      ->sort('timestamp', 'DESC');
    if (!empty($type_tids)) {
      $query->condition('asset.entity.animal_type', $type_tids, 'IN');
    }
    $rows = [];
    foreach ($storage->loadMultiple($query->execute()) as $log) {
      foreach ($log->get('asset')->referencedEntities() as $animal) {
        if ($animal->bundle() === 'animal') {
          $rows[] = [
            'id' => (int) $animal->id(),
            'animal' => $animal->label(),
            'date' => date('Y-m-d', (int) $log->get('timestamp')->value),
          ];
        }
      }
    }
    return $rows;
  }

  /**
   * Animal ids born on farm in the year (to exclude from purchased intake).
   *
   * @return array<int, true>
   */
  protected function bornAnimalIds(?array $type_tids, int $year): array {
    $ids = [];
    foreach ($this->births($type_tids, $year) as $b) {
      $ids[$b['id']] = TRUE;
    }
    return $ids;
  }

  /**
   * Current on-farm head count for the species.
   */
  public function onFarmCount(?array $type_tids): int {
    $query = $this->entityTypeManager->getStorage('asset')->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'animal')
      ->condition('archived', 0);
    if (!empty($type_tids)) {
      $query->condition('animal_type', $type_tids, 'IN');
    }
    $this->herdFilter->applyOnFarm($query);
    return (int) $query->count()->execute();
  }

  /**
   * Count of animals currently in a given disposition.
   */
  protected function dispositionCount(?array $type_tids, string $disposition): int {
    $query = $this->entityTypeManager->getStorage('asset')->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'animal')
      ->condition('disposition', $disposition);
    if (!empty($type_tids)) {
      $query->condition('animal_type', $type_tids, 'IN');
    }
    return (int) $query->count()->execute();
  }

  /**
   * The most recent financial line of a direction referencing an animal.
   *
   * @return array{amount:float,date:string,txn:?int}|null
   */
  protected function financialLine(int $aid, string $direction): ?array {
    if (!$this->moduleHandler->moduleExists('farm_financial_mgmt')) {
      return NULL;
    }
    $storage = $this->entityTypeManager->getStorage('financial_line');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('asset', $aid)
      ->condition('direction', $direction)
      ->sort('txn_date', 'DESC')
      ->range(0, 1)
      ->execute();
    if (!$ids) {
      return NULL;
    }
    $line = $storage->load(reset($ids));
    return [
      'amount' => (float) $line->get('amount')->value,
      'date' => (string) $line->get('txn_date')->value,
      'txn' => $line->get('transaction')->target_id ? (int) $line->get('transaction')->target_id : NULL,
    ];
  }

  /**
   * The animal's primary ear-tag id, or NULL.
   */
  protected function tag($animal): ?string {
    if ($animal->hasField('id_tag') && !$animal->get('id_tag')->isEmpty()) {
      $item = $animal->get('id_tag')->first();
      $id = $item ? trim((string) $item->id) : '';
      return $id !== '' ? $id : NULL;
    }
    return NULL;
  }

  /**
   * Unix start/end timestamps for a calendar year.
   *
   * @return int[]
   */
  protected function yearBounds(int $year): array {
    return [
      (int) strtotime("$year-01-01 00:00:00"),
      (int) strtotime("$year-12-31 23:59:59"),
    ];
  }

}
