# Summary: v11/for-each

Plan: [for-each.md](for-each.md). Branch `feature/v11-for-each`.

| CP | Commit | Delivers |
|---|---|---|
| 1 | cedf58b, dc75340 | List sources, For each runtime, item limit, item path (DB 10) |
| 2 | 39d57e6 | Field source for rules, loop variables, readable outputs after a loop |
| 3 | f93c9be | Editor: For each body box, body moves with its loop, loop item in the pickers, item limit setting |
| 4 | b8e1a05 | Run detail per item, paged |
| 5 | 9490690, ce31d69 | 1.0 upgrade check with a loop run and the limit, docs; review fixes |

For each (Free) runs its body once per order item or cart line, with `loop.item` and `loop.index`. A Wait in the body resumes in the same item. 1.0 workflows and runs look and run as they did.

## 1. Contract changes

- `Core/Steps/Container`: `item()`, `next( $state )`, `batch_read( $state )`, `item_type( $config )`; its `run()` is the result when the list is empty. The Executor keeps a frame per open loop: `step`, `iteration`, `index`, `state`, `after`.
- `Core/Data/ListSource` and `RefList`, which pages by size. The cursor is `<position>|<ref key>` of the last item read. `ListSources` holds `order.items` and `cart.line_items`, the core data fields marked `for_each`.
- `Core/Data/FieldSource`. `context_error( $config, $available, FieldSource $fields, callable $variables )` replaces the `?Trigger` parameter, and `Scope::fields()` reads the same source at run time. TS: `firstIssue`, `firstError`, `summary` and `contextIssue` take a `FieldSource`, built by `fieldsAt( graph, nodeId, outputsOf, loopItemOf )`.
- `run_steps.path` (DB 10) and `KEY item (run_id, path)`. `KEY run_id` is dropped.
- `RunDetail.graph`; `RunStepRow.items`, `RunStepRow.currentItem`; `GET /runs/{id}/items?row=&page=`.
- `yayMatikMeta.automation.entities`: the fields of `order_item` and `cart_item`.
- Setting `loop_item_limit` (10–5,000, default 500).

## 2. Runtime

- Each pass clears the body's outputs and sets `loop.item` and `loop.index`, the innermost loop's. Its rows are stored with `path`, the item positions of the loops it's in (`3`, `2.1`).
- After the last item the loop row completes with `count`, and the run goes on through `done`. A step after the loop reads the body's outputs of the last pass. An empty list goes straight to `done` with `count` 0.
- The item limit counts every body pass of a run, nested ones too. At the limit the loop row completes with its note and the run goes on.
- A slice ends where a new page was read. A frame holds one page.
- A gone order item or cart line skips the body's remaining steps for that item, and the loop goes on.
- These stay as control-steps decided:
  - Stop in the body ends the whole run.
  - Switch and A/B split work per item; A/B split hashes `run.path`.
  - Set variable sets once per pass.

## 3. Editor

- For each card with `body` and `done`. Its body steps sit in a box drawn from their positions (`containerBounds()`, a `loopBody` canvas node behind the edges). React Flow never gets `parentId`.
- Dragging a For each moves its body in one edit. A path change above it moves it and its body (`placeChildren()`).
- "Insert variable" shows a "Loop item" group first inside a body. After the loop, the body's outputs show as "(last item)".
- The rule picker offers the loop item's fields, `loop.index`, and the comparable outputs of the steps it can read.
- Settings → Run history: "Items per run in For each".

## 4. Run detail

- The loop line says "N items" (its `count`). While the run is on it, the line says "On item N", or "Waiting in item N" while the run waits. If the loop stopped at the limit, its note shows muted under the line.
- Items 1–20 are listed, each opening to its steps; the first is open. Previous and Next page through the rest, 20 at a time.
- A loop inside an item reads its items when that item is shown.
- Run history names `loop.*` and `steps.*` rules from the run's graph.

## Unchanged on purpose

- Another plugin's list field isn't a For each source. Only core fields marked `for_each` are.
- A loop row that ended after its last item stores no handle (the Executor ends containers through every non-body exit). Only an empty list stores `done`. Nothing reads it.

## Verification

| Check | Result |
|---|---|
| `pnpm test:php` / `test:php:lite` | 1464 / 1191 pass (2 Pro-only skips in Lite) |
| `pnpm test` / `test:lite` | 644 / 523 pass |
| `check-upgrade`, 3 paths, from the submitted 1.0.0 zips to this branch's build (b8e1a05) | Lite → Lite 54, Pro → Pro 58, Lite → Pro 58 checks, all pass |
| … what it checks | DB 10, `run_steps.path` and `KEY item`, `KEY run_id` gone, 1.0 rows with no path. A loop over 3 order items (quantities 2, 1, 3) waits in item 2, resumes there and completes, with rows by item. Set variable keeps each item's total, notes go on items 1 and 3, and the count after the loop is 3. On Pro, the A/B split in items 1 and 3 takes `AbSplit::pick()`'s path (`a`, `b`). With a limit of 10, an order of 12 items stops at 10 with the note and the run completes |
| Browser | Jack's steps in the PR report |
