# Summary: v11/template-registry

Plan: [template-registry.md](template-registry.md). Branch `feature/v11-template-registry`, base develop b398d92a. Plan 10a of four (10b–10d build on it). See also design §6 "Core templates" and decisions "TR".

| CP | Commit | Delivers |
|---|---|---|
| 1 | 86f153cb | Golden files: today's TS core templates dumped to `tests/fixtures/core-templates-pro.json` (20) and `core-templates-lite.json` (9) |
| 2 | 3b8dfe84 | `Template`, `Chain`, `TemplateRegistry`; the 20 templates as PHP classes; `Module::template_classes()`; `Catalog` sends them; TS definitions removed, the app reads the catalog; meta fixtures; `kb.ts`; check-lite-zip reads Pro ids from PHP |
| 3 | 48d2cae1 | The template id in `settings.template` at create; `GET /workflows/:id/similar`, `SimilarWorkflows`; the notice in the Activate dialog; check-templates; check-upgrade's `template` phase |
| 4 | f9683e87, c44f9586 | Docs: design, decisions TR, Extension API, convention line, README rows 10a–10d, release board, ideas, consent |
| review fix | ef402bb6 | The similar list by name, ignoring case, then by id (it came last update first) |
| review fix | 7a50d9b0 | `UseTemplate.test.tsx`: Use template sends the template id |
| review fix | 71b6e544 | README row 10b is Free / Pro; Deviations |

## What changed and why

Core templates were TypeScript files in the admin app; other plugins' templates were PHP chains sent in the catalog. Now both come from one PHP registry, so 10d's templates, plan 11's combo templates and v1.2's AI catalog read one list. No text, graph, setting or order changed: the PHP output equals the golden files dumped from the TS before the move.

A workflow made with Use template keeps the template's id. Activate uses that id to warn when an active workflow already does the same job (first-order % off and first-order free shipping, both on). It warns only and never blocks. No schema change: the id lives in the existing `workflows.settings` JSON, DB stays 21.

## Flows

**Template class → catalog entry.**
1. A class extends `includes/Workflow/Core/Templates/Template.php`: `ID`, `workflow()`, `category()`, `created()`, `name()`, `description()`, `steps()` (a chain in `TemplateBuilder`'s format, trigger first), `runs_with_versions()` (default false). A group's base class holds what its versions share, e.g. `includes/Pro/Workflow/Templates/WinBack/WinBackTemplate.php`. Shared steps and emails come from `Core/Templates/Chain.php`.
2. Its module lists it in `template_classes()`, in library order: `includes/Workflow/Modules/YayMatikModule.php` (the free 9), `includes/Pro/Workflow/Modules/YayMatikProModule.php` (`parent::` + Pro's 11). Lite and unlicensed Pro load the free module (9); licensed Pro loads the Pro module (20).
3. `Catalog::to_client()` calls `TemplateRegistry::to_client()`: `core()` builds each chain with `TemplateBuilder::graph()` (a chain that doesn't build, e.g. a step of a plugin that is off, is left out), then the extension templates minus `StepIndex::hidden_templates()`. Core entries have no `plugin` and no `before`.
4. The app reads `window.yayMatikMeta.automation.templates` in `apps/admin-page/src/routes/workflows/templates/index.ts` (`createTemplateRegistry()` in `core/registry.ts`). The rank for "Most popular" is still in TS: `workflowRank` in `templates/core/meta.ts`.

**Use template → stored template id.**
1. `TemplatePreviewPage.tsx` → `useCreateDraft().createDraft( name, graph, missing, template.id )` → `createWorkflow()` posts `{ name, graph, template }` (`api/workflow.api.ts`).
2. `RestAPI::create_workflow()` → `Validator::prepare_new()`: `template` is kept only if `TemplateRegistry::group( $id )` knows it (a listed, not hidden template), else null; the draft is created either way.
3. `WorkflowStore::create( $name, $graph, false, $template )` writes `settings` `{"template":"…"}` on insert. `WorkflowSettings::read()` gives `template: string|null` (null for anything else, and for 1.0 rows).

**Opening Activate → the notice.**
1. `ActivateDialog` (`shared/actions/WorkflowActions.tsx`) gets `workflowId` from its three callers: `WorkflowRowMenu.tsx`, `WorkflowEditor.tsx`, `WorkflowOverviewPage.tsx`.
2. `useSimilarWorkflowsQuery( id, open )` (`api/workflow.query.ts`) calls `GET /workflows/:id/similar` on each opening.
3. `RestAPI::similar_workflows()` → `SimilarWorkflows::of()`: no template id → `[]`; else `WorkflowStore::active_for_trigger()` for its live trigger, then `among()` keeps those from the same id, or from another version of the same `workflow` unless its versions run together; sorted by name, ignoring case, then by id; `[ { id, name } ]`.
4. The dialog shows a muted `Alert` naming them (`_n`: one, several). Activate stays enabled.

## Adding a template

- **Free:** a class in `includes/Workflow/Templates/<Group>/`, namespace `YayMatik\Workflow\Templates\<Group>`, listed in `YayMatikModule::template_classes()`. It shows in Lite and Pro.
- **Pro:** a class in `includes/Pro/Workflow/Templates/<Group>/`, listed in `YayMatikProModule::template_classes()`. Pro only: check-lite-zip greps `const ID = '…'` under that folder.
- **Combo (plan 11):** a Pro class as above whose chain uses the products' step ids (the `dev/ecosystem/` scaffolds). While a product is off its steps aren't registered, the chain doesn't build and the library leaves the template out; `group()` still knows the id (it builds nothing), so a draft from a stale tab keeps it. A combo template whose versions are each for different customers sets `runs_with_versions()` true, as `CrossSellTemplate` does.

Every template: texts with `__()`, email bodies with `Chain::email_message()`, `category()` from `Declaration::TEMPLATE_CATEGORIES`, `workflow()` matching `[a-z_]+`. Then update:

- `tests/fixtures/core-templates-pro.json`, and `core-templates-lite.json` for a free template: add the entry by hand in list order (there is no writer yet; 10d plans one) and review the diff. `CoreTemplatesTest` compares canonical JSON.
- A new `workflow` key: add it to `workflowRank` (`templates/core/meta.ts`) and to `TemplateWorkflow` (`packages/types/src/workflow.ts`); `parity.test.ts` checks the rank.
- `apps/admin-page/src/test/fixtures/meta.json` (and `meta-lite.json` for a free one): `./run.sh meta-fixture --wp-env`, then keep only the `templates` changes (the regenerated files carry wp-env drift).
- A free template: the id list in `apps/admin-page/src/lite/templates.test.ts`.

## Rules that are easy to break

- **The golden files are the reference.** A failing `CoreTemplatesTest` after a refactor means the PHP is wrong: fix the PHP, never the file. Edit a golden file only for a change you mean (a new template, a new text), in the same commit.
- **Chains are built only for the catalog.** `group()`, `Validator::prepare_new()`, `SimilarWorkflows` and the `StepIndex` / `TemplateCheck` refresh read `ID`, `workflow()` and `runs_with_versions()` only, never `steps()`. `TemplateBuildTest` counts `steps()` calls with a spy template.
- **A PUT never changes the template id.** `Validator::prepare_changes()` refuses `settings.template` with 400; every settings writer (`with_run_limit`, `with_transactional`, `with_replaces`) keeps unknown keys. There is no `with_template()`. `TemplateIdTest` and `WorkflowSettingsTest` check it.
- **The cross-sell exception is `runs_with_versions()`,** not a group name in core. Cross-sell to first-time buyers, to repeat buyers and the upsell are for different orders, so they run together without a notice; the same cross-sell template twice is named.
- **The notice never uses the cache.** Another tab may have activated or deactivated a workflow since the page loaded. The query has `staleTime: 0`, `gcTime: 0`, no window-focus refetch and no retry, and the notice hides while `isFetching`, so an answer from an earlier opening never shows.
- **A combo template the suite can't build is left out silently.** `core()` skips a chain that doesn't build, so `CoreTemplatesTest` only sees templates whose steps the loaded modules register.

## Known limits

- Workflows made before this plan (1.0 and dev builds), from scratch, or by an upgrade-to-workflow hand-over have no template id: no notice, for them or naming them.
- If Activate is clicked before the read ends, or the read fails, there is no notice; Activate works as before.
- The editor saves on confirm, so a trigger changed less than an autosave before opening Activate is read as the saved one (hand-over choices have the same gap).
- `login_no_cart` has no `workflowRank`: it sorts after the ranked workflows, and `parity.test.ts` skips it.

## How to check it

- PHPUnit: `CoreTemplatesTest` (golden for the edition, free modules = Lite golden, each template saves and activates as is), `TemplateBuildTest`, `TemplateIdTest`, `SimilarWorkflowsTest`, `WorkflowSettingsTest`, `WorkflowStoreTest`, `ChainTest`, `Pro/Workflow/Templates/LoginNoCartTest`. Run `pnpm test:php` and `pnpm test:php:lite`.
- Vitest: `ActivateDialog.test.tsx` (one, several, none, loading, error, each opening, an old answer never shows), `UseTemplate.test.tsx`, `templates/templates.test.ts`, `lite/templates.test.ts`, `parity.test.ts`. Run `pnpm test` and `pnpm test:lite`.
- `./run.sh check-templates --wp-env` (also in `check-all --wp-env`; needs `dev/example-extension`): create from a catalog id and a junk one, every PUT and action keeps the id, the similar cases including name order, acme off → `[]`.
- `check-lite-zip` (in the Lite release build): Pro template ids from PHP, looked for in `assets/dist` and every PHP file of the zip; an empty id list fails.
- `./run.sh check-upgrade --wp-env`, phase `template`: a 1.0 workflow opens with `settings.template` null, activates, and its similar list is `[]`.

## Verification

After 7a50d9b0 (Dec 28): `test:php` 2661 (6 skipped), `test:php:lite` 2212 (2 skipped), `pnpm test` 843 (2 skipped), `test:lite` 732 (23 skipped); lint (0 errors, 3 old warnings), `lint:php`, build clean; `check-templates --wp-env` 21 PASS. Dec 25, after CP3: `check-all --wp-env` 28/28, `check-upgrade` Lite→Lite 131, Pro→Pro 143, Lite→Pro 139 (from the submitted 1.0 zips), `pnpm e2e` 12/12, `check-lite-zip` clean (32 names) with both failures planted.

Browser test: Jack, Dec 28, all steps, Pro on wp-env.
