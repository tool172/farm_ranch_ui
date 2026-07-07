<?php

declare(strict_types=1);

namespace Drupal\farm_ranch_ui\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;

/**
 * Restricts animal queries to animals still in the herd ("on farm").
 *
 * farm_animal_disposition records an animal leaving the herd (dead, sold, etc.)
 * by setting its `disposition` field — but it does NOT archive the asset. So a
 * dead or sold animal still passes the usual `archived = 0` condition and would
 * be counted in head counts, composition, weights and breeding boxes.
 *
 * This helper adds an "on farm" condition (disposition in the configured
 * on-farm set, OR no disposition set — which the module treats as on farm) when
 * farm_animal_disposition is enabled. When it is not, queries fall back to the
 * `archived` filter alone and nothing changes.
 */
class HerdFilter {

  /**
   * On-farm dispositions if the module's config is unavailable.
   */
  protected const FALLBACK_ON_FARM = ['active', 'leased_in'];

  public function __construct(
    protected ModuleHandlerInterface $moduleHandler,
    protected ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Whether disposition-based herd filtering applies in this instance.
   */
  public function isActive(): bool {
    return $this->moduleHandler->moduleExists('farm_animal_disposition');
  }

  /**
   * The disposition values that mean the animal is still in the herd.
   *
   * @return string[]
   */
  public function onFarmDispositions(): array {
    return $this->configFactory->get('farm_animal_disposition.settings')->get('on_farm_dispositions')
      ?: self::FALLBACK_ON_FARM;
  }

  /**
   * Adds an "on farm" condition to an animal asset entity query.
   *
   * No-op when farm_animal_disposition is not enabled.
   *
   * @param \Drupal\Core\Entity\Query\QueryInterface $query
   *   An asset entity query already scoped to animals.
   */
  public function applyOnFarm(QueryInterface $query): void {
    if (!$this->isActive()) {
      return;
    }
    $on_farm = $query->orConditionGroup()
      ->condition('disposition', $this->onFarmDispositions(), 'IN')
      ->notExists('disposition');
    $query->condition($on_farm);
  }

}
