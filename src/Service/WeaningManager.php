<?php

declare(strict_types=1);

namespace Drupal\farm_ranch_ui\Service;

use Drupal\asset\Entity\AssetInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * Weans one or more calves: promotes them off the "juvenile" stage and moves
 * them out of the cow-calf group (optionally into a contemporary group).
 *
 * Shared by the single Wean confirm form and the batch "Wean all" form.
 */
class WeaningManager {

  use StringTranslationTrait;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected TimeInterface $time,
  ) {}

  /**
   * Weans a set of animals.
   *
   * @param \Drupal\asset\Entity\AssetInterface[] $assets
   *   The animals to wean.
   * @param int|null $target_group_id
   *   Optional group to move the weaned animals into (a contemporary group). If
   *   NULL and $remove_from_group is TRUE, they are simply taken out of their
   *   current group.
   * @param bool $remove_from_group
   *   Whether to change group membership at all.
   *
   * @return int
   *   The number of animals weaned.
   */
  public function wean(array $assets, ?int $target_group_id = NULL, bool $remove_from_group = TRUE): int {
    $ids = [];
    foreach ($assets as $asset) {
      $stage = $this->promotedStage($asset);
      if ($stage !== NULL && $asset->hasField('animal_stage')) {
        $asset->set('animal_stage', $stage);
        $asset->save();
      }
      $ids[] = (int) $asset->id();
    }
    if (!empty($ids) && $remove_from_group) {
      if ($target_group_id !== NULL) {
        $this->groupLog($ids, [$target_group_id], (string) $this->t('Weaned — moved to contemporary group'));
      }
      else {
        $this->groupLog($ids, [], (string) $this->t('Weaned — removed from group'));
      }
    }
    return count($ids);
  }

  /**
   * Finds or creates an active group asset by name, returning its id.
   */
  public function ensureGroup(string $name): int {
    $storage = $this->entityTypeManager->getStorage('asset');
    $existing = $storage->loadByProperties(['type' => 'group', 'name' => $name]);
    if (!empty($existing)) {
      return (int) reset($existing)->id();
    }
    $group = $storage->create(['type' => 'group', 'name' => $name, 'status' => 'active']);
    $group->save();
    return (int) $group->id();
  }

  /**
   * Creates a group-assignment log.
   */
  protected function groupLog(array $asset_ids, array $group_ids, string $name): void {
    $this->entityTypeManager->getStorage('log')->create([
      'type' => 'activity',
      'name' => $name,
      'status' => 'done',
      'timestamp' => $this->time->getRequestTime(),
      'is_group_assignment' => TRUE,
      'asset' => $asset_ids,
      'group' => $group_ids,
    ])->save();
  }

  /**
   * The stage a juvenile is promoted to, by sex / sterility.
   */
  protected function promotedStage(AssetInterface $asset): ?string {
    foreach (['is_sterile', 'is_castrated'] as $field) {
      if ($asset->hasField($field) && !$asset->get($field)->isEmpty() && $asset->get($field)->value) {
        return 'castrated_male';
      }
    }
    $sex = $asset->hasField('sex') && !$asset->get('sex')->isEmpty() ? $asset->get('sex')->value : NULL;
    return match ($sex) {
      'F' => 'immature_female',
      'M' => 'intact_male',
      default => NULL,
    };
  }

}
