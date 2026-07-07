# Farm Ranch UI

> Species-specific livestock dashboards, rendered natively inside
> [farmOS](https://farmos.org).

Farm Ranch UI gives each livestock **species** its own dashboard — cattle,
goats, pigs, sheep, or anything in your `animal_type` vocabulary — with the herd
at a glance, a breeding workflow, pastures, weights and growth, and (optionally)
per-animal economics. It's built the farmOS-native way: server-rendered PHP
controllers, Twig, and Views — **no Vue, no JSON:API, no separate front end**.

Nothing is hard-coded to cattle. Every page is parameterized by species and uses
species-correct language automatically — a birth is *calving* for cattle,
*kidding* for goats, *farrowing* for pigs; a young female is a *heifer*,
*doeling*, or *gilt*.

- **farmOS:** 4.x · **Drupal:** 10 / 11

---

## What you get

- **A dashboard per species** at `/ranch/dashboard/{species}` — head count, herd
  composition (by stage and sex), how many cows are pregnant / open / exposed,
  how many are ready to breed, average daily gain, and (if enabled) herd
  economics.
- **A breeding workflow** — a five-box pipeline (Breeding → Preg checking →
  Calving → Weaning → Ready to breed) with live counts; click a box to see and
  act on the animals in it, with each row linking to the right log or quick form
  (breed, pregnancy check, birth, wean).
- **Fields & Pastures** — the species' land and grazing at a glance (with a
  rotation Gantt when the grazing plan module is present).
- **Weight & Growth** — latest weight and average daily gain per animal, sorted
  by ADG, with a one-click prefilled weigh-in.
- **Herd economics (optional)** — running cost, projected market value, and
  margin per animal and for the herd, when the financial and price modules are
  installed.
- **Menus that follow your herd** — a species only gets a dashboard menu while it
  has live animals on the farm; add your first sheep and the Sheep menu appears,
  sell the last one and it goes away.

---

## Install

```bash
drush en farm_ranch_ui -y
drush cr
```

Dashboards appear in the farmOS toolbar, one submenu per species that has active
animals.

### Requirements

Core dependencies (declared in `farm_ranch_ui.info.yml`): `farm_animal`,
`farm_land`, `farm_log`, Views, Taxonomy, and Better Exposed Filters.

### Optional integrations (used only if present — the module degrades gracefully)

| Module | Adds |
|---|---|
| `farm_breeding` | the breeding pipeline and stage data |
| `farm_animal_disposition` | disposition-aware herd counts (dead / sold animals drop out) |
| `farm_grazing_rotation_plan` | the rotation Gantt / grazing plan on Fields & Pastures |
| `farm_financial_mgmt` | per-animal and herd **running cost** |
| `farm_cattle_prices` | live USDA **market values** for cattle economics |

None of these are hard dependencies; each surface simply hides when its module
isn't installed.

---

## Using it

- **Pick a species** from the toolbar (e.g. *Cattle Dashboard*). The pages —
  Dashboard, Fields & Pastures, Breeding, Weight & Growth — are the same for
  every species, with the right terminology.
- **Work the breeding pipeline.** Each box is a stage of the reproductive cycle;
  the rows link straight to the action (a heifer in *Ready to breed* links to the
  breeding quick form; an animal in *Weaning* links to the wean form). Cows
  re-enter through *Breeding*, not *Ready to breed* — that box is the heifers'
  first-breeding on-ramp.
- **Record weights** from the Weight & Growth page — the "Weigh" link opens a
  prefilled observation log (farmOS records weights as quantities on logs). Once
  two weigh-ins exist, average daily gain shows up automatically.
- **Filter the herd list** by breed, sex, or name, and choose how many rows to
  show; the filter collapses out of the way until you use it.

---

## Settings

**Farm settings → Ranch UI** (`/farm/settings/ranch`):

- **Breeding and weaning ages** per species — the thresholds that drive the
  "ready to breed" and "ready to wean" logic (defaults are cattle-oriented; set
  your own for goats, sheep, pigs).
- **Show market pricing** — turn the projected-value / margin columns on or off.
  With it off you still get running cost; with it on you also get market value
  and margin (cattle only, since prices come from the cattle-price feed).

---

## How it fits together

- **Species terminology** is resolved centrally (`SpeciesResolver`) by walking
  the `animal_type` taxonomy, so a new species inherits correct labels with no
  per-species code.
- **Herd membership** respects `farm_animal_disposition` when present: animals
  marked dead, sold, or otherwise off-farm drop out of counts and lists (falling
  back to the archived flag otherwise).
- **Economics** is a soft composition: running cost from `farm_financial_mgmt`,
  weight from this module, and market price from `farm_cattle_prices` — each
  guarded so a missing piece degrades to a dash rather than an error.

## Good to know

- Weights are **quantities on observation logs**, not a dedicated weight log type
  — that's the farmOS-native model, so your weigh-ins live with the rest of your
  records.
- The dashboards are **read-and-route**: they summarize and send you to the
  correct farmOS form to record data, rather than duplicating data entry.
- Everything renders server-side; there's no separate app to build or deploy.

## Permission

- **Access ranch UI** — view the species dashboards and their pages.
