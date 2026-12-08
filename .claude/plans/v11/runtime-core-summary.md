# Summary: v11/runtime-core

Plan: [runtime-core.md](runtime-core.md). Branch `feature/v11-runtime-core`.

| CP | Commit | Delivers |
|---|---|---|
| 1 | 0122409 | Step handles, `Container` interface, graph schema v2 |
| 2 | 4a65e25 | Loop frames, step rows per iteration, DB version 9, 1.0 upgrade checks |
| 3 | 7a9f5a1 | Editor draws handles from the catalog |

No new step ships in this plan. Today's workflows look and run as they did. Plan 2 (control steps) builds Switch and the loop steps on this core.

## 1. Handles

A handle is a named exit of a step. `Step::handles( $config )` returns `id => label` and is empty by default. A condition declares `then` (Yes) and `otherwise` (No). An edge's `sourceHandle` names the handle it leaves from.

**Run flow for one step** (`Executor::slice()` and `outcome()`):

1. The step runs and returns a `StepResult`. `StepResult::ok( $outputs, $handle )` carries the handle it chose.
2. The handle is checked against `handles()`:
   - a step with handles must choose one it declares;
   - a step without handles must choose none.

   Otherwise the step fails with "The step didn’t choose a path." or "The step chose a path it doesn’t have". A step with handles that returns a wait also fails, because a wait can't choose a path.
3. The handle is stored in `run_steps.handle`.
4. The queue gets the children on that handle (`children( $edges, $id, $handle )`).

**A step that didn't complete** (skipped, failed with "continue", or from a plugin that's off) has no handle. `past()` decides where the run goes next:

| Step | Next |
|---|---|
| Has handles, not a container | Its path ends, as a condition's did in 1.0 |
| Container | Skips its body, follows its non-body handles (`exits()`) |
| No handles | All its children |
| Unknown step from a plugin that's off | Its saved non-body edges |

**Reading a stored handle** (`stored_handle()`): when a step is read again from its row (a resumed run), the handle comes from `row.handle`. A 1.0 row has no handle, so a condition's 1.0 row falls back to `output.result` (true → `then`, false → `otherwise`).

## 2. Graph schema v2

`GraphSchema::VERSION = 2`. A 1.0 graph has no `parentId` and uses only condition handles, so it is already valid v2. Saving writes `schemaVersion: 2`; nothing is migrated.

v2 adds two checks:

- **Edge handle:** the handle must be one the source step declares. A step without handles takes `null`. A kept unregistered step takes `null` or any valid id.
- **`parentId`:** a node inside a container's body names that container.
  - A child reached through the container's `body` handle has the container as its `parentId`. Any other child has its source's `parentId`.
  - A trigger can't have a parent, and a node can't be its own.
  - The parent chain must be made of containers and can't loop.

`model/structure.ts` mirrors these rules for the editor.

## 3. Containers and loop frames

A step that implements `Container` (`Core/Steps/Container.php`) runs its `body` handle once per item:

- `next( $scope, $config, null )` returns the state of the first item, or `null` when there are none.
- `next( $scope, $config, $state )` returns the next state, or `null` when the items run out.

### Saved position

A run's `position` is now:

```
{ queue: string[], frames: Frame[], iterations: int }
Frame = { step, iteration, state, after: string[] }
```

- `queue` holds the steps left to run in the current body (or at top level).
- `frames` holds the containers the run is inside; the innermost is last.
- `after` holds the queue to go back to when that container ends.
- `iterations` is a counter for the whole run. It numbers each body pass, so every pass gets an iteration no other pass uses.

### Flow

```
queue: [loop, x]           frames: []
  ↓ loop entered (row L written, status running)
queue: [body children]     frames: [{loop, it 1, state, after [x]}]
  ↓ body steps run with iteration 1
queue: []                  → next_item(): next( state ) → state 2
queue: [body children]     frames: [{loop, it 2, state 2, after [x]}]
  ↓ …
queue: []                  → next_item(): next() → null
  → finish row L, pop frame
queue: [x] + exits(loop)   frames: []
```

- **Entry:** the container's row is started at the outer iteration. `next( null )` runs inside `run_step()`, so the usual error handling applies. With items, the outcome is `ENTERED`, the row stays `running` and a frame is pushed. With no items, the step completes at once and the run follows `exits()`.
- **Between items** (`next_item()`): runs when the queue is empty but frames remain.
  - It advances the innermost frame, or ends it and finishes the container row.
  - When the container's plugin is off, or `next()` throws `GoneEntity`, the container ends as skipped.
  - When `next()` throws anything else, the container fails. With the stop policy the run fails, and the frame is saved as it was before the call.
- **Nesting** works by stacking frames. Steps always run at the innermost frame's iteration.
- **Waits in a body:** a Wait saves the full position, frames included. On resume the run continues in the same item.
- **Slices:** the loop runs while `queue || frames`. A slice can end between body steps or between items, and the next slice picks up from the saved frames.
- **Cancel and fail:** `fail()` and the catch-all close every open row. `cancel_waiting` closes `running` and `waiting` rows, so a container row never stays `running` after its run ends.

## 4. Step rows per iteration

`run_steps` has one row per step per iteration, not one per step.

- `iteration` is 0 outside any loop and the frame's iteration inside one.
- `RunRepository::step( $run_id, $step_id, $iteration )` reads one row: `RunStepStore::find()` takes the latest (highest id) when rows repeat.
- The Executor reads only that row before it runs a step. That covers the "already ran" check, the `ProUsage` check and the stored handle.
- `start_step()` takes the iteration, and `finish_step()` takes the handle.
- `StepKey` (row id + run start) is unchanged, so each iteration's email or coupon gets its own key.

Run detail and other readers still list the rows in id order. A container's row is written when the container starts, so it appears before its body rows.

## 5. DB version 9 and the 1.0 upgrade path

`Schema::DB_VERSION` goes from 8 to 9. `dbDelta` adds:

- `run_steps.handle varchar(100) NULL`
- `KEY step (run_id, step_id, iteration)`, a plain key because repeated rows are allowed (see `find()`)

Nothing is rewritten. A 1.0 site keeps its rows as they are: iteration 0, no handle.

**A run waiting since 1.0:**

1. Its position is `{ queue: ['wait'] }`. `position()` reads it as `frames: []`, `iterations: 0`.
2. The Wait's 1.0 row is found at iteration 0 and is past its time, so it completes. Its step doesn't run again.
3. Later steps run at iteration 0. A condition reached from a 1.0 row reads its handle from `output.result`.
4. The run completes on the same path it would have taken in 1.0.

**Proof:**

- Unit tests in `ExecutorTest`: a 1.0 run waiting before a condition resumes and takes `then`, and a 1.0 condition row without a handle is read again after a crash.
- `./run.sh check-upgrade --wp-env`, from the submitted 1.0.0 zips to this branch's build, for Lite → Lite, Pro → Pro and Lite → Pro:
  - the DB version is 9;
  - the `run_steps` count is the same before and after;
  - 1.0 rows keep iteration 0 and no handle;
  - the new index exists;
  - the waiting run keeps `{"queue":["wait"]}`;
  - after resume, the rows are `before@0 wait@0 after@0:then email@0`, all completed, and the run completes.

**Known limit:** a graph saved as v2 can't be edited after a downgrade to 1.0, which reports it as "saved by a newer version". Runs are not affected. This goes in the 1.1 release notes.

## 6. Editor

- The catalog sends `handles` (`{id, label}[]`) and `container` for each step (`Catalog::handles()`).
- The editor reads handles only from the catalog:
  - the card draws one handle and one "+" per catalog handle (`NodeCardView`, `WorkflowNodeCard`);
  - a new step lands offset by its handle's index and gets `parentId` when added under `body` (`graph.ts addNode`);
  - removing a container moves its steps to where it sat;
  - reading order follows handle order;
  - the unsaved-changes check includes `parentId`;
  - the template preview labels a step with its handle's label (`%s:`).
- Yes / No marks show only on conditions.
- Handles are drawn from a step's default config. Handles that depend on the step's settings come with Switch in plan 2.

## Unchanged on purpose

- `Extension/Register/TemplateBuilder.php` and `shared/canvas/flow.ts` keep `then` / `otherwise` as a condition's handle ids, so core and extension templates stay valid. Chain-format handles for Switch belong to plan 10.

## Verification

| Check | Result |
|---|---|
| `pnpm test:php` / `test:php:lite` | 1348 / 1089 pass |
| `pnpm test` / `test:lite` | 573 / 455 pass |
| `pnpm build`, `pnpm lint`, phpcs | clean |
| `check-upgrade`, 3 paths | pass |
| Browser (Jack) | condition layout; adding steps on both paths, then save and reload; template preview labels; real runs where the Yes and No paths each ran alone |
| `/wcheck` | no console errors on the workflow, editor, run detail and template preview; a run on the No path shows Condition → No → Add order note only; the editor opens with no unsaved changes; the preview reads "Yes: Send internal email" |
