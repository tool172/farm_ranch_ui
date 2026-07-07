<?php

declare(strict_types=1);

namespace Drupal\farm_ranch_ui\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\asset\Entity\AssetInterface;

/**
 * Per-animal and herd economics: running cost vs projected market value.
 *
 * Composes three sources, each an OPTIONAL soft integration (the widget
 * degrades gracefully when a module or its data is absent):
 *  - running cost  → farm_financial_mgmt RunningCostCalculator (cattle-scoped)
 *  - current weight → this module's WeightData
 *  - market $/cwt   → farm_cattle_prices USDA MARS averages (3-month window)
 *
 * Price classes carry mixed units: feeder/slaughter are $/cwt (× weight),
 * replacement heifers and cow-calf pairs are $/head (flat).
 */
class RanchEconomics {

  /**
   * animal_stage → farm_cattle_prices class. Juvenile resolves by sex.
   */
  protected const STAGE_CLASS = [
    'castrated_male' => 'feeder_steer',
    'immature_female' => 'replacement_heifer',
    'mature_female' => 'slaughter_cow',
    'intact_male' => 'slaughter_cow',
  ];

  /**
   * Pricing unit per class.
   */
  protected const CLASS_UNIT = [
    'feeder_steer' => 'cwt',
    'feeder_heifer' => 'cwt',
    'slaughter_cow' => 'cwt',
    'replacement_heifer' => 'head',
    'cow_calf_pair' => 'head',
  ];

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ModuleHandlerInterface $moduleHandler,
    protected TimeInterface $time,
    protected WeightData $weightData,
    protected ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Whether the financial running-cost service is available.
   */
  public function hasRunningCost(): bool {
    return $this->moduleHandler->moduleExists('farm_financial_mgmt');
  }

  /**
   * Whether market pricing is turned on in settings (default on).
   */
  public function pricingEnabled(): bool {
    return (bool) ($this->configFactory->get('farm_ranch_ui.settings')->get('show_market_pricing') ?? TRUE);
  }

  /**
   * Whether market price data is available AND enabled.
   */
  public function hasPrices(): bool {
    return $this->pricingEnabled()
      && $this->moduleHandler->moduleExists('farm_cattle_prices')
      && !empty($this->currentPrices());
  }

  /**
   * Current $/cwt (or $/head) per class, most recent window. Cached per request.
   */
  public function currentPrices(): array {
    static $prices = NULL;
    if ($prices !== NULL) {
      return $prices;
    }
    $prices = [];
    if ($this->moduleHandler->moduleExists('farm_cattle_prices')) {
      // Optional cross-module service — resolved lazily to avoid a hard dep.
      $averages = \Drupal::service('farm_cattle_prices.usda_api')->getPeriodAverages();
      $prices = $averages['3mo'] ?? $averages['6mo'] ?? $averages['1yr'] ?? [];
    }
    return $prices;
  }

  /**
   * The price class for an animal, or NULL if it cannot be classed.
   *
   * farm_cattle_prices is cattle-only, so projected value applies to cattle
   * only — a goat or pig is not priced against cattle classes even though it
   * shares the animal_stage vocabulary. (Running cost stays species-agnostic.)
   */
  public function priceClassFor(AssetInterface $animal): ?string {
    if (!$this->isCattle($animal)) {
      return NULL;
    }
    $stage = ($animal->hasField('animal_stage') && !$animal->get('animal_stage')->isEmpty())
      ? $animal->get('animal_stage')->value : NULL;
    if ($stage === 'juvenile') {
      $sex = ($animal->hasField('sex') && !$animal->get('sex')->isEmpty()) ? $animal->get('sex')->value : 'M';
      return $sex === 'F' ? 'feeder_heifer' : 'feeder_steer';
    }
    return self::STAGE_CLASS[$stage] ?? NULL;
  }

  /**
   * Whether an animal is cattle (by its animal_type species term).
   */
  protected function isCattle(AssetInterface $animal): bool {
    if (!$animal->hasField('animal_type') || $animal->get('animal_type')->isEmpty()) {
      return FALSE;
    }
    $term = $animal->get('animal_type')->entity;
    if ($term === NULL) {
      return FALSE;
    }
    $name = $term->label();
    $parents = $this->entityTypeManager->getStorage('taxonomy_term')->loadParents($term->id());
    if ($parents) {
      $name = reset($parents)->label();
    }
    $name = strtolower((string) $name);
    return str_contains($name, 'cattle') || str_contains($name, 'cow')
      || str_contains($name, 'beef') || str_contains($name, 'dairy');
  }

  /**
   * Projected market value for an animal, or NULL when it cannot be computed.
   */
  public function projectedValue(AssetInterface $animal): ?float {
    if (!$this->pricingEnabled()) {
      return NULL;
    }
    $class = $this->priceClassFor($animal);
    if ($class === NULL) {
      return NULL;
    }
    $price = $this->currentPrices()[$class] ?? NULL;
    if ($price === NULL) {
      return NULL;
    }
    if ((self::CLASS_UNIT[$class] ?? 'cwt') === 'head') {
      return round((float) $price, 2);
    }
    $weight = $this->weightData->getAnimalSummary((int) $animal->id())['latest'] ?? NULL;
    if ($weight === NULL) {
      return NULL;
    }
    return round(($weight / 100) * (float) $price, 2);
  }

  /**
   * Economics for one animal: running cost, projected value, margin.
   *
   * @param int[] $herd_ids
   *   The cattle cost-sharing herd (for scoped running-cost allocation).
   */
  public function animalEconomics(AssetInterface $animal, array $herd_ids, array $type_tids, int $start, int $end): array {
    $running = NULL;
    if ($this->hasRunningCost()) {
      // Pass the species type_tids as the enterprise scope so species-tagged
      // allocatable expenses pool only within this species (two-tier pool).
      $running = \Drupal::service('farm_financial_mgmt.running_cost_calculator')
        ->getRunningCost((int) $animal->id(), $start, $end, $herd_ids, $type_tids)['running_cost'];
    }
    $projected = $this->projectedValue($animal);
    $margin = ($running !== NULL && $projected !== NULL) ? round($projected - $running, 2) : NULL;
    return [
      'running_cost' => $running,
      'price_class' => $this->priceClassFor($animal),
      'projected_value' => $projected,
      'margin' => $margin,
    ];
  }

  /**
   * Herd-level totals over the period for a species (type_tids).
   */
  public function herdSummary(array $type_tids, int $start, int $end): array {
    $ids = $this->herdIds($type_tids);
    $animals = $this->entityTypeManager->getStorage('asset')->loadMultiple($ids);

    $running_total = 0.0;
    $value_total = 0.0;
    $costed = 0;
    $valued = 0;
    foreach ($animals as $animal) {
      $e = $this->animalEconomics($animal, $ids, $type_tids, $start, $end);
      if ($e['running_cost'] !== NULL) {
        $running_total += $e['running_cost'];
        $costed++;
      }
      if ($e['projected_value'] !== NULL) {
        $value_total += $e['projected_value'];
        $valued++;
      }
    }
    return [
      'head' => count($ids),
      'costed' => $costed,
      'valued' => $valued,
      'running_cost' => $costed > 0 ? round($running_total, 2) : NULL,
      // Only report a herd value/margin when something was actually priced
      // (e.g. non-cattle species have no cattle price class).
      'projected_value' => $valued > 0 ? round($value_total, 2) : NULL,
      'margin' => $valued > 0 && $costed > 0 ? round($value_total - $running_total, 2) : NULL,
      'has_running_cost' => $this->hasRunningCost(),
      'has_prices' => $this->hasPrices(),
    ];
  }

  /**
   * Active animal ids for a species (+ breeds).
   */
  public function herdIds(array $type_tids): array {
    if (empty($type_tids)) {
      return [];
    }
    return array_map('intval', array_values($this->entityTypeManager->getStorage('asset')->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'animal')
      ->condition('archived', 0)
      ->condition('animal_type', $type_tids, 'IN')
      ->execute()));
  }

  /**
   * Default period: year-to-date (Jan 1 of the current year → now).
   */
  public function ytd(): array {
    $now = $this->time->getRequestTime();
    return [(int) strtotime(date('Y-01-01', $now)), $now];
  }

}
