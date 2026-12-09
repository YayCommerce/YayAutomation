# Plan: Runtime core — step handles, graph schema v2, loop frames

## Goal
Steps declare their own handles; graphs and run positions can hold container steps and loop iterations; every 1.0 workflow, graph and waiting run behaves as before. No behaviour change.

## Approach
- **Step handles.** `Step::handles( array $config ): array` (handle id => label), default `[]`. Condition: `then` → Yes, `otherwise` → No. Triggers, actions and extension steps: none.
- **Containers.** `Steps/Container` interface: `next( Scope $scope, array $config, ?array $state ): ?array` — the next item's state, null when done. A container's handles include `body`.
- **Chosen handle.** `StepResult::ok( $outputs, ?string $handle )`. The Executor follows `children( $edges, $id, $result->handle() )`; a handle the step doesn't declare fails the step. `Executor::branch()` goes.
- **Paths after a step that doesn't complete** (skipped, failed with `continue`, or its plugin inactive) replace the `instanceof Condition` rule (`Executor.php` around line 213): a step with handles that isn't a container ends its path, as a condition does today; a container skips its body and follows its non-body handles; a step with no handles runs its children.
- **Graph schema v2.** `GraphSchema::VERSION = 2`; `prepare()` reads 1 or 2, writes 2; above 2 stays "saved by a newer version". Edge rule: the handle must be one of the source step's `handles( config )`; no handles → `null`; a kept, unregistered source → `null` or a well-formed id. A node may carry `parentId`, which must name a container node; a child through `body` has the container as `parentId`, any other child its edge parent's `parentId`; the trigger has none. v2 only adds optional keys, so stored v1 graphs need no conversion on read.
- **Run position.** `{ queue, frames, iterations }`; frame `{ step, iteration, state, after }`. A 1.0 `{ queue }` reads as no frames. Entering a container pushes a frame (iteration = `++iterations`) and queues its `body` children; when the body queue empties the Executor calls `next()` again (new iteration) or, on null, pops the frame and goes on with `after` plus the container's non-body children. The container's own row is written once, when it ends.
- **Rows per iteration.** A step's iteration is the top frame's `iteration`, 0 outside loops. `RunRepository::step( $run_id, $step_id, $iteration )` reads the one row a step needs (when rows repeat, the latest: highest id) instead of loading the run's rows; `RunStepStore::start()` takes the iteration. Every other reader of per-step rows in the Executor works per iteration (e.g. the `ProUsage` check before a step's first run). `StepKey` stays row id + run start (D28).
- **DB version 9.** `run_steps`: KEY `(run_id, step_id, iteration)` and a nullable `handle` column, set from `StepResult`. A 1.0 condition row without `handle` reads its branch from `output.result`.
- **Catalog and editor.** The catalog sends `handles` (`{ id, label }[]` from `handles( [] )`) and `container` per step; the editor draws handles, labels and "+" buttons from it. Today's steps look the same.

## Checkpoints
1. ✅ **Step handles + graph schema v2** (0122409) — Risk: 2 — `Step::handles()`, `Container`, `StepResult` handle, Executor routing by handle and the path rule above, `GraphSchema` v2 rules (`parentId` included). Tests: `GraphShapeTest` (v1 in → v2 out; handles checked per step; `parentId` rules with a fake container; `same()` of a v1 graph and its v2 copy); `StepContractTest` (conditions exactly `then` / `otherwise`, actions and triggers none); `ExecutorTest` (condition paths unchanged; the path rule's three cases: handled step skipped ends its path, container skipped follows non-body handles, step without handles runs its children).
2. ✅ **Loop frames + step rows per iteration + 1.0 upgrade tests** (4a65e25) — Risk: 3 — position shape, frames driven by `Container::next()`, per-iteration rows, `RunRepository::step()`, DB v9 (index + `handle`). Tests: `ExecutorTest` with a fake 3-item container (a row per body step per item; a Wait in the body saves the frame and resumes into the same item; a slice yield mid-body resumes at the right item; cancelling a run waiting in a body closes its rows); `RunStepStoreTest` / repository: repeated rows → the latest. 1.0 upgrade tests on 1.0-shaped fixtures: a v1 graph opens and saves as v2 without reading as edited; a waiting run with `{ queue }` and iteration-0 rows resumes, crosses a condition, completes; a 1.0 condition row with no `handle` is re-read right. Real site: `check-upgrade.php` seeds a condition before its Wait; `./run.sh check-upgrade --wp-env` from the submitted 1.0.0 zips in `/Users/imac/yaymatik-submitted/` (Lite `yaymatik-automation-for-woocommerce.zip`, Pro `yaymatik-pro.zip`) to the branch build, Lite and Pro.
3. ✅ **Editor handles** (7a9f5a1) — Risk: 2 — catalog `handles` + `container`, `./run.sh meta-fixture`; types: `WorkflowBranch` → a handle id string, `WorkflowNode.parentId?`; `structure.ts` mirrors `GraphSchema`; `NodeCardView`, `WorkflowNodeCard`, `graph.ts` (new-step offset and reading order by handle order), `TemplatePreviewPage` take handles from the catalog. Tests: Vitest structure / graph / parity. `/wcheck`: Yes / No unchanged, adding steps on both paths works.

## Unchanged on purpose
- `includes/Workflow/Extension/Register/TemplateBuilder.php` and `apps/admin-page/src/routes/workflows/shared/canvas/flow.ts` keep `then` / `otherwise` as a condition's handle ids, so core and extension templates stay valid. Chain-format handles for Switch belong to plan 10 (template-registry).

## Known limits
- A graph saved as v2 can't be edited after a downgrade to 1.0 ("saved by a newer version"). Note it in the 1.1 release notes.

## Out of Scope
- Switch, Set variable, Stop, A/B split (plan 2).
- For each: sources, `loop.*`, item limit, container card, run detail per item (plan 3).
- Showing the chosen handle in run detail; config-driven handles in the editor (plan 2, for Switch).
- Retries (`attempt`) and replay (plan 6).
- A new node kind.

## Deviations
- CP1: a step with handles that returns `wait()` fails ("The step didn’t choose a path."), as a wait carries no handle. Review fix.
- CP1/CP2: a kept action this site can't read counts as a container in `GraphSchema` (and `structure.ts`), so a Pro or plugin container that's off keeps its body steps; a cycle of `parentId`s is refused.
- CP2: a container's row is written when it starts and stays `running` until its last item finishes it (not written once at the end), so run detail lists it before its body rows. The frame stays `{ step, iteration, state, after }`; the row is found by the outer iteration.
- CP2: `fail()` and the Executor's catch-all close the run's open rows (`close_steps`), and `RunStepStore::cancel_waiting()` closes `running` rows as well as `waiting` ones, so a container row never stays open in a finished run. A 1.0 run that crashed mid-step now ends with that row `failed` instead of `running`.
- CP2: a step of a plugin that's off follows its saved edges other than `body` (was: edges without a handle), the same for extension steps; a container whose plugin turns off mid-loop is skipped and its saved exits go on.
- CP2: `check-upgrade.sh` reads the plugin folders from the zips (the free zip's folder is the WordPress.org slug since plan 035, so the old `yaymatik` names failed two harness checks) and replaces a same-edition zip in place, so Pro 1.0 → Pro runs.
- CP3: the template preview's "Yes:" / "No:" became "%s:" with the handle's label from the catalog (one string fewer to translate).
- CP3: `meta.json` / `meta-lite.json` got only `handles` and `container` per step (the regenerated file carries this dev site's roles and gateways).
- Not done (review, later): an inactive step's saved named handles aren't drawn (no such step exists; the Extension API has no handles); handles that depend on a step's settings are drawn from its defaults (plan 2, Switch).

## Decisions
- 1. A finished step's chosen handle: a nullable `run_steps.handle` column set from `StepResult`; a 1.0 condition row without it reads `output.result` — confirmed
- 2. Iterations: a run-unique counter per item visit (`position.iterations`), not the innermost item index — confirmed
- 3. v1 graphs: no conversion on read; `prepare()` accepts v1 and writes v2 — confirmed
- 4. Containers now: `Container::next()` and the Executor's frame walk, tested with a fake container — confirmed
- 5. `run_steps` index: plain KEY, not UNIQUE (dbDelta can't add a unique key over duplicate rows on a live site) — confirmed
- 6. No new node kind: Switch is a `condition`, For each an `action` with `container`; handles decide routing — confirmed
- 7. Parent container key: `parentId` (React Flow's name) — confirmed
- 8. check-upgrade uses the exact submitted 1.0.0 zips in `/Users/imac/yaymatik-submitted/`, not a fresh build — confirmed

## Meta
- Dev: Jack
- Target branch: feature/v11-runtime-core
- Base branch: develop
- Summary: [runtime-core-summary.md](runtime-core-summary.md); browser checks and /wcheck passed
