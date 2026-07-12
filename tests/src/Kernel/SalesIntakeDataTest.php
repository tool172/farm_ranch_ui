<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_ranch_ui\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\farm_ranch_ui\Service\HerdFilter;
use Drupal\farm_ranch_ui\Service\SalesIntakeData;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Pins the Sales & Intake herd-change reconciliation (Phase 6).
 *
 * The reconciliation is opening + born + purchased − sold − died = closing,
 * where opening is derived from the closing head and the year's flows so it
 * always balances — this test proves the flow counts and the derivation are
 * right against a controlled opening/intake/sold fixture, and that the financial
 * bridge marks rows unpriced when farm_financial_mgmt is absent.
 */
#[Group('farm')]
#[RunTestsInSeparateProcesses]
class SalesIntakeDataTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * farm_animal_disposition ships no config schema for its settings.
   *
   * {@inheritdoc}
   */
  protected $strictConfigSchema = FALSE;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'asset',
    'entity',
    'entity_reference_revisions',
    'farm_animal',
    'farm_animal_disposition',
    'farm_entity',
    'farm_entity_fields',
    'farm_field',
    'farm_format',
    'farm_id_tag',
    'farm_log',
    'farm_log_asset',
    'file',
    'filter',
    'fraction',
    'image',
    'log',
    'options',
    'quantity',
    'state_machine',
    'system',
    'taxonomy',
    'text',
    'user',
    'views',
  ];

  protected SalesIntakeData $service;
  protected int $speciesTid;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setUpCurrentUser([], [], TRUE);
    $this->installEntitySchema('asset');
    $this->installEntitySchema('log');
    $this->installEntitySchema('taxonomy_term');
    $this->installEntitySchema('user');
    $this->installEntitySchema('user_role');
    $this->installConfig([
      'farm_format',
      'farm_animal',
      'farm_animal_disposition',
      'farm_log_asset',
      'system',
    ]);

    // A species term in the animal_type vocabulary.
    if (Vocabulary::load('animal_type') === NULL) {
      Vocabulary::create(['vid' => 'animal_type', 'name' => 'Animal type'])->save();
    }
    $species = Term::create(['vid' => 'animal_type', 'name' => 'Cattle']);
    $species->save();
    $this->speciesTid = (int) $species->id();

    $herd_filter = new HerdFilter(
      $this->container->get('module_handler'),
      $this->container->get('config.factory'),
    );
    $this->service = new SalesIntakeData(
      $this->container->get('entity_type.manager'),
      $this->container->get('datetime.time'),
      $this->container->get('module_handler'),
      $this->container->get('config.factory'),
      $herd_filter,
    );
  }

  /**
   * Creates an animal with a disposition and a created timestamp.
   */
  protected function animal(string $name, string $disposition, int $created): void {
    $asset = $this->container->get('entity_type.manager')->getStorage('asset')->create([
      'type' => 'animal',
      'name' => $name,
      'animal_type' => $this->speciesTid,
      'disposition' => $disposition,
    ]);
    $asset->save();
    // Override the auto-set created timestamp to place the animal in a year.
    $asset->set('created', $created)->save();
  }

  /**
   * The reconciliation counts the flows correctly and derives opening.
   */
  public function testReconciliation(): void {
    $year = (int) date('Y');
    $last_year = strtotime(($year - 1) . '-06-01');
    $this_year = strtotime($year . '-06-01');

    // Opening herd: 2 active animals from last year.
    $this->animal('Opening 1', 'active', $last_year);
    $this->animal('Opening 2', 'active', $last_year);
    // Intake this year: 2 active + 1 sold (all created this year, none born).
    $this->animal('Intake 1', 'active', $this_year);
    $this->animal('Intake 2', 'active', $this_year);
    $this->animal('Sold 1', 'sold', $this_year);

    $s = $this->service->summary([$this->speciesTid], $year);

    $this->assertSame(4, $s['closing'], 'Closing = on-farm active (2 opening + 2 intake).');
    $this->assertSame(3, $s['purchased'], 'Purchased = 3 created this year without a birth log.');
    $this->assertSame(1, $s['sold'], 'Sold = 1.');
    $this->assertSame(0, $s['born'], 'No births.');
    $this->assertSame(0, $s['died'], 'No deaths.');
    $this->assertSame(2, $s['opening'], 'Opening derives to the 2 last-year animals.');

    // The reconciliation identity holds.
    $this->assertSame(
      $s['closing'],
      $s['opening'] + $s['born'] + $s['purchased'] - $s['sold'] - $s['died'],
      'opening + born + purchased − sold − died = closing.',
    );
  }

  /**
   * Without farm_financial_mgmt, every sale/purchase row is unpriced.
   */
  public function testBridgeUnpricedWhenFinancialAbsent(): void {
    $year = (int) date('Y');
    // Sold this year but acquired last year (so it is only a sale, not intake).
    $this->animal('Sold 1', 'sold', strtotime(($year - 1) . '-06-01'));
    // Acquired this year (intake).
    $this->animal('Intake 1', 'active', strtotime($year . '-06-01'));

    $sales = $this->service->sales([$this->speciesTid], $year);
    $intake = $this->service->intake([$this->speciesTid], $year);

    $this->assertCount(1, $sales);
    $this->assertFalse($sales[0]['priced'], 'Sale is unpriced with no financial module.');
    $this->assertTrue($sales[0]['approx'], 'Unpriced sale date is approximate.');
    $this->assertCount(1, $intake);
    $this->assertFalse($intake[0]['priced'], 'Intake is unpriced with no financial module.');

    $s = $this->service->summary([$this->speciesTid], $year);
    $this->assertSame(2, $s['unpriced'], 'Both the sale and the intake count as unpriced.');
  }

}
