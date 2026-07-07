<?php

declare(strict_types=1);

namespace Drupal\Tests\farm_ranch_ui\Functional;

use Drupal\asset\Entity\Asset;
use Drupal\taxonomy\Entity\Term;
use Drupal\Tests\farm_test\Functional\FarmBrowserTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the species dashboard.
 */
#[Group('farm')]
#[RunTestsInSeparateProcesses]
class DashboardTest extends FarmBrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'farm_animal',
    'farm_land',
    'better_exposed_filters',
    'farm_ranch_ui',
  ];

  /**
   * The species (parent) term.
   */
  protected Term $species;

  /**
   * The breed (child) term.
   */
  protected Term $breed;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // Build a two-level animal_type hierarchy: Cattle (species) -> Angus (breed).
    $this->species = Term::create([
      'vid' => 'animal_type',
      'name' => 'Cattle',
    ]);
    $this->species->save();

    $this->breed = Term::create([
      'vid' => 'animal_type',
      'name' => 'Angus',
      'parent' => [$this->species->id()],
    ]);
    $this->breed->save();

    // One active animal tagged with the breed.
    Asset::create([
      'type' => 'animal',
      'name' => 'Test cow',
      'animal_type' => ['target_id' => $this->breed->id()],
    ])->save();
  }

  /**
   * Tests dashboard access and rendering.
   */
  public function testDashboard(): void {
    // A permitted user sees the species dashboard.
    $user = $this->createUser(['access ranch ui', 'view any asset']);
    $this->drupalLogin($user);

    $this->drupalGet('/ranch/dashboard/cattle');
    $this->assertSession()->statusCodeEquals(200);
    // Summary cards and the species-correct birth-event label render.
    $this->assertSession()->pageTextContains('Total head');
    $this->assertSession()->pageTextContains('Expected calvings');
    // The active animal appears in the embedded list.
    $this->assertSession()->pageTextContains('Test cow');

    // A breed term is not a dashboard target (only top-level species).
    $this->drupalGet('/ranch/dashboard/angus');
    $this->assertSession()->statusCodeEquals(403);

    // An unknown animal type is forbidden.
    $this->drupalGet('/ranch/dashboard/does-not-exist');
    $this->assertSession()->statusCodeEquals(403);

    // A user without the permission is denied.
    $blocked = $this->createUser(['view any asset']);
    $this->drupalLogin($blocked);
    $this->drupalGet('/ranch/dashboard/cattle');
    $this->assertSession()->statusCodeEquals(403);
  }

  /**
   * Tests a species term with no active animals is forbidden.
   */
  public function testSpeciesWithoutAnimals(): void {
    // A second species with no animals.
    $goats = Term::create(['vid' => 'animal_type', 'name' => 'Goats']);
    $goats->save();

    $user = $this->createUser(['access ranch ui', 'view any asset']);
    $this->drupalLogin($user);

    $this->drupalGet('/ranch/dashboard/goats');
    $this->assertSession()->statusCodeEquals(403);
  }

  /**
   * Tests the species label map (cattle row vs. neutral fallback).
   */
  public function testSpeciesLabels(): void {
    /** @var \Drupal\farm_ranch_ui\Service\SpeciesResolver $resolver */
    $resolver = \Drupal::service('farm_ranch_ui.species_resolver');

    $cattle = $resolver->resolve('cattle');
    $this->assertNotNull($cattle);
    $this->assertEquals('calving', $cattle['labels']['birth_event']);
    $this->assertEquals('herd', $cattle['labels']['group']);

    // Resolving the breed resolves up to the species and flags it.
    $angus = $resolver->resolve('angus');
    $this->assertTrue($angus['is_child']);
    $this->assertEquals($this->species->id(), $angus['species_tid']);

    // An unrecognized (but existing) species term gets the neutral fallback.
    Term::create(['vid' => 'animal_type', 'name' => 'Yaks'])->save();
    $yaks = $resolver->resolve('yaks');
    $this->assertNotNull($yaks);
    $this->assertEquals('birth', $yaks['labels']['birth_event']);
    $this->assertEquals('group', $yaks['labels']['group']);

    // isValidSpecies: species true, breed false, unknown false.
    $this->assertTrue($resolver->isValidSpecies('cattle'));
    $this->assertFalse($resolver->isValidSpecies('angus'));
    $this->assertFalse($resolver->isValidSpecies('nope'));
  }

}
