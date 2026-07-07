<?php

declare(strict_types=1);

namespace Drupal\farm_ranch_ui\Access;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\farm_ranch_ui\Service\SpeciesResolver;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Access check for the species dashboard route.
 *
 * Grants access only when {animal_type} resolves to a valid top-level species
 * term (not a breed, not unknown) AND that species — the species term plus its
 * child breed terms — has at least one active animal asset.
 *
 * Note: this site's farmOS assets have no `status` field (CLAUDE.md's example
 * query assumes one); "active" is the `archived = 0` boolean condition instead.
 */
class DashboardAccess implements ContainerInjectionInterface {

  /**
   * Cache tags that invalidate this result when animals or terms change.
   */
  protected const CACHE_TAGS = ['asset_list:animal', 'taxonomy_term_list:animal_type'];

  public function __construct(
    protected SpeciesResolver $speciesResolver,
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('farm_ranch_ui.species_resolver'),
      $container->get('entity_type.manager'),
    );
  }

  /**
   * Checks access to the dashboard for a given species.
   *
   * @param string $animal_type
   *   The species term machine name or term ID from the route.
   *
   * @return \Drupal\Core\Access\AccessResultInterface
   *   Allowed only for a top-level species term that has ≥1 active animal.
   */
  public function check(string $animal_type): AccessResultInterface {
    $forbidden = AccessResult::forbidden()->addCacheTags(self::CACHE_TAGS);

    // Must resolve, and the parameter itself must be a top-level species term
    // (a breed param resolves up to its parent but is not a dashboard target).
    $context = $this->speciesResolver->resolve($animal_type);
    if ($context === NULL || $context['is_child']) {
      return $forbidden;
    }

    // The species (term + child breeds) must have at least one active animal.
    $count = $this->entityTypeManager->getStorage('asset')->getQuery()
      ->condition('type', 'animal')
      ->condition('archived', 0)
      ->condition('animal_type', $context['type_tids'], 'IN')
      ->accessCheck(TRUE)
      ->count()
      ->execute();

    return $count > 0
      ? AccessResult::allowed()->addCacheTags(self::CACHE_TAGS)
      : $forbidden;
  }

}
