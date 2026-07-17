<?php

declare(strict_types=1);

namespace Drupal\farm_ranch_ui\Controller;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\farm_ranch_ui\Service\BreedingData;
use Drupal\farm_ranch_ui\Service\DashboardData;
use Drupal\farm_ranch_ui\Service\HerdFilter;
use Drupal\farm_ranch_ui\Service\RanchEconomics;
use Drupal\farm_ranch_ui\Service\SalesIntakeData;
use Drupal\farm_ranch_ui\Service\SpeciesResolver;
use Drupal\farm_ranch_ui\Service\WeightData;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Renders the species livestock dashboard.
 */
class DashboardController extends ControllerBase {

  public function __construct(
    protected SpeciesResolver $speciesResolver,
    protected DashboardData $dashboardData,
    protected BreedingData $breedingData,
    protected RequestStack $requestStack,
    protected TimeInterface $time,
    protected WeightData $weightData,
    protected HerdFilter $herdFilter,
    protected RanchEconomics $economics,
    protected SalesIntakeData $salesIntakeData,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('farm_ranch_ui.species_resolver'),
      $container->get('farm_ranch_ui.dashboard_data'),
      $container->get('farm_ranch_ui.breeding_data'),
      $container->get('request_stack'),
      $container->get('datetime.time'),
      $container->get('farm_ranch_ui.weight_data'),
      $container->get('farm_ranch_ui.herd_filter'),
      $container->get('farm_ranch_ui.economics'),
      $container->get('farm_ranch_ui.sales_intake_data'),
    );
  }

  /**
   * Builds the dashboard page for a species.
   *
   * @param string $animal_type
   *   The species term machine name or term ID from the route.
   *
   * @return array
   *   A render array.
   */
  public function view(string $animal_type): array {
    $context = $this->speciesResolver->resolve($animal_type);
    // DashboardAccess guarantees a valid top-level species before we get here;
    // guard defensively in case the route is reached another way.
    if ($context === NULL || $context['is_child']) {
      throw new NotFoundHttpException();
    }

    $cards = $this->dashboardData->getCards($context['type_tids'], $context['labels']);
    $composition = $this->dashboardData->getComposition($context['type_tids'], $context['labels']);

    // Breeding workflow box counts (computed once, shared by the composition box
    // and the summary tile). Empty when farm_breeding is not enabled.
    $breeding_boxes = $this->moduleHandler()->moduleExists('farm_breeding')
      ? $this->breedingData->getBoxes($context['type_tids'], $this->breedingSpeciesKey($context))
      : [];
    // Surface the replacement-heifer "ready to breed" count alongside the cow
    // composition so it is visible on the home dashboard.
    $composition['ready_to_breed'] = $breeding_boxes['ready_to_breed']['count'] ?? 0;

    // Fill the "Expected calvings" card with the actual dams and their days
    // until due (from breeding logs); leave the "—" placeholder when
    // farm_breeding is off. Lists the soonest few, with a link for the rest.
    if ($breeding_boxes) {
      $calvings = $this->breedingData->expectedCalvings($context['type_tids']);
      $shown = 5;
      $breeding_url = Url::fromRoute('farm_ranch_ui.breeding', ['animal_type' => $animal_type])->toString();
      foreach ($cards as &$card) {
        if ($card['id'] !== 'expected_births') {
          continue;
        }
        $card['value'] = count($calvings);
        $card['list'] = array_map(fn(array $c): array => [
          'label' => $c['label'],
          'url' => $c['url'],
          'when' => $this->dueLabel($c['days']),
          'overdue' => $c['days'] < 0,
        ], array_slice($calvings, 0, $shown));
        $card['more'] = max(0, count($calvings) - $shown);
        $card['more_url'] = $breeding_url;
        $card['sub'] = $calvings ? NULL : $this->t('None upcoming');
        break;
      }
      unset($card);
    }

    // Health alerts card: when farm_health is enabled, surface the species'
    // actionable health signals — animals under withdrawal (do-not-ship) and
    // boosters due — linking to the Health page. Falls back to the pending
    // medical/observation count that DashboardData already put on the card.
    if ($this->moduleHandler()->moduleExists('farm_health')) {
      $health = \Drupal::service('farm_health.health_data');
      $withdrawal_rows = $health->withdrawalBoard($context['type_tids']);
      $booster_rows = $health->boosterAnimals($context['type_tids']);
      $health_url = Url::fromRoute('farm_health.species_overview', ['animal_type' => $animal_type])->toString();
      $cap = 6;

      // Two labelled groups of animal links: withdrawal (with days left) and
      // boosters due, each capped with a "+N more" link to the Health page.
      $groups = [];
      if ($withdrawal_rows) {
        $groups[] = [
          'label' => $this->t('Under withdrawal'),
          'items' => array_map(fn(array $r): array => [
            'label' => $r['tag'] ?: $r['animal'],
            'url' => $r['animal_url'],
            'when' => $this->formatPlural($r['days_left'], '1 day', '@count days'),
          ], array_slice($withdrawal_rows, 0, $cap)),
          'more' => max(0, count($withdrawal_rows) - $cap),
          'more_url' => $health_url,
        ];
      }
      if ($booster_rows) {
        $groups[] = [
          'label' => $this->t('Boosters due'),
          'items' => array_map(fn(array $r): array => [
            'label' => $r['tag'] ?: $r['label'],
            'url' => $r['url'],
            'when' => NULL,
          ], array_slice($booster_rows, 0, $cap)),
          'more' => max(0, count($booster_rows) - $cap),
          'more_url' => $health_url,
        ];
      }

      foreach ($cards as &$card) {
        if ($card['id'] !== 'health_alerts') {
          continue;
        }
        $card['value'] = count($withdrawal_rows) + count($booster_rows);
        // Boosters need action (red); a withdrawal hold is informational (amber).
        $card['dot'] = $booster_rows ? 'red' : ($withdrawal_rows ? 'amber' : 'green');
        $card['groups'] = $groups;
        $card['sub'] = $groups ? NULL : $this->t('All clear');
        break;
      }
      unset($card);
    }

    // Average daily gain card, derived from recent weight quantities. Shows "—"
    // when no weights are logged (per spec) rather than a fabricated number.
    $weight_summary = $this->weightData->getHerdSummary($context['type_tids']);
    $units = $weight_summary['units'] ? ' ' . $weight_summary['units'] : '';
    $cards[] = [
      'id' => 'adg',
      'label' => $this->t('Avg daily gain'),
      'value' => $weight_summary['avg_adg'] !== NULL
        ? $this->t('@n@u/day', ['@n' => $weight_summary['avg_adg'], '@u' => $units])
        : '—',
      'sub' => $weight_summary['count_weighed']
        ? $this->t('@n weighed · @w avg', ['@n' => $weight_summary['count_weighed'], '@w' => $weight_summary['avg_weight'] . $units])
        : $this->t('No weights logged'),
      'dot' => $weight_summary['avg_adg'] !== NULL ? 'green' : NULL,
      'url' => Url::fromRoute('farm_ranch_ui.weight', ['animal_type' => $animal_type])->toString(),
    ];

    // Herd economics tile: running cost vs projected market value (YTD). Only
    // when a source (financial running cost or market prices) is available.
    $economics = NULL;
    if ($this->economics->hasRunningCost() || $this->economics->hasPrices()) {
      [$econ_start, $econ_end] = $this->economics->ytd();
      $hs = $this->economics->herdSummary($context['type_tids'], $econ_start, $econ_end);
      $money = fn($v) => $v !== NULL ? '$' . number_format((float) $v, 2) : '—';
      $economics = [
        'has_pricing' => $this->economics->hasPrices(),
        'running_cost' => $money($hs['running_cost']),
        'projected_value' => $money($hs['projected_value']),
        'margin' => $money($hs['margin']),
        'margin_negative' => $hs['margin'] !== NULL && $hs['margin'] < 0,
        'sub' => $this->t('@c of @h costed · @v valued', ['@c' => $hs['costed'], '@h' => $hs['head'], '@v' => $hs['valued']]),
        'url' => Url::fromRoute('farm_ranch_ui.weight', ['animal_type' => $animal_type])->toString(),
      ];
    }

    // Contextual argument approach (documented choice): pass the full species +
    // child-breed term ID list, "+"-joined, as the View argument. The View's
    // animal_type contextual filter uses break_phrase (OR), so this scopes the
    // list to the species and all its breeds. (The alternative — pass only the
    // species tid and resolve children via a taxonomy-depth argument — is not
    // available, because animal_type uses the entity_target_id argument plugin,
    // not a taxonomy-depth one.)
    $argument = implode('+', $context['type_tids']);

    return [
      '#theme' => 'ranch_dashboard',
      '#attached' => ['library' => ['farm_ranch_ui/dashboard']],
      '#species' => $context,
      '#cards' => $cards,
      '#composition' => $composition,
      '#breeding_summary' => $this->breedingSummary($animal_type, $context, $breeding_boxes),
      '#sales_summary' => $this->salesSummary($animal_type, $context),
      '#economics' => $economics,
      '#quick_links' => [],
      '#animals_view' => views_embed_view('ranch_animals', 'embed_1', $argument),
      '#cache' => [
        'tags' => ['asset_list:animal', 'log_list:breeding', 'log_list:observation', 'taxonomy_term_list:animal_type'],
        'contexts' => ['user.permissions'],
      ],
    ];
  }

  /**
   * Builds the breeding summary tile (box counts + links) for the home page.
   *
   * @return array|null
   *   The summary, or NULL if farm_breeding is not enabled.
   */
  /**
   * The Sales & Intake at-a-glance tile for the species dashboard home.
   */
  protected function salesSummary(string $animal_type, array $context): array {
    $year = (int) date('Y', $this->time->getRequestTime());
    $s = $this->salesIntakeData->summary($context['type_tids'], $year);
    return [
      'year' => $year,
      'unpriced' => $s['unpriced'],
      'boxes' => [
        ['count' => $s['sold'], 'title' => $this->t('Sold')],
        ['count' => $s['born'] + $s['purchased'], 'title' => $this->t('In')],
        ['count' => ($s['net'] >= 0 ? '+' : '') . $s['net'], 'title' => $this->t('Net head')],
      ],
      'url' => Url::fromRoute('farm_ranch_ui.sales', ['animal_type' => $animal_type])->toString(),
    ];
  }

  /**
   * {@inheritdoc}
   */
  protected function breedingSummary(string $animal_type, array $context, ?array $data = NULL): ?array {
    if (!$this->moduleHandler()->moduleExists('farm_breeding')) {
      return NULL;
    }
    // Reuse pre-computed boxes when provided (view() shares them), else compute.
    $data ??= $this->breedingData->getBoxes($context['type_tids'], $this->breedingSpeciesKey($context));
    $birth = ucfirst($context['labels']['birth_event'] ?? 'calving');
    $titles = [
      'ready_to_breed' => $this->t('Ready to breed'),
      'breeding' => $this->t('Breeding'),
      'preg_checking' => $this->t('Preg checking'),
      'calving' => $birth,
      'weaning' => $this->t('Weaning'),
    ];
    $boxes = [];
    foreach ($data as $id => $box) {
      $boxes[] = [
        'id' => $id,
        'title' => $titles[$id],
        'count' => $box['count'],
        'url' => Url::fromRoute('farm_ranch_ui.breeding', ['animal_type' => $animal_type], ['query' => ['box' => $id]])->toString(),
      ];
    }
    return [
      'boxes' => $boxes,
      'url' => Url::fromRoute('farm_ranch_ui.breeding', ['animal_type' => $animal_type])->toString(),
    ];
  }

  /**
   * Builds the Fields & Pastures page for a species: a map plus two tables
   * (pastures in use, and pastures not in use), each with acreage.
   *
   * @param string $animal_type
   *   The species term machine name or term ID from the route.
   *
   * @return array
   *   A render array.
   */
  public function fields(string $animal_type): array {
    $context = $this->speciesResolver->resolve($animal_type);
    if ($context === NULL || $context['is_child']) {
      throw new NotFoundHttpException();
    }

    $data = $this->dashboardData->getFields($context['type_tids']);

    $in_use = [];
    $not_in_use = [];
    $features = [];
    $geophp = \Drupal::service('geofield.geophp');
    foreach ($data['pastures'] as $pasture) {
      if ($pasture['count'] > 0) {
        $in_use[] = $pasture;
      }
      else {
        $not_in_use[] = $pasture;
      }
      // Build a GeoJSON feature per pasture, labelled with its head count, for
      // the map overlay.
      if (!empty($pasture['wkt']) && ($geom = $geophp->load($pasture['wkt']))) {
        $features[] = [
          'type' => 'Feature',
          'geometry' => json_decode($geom->out('json'), TRUE),
          'properties' => [
            'name' => $pasture['name'],
            'count' => $pasture['count'],
            // farmOS-map shows this as the on-pasture label.
            'label' => (string) $pasture['count'],
          ],
        ];
      }
    }

    // Render the farmOS map: a GeoJSON layer of the pastures, each labelled with
    // the number of head currently in it (via the ranch_pasture_labels behavior).
    $map = NULL;
    if (!empty($features)) {
      $map = [
        '#type' => 'farm_map',
        // The ranch_pasture_labels farmOS-map behavior (loaded by the
        // pasture_map library) auto-attaches and draws this GeoJSON with the
        // head count labelled on each pasture.
        '#map_type' => 'geofield',
        '#attached' => [
          'library' => ['farm_ranch_ui/pasture_map'],
          'drupalSettings' => [
            'farmRanchUi' => [
              'pastures' => ['type' => 'FeatureCollection', 'features' => $features],
            ],
          ],
        ],
      ];
    }

    // Species-correct, pluralized column headers (Bulls/Cows/Calves for cattle,
    // Bucks/Does/Kids for goats, etc.).
    $labels = $context['labels'];
    $plural = fn(string $w): string => ucfirst(
      str_ends_with($w, 'f') ? substr($w, 0, -1) . 'ves' : $w . 's'
    );
    $head_labels = [
      'bulls' => $plural($labels['adult_male'] ?? 'male'),
      'cows' => $plural($labels['adult_female'] ?? 'female'),
      'calves' => $plural($labels['young'] ?? 'young'),
    ];

    // Herd-aware "move to pasture": one prefilled link to the Movement quick
    // form per herd (group asset), moving every member in a single log.
    $herds = [];
    foreach ($this->dashboardData->getHerdGroups($context['type_tids']) as $herd) {
      $herd['move_url'] = Url::fromRoute('farm.quick.movement', [], [
        'query' => ['asset' => [$herd['id']]],
      ])->toString();
      $herds[] = $herd;
    }
    $move_url = Url::fromRoute('farm.quick.movement')->toString();

    return [
      '#theme' => 'ranch_fields',
      '#attached' => ['library' => ['farm_ranch_ui/dashboard']],
      '#species' => $context,
      '#animal_type' => $animal_type,
      '#map' => $map,
      '#in_use' => $in_use,
      '#not_in_use' => $not_in_use,
      '#head_labels' => $head_labels,
      '#unassigned' => $data['unassigned'],
      '#herds' => $herds,
      '#move_url' => $move_url,
      '#cache' => [
        'tags' => ['asset_list:animal', 'asset_list:land', 'taxonomy_term_list:animal_type'],
        'contexts' => ['user.permissions'],
      ],
    ];
  }

  /**
   * Builds the Breeding workflow page for a species: five stage boxes with live
   * counts that filter the animal table below.
   *
   * @param string $animal_type
   *   The species term machine name or term ID from the route.
   *
   * @return array
   *   A render array.
   */
  public function breeding(string $animal_type): array {
    $context = $this->speciesResolver->resolve($animal_type);
    if ($context === NULL || $context['is_child']) {
      throw new NotFoundHttpException();
    }

    $species_key = $this->breedingSpeciesKey($context);
    $data = $this->breedingData->getBoxes($context['type_tids'], $species_key);

    // Species-correct box titles (Calving → Kidding / Lambing / Farrowing).
    $birth = ucfirst($context['labels']['birth_event'] ?? 'calving');
    $titles = [
      'breeding' => $this->t('Breeding'),
      'preg_checking' => $this->t('Preg checking'),
      'calving' => $birth,
      'weaning' => $this->t('Weaning'),
      'ready_to_breed' => $this->t('Ready to Breed'),
    ];
    // Display order: the dam cycle first, replacement heifers' on-ramp last.
    $order = ['breeding', 'preg_checking', 'calving', 'weaning', 'ready_to_breed'];

    // Active box from the query string (default to the first with a count).
    $request = $this->requestStack->getCurrentRequest();
    $active = $request->query->get('box');
    if (!isset($data[$active])) {
      $active = NULL;
      foreach ($order as $id) {
        if (($data[$id]['count'] ?? 0) > 0) {
          $active = $id;
          break;
        }
      }
      $active = $active ?? 'breeding';
    }

    // Build the box chips in display order.
    // The breeding-age threshold that gates Ready to Breed, shown on that box.
    $ready_age = $this->breedingAgeLabel($species_key);
    $boxes = [];
    foreach ($order as $id) {
      $boxes[] = [
        'id' => $id,
        'title' => $titles[$id],
        'count' => $data[$id]['count'] ?? 0,
        'active' => $id === $active,
        'url' => Url::fromRoute('farm_ranch_ui.breeding', ['animal_type' => $animal_type], ['query' => ['box' => $id]])->toString(),
        'subtitle' => $id === 'ready_to_breed' ? $ready_age : NULL,
      ];
    }

    return [
      '#theme' => 'ranch_breeding',
      '#attached' => ['library' => ['farm_ranch_ui/dashboard']],
      '#species' => $context,
      '#boxes' => $boxes,
      '#active' => $active,
      '#active_title' => $titles[$active] ?? '',
      '#wean_all_url' => $active === 'weaning' && ($data['weaning']['count'] ?? 0) > 0
        ? Url::fromRoute('farm_ranch_ui.wean_all', ['animal_type' => $animal_type])->toString()
        : NULL,
      '#rows' => $this->breedingTableRows($data[$active]['ids'] ?? [], $active, $species_key, $context, $animal_type),
      '#cache' => [
        'tags' => ['asset_list:animal', 'log_list:breeding', 'taxonomy_term_list:animal_type'],
        'contexts' => ['user.permissions', 'url.query_args:box'],
      ],
    ];
  }

  /**
   * Builds animal table rows for a box.
   */
  protected function breedingTableRows(array $animal_ids, string $box, string $species_key, array $context, string $animal_type): array {
    if (empty($animal_ids)) {
      return [];
    }
    $now = $this->time->getRequestTime();
    $breeding_age = $this->breedingData->getBreedingAgeDays($species_key);

    // Per-box action templates (label + path). The clicked animal and a return
    // path are appended per-row below, so each action lands on the relevant form
    // prefilled with that animal:
    //  - Breed (/quick/breeding) and Preg check (/log/add/pregnancy_check) read
    //    the `asset` query param natively (QuickPrepopulateTrait / farm_log_asset).
    //  - Birth (/quick/birth) has no native prefill; farm_ranch_ui_form_alter()
    //    fills birth_mother from the same `asset` param.
    // Breeding/Preg checking offer both Preg check AND Birth log (the check is
    // optional — you may go straight to calving). Wean is per-animal.
    $preg = ['label' => $this->t('Preg check'), 'path' => '/log/add/pregnancy_check'];
    $birth = ['label' => $this->t('Birth log'), 'path' => '/quick/birth'];
    $box_actions = match ($box) {
      'ready_to_breed' => [['label' => $this->t('Breed'), 'path' => '/quick/breeding']],
      'breeding', 'preg_checking' => [$preg, $birth],
      'calving' => [$birth],
      default => [],
    };
    // Actions return to the box they were launched from.
    $box_destination = Url::fromRoute('farm_ranch_ui.breeding', ['animal_type' => $animal_type], ['query' => ['box' => $box]])->toString();
    $wean_destination = Url::fromRoute('farm_ranch_ui.breeding', ['animal_type' => $animal_type], ['query' => ['box' => 'weaning']])->toString();

    $assets = $this->entityTypeManager()->getStorage('asset')->loadMultiple($animal_ids);
    $rows = [];
    foreach ($assets as $asset) {
      $birthdate = $asset->hasField('birthdate') && !$asset->get('birthdate')->isEmpty()
        ? (int) $asset->get('birthdate')->value : NULL;
      $age_days = $birthdate ? (int) floor(($now - $birthdate) / 86400) : NULL;
      $tag = ($asset->hasField('id_tag') && !$asset->get('id_tag')->isEmpty())
        ? ($asset->get('id_tag')->first()->get('id')->getValue() ?? '') : '';

      if ($box === 'weaning') {
        $actions = [[
          'label' => $this->t('Wean'),
          'url' => Url::fromRoute('farm_ranch_ui.wean', ['asset' => $asset->id()], ['query' => ['destination' => $wean_destination]])->toString(),
        ]];
      }
      else {
        // Build each action's URL for this animal: prefill via ?asset and
        // return to the box via ?destination.
        $actions = array_map(fn(array $a) => [
          'label' => $a['label'],
          'url' => Url::fromUri('internal:' . $a['path'], [
            'query' => ['asset' => $asset->id(), 'destination' => $box_destination],
          ])->toString(),
        ], $box_actions);
      }

      $rows[] = [
        'id' => $asset->id(),
        'name' => $asset->label(),
        'url' => $asset->toUrl('edit-form')->toString(),
        'tag' => $tag,
        'age' => $age_days !== NULL ? $this->formatAge($age_days) : '—',
        'actions' => $actions,
      ];
    }
    return $rows;
  }

  /**
   * Builds the Weight & Growth page for a species: a herd summary plus a
   * per-animal table of latest weight, ADG and last-weighed date.
   *
   * @param string $animal_type
   *   The species term machine name or term ID from the route.
   *
   * @return array
   *   A render array.
   */
  public function weight(string $animal_type): array {
    $context = $this->speciesResolver->resolve($animal_type);
    if ($context === NULL || $context['is_child']) {
      throw new NotFoundHttpException();
    }

    $summary = $this->weightData->getHerdSummary($context['type_tids']);
    // Units come from the logged weight quantities; left blank when unknown.
    $units = $summary['units'];
    $suffix = $units ? ' ' . $units : '';

    // Per-animal rows, heaviest gainers first (animals without weights last).
    $animal_query = $this->entityTypeManager()->getStorage('asset')->getQuery()
      ->accessCheck(TRUE)
      ->condition('type', 'animal')
      ->condition('archived', 0)
      ->condition('animal_type', $context['type_tids'], 'IN');
    $this->herdFilter->applyOnFarm($animal_query);
    $animal_ids = $animal_query->execute();
    $assets = $this->entityTypeManager()->getStorage('asset')->loadMultiple($animal_ids);

    // "Weigh" returns to this page after the log is saved.
    $return = Url::fromRoute('farm_ranch_ui.weight', ['animal_type' => $animal_type])->toString();

    // Economics (running cost vs projected market value) — soft integrations,
    // each independently toggled: running cost needs farm_financial_mgmt;
    // pricing needs farm_cattle_prices + the market-pricing setting on.
    [$econ_start, $econ_end] = $this->economics->ytd();
    $herd_ids = $this->economics->herdIds($context['type_tids']);
    $show_running = $this->economics->hasRunningCost();
    $show_pricing = $this->economics->hasPrices();
    $compute_econ = $show_running || $show_pricing;

    $rows = [];
    foreach ($assets as $asset) {
      $animal = $this->weightData->getAnimalSummary((int) $asset->id());
      $row_units = $animal['units'] ?: $units;
      $row_suffix = $row_units ? ' ' . $row_units : '';
      $tag = ($asset->hasField('id_tag') && !$asset->get('id_tag')->isEmpty())
        ? ($asset->get('id_tag')->first()->get('id')->getValue() ?? '') : '';
      $econ = $compute_econ ? $this->economics->animalEconomics($asset, $herd_ids, $context['type_tids'], $econ_start, $econ_end) : [];
      $money = fn($v) => $v !== NULL ? '$' . number_format((float) $v, 2) : '—';
      $rows[] = [
        'id' => $asset->id(),
        'name' => $asset->label(),
        'url' => $asset->toUrl()->toString(),
        'tag' => $tag,
        'weight' => $animal['latest'] !== NULL ? $animal['latest'] . $row_suffix : '—',
        'adg' => $animal['adg'] !== NULL ? $animal['adg'] . $row_suffix . '/d' : '—',
        'adg_value' => $animal['adg'],
        'last' => $animal['last_weighed'] ? \Drupal::service('date.formatter')->format($animal['last_weighed'], 'custom', 'M j, Y') : '—',
        'running_cost' => $show_running ? $money($econ['running_cost'] ?? NULL) : NULL,
        'projected_value' => $show_pricing ? $money($econ['projected_value'] ?? NULL) : NULL,
        'margin' => ($show_running && $show_pricing) ? $money($econ['margin'] ?? NULL) : NULL,
        'margin_negative' => ($econ['margin'] ?? 0) < 0,
        // farmOS prepopulates the log's asset field from the `asset` query param
        // (see farm_ui_action AddEntity). Return here after saving.
        'weigh_url' => Url::fromRoute('entity.log.add_form', ['log_type' => 'observation'], [
          'query' => ['asset' => $asset->id(), 'destination' => $return],
        ])->toString(),
      ];
    }
    // ADG descending; un-weighed animals (NULL) sink to the bottom.
    usort($rows, fn($a, $b) => ($b['adg_value'] ?? -INF) <=> ($a['adg_value'] ?? -INF));

    return [
      '#theme' => 'ranch_weight',
      '#attached' => ['library' => ['farm_ranch_ui/dashboard']],
      '#species' => $context,
      '#summary' => [
        'count_weighed' => $summary['count_weighed'],
        'total' => count($assets),
        'avg_weight' => $summary['avg_weight'] !== NULL ? $summary['avg_weight'] . $suffix : '—',
        'avg_adg' => $summary['avg_adg'] !== NULL ? $summary['avg_adg'] . $suffix . '/day' : '—',
      ],
      '#rows' => $rows,
      '#show_running' => $show_running,
      '#show_pricing' => $show_pricing,
      '#cache' => [
        'tags' => ['asset_list:animal', 'log_list:observation', 'taxonomy_term_list:animal_type'],
        'contexts' => ['user.permissions'],
      ],
    ];
  }

  /**
   * Formats an age in days as "N mo" or "N yr".
   */
  protected function formatAge(int $days): string {
    if ($days < 60) {
      return (string) $this->t('@n d', ['@n' => $days]);
    }
    if ($days < 730) {
      return (string) $this->t('@n mo', ['@n' => (int) round($days / 30.4)]);
    }
    return (string) $this->t('@n yr', ['@n' => round($days / 365, 1)]);
  }

  /**
   * Human-readable "days until due" label (handles today and overdue).
   */
  protected function dueLabel(int $days): string {
    if ($days < 0) {
      return (string) $this->formatPlural(-$days, '1 day overdue', '@count days overdue');
    }
    if ($days === 0) {
      return (string) $this->t('due today');
    }
    return (string) $this->formatPlural($days, 'in 1 day', 'in @count days');
  }

  /**
   * The breeding-age threshold as a rounded "N months" label.
   *
   * Reflects the per-species value configured on /farm/settings/ranch (cattle
   * defaults to 420 days ≈ 14 months).
   */
  protected function breedingAgeLabel(string $species_key): string {
    $months = (int) round($this->breedingData->getBreedingAgeDays($species_key) / 30.44);
    return (string) $this->formatPlural($months, '@count month', '@count months');
  }

  /**
   * Normalises the species context to a breeding settings key.
   */
  protected function breedingSpeciesKey(array $context): string {
    $name = strtolower($context['name'] ?? '');
    return match (TRUE) {
      str_contains($name, 'dairy') => 'dairy_cattle',
      str_contains($name, 'cattle') || str_contains($name, 'cow') => 'cattle',
      str_contains($name, 'sheep') => 'sheep',
      str_contains($name, 'goat') => 'goat',
      str_contains($name, 'pig') || str_contains($name, 'hog') => 'pig',
      str_contains($name, 'horse') => 'horse',
      default => 'cattle',
    };
  }

  /**
   * Title callback for the dashboard route.
   *
   * @param string $animal_type
   *   The species term machine name or term ID from the route.
   *
   * @return string
   *   The page title, e.g. "Cattle dashboard".
   */
  public function title(string $animal_type): string {
    $context = $this->speciesResolver->resolve($animal_type);
    $name = $context['name'] ?? ucfirst($animal_type);
    return (string) $this->t('@species dashboard', ['@species' => $name]);
  }

  /**
   * Title callback for the breeding route.
   */
  public function breedingTitle(string $animal_type): string {
    $context = $this->speciesResolver->resolve($animal_type);
    $name = $context['name'] ?? ucfirst($animal_type);
    return (string) $this->t('@species breeding', ['@species' => $name]);
  }

  /**
   * Title callback for the weight route.
   */
  public function weightTitle(string $animal_type): string {
    $context = $this->speciesResolver->resolve($animal_type);
    $name = $context['name'] ?? ucfirst($animal_type);
    return (string) $this->t('@species weight & growth', ['@species' => $name]);
  }

  /**
   * Builds the Sales & Intake page: herd-change reconciliation + sale/purchase
   * tables bridged to farm_financial_mgmt for the dollars.
   */
  public function salesIntake(string $animal_type): array {
    $context = $this->speciesResolver->resolve($animal_type);
    if ($context === NULL || !empty($context['is_child'])) {
      throw new NotFoundHttpException();
    }
    $tids = $context['type_tids'];
    $request = $this->requestStack->getCurrentRequest();
    $this_year = (int) date('Y', $this->time->getRequestTime());
    $year = (int) ($request->query->get('year') ?: $this_year);

    $summary = $this->salesIntakeData->summary($tids, $year);
    $sales = $this->salesIntakeData->sales($tids, $year, TRUE);
    $intake = $this->salesIntakeData->intake($tids, $year);
    $deaths = $this->salesIntakeData->deaths($tids, $year);

    // Bridge: a prefilled "record income/expense" link for each unpriced row.
    $has_financial = $this->moduleHandler()->moduleExists('farm_financial_mgmt');
    $currency = $has_financial ? ($this->config('farm_financial_mgmt.settings')->get('currency') ?: 'USD') : '';
    $record = function (array $row, string $direction) use ($has_financial): ?string {
      if ($row['priced'] || !$has_financial) {
        return NULL;
      }
      return Url::fromRoute('entity.financial_transaction.add_form', [], [
        'query' => ['ffm_asset' => $row['id'], 'ffm_direction' => $direction],
      ])->toString();
    };
    foreach ($sales as &$s) {
      $s['record_url'] = $record($s, 'income');
    }
    unset($s);
    foreach ($intake as &$p) {
      $p['record_url'] = $record($p, 'expense');
    }
    unset($p);

    return [
      '#theme' => 'ranch_sales',
      '#attached' => ['library' => ['farm_ranch_ui/dashboard']],
      '#species' => $context,
      '#labels' => $context['labels'],
      '#year' => $year,
      '#currency' => $currency,
      '#has_financial' => $has_financial,
      '#summary' => $summary,
      '#sales' => $sales,
      '#intake' => $intake,
      '#deaths' => $deaths,
      '#prev_url' => Url::fromRoute('farm_ranch_ui.sales', ['animal_type' => $animal_type], ['query' => ['year' => $year - 1]])->toString(),
      '#next_url' => $year < $this_year
        ? Url::fromRoute('farm_ranch_ui.sales', ['animal_type' => $animal_type], ['query' => ['year' => $year + 1]])->toString()
        : NULL,
      '#cache' => ['max-age' => 0],
    ];
  }

  /**
   * Title callback for the Sales & Intake route.
   */
  public function salesIntakeTitle(string $animal_type): string {
    $context = $this->speciesResolver->resolve($animal_type);
    $name = $context['name'] ?? ucfirst($animal_type);
    return (string) $this->t('@species sales & intake', ['@species' => $name]);
  }

}
