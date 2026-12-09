# Plan: Control steps — Switch, Set variable, Stop, A/B split

## Goal
Four declarative control steps on the runtime-core handles: Switch, Set variable and Stop (Free), A/B split (Pro, absent from the Lite zip). 1.0 graphs, runs and the runtime-core tests are unchanged.

## Approach

### Contract (core)
- **Outputs by settings.** `Step::outputs()` becomes `outputs( array $config )`, like `handles( $config )`. Set variable's output label and type come from its settings; For each (`loop.item`) and Get data (plan 3, 4) need the same, so core changes once here. `Step` is `@internal`, so the 17 overrides change mechanically. Callers pass the node's config; with no node (catalog, `StepIndex`), `sanitize( [] )`.
  - Checked: the public Extension API is `YayMatik\Extension\*` (`stubs/yaymatik-extension-api.php`, `tests/Unit/Extension/SurfaceTest.php`); neither names `Step::outputs()`. `Register/ExtensionAction` and `ExtensionEmailAction` are internal: their `outputs()` gains the ignored `$config` and still returns the declared `outputs`; the declaration keys don't change. Nothing in `dev/ecosystem/` or `dev/example-extension/` extends `Step` (fake adapters use the Extension API); only `tests/Support/Fake*` do, and they change with it.
- **A step that ends the run.** New interface `Core/Steps/EndsRun` (beside `Container`). Such a step has no exits: `GraphSchema` refuses any edge out of it, the catalog sends `ends: true`, the editor draws no "+" under it. When it completes, the Executor ends the run (see Stop).
- **Rules plugin check on `Step`.** `Step::inactive_plugin( $config ): ?string`, default null, replaces the two `instanceof Criteria` checks (Executor `run_step()`, `Validator::inactive_plugin()`). Criteria and Switch implement it.
- **Item position path.** A frame gains `index` (1 for the first item, + 1 per `next_item()`); no 1.0 run has frames, and runtime-core's frames only exist in tests. `Scope::set_current_step()` also sets `run.path`: the `index`es of the open frames joined by `.` (`"3"`, `"3.1"`), `''` at top level. Read by A/B split.
- **Chosen path in run detail.** `RunPresenter` adds `handle` and `handleLabel` (from the pinned graph node: `handles( $config )[ $handle ]`; null for a step this site can't read). Run detail shows "Path: <label>" for a row with a handle whose step declares no outputs (Switch, A/B split). Condition rows look as in 1.0.

### Switch (Free) — `includes/Workflow/Conditions/SwitchCases.php`, id `switch`, kind `condition`
- `switch` is a PHP reserved word, hence the class name. Kind `condition` per runtime-core decision 6.
- Config `{ cases: [ { id, label, match, rules } ] }`, 1–10 cases. Handles: each case `id => label` in case order, then `default => "Otherwise"`.
- **Case ids** are made once by the editor when a case is added (`createId( 'case' )`) and stored. Never from position or label: reorder and rename keep edges. `default` is fixed and can't be a case id. A missing, invalid or duplicate id is invalid config (PHP never makes ids, so `sanitize()` stays pure).
- **Label** optional, ≤ 40 chars; empty shows "Case N" by current position (display only).
- **Rules** go through the registered `condition` step (Criteria, or CriteriaPro on Pro): per case its `sanitize_item`, rule checks, `context_error`, `uses`, `inactive_plugin`, `evaluate`. Groups and variable comparisons are Pro, as on Condition; `ProUsage` checks Switch cases too. Each case needs at least one rule.
- **Run:** first case whose rules match → its handle; none → `default`. No outputs. Skipped (a rule's plugin is off): its path ends, as Condition's does.
- **Deleting a case that has steps under it.** Editor: confirm "The N steps on this path will be unlinked."; the case and its edge go in one edit; the steps stay on the canvas unlinked, as `removeNode()` leaves them, and the Validator's existing `unlinked` error blocks Activate until they're deleted. A save (any client) with an edge on a handle the config no longer has is refused by `GraphSchema` ("Invalid connection between steps."), as today.

### Set variable (Free) — `includes/Workflow/Actions/SetVariable.php`, id `set_variable`, kind `action`
- Config `name` (required, 1–40 chars, plain text; a label only, not a key, so no character or uniqueness rules), `type` (`text` default, `number`, `money`), `value` (text with variables).
- Output `steps.<id>.value`, label = name, type from `type` (`outputs( $config )`). Shows in later steps' Insert variable; the Validator accepts it only below the step (`reach()`'s `$above`, unchanged).
- **Text:** merge tags resolve as plain text (`Scope::text()`), as in any text field.
- **Number / money:** the value is a fixed number (`.` decimal, as the number input stores it) or exactly one merge tag; anything else is invalid config at save ("Enter a number or one variable."). A tag is read raw (`Scope::get()`), not as text: a money tag renders through `wc_price()` (`DataItem::money()`, e.g. "1.234,50 €" on a `,` decimal store), which no parser should have to undo. A raw value that isn't numeric fails the step ("“{{ tag }}” isn't a number here."). Money is shown in the store currency, as other money outputs are.
- Tests: `{{ order.total }}` into money and number on a store with `.` decimals and one with `,` decimals and `.` thousands (both give the raw float); a fixed `12.5`; mixed text refused at save.
- **Variables are per step and set once per pass.** No run-wide mutable variables: to change a value, add another Set variable and read its id. More than once in a run (inside For each, plan 3): one row per iteration; steps below it in the same pass read that pass's value; after the loop `steps.<id>.value` holds the last pass's value (`set_step_outputs()` overwrites). Plan 3 needs no change here.

### Stop (Free) — `includes/Workflow/Actions/Stop.php`, id `stop`, kind `action`, implements `EndsRun`
- Config `reason`: plain text (no variables: it goes to `runs.error`, which the privacy index reads), ≤ 200 chars, optional; empty = "The workflow stopped the run."
- **Run:** the row completes (no outputs); the Executor clears `queue` and `frames`, closes open container rows `completed`, saves the run `completed` with `error` = reason, `wait_until` null.
- **Where the reason lives:** `runs.error`, no schema change. Run detail already prints `run.error` under the steps as "why the run ended" (muted), and the runs list shows it the same way. No DB version bump.
- **Readers of `runs.error`** (checked): `RunPresenter::run()` (passes it on), `RunDetailSheet` and `WorkflowRuns` (muted text, no failure styling), `RunStore` privacy index (`index_emails()` reads emails out of it) and erase (scrubs it as text), `RunStore::cancel_waiting` (writes it). Stats (`RunStore::stats()`), Health check and counts read `status` only; no query uses `error IS NOT NULL`. None treats it as a failure, so nothing changes. The reason is plain text, so the privacy index finds an email only if the admin typed one into it, as for any other note.
- **Resume:** a Stop row found completed (crash after the row, before the run save) ends the run the same way.
- **Inside a loop body** (plan 3): Stop ends the whole run, not the loop or the item; every open frame and queued step is dropped. A "skip to next item" step would be a new step later.
- **Fan-out:** a node never has several children on one path: `GraphSchema` allows one child per handle, and a step without handles has one. Several steps wait in the queue only after a container (its `after` list, plus its exits) or across a Switch / A/B split's taken path. Stop drops all of them: it ends every pending path of the run.

### A/B split (Pro) — `includes/Pro/Workflow/Conditions/AbSplit.php`, id `ab_split`, kind `condition`
- Registered by `YayMatikProModule`; TS in `apps/admin-page/src/pro/`. `ProCatalog::STEPS` gets `ab_split => condition`, so a Lite site keeps a saved node as "needs Pro", and `check-lite-zip.sh` greps `ab_split` in the Lite `assets/dist`.
- Config `{ variants: [ { id, label, weight } ] }`, 2–5 variants; defaults `a` "A" 50, `b` "B" 50; added ones get `createId( 'variant' )`. Handles: variant `id => label`.
- **Weights:** whole percents, each 1–99, sum exactly 100; else invalid config ("Weights must add up to 100%.").
- **Pick:** `bucket = hexdec( substr( md5( "{run_id}:{step_id}:{path}" ), 0, 8 ) ) % 100`, then cumulative weights in variant order. `path` is `run.path`, the item position path of the enclosing frames (`"3"`, `"3.1"`, `''` at top level), not the run-unique iteration counter: a replay (plan 6) that rebuilds the frames gets the same positions and picks the same path. Each loop item picks on its own. No outputs; the chosen path shows in run detail.

### Editor
- `defineStep` gains `handles?( config )` and `outputs?( config )`; `handlesOf()` and `availableVariables()` use them, else the catalog's. Switch, A/B split, Set variable define them. Parity: a shared fixture `tests/fixtures/handles.json` (config → handles) run by PHPUnit and Vitest; `variables.json` gets a Set variable case.
- **Inactive step** (plugin off, or a Pro step on Lite): handles = the distinct `sourceHandle`s of its saved edges, in edge order, labelled "Path 1…n", no "+" under them. Its edges stay drawn.
- "+" menu: the registry's condition-kind steps (Condition, Switch, then A/B split when Pro registers it), then Action. Set variable and Stop are in the action picker under a "Flow" category.
- Switch panel: case rows (label, rules editor of Condition, up/down, delete, add up to 10). A/B panel: variant label + weight, running total, add / delete (2–5). Delete with steps under it as above.
- `structure.ts` mirrors `GraphSchema` for `ends`; every `kind === 'condition'` that means Criteria (`registry.ts`, `structure.ts`, `validation.ts`, `StepPanel.tsx`, `templates/core/meta.ts`) is checked and narrowed to `block === 'condition'` where it does.

### Kind `condition` in PHP (audit)
- `GraphSchema::prepare()` `$known`: a condition node must name its step; holds for Switch and A/B split. A kept condition (A/B split on Lite) isn't a container (`is_container()` needs an action). No change.
- `Validator`: no reader of the kind besides `no_action` (actions only); `inactive_plugin()` moves to `Step::inactive_plugin()`.
- `ProUsage::node()`: rules checked for `Criteria::ID` only → also Switch cases. `ProCatalog::missing()`'s features come from the registered `condition` step, which Switch uses, so they hold.
- `Catalog`: no kind-specific code.
- `Executor`: `stored_handle()`'s 1.0 fallback is for `Condition` (the class), so Switch and A/B split (not `Condition` subclasses) never fall back; their rows always carry `handle`.
- `TemplateBuilder`: treats every condition-kind step as `then` / `otherwise`. Until plan 10 it refuses a step with handles other than those: "Step \"x\": a step with more than Yes / No paths can't be used in a template yet." Its `then` / `otherwise` chains are unchanged.

### Text
- Descriptions: Switch "Take the path of the first case whose rules match, otherwise the Otherwise path."; Set variable "Save a value under a name for later steps."; Stop "End the run here as completed."; A/B split "Send each run down one path at random, by weight." (wording may be polished in CP).
- "Case %d" and "Path %d" (PHP and TS) carry translator comments (`/* translators: %d: case number, starting at 1 */`).

### Upgrade test (1.0 → this branch)
`./run.sh check-upgrade --wp-env`, from `/Users/imac/yaymatik-submitted/` (Lite `yaymatik-automation-for-woocommerce.zip`, Pro `yaymatik-pro.zip`), Lite → Lite, Pro → Pro, Lite → Pro. Today's assertions stay (DB 9, rows, waiting run resumes on its 1.0 path). `check-upgrade.php` adds, after the update:
- the seed has an unsubscribe (added if missing); it's still there and still blocks a customer email;
- every seeded 1.0 workflow opens (`GraphSchema::prepare()` ok, no new issues) and saves without reading as edited;
- a new workflow Trigger → Set variable → Switch (case on order total → Send internal email with `{{ steps.<id>.value }}`; Otherwise → Stop "Low total") runs on two orders: one takes the case, one ends `completed` with "Low total" in `runs.error`;
- Pro targets: the same with A/B split before the email; the chosen handle is stored and matches the hash pick.
- `run_steps` and `runs` counts of 1.0 rows unchanged; DB version still 9.

## Checkpoints
1. ✅ **Core contract + Set variable + Stop** (c0ef7f3) — Risk: 3 — `outputs( $config )` across steps and callers; `EndsRun` (`GraphSchema`, catalog `ends`, Executor end-run); `Step::inactive_plugin()`; frame `index` + `run.path`; `SetVariable`, `Stop` in `YayMatikModule`. Tests: `StepContractTest` (every step's outputs with defaults equal today's); `GraphShapeTest` (edge out of Stop refused; 1.0 fixtures unchanged); `ExecutorTest` (Set variable number / money / text with `.` and `,` decimal stores, non-numeric fails; `run.path` inside nested fake containers; Stop at top level and inside a fake-container body ends the run `completed` with the reason and closes the container row; a completed Stop row re-read on resume ends the run); `ValidatorTest` (Set variable output only below; type in `variables()`). Every runtime-core test passes unchanged.
2. ✅ **Switch + A/B split + run detail path** (2df486c) — Risk: 2 — `SwitchCases` (Free), `AbSplit` (Pro) + `ProCatalog`, `ProUsage` for Switch cases, `RunPresenter` `handle` / `handleLabel`, `TemplateBuilder` guard. Tests: Switch first match wins, default, reorder keeps ids, dangling edge refused, skipped when a rule's plugin is off, Pro rule features need Pro on Lite; A/B weights rules, determinism (same run + step + path → same handle; a different iteration counter with the same path → same handle), spread over 10 000 run ids within ±2 % of weights; `pnpm test:php:lite` (A/B absent, saved node kept as needs-Pro).
3. ✅ **Editor** (76d6c81) — Risk: 2 — TS steps (`steps/conditions/switch`, `steps/actions/set-variable`, `steps/actions/stop`, `pro/…/ab-split`), `defineStep` handles / outputs, inactive-step handles, "+" menu, Flow category, case / variant delete flow, `ends` in `structure.ts`, run detail "Path:", `./run.sh meta-fixture`. Tests: Vitest parity (`handles.json`, `variables.json`), structure, graph, `pnpm test:lite`. `/wcheck` steps for Jack.
4. ✅ **Upgrade check + Lite zip + docs** (99f34f5) — Risk: 3 — `check-upgrade.php` additions above, three paths; Lite zip build + `check-lite-zip.sh` passes and fails on a planted `ab_split`; docs: `workflow-core-design.md` (control steps, `EndsRun`, outputs by settings), `workflow-core-decisions.md` (the decisions below), ROADMAP-dev V11.6; summary `control-steps-summary.md`.

## Left out of the asked scope (proposed)
- **Rules on step outputs** (Switch / Condition comparing `steps.<id>.value`): rules read data items and trigger facts only (`DataRegistry::field()`); adding outputs touches Criteria, Operators, the TS rule picker and `ProUsage`. Without it Set variable feeds text fields only. See decision 2.
- **Set variable types date and yes/no; expressions (math on values):** no parser in core; text / number / money cover the v1.1 templates.
- **Adding up across loop items** (sum, append): plan 3 gives `steps.<loop>.count`; a running total is its own step later.
- **A/B results per variant** (conversions): needs attribution; reporting is v1.2.
- **Drag to reorder cases:** up / down buttons only.

## Out of Scope
- `TemplateBuilder.php` / `shared/canvas/flow.ts` chain handles for Switch (plan 10).
- For each, `loop.*`, the container card (plan 3); retries and replay (plan 6).
- A schema change: none needed.

## Decisions (Dec 9, Jack)
1. Outputs by settings: `Step::outputs()` becomes `outputs( array $config )` on every step, not a second method; public Extension API unchanged (checked above) — confirmed
2. Rules on step outputs: out of this plan. Follow-up: plan 3 adds rules on `loop.item` and `steps.<id>.value` through one field-source seam (README plan 3 scope) — confirmed
3. Branching steps are kind `condition` (Switch, A/B split; runtime-core decision 6); Set variable and Stop are actions in a "Flow" category; PHP kind readers audited above — confirmed
4. Deleting a case / variant with steps under it: confirm, then its steps stay unlinked (Validator `unlinked` blocks Activate); not deleting the subtree — confirmed
5. Stop's reason in `runs.error` with status `completed`, plain text without variables; no schema change; no reader treats `runs.error` as failure — confirmed
6. Stop ends the whole run, also inside a loop and across every pending path (no fan-out on one path; queued steps after a container dropped too) — confirmed
7. A/B pick hashes run id + step id + the item position path of the enclosing frames (`"3"`, `"3.1"`, `''` at top level), not the iteration counter; weights whole percents summing to 100 — changed, confirmed
8. Set variable types: text, number, money; number / money = a fixed number or one merge tag read raw — confirmed
9. Inactive step's saved handles drawn as "Path 1…n" from its edges, no "+" — confirmed
10. Run detail "Path: <label>" only for rows with a handle on steps without outputs (Condition rows unchanged) — confirmed
11. Set variable values are snapshots for every type, text capped at 1,000 characters, kept until run history cleanup; privacy policy line; erase in plan 9 (decisions doc SV) — confirmed (Dec 9, after CP1 review)

## Deviations
- CP1: number / money Set variable refuses a tag with filters (a filter gives text, never the raw number); review fix.
- CP1: Stop closes the open container rows one by one (`completed`, error null) instead of `close_steps()`, which writes an error string.
- CP1: Set variable has `sample_outputs()` (a value without variables is its own sample), so previews and test emails show it; review fix.
- CP1: `dev/scripts/check-runs.php` and `check-ecosystem.php` follow the new `outputs( $config )` / `set_current_step( …, $path )`; review fix.
- CP1: `ends` (catalog type) and `run.path` have their readers in CP3 (editor) and CP2 (A/B split).
- CP1 review (important): a text Set variable stores rendered text, so customer data (a name, an email inside a sentence) sits in runs where the privacy index and erase don't reach it. Jack (Dec 9): keep the snapshot for every type; cap text at 1,000 characters; run history cleanup deletes it (`run_retention_days`, default 90, checked); privacy policy line; decisions doc SV; erase follow-up in plan 9 (README).
- CP2: new field type `paths` (`Field::paths( $key, $label, $item )`, `{ id, label, … }` rows), used by Switch `cases` and A/B split `variants`; the catalog sends `item`, which the CP3 panel reads.
- CP2: `ModuleRegistry` takes any `Step` of kind `condition` from `Module::conditions()`, not only `Condition` subclasses (Switch and A/B split are plain `Step`s).
- CP2: minimal TS `defineStep`s for `switch` and `ab_split` so catalog parity holds; their panels come in CP3.
- CP2: case and path ids are stored as sent (no `sanitize_key()` lowercasing, which would detach an edge on `Case-A`); `is_valid_id()` refuses anything else. Review fix.
- CP2 review: a Switch rules error carries its `case` index (A/B: `path`) through `Validator::config_issue()`; `missing_data` points at a `paths` field too; run detail computes each step's handle labels once.
- CP2 review, skipped: `ProUsage::texts()` also scans case / path labels; a label with `{{` only marks the node needs-Pro when it names a Pro tag, harmless. CP3 items: `validation.ts` `inactiveRulePlugin` assumes Criteria for every condition kind; StepForm has no `paths` widget yet.
- CP3: TS `Step.handles` / `outputs` are functions of the settings; `handlesOf( graph, node )` takes the graph so a condition this site can't read numbers its saved paths. Canvas cards read the graph from `CanvasGraphContext` (was `CanvasTriggerContext`).
- CP3: `Step.inactivePlugin( config )` mirrors PHP `Step::inactive_plugin()`; Criteria and Switch set it, replacing `validation.ts`'s Criteria-only check.
- CP3: `updateNodeConfig()` drops the edge of a path the new settings no longer have (deleted case / variant), so the delete is one edit.
- CP3: `availableVariables()` takes `outputsOf` from its caller (the registry's steps import it); none from an inactive step, as in PHP.
- CP3: `createId()` moved to `model/ids.ts`: step folders import it, and `model/graph.ts` imports the steps.
- CP3: children under 3+ paths sit `2 × BRANCH_OFFSET` apart (two paths unchanged); handles past two spread over 10–90% of the card with cut labels. Review fix.
- CP3: no "+" under Stop (`ends`) or under a condition this site can't read; still allowed under an inactive action. Review fix.
- CP3: `needsProductReviews` reads Switch cases too. Review fix.
- CP3: the Lite meta fixture's `proMissing` gains `ab_split` (CP2's copy left it out).
- CP4: the upgrade check compares each 1.0 workflow's issues with the ones 1.0 itself reported (a 1.0 review template already had `missing_data`, since 1.0's activate skipped validation); no new issue may appear. Set variable money is compared as a number.
- CP4 review: `Field::paths()` loses `$item` (no reader; the Switch and A/B split panels are custom); the catalog no longer sends `item`.
- CP4 review: swapping a step for Stop drops its link down (`setNodeStep()`); `TemplateBuilder` refuses a step after Stop with its own message; an A/B share sent as `"50.0"` counts as 50.
- CP4 review: past four paths the handles keep 72px apart and may run past the card. Canvas cards read `{ edges, trigger }` from `CanvasGraphContext`, memoised, so dragging a card doesn't redraw the others.
- Browser test: React Flow measured a card's handles only at mount, so adding, deleting or moving a case / path left edges undrawn or starting from old spots until reload. `NodeCardView` calls `useUpdateNodeInternals()` when its handle ids or their order change (editor and read-only canvas; a label change alone doesn't).
- Browser test (older bug): the "+" menu and the email actions menu were modal Radix menus, whose scroll lock sets `overflow` on `<body>` and shifted the page under the admin bar. Both are now `modal={false}`, like the other two menus; the popovers are non-modal by default.
- Browser test: an empty Stop reason shows the default reason on the card (the catalog placeholder, PHP `Stop::default_reason()`), not "Not set".
- Browser test: past two paths a card was still `CARD_WIDTH`, so 5+ labels ran past its edges and short ones were cut. A card is now `nodeWidth( paths )` = max(`CARD_WIDTH`, 88px a path); each path gets an equal slot and the label row spans the whole card, so pills sit over their handles. New steps line up by centre, not left edge (`addNode()`). Supersedes the CP4 review's 72px spacing.
- Browser test: `addNode()` placed a child by the path count at the time, so after a 5th case its child landed on another. When a step's paths change (`updateNodeConfig()`: add, delete, reorder), it keeps its centre as its width changes and each step under it moves under its path, with its subtree by the same amount (not the steps inside a container, which move with it). Trade-off: a step under such a path that the user moved by hand is placed again.
- Browser test: run detail showed a Set variable's card summary ("Order value = Order total"), not what it set. `runResults.ts` gives it "<name> = <value>" from `output.value`: number and money as stored, text whitespace-collapsed and cut at 80 characters with "…" (the line wraps, and text may run to 1,000). No output (e.g. a failed or old row) falls back to the summary.
- Browser test: a modal dialog (Activate / Deactivate confirm, Rename, Insert variable), like the "+" menu before, hid the admin bar and showed a band over the header. Radix's scroll lock (react-remove-scroll-bar) sets `overflow: hidden`, `position: relative` and margins on `<body>` with `!important`; with `<html>` not scrolling in the editor, `<body>` became the scroller. One rule in `preflight.css` undoes them on `body.yaymatik-page[data-scroll-locked]`; dialogs, menus and selects stay modal (react-remove-scroll still blocks wheel and touch scrolling behind them, the overlay still takes clicks). The `modal={false}` on the "+" and email-actions menus (c2af71f) is reverted. jsdom does no layout, so checked in Chrome on wp.test (editor, `<html>` not scrolling): with the Rename dialog, the "+" menu and the Wait unit select open, `body[data-scroll-locked]` is set while `<body>` stays `overflow: visible`, `position: static`, margin and padding 0; admin bar at 0–32px, app header at 32px; `<body>` has `pointer-events: none` and a click on a card behind the dialog closes the dialog without opening the step panel; Escape closes the dialog and releases the lock; no console errors.
- Browser test, Lite: the free edition can't be opened on wp-env (admin-shell's `PluginSubmenu::redirect_to_licenses()` sends the page to Licenses with `yaymatik_dev_edition=lite`), so T7 is covered by tests. New: `canAddUnder()` (moved out of `WorkflowNodeCard`, so it is testable) with its test, "+" menu condition list, action picker lists Set variable and Stop, TS and PHP Activate refused on a saved A/B split with its path's step still linked.

## Follow-ups
- Plan 10 (template-registry): a stored graph whose step has 3+ paths draws the wider card from its saved left edge (no re-centre on load); template graphs with a Switch or A/B split must be laid out centred. In README § 10.
- Backlog (pre-existing): the editor can't insert a step between two linked steps; "+" shows only under a path with no step. In README § 10 Backlog.
- Dev tooling: browser testing the free edition on wp-env needs a way past admin-shell's license redirect (`PluginSubmenu::redirect_to_licenses()` with `yaymatik_dev_edition=lite`). Not fixed here.

## Meta
- Dev: Jack
- Target branch: feature/v11-control-steps
- Base branch: develop
