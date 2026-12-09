# Summary: v11/control-steps

Plan: [control-steps.md](control-steps.md). Branch `feature/v11-control-steps`.

| CP | Commit | Delivers |
|---|---|---|
| 1 | c0ef7f3, a0f844b | Outputs by settings, `EndsRun`, Set variable, Stop; text capped, privacy policy line |
| 2 | 2df486c | Switch, A/B split (Pro), run detail path, TemplateBuilder guard |
| 3 | 76d6c81 | Editor: paths by settings, Switch and A/B split panels, Flow steps |
| 4 | 99f34f5 | 1.0 upgrade check with the new steps, Lite zip check, docs |

Four new steps: Switch, Set variable and Stop in the free plugin, A/B split in YayMatik Pro. 1.0 workflows look and run as they did.

## 1. Contract changes

- `Step::outputs( array $config )` on every step (was `outputs()`). Callers pass the node's config, or `sanitize( [] )` where there is no node (catalog, step index). The Extension API is unchanged.
- `Step::inactive_plugin( $config )`, default null. The Executor and the Validator call it on every step, in place of two `instanceof Criteria` checks. Criteria and Switch implement it.
- `Core/Steps/EndsRun` (`reason( $config )`): no edge may leave the step; the catalog sends `ends: true`.
- `Field::paths( $key, $label )`: rows `{ id, label, … }`, one handle each. The step's own panel draws the rest of a row.
- `ModuleRegistry` takes any step of kind `condition` from `Module::conditions()`.
- A loop frame counts its items (`index`); `run.path` joins the open frames' indexes.

## 2. Steps

| Step | Edition | Kind | Paths | Outputs |
|---|---|---|---|---|
| Switch (`switch`, `SwitchCases`) | Free | condition | each case, then `default` (Otherwise) | none |
| A/B split (`ab_split`) | Pro | condition | each path | none |
| Set variable (`set_variable`) | Free | action, Flow | one | `value`, labelled and typed by its settings |
| Stop (`stop`) | Free | action, Flow, `EndsRun` | none | none |

- **Switch.** Each case's rules go through the registered Condition step (CriteriaPro on Pro). The first case that matches wins, else Otherwise. Case ids are stored as sent and must pass `GraphSchema::is_valid_id()`. A rules error carries `case` (A/B split: `path`) to the panel.
- **A/B split.** `md5( "{run}:{step}:{path}" )`, first 8 hex digits, mod 100, against the shares in order. Shares are whole percents, 1–99, adding up to 100; 2–5 paths.
- **Set variable.** Text renders merge tags and is cut at 1,000 characters. Number and money take a fixed number, or one merge tag without filters read raw.
- **Stop.** The reason, plain text up to 200 characters, goes to `runs.error` of a `completed` run. The Executor completes open container rows and drops the queue and the frames. It ends the whole run, also inside a loop.

## 3. Editor

- `defineStep` takes `handles( config )`, `outputs( config )` and `inactivePlugin( config )`. `Step.handles` and `Step.outputs` are functions of the settings.
- `handlesOf( graph, node )`: a condition this site can't read keeps its saved paths, numbered "Path 1…n", with no "+".
- "+" lists every condition-kind step (Condition, Switch, then A/B split with Pro), then Action. No "+" under Stop.
- Switch panel: case rows (name, up / down, delete, the Condition rules editor), up to 10. A/B split panel: name and share per path, running total, 2–5.
- Deleting a case or path drops its edge in the same edit (`updateNodeConfig()`). When steps hang under it, the panel asks first; they stay, unlinked.
- A card widens with its paths (`nodeWidth()`: 88px a path, at least `CARD_WIDTH`); past two paths each gets an equal slot, and only a longer label is cut. Steps under it sit `2 × BRANCH_OFFSET` apart, centred under it. When its paths change (add, delete, reorder) it keeps its centre and the steps under it move under their paths, with what hangs below.
- Run detail shows "Path: <label>" for a step without outputs that took a path.
- Parity: `tests/fixtures/handles.json` (PHP `HandlesFixtureTest`, Vitest `handles.test.ts`); `variables.json` has a Set variable case.

## Unchanged on purpose

- `TemplateBuilder` and `shared/canvas/flow.ts` chain only Yes / No paths. `TemplateBuilder` refuses a condition-kind step with other paths until plan template-registry.
- No schema change; DB version stays 9.

## Verification

| Check | Result |
|---|---|
| `pnpm test:php` / `test:php:lite` | 1414 / 1142 pass |
| `pnpm test` / `test:lite` | 614 / 493 pass |
| `pnpm build`, `pnpm lint`, phpcs | clean (3 lint warnings in kit files, outside this plan) |
| Lite zip | `check-lite-zip.sh` passes (23 names; rerun on the Dec 9 build); fails with `ab_split` planted in `assets/dist` |
| `check-upgrade`, 3 paths | Lite → Lite, Pro → Pro, Lite → Pro all pass, from the submitted 1.0.0 zips: 1.0 workflows open with the issues 1.0 gave them and save as no edit; the unsubscribe stays and still skips a customer email; Set variable → Switch → emails / Stop runs on three orders (Big case, Otherwise then Stop with "Low total", unsubscribed customer skipped); on Pro the A/B split's stored path matches `AbSplit::pick()` |
| `check-upgrade` rerun (Dec 9, after the browser-test fixes, zips of 6918613) | Lite → Lite 38, Pro → Pro 40, Lite → Pro 40 checks, all pass: the same 1.0 checks, the waiting run resumes and completes, Controls big / small / gone, A/B path `b` on Pro |
| Browser (Jack, Dec 9) | T1–T6, T8–T9 pass; T7 (free edition) replaced by tests, below |
| `/wcheck` (Dec 9) | dialog, "+" menu and select keep the admin bar and header in place; a dialog blocks clicks behind it; Escape closes it; no console errors |

## Free edition coverage (T7)

wp-env can't open the free edition's page (admin-shell's license redirect), so these tests stand in, under `pnpm test:lite` and `pnpm test:php:lite`:

| What | Test |
|---|---|
| A saved `ab_split` stays as needs-Pro | `tests/Unit/Core/Definition/ProUsageTest.php` `test_the_free_edition_keeps_a_saved_ab_split_with_its_paths`; `model/proUsage.test.ts` "names each Pro part, and nothing else" |
| Its paths are "Path 1…n" from its edges | `model/graph.test.ts` "numbers the saved paths of a step this site can't read" |
| Its edges stay | `ProUsageTest` `test_the_free_edition_keeps_a_saved_ab_split_with_its_paths` (config and `sourceHandle` stored as sent) |
| No "+" under it | `model/structure.test.ts` "offers \"+\" under a step that runs on, not under Stop or a split the free plugin keeps as saved" |
| Activate refused, its path's step still linked | `ProUsageTest` `test_the_free_edition_keeps_a_saved_ab_split_with_its_paths` (`Validator::errors()` = needs_pro on the split only); `model/proUsage.test.ts` "blocks Activate on a saved A/B split in the free edition; the step on its path stays linked" |
| "+" menu: Switch, no A/B split | `model/structure.test.ts` "lists Switch among the conditions to add; A/B split only with Pro" |
| Set variable and Stop in the action picker | `pages/editor/StepPicker.test.tsx` "offers Set variable and Stop among the actions" |
| The Lite zip has no `ab_split` | `dev/scripts/lib/check-lite-zip.sh`, run by `./run.sh release` (23 names checked) |
