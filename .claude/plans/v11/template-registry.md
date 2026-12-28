# Plan: v11 10a template-registry

## Goal

The 20 core templates (9 free, 11 Pro) come from PHP through the catalog, byte for byte as today. A workflow remembers the template it came from. Activate warns when another active workflow does the same job.

## Research (develop b398d92a, Dec 25)

- `origin/develop` is still b398d92a: nothing moved, nothing changes for this plan.
- TS core templates: `apps/admin-page/src/routes/workflows/templates/` (7 folders, 9 templates) and `src/pro/routes/workflows/templates/` (6 folders, 11 templates), listed by `templates/index.ts` + `@edition/templates` (`pro/templates.ts`: Pro's 11 only while licensed; `lite/templates.ts`: none). Helpers: `core/{flow,email,defineTemplate,types}.ts`. Readers keep `core/{meta,plugins,registry}.ts`.
- Catalog: `Catalog::templates()` (`Core/Definition/Catalog.php:49`) sends extension templates only: `TemplateBuilder::graph()` per chain, hidden ids from `StepIndex::hidden_templates()` (an option read; `TemplateCheck` runs only when the fingerprint changes), `plugin` = module id. Called once per admin page (`AdminPage.php:99`).
- Modules: `ModuleRegistry::classes()` = `[ YayMatikModule, WoocommerceModule ]`; licensed Pro swaps in `YayMatikProModule` / `WoocommerceProModule` (`Pro/Boot.php:36,56`). Unlicensed Pro and Lite keep the free modules. That already gives 9 / 20 / 9.
- Extension template ids and `workflow` keys start with `<module>_` (`Declaration::own_id_error()`), core ids don't: no clash.
- Create: `RestAPI::create_workflow()` → `Validator::prepare_new()` (name, graph) → `WorkflowStore::create( $name, $graph, $hidden )`; the insert writes no `settings` (NULL). PUT: `Validator::prepare_changes()` accepts `settings` with `runLimit` / `transactional` only and answers 400 to any other key. Every settings writer (`with_run_limit`, `with_transactional`, `with_replaces`) keeps unknown keys.
- Activate dialog: `ActivateDialog` (`shared/actions/WorkflowActions.tsx:263`), opened from the Overview (`WorkflowOverviewPage.tsx:217`), the editor (`WorkflowEditor.tsx:398`, confirm runs `saveFirst` then activate) and the list's row menu (`WorkflowRowMenu.tsx:128`). The list's bulk bar has Deactivate and Delete only: no bulk Activate, nothing to change there. Hand-over choices render as `children` of `ConfirmDialog`.
- `WorkflowStore::active_for_trigger( $step_id )`: one query, active + same live `trigger_id`, hidden (broadcast) workflows left out.
- Guarded templates (consent correction): `customer.unsubscribed is_false` sits in 4 files (free `review-request`, `first-order-thank-you`; Pro `win-back`, `cross-sell-upsell`), 10 templates (the Pro review reminder reuses the free check).
- Catalog on wp-env today (Pro, licensed, acme example extension on): `to_client()` median 2.13 ms, p90 2.75 ms (30 runs); 115,287 B JSON, 18,921 B gzipped; `templates` 3,208 B (3 acme templates).

## Approach

### Where things live

| What | Path | Class |
|---|---|---|
| Template contract | `includes/Workflow/Core/Templates/Template.php` | `YayMatik\Workflow\Core\Templates\Template` (abstract) |
| Chain helpers (port of `flow.ts` + `email.ts`) | `includes/Workflow/Core/Templates/Chain.php` | `Chain` |
| Registry | `includes/Workflow/Core/Templates/TemplateRegistry.php` | `TemplateRegistry` |
| Activate warning | `includes/Workflow/Core/Templates/SimilarWorkflows.php` | `SimilarWorkflows` |
| Free templates | `includes/Workflow/Templates/<Group>/<Name>.php`, one folder per `workflow` key, like the TS folders | e.g. `YayMatik\Workflow\Templates\AbandonedCheckout\CheckoutReminderCoupon` |
| Pro templates | `includes/Pro/Workflow/Templates/<Group>/<Name>.php` | e.g. `YayMatik\Pro\Workflow\Templates\CrossSellUpsell\CrossSellCoupon` |

- **`Template`**: `public const ID`; `id()`, `workflow()`, `category()`, `created()`, `name()`, `description()`, `steps()` (a chain in `TemplateBuilder`'s format), `runs_with_versions(): bool` (default false). A group's base class in its folder (e.g. `CrossSellTemplate`) holds `workflow()`, `category()`, `created()` and the texts its versions share. `CrossSellTemplate::runs_with_versions()` is true: that keeps the cross-sell rule out of core as a hard-coded group name.
- **Listing follows the module layout.** `Module::template_classes(): array` (default `[]`), Template classes in library order. `YayMatikModule` lists the 7 free groups' classes in today's order; `YayMatikProModule` returns `parent::` + Pro's 11. Lite and unlicensed Pro run `YayMatikModule`: 9. Licensed Pro: 20. Named `template_classes()` because `ExtensionModule::templates()` already returns declared args by id.
- **`Chain`** (static): `line( $trigger, $steps )`, `wait()`, `email()`, `coupon( array $overrides )` (Generate coupon's field defaults, then the overrides, as `{ ...generateCouponStep.defaults(), ...overrides }`: e.g. `amount` + `expiry_days`, or first-order and win-back free shipping's `discount_type` `free_shipping` with `amount` null), `rule()` (with `valueType` `value`), `customer_email( $subject, $heading, $lines )`, `email_message( $paragraphs )`, `COUPON_LINE`, `ITEM_LINES`. `email_message()` ports `emailMessage()` exactly: `&`, `<`, `>` escaped in that order, then `"\n"` → `"<br>\n"`, one `<p>` per paragraph joined by `"\n"`. Not `esc_html()`: it also escapes quotes and breaks `default: "there"`.
- **`TemplateRegistry`**:
  - `to_client(): array`: core templates first (each class's chain through `TemplateBuilder::graph()`, configs as objects, keys `id name description category workflow createdAt graph`, **no `plugin`, no `before`**), then extension templates exactly as `Catalog::templates()` does today, which it replaces. `Catalog::to_client()` calls it; nothing else does. A core chain that fails to build is skipped like a hidden extension template (a step of a plugin that is off); the PHPUnit guard makes that impossible for the 20.
  - `group( string $id ): ?array` → `[ 'workflow' => string, 'together' => bool ]` for a template in the catalog now, else null. Reads `ID` / `workflow()` / `runs_with_versions()` of the listed classes and the extension args (`workflow` key; `together` false) minus `StepIndex::hidden_templates()`. Never calls `steps()` or `TemplateBuilder`, so create and the warning build no template, and `StepIndex` / `TemplateCheck` never see core templates.
- **What plan 11 adds without touching core**: Pro template classes under `includes/Pro/Workflow/Templates/` listed in `YayMatikProModule::template_classes()`, their chains using the scaffolds' step ids. While a product is off its step isn't registered, `TemplateBuilder` fails, and the library leaves the template out. `group()` still knows the id then (it builds nothing): a draft made from a stale tab keeps the id, which is harmless.

### Template id (decision 10)

- `POST /workflows` takes `template` (string). `Validator::prepare_new()` returns `template`: the id when `TemplateRegistry::group( $id )` is not null, else null (unknown, stale tab, a hidden extension template, not a string: ignored, the draft is still created).
- `WorkflowStore::create( $name, $graph, $hidden = false, ?string $template = null )` writes `settings` `{"template":"…"}` on insert; null writes nothing, as today.
- `WorkflowSettings::read()` adds `template: string|null` (a non-empty string, else null; 1.0 rows: null). No `with_template()`: nothing writes it after create. PUT can't change it: `prepare_changes()` keeps refusing a `settings.template` key with 400 (unchanged), and every writer keeps the key.
- TS: `WorkflowSettings.template: string | null` in `packages/types`; `createWorkflow()` sends `template`; `useCreateDraft().createDraft( name, graph, missing, templateId )`; the preview passes `template.id`. Extension templates go through the same path, so they get it too.

### Activate warning (decision 11)

- **Data**: `GET /workflows/(?P<id>\d+)/similar` → `[ { id, name } ]`, by name. `SimilarWorkflows::of( $workflow )`: no template id → `[]`; else `WorkflowStore::active_for_trigger( <live trigger step id> )` (one query), minus itself, then `among()` keeps the ones whose template id is the same, or, when `group()` of its own id is known and not `together`, whose `group()` has the same `workflow`. A template not in the catalog now (plugin off or gone) has no group: only the same id matches it, and nothing errors. `among( $workflow, $candidates )` is pure, for PHPUnit.
- **Why an endpoint, not a field on every workflow response**: only this dialog reads it. A field would need the computation on every list / get / save response (the list could do it from the rows it already loaded, with no query per workflow) and would still be stale in an open tab. The endpoint is read when the dialog opens, so the list endpoint is untouched.
- **Fresh data**: `useSimilarWorkflowsQuery( id, open )`: key `workflowKeys.similar( id )`, `enabled: open`, `staleTime: 0`, `gcTime: 0`. Mutations don't touch it (they invalidate list, detail, versions and runs, not `all`); it needs nothing from them, as each opening refetches. Each opening refetches, from the Overview, the editor and the row menu alike, so a workflow activated in another tab since the page loaded is named. The notice shows only from a fetch finished since this opening: `gcTime: 0` drops the answer when the dialog closes, and the notice is hidden while `isFetching`, so a previous answer never shows. While it loads, or if it fails, the dialog shows no notice and Activate works as before. Accepted gap: the editor saves on confirm (`saveFirst`), so a trigger changed less than an autosave before opening is read as the saved one. Hand-over choices have the same gap.
- **In the dialog**: `ActivateDialog` takes `workflowId`; the three callers pass `workflow.id`. The notice is an `Alert variant="muted"` with a `TriangleAlert` icon, the first child under the description (after "Your draft changes aren’t included…" when shown), above the hand-over choices. It never disables Activate.
- **Text** (`_n`, count = names; names as `“A”, “B”` like `alsoSentBy`; `/* translators: %s: workflow names in quotes */`):
  - One: `%s is already active and does a similar job. Both can run for the same event, so people may get two messages.`
  - Several: `%s are already active and do a similar job. They can all run for the same event, so people may get several messages.`

### TS readers after the move

| Reader | After |
|---|---|
| `templates/index.ts` | `createTemplateRegistry( window.yayMatikMeta.automation.templates )`; exports as today (`categoryLabels`, `needs*`, `rankOf`, `sendsCustomerEmail`, `pluginsOf`, `templates`, `findTemplate`, `versionsOf`) |
| `templates/core/registry.ts` | one list in; the dev-only guard and the duplicate-id throw go (PHPUnit checks core ids; `Declaration` refuses an extension duplicate) |
| `core/meta.ts`, `core/plugins.ts` | unchanged; `pluginsOf()` (PR #112) keeps its behaviour and its tests |
| Library (`TemplatesDialog`, `LibraryFilters`) | unchanged: same `templates` export |
| Preview (`TemplatePreviewPage`, `useCreateDraft`) | passes `template.id` on create |
| `test/parity.test.ts` | unchanged loop, now over PHP's templates from the meta fixture; adds: every template without `plugin` has a `workflowRank` (the "workflow is known" check: the rank lives in TS) |
| `templates/templates.test.ts` | keeps the tests of TS functions (`needsCartTracking`, `needsProductReviews`, `sendsCustomerEmail`, `versionsOf`, rank order) over the fixture's templates; content tests, unique ids, "saves and can be activated" and `emailMessage` move to PHPUnit + the golden file |
| `pro/.../templates.test.ts` | keeps the 11 + 9 id list and the `needsProductReviews` case; content tests go (golden file) |
| `lite/templates.test.ts` | unchanged: the 9 ids, now from `meta-lite.json` |
| `extensionTemplates.test.tsx` | sets `templates: [ ...meta.automation.templates, template ]` (today `[ template ]`, core came from TS) |
| e2e (`dev/e2e/specs/journeys.spec.ts`) | unchanged (search "First-order", Use template, Activate); run once |
| Meta fixtures | `./run.sh meta-fixture --wp-env`: `meta.json` gains the 20, `meta-lite.json` the 9 |
| `dev/ai-lab/src/kb.ts` | `coreTemplates()` (reads both TS template folders as text) goes; core templates come from the catalog (`src.templates`) like the others: `plugin` falls back to `yaymatik` when the entry has none, `edition` is `pro` for the ids under `includes/Pro/Workflow/Templates` (same `const ID` grep as check-lite-zip), else `free` (today hard-coded `free` for catalog templates) |
| Deleted | every template folder (free and Pro), `core/{flow,email,defineTemplate,types}.ts`, `pro/templates.ts`, `lite/templates.ts`, `@edition/templates` in `types/edition.d.ts`; each searched for callers first |

### check-lite-zip (decision 9)

Pro template ids: `grep -rhoE "const ID = '[a-z0-9-]+'" includes/Pro/Workflow/Templates`. Empty → "No Pro template ids found in includes/Pro/Workflow/Templates" and exit 1. The zip is unzipped whole; each template id is looked for (quoted, as today) in `assets/dist` and in every `*.php`. `yaymatik-pro` stays an `assets/dist` check only: the free `yaymatik.php` names `yaymatik-pro.php` on purpose (the Pro handoff). Proofs, on a scratch copy of the zip, never the repo: (1) point the grep at an empty folder → exit 1 with the empty message; (2) add `'win-back-discount'` to a PHP file inside the copy → exit 1, "win-back-discount in PHP".

### Measurements

Same 30-run `wp eval-file` on wp-env (Pro, licensed, acme on) after CP2, logged under Deviations beside today's 2.13 ms / 115,287 B / 18,921 B gz. Expected: about +39 KB, +4 KB gzipped, and a few ms for 20 builds.

### Which test goes red

| Mistake | Red |
|---|---|
| A changed text (name, subject, a line) | `CoreTemplatesTest` golden (Pro and Lite suites); the `.pot` msgid diff |
| A lost `sourceHandle` | golden (edges); `Validator::errors` guard (unlinked step) |
| A Pro id in Lite | Lite suite golden (9 ids); `lite/templates.test.ts`; check-lite-zip (dist or PHP) |
| Warning for two cross-sell versions | `SimilarWorkflowsTest` "versions that run together don't count"; check script |
| A template built outside the catalog (decision 3) | `TemplateBuildTest`: a spy `Template` whose `steps()` counts calls is listed; `TemplateRegistry::group()`, `Validator::prepare_new()` with its id, `SimilarWorkflows::among()` and a registry refresh (`ModuleRegistry` rebuild with `StepIndex::refresh()`) leave the count at 0; `to_client()` raises it to 1 |
| A PUT that drops the template id | `WorkflowSettingsTest` (each `with_*` keeps `template`); check script PUT run limit / transactional, rename, activate, deactivate, hand over, then GET |

## Checkpoints

1. ✅ **CP1 Golden fixture** (86f153cb) — Risk 1 — Vitest `templates/golden.test.ts` dumps today's TS core templates (list order; `id name description category workflow createdAt graph`: ids, positions, edges, handles, configs, texts) with `toMatchFileSnapshot` to `tests/fixtures/core-templates-pro.json` (`pnpm test`) and `core-templates-lite.json` (`pnpm test:lite`). Both files are committed. No other change.
2. ✅ **CP2 PHP registry, TS definitions removed** (3b8dfe84) — Risk 2 — `Template`, `Chain`, `TemplateRegistry`, 20 classes, `Module::template_classes()`, `Catalog` through the registry. `CoreTemplatesTest`: the registry's core entries equal the golden file in the Pro suite (licensed) and the Lite suite, and with the free modules in the Pro suite (unlicensed: 9). Canonical JSON: sorted keys, `{}` and `[]` kept apart, strict types, one `assertSame` on two strings. The guard (decision 5): each template in both editions passes `GraphSchema::prepare`, has no `Validator::errors`, a unique id, a category from `Declaration::TEMPLATE_CATEGORIES`, a `workflow` of `[a-z_]+`. `TemplateBuildTest` (decision 3, see "Which test goes red"). `ChainTest`: `email_message` cases from the TS test plus a quote and `&`. TS: readers as in the table, deletions, meta fixtures, CP1's golden test deleted (its subject is gone; PHP now checks the files). `kb.ts` as in the table; proof without a model: dump the lab's template entries (`id`, `name`, `purpose`, `edition`) before (develop) and after, the 20 core ids equal. check-lite-zip with both planted failures. `.pot` msgid sets (msgid, msgid_plural, msgctxt) before (develop) and after, from `./run.sh release` for Lite and Pro: diff empty. Measurements. `pnpm build`, `pnpm test`, `pnpm test:lite`, `pnpm test:php`, `pnpm test:php:lite`, `check-all --wp-env`.
3. ✅ **CP3 Template id and Activate warning** (48d2cae1) — Risk 2 — Create stores `template`; `WorkflowSettings::read()`; route `similar`, `SimilarWorkflows`; TS query, `ActivateDialog` notice, three callers. PHPUnit: read (null for 1.0 JSON, junk), `prepare_new` (catalog id kept, unknown / non-string dropped), every `with_*` keeps it, `among()` (same id; same group; versions together don't count unless same id; other trigger; inactive; no id; unknown group → same id only; itself). Vitest: notice for one and several, none for `[]`, while loading, on error; refetch on each opening; open with a match, close, the match goes away on the server, reopen → the old notice never shows. wp-cli `dev/scripts/check-templates.{sh,php}` (in `check-all --wp-env`): create from a catalog id and a junk one, the PUT matrix above, two first-order versions → named, two cross-sell versions → not named, the same cross-sell twice → named, an acme template with the acme plugin deactivated → `[]`, no error. Upgrade: `check-upgrade.php` adds, after the upgrade, a 1.0 workflow that opens (GET, `settings.template` null), activates, and whose `similar` is `[]`; three runs of `./run.sh check-upgrade --wp-env`, as in the earlier v11 plans, from the zips in `/Users/imac/yaymatik-submitted/`: Lite → Lite (`yaymatik-automation-for-woocommerce.zip` → the new Lite zip), Pro → Pro (`yaymatik-pro.zip` → the new Pro zip), Lite → Pro (`yaymatik-automation-for-woocommerce.zip` → the new Pro zip). `pnpm e2e`.
4. ✅ **CP4 Docs** (f9683e87) — Risk 1 — as listed below; the README row is marked ✅ with the last code commit before the PR.

After each risk 2 CP: `/code-review high`.

## Docs

- `.claude/plans/v11/README.md`: row 10 becomes 10a–10d (10a linked to this plan). 10a: this plan. 10b claims and stops: run once per order, milestone key, Customer inactive's stop, `customer.accepts_marketing`. 10c steps and triggers: stock triggers, Stop waiting runs, Find coupon, note item, payment link field, insert a step between two linked steps. 10d templates: chain keys for Switch / For each, consent guards, core templates may leave a setup field blank, 16 templates: Branched post-purchase, Nth order reward, Negative review alert, Unusual quantity alert; failed or pending payment, signed up never bought, product how-to, second-order nudge, lapsed VIP, regular reorder, stuck in processing; low or out of stock, run failed alert, Slack alert, new order to Zapier or Make, new customer to Mailchimp. "Scope per plan → 10" rewritten to match. New arrival and Download not used leave 1.1 with their product published trigger and download check.
- `versions/v1.1/v1.1-release-board.md`: rows 10a–10d; the "New templates that need only v1.1" list matches 10d (Download not used and New arrival out).
- `template-library/ideas.md`: the 16 rows say "v1.1, plan 10d"; New arrival and Download not used move out of v1.1.
- `v11/consent.md` C3 (and the Research line, decision 5, Out of Scope): 10 templates in 4 files, not five; the guard is a new field `customer.accepts_marketing` that follows opt-in mode (plan 10b), because `customer.subscribed` is false for everyone who never ticked the box and would stop those emails while opt-in is off.
- `docs/ROADMAP-dev.md:325`: drop "Not in 1.1: Slack message (v1.2 Connectors)" (board D4: Slack is in 1.1).
- `.claude/docs/context-dev-convention.md`: "New template" line rewritten (same length): a class in `includes/Workflow/Templates/<Group>/` (Pro: `includes/Pro/…`) extending `Core/Templates/Template`, listed in its module's `template_classes()`; texts with `__()`, messages with `Chain::email_message()`; `workflow` groups versions and needs a `workflowRank`; then `./run.sh meta-fixture` and the golden files.
- Also, because they describe what changes: `docs/workflow-core-design.md` §6 line 218 (core templates come from the same registry; template id; the warning); `docs/workflow-core-decisions.md` new section TR (PHP chains, golden proof, endpoint rather than field, notice not block, cross-sell exception); `docs/extension-api.md:450` ("as TS `flow.ts` does" → as for core templates).

## Out of Scope

Everything in 10b–10d. Chain keys for Switch / For each. Any content, wording or graph change. Moving `workflowRank` to PHP. A golden-file writer (10d needs one for its 16 templates). A DB change: DB 22 stays free. Bulk Activate.

## Decisions

1. Proof before change: CP1 commits golden files dumped from today's TS for both editions; the PHP registry reproduces them. No content, wording or graph change.
2. Core templates are chains built by `TemplateBuilder`; Pro's under `includes/Pro/`, free ones outside. Lite 9, Pro licensed 20, Pro unlicensed 9.
3. Built only when the catalog is sent; never through `StepIndex` / `TemplateCheck`. `TemplateBuildTest` proves it.
4. A core entry has no `plugin` key.
5. The dev-only TS guard becomes PHPUnit over both editions (prepare, no errors, unique ids, known category; workflow format in PHP, its rank in `parity.test.ts`).
6. `email_message()` ports `emailMessage()` exactly, not `esc_html()`.
7. Every msgid stays byte for byte; `.pot` msgid sets compared for Lite and Pro.
8. The TS templates folder keeps `meta`, `plugins`, `registry`; `pluginsOf()` unchanged; definitions, helpers and `@edition/templates` deleted.
9. check-lite-zip reads Pro template ids from PHP, fails on an empty list, searches PHP and `assets/dist` for them (`yaymatik-pro` stays `assets/dist` only); both failures planted.
10. Template id sent by Use template, stored only for a template in the catalog now, else ignored; never changed by PUT; `read()` null for older workflows; extension templates too.
11. Activate notice only, in the existing dialog, from `GET /workflows/:id/similar` read on each opening; same group, or only the same id for versions that run together (cross-sell); active and same live trigger; no id → none; a missing template → no error.
12. No DB change.
13. (This plan) The cross-sell exception is `Template::runs_with_versions()`, not a group name in core.

## Deviations

- CP2: `TemplateRegistry::group()` moved to CP3, which brings its callers (`Validator::prepare_new()`, `SimilarWorkflows`); CP2's `TemplateBuildTest` covers the registry rebuild and `to_client()`, CP3 adds the rest.
- CP2: the guard calls `Validator::errors()` with `status: inactive` and cart tracking on, as Activate does: without a status, setup issues (cart tracking off) aren't checked.
- CP2: `workflowRank` has no `login_no_cart` today (it sorts after the ranked workflows). The parity rank check skips it rather than adding a rank, which this PR may not change. Listed in the report.
- CP2, mechanical: `model/graph.test.ts`, `model/structure.test.ts`, `model/validation.test.ts`, `pages/editor/StepPanel.test.tsx` imported the High-value order alert folder; they read it with `findTemplate()` now.
- CP2: the Pro test "is the graph check-login runs through the PHP engine" (TS template vs `tests/Unit/Pro/fixtures/login-no-cart.json`) moved to PHPUnit as `Pro/Workflow/Templates/LoginNoCartTest` (review finding).
- CP2: Vitest keeps "%s saves and can be activated as is" (`structureErrors` + `validateWorkflow`) over the fixture's templates beside the PHPUnit guard: the TS and PHP checks can differ (review finding).
- CP2: `Template::runs_with_versions()` moved to CP3 with `group()`, its reader (review finding).
- CP2: meta fixtures got only their `templates` lists; the regenerated files also carried wp-env drift (`order.payment_method` options), left out.
- CP2 measurements (wp-env, Pro licensed, acme on; 3 × 30 runs of `Catalog::to_client()`, gzencode level 6): before (develop) median 2.27 / 2.42 / 2.35 ms, p90 2.58–2.85 ms, 115,287 B JSON, 19,200 B gz, `templates` 3,208 B (3); after median 2.59 / 2.51 / 2.55 ms, p90 2.90–2.96 ms, 153,657 B JSON (+38,370), 22,846 B gz (+3,646), `templates` 41,578 B (23).
- CP2 proofs: `.pot` msgid sets (msgctxt, msgid, msgid_plural) equal, Lite 1,412 → 1,412, Pro 1,944 → 1,944. ai-lab template entries (id, name, purpose, edition, plugin) equal for all 82. check-lite-zip: empty id folder → "No Pro template ids found …", exit 1; `'win-back-discount'` planted in a PHP file of a zip copy → "win-back-discount in PHP", exit 1.
- CP2: `Declaration::TEMPLATE_CATEGORIES` is public, for the guard.
- CP2: the ai-lab's 20 core entries come in library order now (folder order before); entries themselves unchanged.
- CP3, mechanical: `WorkflowSettingsTest` and `WorkflowStoreTest` expect `'template' => null` in what `read()` / `find()` give, and the key in their keys lists.
- CP3: check-templates hands over a workflow built from acme's Upgrade draft graph under the `welcome-email` id (no core template overlaps a feature); the Upgrade draft itself is deleted at once.
- CP3 review fixes: the similar query sets `refetchOnWindowFocus: false` and `retry: false` (a refetch hid the notice while it ran); check-templates restores acme-rewards' earlier state; check-upgrade's `template` phase deactivates only after a successful Activate; docblocks cut to one line. Skipped: `kb.ts` builds from the site's catalog (steps already did), so a Lite site gives a Lite KB, as before for steps.
- CP3: `ActivateDialog.test.tsx` waits until the query settles (up to 20 ticks): one tick was flaky in the full suite.
- CP3 checks: check-templates 19 PASS; check-all --wp-env 28/28 after the check-run-limit fix; check-upgrade Lite → Lite 131, Pro → Pro 143, Lite → Pro 139 PASS, 0 FAIL; e2e 12/12 (in `mcr.microsoft.com/playwright:v1.64.1-noble`: Playwright 1.64 has no macOS 12 build).
- CP4: `template-library/ideas.md` had no row for Negative review alert or Unusual quantity alert; both are added (Store operations and After the purchase), so 16 rows say "v1.1, plan 10d". New arrival and Download not used say "After v1.1". The board's "New templates that need only v1.1" lists the 16 of 10d.
- CP4: `docs/workflow-core-decisions.md` VS5 still says Slack moves to v1.2 (board D4 put it in 1.1); not in this plan's doc list, left and reported.
- CP3, mechanical: check-upgrade's `verify` expects `'template' => null` in a 1.0 workflow's settings (it failed in all three runs before); check-run-limit's "a new workflow reads settings with no limit, typed" and "broken JSON reads as no limit" likewise.
- CP3: check-upgrade's `template` phase activates the inactive 1.0 workflow and deactivates it again in the same phase, before `runlimit` (which stays last).
- Review fix: `SimilarWorkflows::among()` (so `of()`) sorts by name ignoring case, then by id; it came in `active_for_trigger()`'s order (last update first), so step 8 named free shipping before % off. New PHPUnit case `test_named_by_name_ignoring_case_then_by_id`; check-templates activates free shipping after % off and checks a third copy names them by name.
- Browser test: Jack, Dec 28, all steps passed, Pro on wp-env.
- Review fix: no test failed when Use template stopped sending `template` (only an ESLint warning). New `UseTemplate.test.tsx`: Use template on the preview posts the template's id with its name and graph (`useCreateDraft` not mocked; `createWorkflow` is).

## Jack's browser steps (Pro on wp-env, http://localhost:8910/wp-admin, one pass)

Start: no active workflow made from a first-order or cross-sell template (deactivate any first).

1. Check the acme example's state: **Plugins** → **Installed Plugins**, row **Acme Rewards for YayMatik (example)**. Either state works; note which. Open **YayMatik** (`admin.php?page=yaymatik#/workflows`). Click **Browse templates**. → The count by the search reads "20 of 20 templates" with acme inactive, "23 of 23 templates" with it active (20 core + 3 acme); a card for "Cross-sell to first-time buyers" is there.
2. Type `First-order` in **Search templates**. Click **First-order thank-you: % off next order**, then **Use template**. → Toast "Draft created. Review the emails, then activate it."; the editor opens.
3. Click **Activate**. → Dialog "Activate “First-order thank-you: % off next order”?" with no notice. Click **Activate**. → Toast "Workflow activated".
4. Back to the list, **Browse templates**, search `First-order`, click **First-order thank-you: free shipping**, **Use template**, then **Activate**. → The dialog shows: "“First-order thank-you: % off next order” is already active and does a similar job. Both can run for the same event, so people may get two messages." Activate is enabled. Click **Activate**. → "Workflow activated"; both are Active in the list.
5. **Browse templates** → **Cross-sell to first-time buyers** → **Use template** → **Activate** → **Activate**. Then **Browse templates** → **Cross-sell to repeat buyers** → **Use template** → **Activate**. → No notice (versions that run together). Click **Activate**.
6. **Browse templates** → **Cross-sell to first-time buyers** → **Use template** → **Activate**. → The notice names “Cross-sell to first-time buyers” (a copy of this very template). Click **Cancel**.
7. Stale tab. The list now has two rows named "Cross-sell to first-time buyers": the active one (step 5) and the draft (step 6). Open the list in a second browser tab and leave it. In the first tab, the active row's **⋯** (**Actions for Cross-sell to first-time buyers**) → **Deactivate** → **Deactivate**. In the second tab, without reloading, the draft row's **⋯** → **Activate**. → No notice (the other one is off now). Click **Cancel**. In the first tab, that row's **⋯** → **Activate** → **Activate**. In the second tab, still not reloaded, the draft row's **⋯** → **Activate**. → The notice names “Cross-sell to first-time buyers” again. Click **Cancel**.
8. Several, from the Overview: **Browse templates** → **First-order thank-you: free shipping** → **Use template**. In the list, click the name of the new draft, the row whose status is Inactive (the Overview opens), then **Activate**. → "“First-order thank-you: % off next order”, “First-order thank-you: free shipping” are already active and do a similar job. They can all run for the same event, so people may get several messages." Click **Cancel**.
9. From scratch: click **Create workflow**, then **Choose a trigger**. In **Search plugins and triggers** type `Order status`, click **Order status changed**; leave its settings as they are. Click **Add step** (the + under the trigger card). In **Search plugins and actions** type `Send email`, click **Send email**. In the panel: **To** `{{ customer.email }}`, **Subject** `Test`, **Message** `Hi`. Wait for the pill at the bottom right to read **Saved**, then click **Activate**. → Dialog "Activate “New workflow”?" with no notice. Click **Cancel**.
10. Clean-up: in the list tick every workflow made above, click **Deactivate** → **Deactivate**, then tick them again, **Delete** → **Delete**. → The list is as before step 1.

## Meta

- Target branch: feature/v11-template-registry (created at /wdev from develop b398d92a or later)
- Base branch: develop
