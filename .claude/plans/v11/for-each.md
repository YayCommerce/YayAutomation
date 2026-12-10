# Plan: For each — loops over paged list sources

## Goal
A free For each step that runs its body once per item of a list (order items, cart items today; Get data's query sources in plan 4), with `loop.item` / `loop.index`, a per-run item limit, Waits inside the body, rules on `loop.item` and step outputs through one field-source seam, run detail grouped per item, and a container card in the editor. 1.0 graphs, runs and the runtime-core / control-steps tests are unchanged.

## Approach

### Kept from control-steps (no change)
- Frame `index` and `run.path` as they are; A/B split hashes `run.path`, so each item picks on its own and a replay picks the same.
- Stop inside the body ends the whole run (`Executor::end()` already closes container rows).
- Set variable sets once per pass; after the loop `steps.<id>.value` holds the last pass's value.
- Switch / A/B split inside the body need no change; tests prove it.

### List source (core seam) — `Core/Data/ListSource.php`, `Core/Data/ListSources.php`
- `interface ListSource { page( ?string $cursor, int $size ): array{ items: Ref[], cursor: ?string } }`. Keyset by id: the cursor is the last item's id; `null` cursor out = no more pages.
- `RefList` (one-page source): a list of Refs already in hand, kept in list order (order line order, cart order), never sorted. It pages by size, keyset on the position in the list: `page( cursor, size )` returns the items after position `cursor` and the last returned position as the next cursor (null at the end). Order items and cart items use it, so they exercise the cursor path and the batch-boundary yield now.
- `ListSources::from( Scope $scope, string $path ): ?ListSource` — the one place For each turns its `source` path into a source. Today: a value of type `list<entity>` read from Scope → `RefList`. Plan 4 adds its query branch here (a Get data output), nothing in the Executor or For each.
- **Order items:** `order.items` already is `list<entity order_item>` of Refs.
- **Cart items:** new data item `cart_item` (`DataItems/CartItemData`, not standalone): name, quantity, line total (money, the cart's currency), product (relation). Ref id `<cart_id>:<WooCommerce cart item key>`, so two lines of one product with different meta stay apart; the saved line keeps its key (added to `CartSnapshot` lines if missing). Items run in cart order. `RefResolver` reads the line live from the saved cart row, gone when the line or the cart is gone (`GoneEntity` → the step is Skipped, as for a deleted order). New field `cart.line_items` (`list<entity cart_item>`, `merge_tag` false, `conditional` false), so the source is a path like `order.items`.

### For each step — `includes/Workflow/Actions/ForEach.php` (class `ForEachItem`: `foreach` is reserved), id `for_each`, kind `action`, category Flow, implements `Container`
- Config `source`: a select of the list paths the step can read (`order.items` when the trigger gives an order, `cart.line_items` for a cart trigger). Required; `context_error` refuses a source the trigger doesn't provide.
- Handles `body` "Each item", `done` "After the last item". Description "Run the steps inside once for each item of a list."
- Output `count` (number, "Items done"), read as `steps.<loop>.count` after `done`.
- `Container` gains `item( array $state )`: the Ref of the item a state stands for. State: `{ items: Ref JSON[] (the current page, at most one), at: int, cursor: ?string }`. `next()` moves `at`; at the end of a page with a cursor it reads the next page (`page( cursor, 50 )`).
- **A slice ends at a batch boundary:** when `next()` read a new page, the Executor yields after saving the frame (only when it can slice, as today). An order with more than 50 items yields there.

### Runtime (Executor, Scope)
- **`loop.item` / `loop.index` in Scope:** a `loop` section, not stored (`to_array()` leaves it out). Before each step the Executor sets it from the innermost frame: `item` = the container's `item( state )` (a Ref), `index` = frame `index`. Outside loops it is empty. Only the innermost loop's item is readable.
- **Body outputs per pass:** at the start of each pass (`next_item()` and entry) the Executor clears the scope outputs of the container's body steps (its `parentId` descendants). A step skipped in item 3 no longer shows item 2's value to the steps below it. After the loop a body output holds the last pass's value, or nothing when that step didn't run in the last pass.
- **Count:** the container row finishes `completed` with `{ count }` (items whose pass started) and `set_step_outputs( loop, { count } )`; an empty list completes at once with `count` 0.
- **Per-run item limit:** setting `loop_item_limit`, range 10–5,000, default 500, in Settings › Run history. Counted on `position.iterations` (every body pass in the run, nested loops included; no new counter). When the next pass would pass the limit, the container ends `completed` with its count so far, its row's `error` holds the note "Stopped at %d items, the limit per run (Settings).", and the run goes on through `done`. Every later loop in the run ends the same way at entry. Run detail shows the note on the loop line (muted, like Stop's reason).
- **Wait inside the body:** allowed (README decision). The position with frames is saved, the run resumes in the same item. Deactivate and Apply cancel it through `cancel_waiting`, which already closes `running` container rows. Tests: Wait in item 2 of 3, resume, then items 3 and done; cancel while waiting leaves no `running` row.
- **Item path on rows:** `run_steps.path varchar(64) NULL` (DB version 10, dbDelta), written by `start_step()` from the same `run.path`. 1.0 and DB 9 rows stay NULL = top level. Index `KEY item (run_id, path)`. Run detail groups and pages on it.
- **Redundant index dropped:** `KEY run_id (run_id)` on `run_steps` is covered by `step (run_id, step_id, iteration)` (runtime-core follow-up). dbDelta never drops an index, so the DB 10 upgrade runs `DROP INDEX run_id` when `SHOW INDEX` finds it; the `CREATE TABLE` loses the line.

### Field-source seam (rules on `loop.item` and `steps.<id>.value`)
- New `Core/Data/FieldSource`: `field( string $key ): ?array` (the field shape `DataRegistry::field()` returns) for every key a rule may name at one step: data item fields, `trigger.<fact>`, `loop.item.<field>` (the item entity's fields, relations followed like merge tags), `loop.index` (number), `steps.<id>.<key>` (an output of a step above: text → string, number → number, money → number with money value type, enum → enum with its options; other types not comparable).
- Built two ways: `FieldSource::at( array $graph, string $node_id, ?Trigger )` (Validator, Executor before a step: walks the steps above and the enclosing containers) — same walk as `Validator::variables()`.
- `Step::context_error( $config, $available, FieldSource $fields, callable $variables )`: the `?Trigger` parameter becomes the field source (`$fields->trigger()` still gives the trigger). `Step` is `@internal`; callers: Executor, Validator, SwitchCases, ExtensionStep (ignores it), Criteria, CriteriaPro, tests.
- Criteria / CriteriaPro: `rule_error()` and `rule_matches()` read `$fields->field()` / `$scope->field()` instead of `DataRegistry::field()`. Scope gets the same source from the Executor (`set_fields()`), as it gets `set_output_display()`. A rule on `loop.item.*` or `steps.*` with a fixed value is Free; comparing two variables stays Pro (as today).
- `uses()` and `inactive_plugin()` skip `loop.` and `steps.` keys (no data item); a rule on a step output this site can't read is `ruleVariable`.

### Validator and variable picker
- `Validator::variables()` and TS `availableVariables()`: inside a body (the step's `parentId` chain has a container), `loop.index` and the item entity's fields as `loop.item.<field>` (and its relations) come first after the trigger facts. Outside a body they're absent, and `reach()` refuses `{{ loop.* }}` with "{{ loop.item.name }} only works inside a For each." (`missing_data`).
- **After the loop** (decision 1): a step on `done` (or below it) lists `steps.<loop>.count` and the outputs of the loop's body steps labelled "<label> (last item)". `reach()` accepts them there. Inside the body, a body step's outputs are readable only below it, as today.
- Parity: `tests/fixtures/variables.json` gets a For each case (inside body, after done, outside).

### Editor — container card (`steps/actions/for-each`, canvas)
- TS `defineStep({ id: 'for_each' })` with the source select; `container: true` from the catalog.
- **Container card:** the For each card itself is a normal card (width `nodeWidth( 2 )` = `CARD_WIDTH`, two handles "Each item" / "After the last item"), plus a body region drawn behind its body steps: a non-interactive rounded box from the bounding box of the nodes whose `parentId` is the loop (padding 24px; empty body = no box), computed from the graph each render (`model/graph.ts` `containerBounds()`, using `nodeWidth()` of each step via `widthOf`, never `CARD_WIDTH`). Positions stay absolute; nothing about layout is stored.
- **Dragging a For each card** moves its body steps (its `parentId` descendants, nested ones too) by the same delta, in one edit (`moveNode()`).
- Graph `parentId` is never passed to React Flow as a node `parentId`: positions stay absolute.
- `addNode()` under `body` and `done` follows the path rule from control-steps (centred under the path with `branchOffset`).
- **Re-placement fix:** `placeChildren()` skips descendants whose `parentId` differs from the moved parent's, on the belief that container children move with the container; positions are absolute, so a For each under a Switch path would leave its body behind. It moves every descendant by the same delta.
- "+" under each handle; no "+" inside after Stop, as today. `removeNode()` of a For each keeps its body steps where they sit (runtime-core).
- Variable picker: a "Loop item" section at the top inside a body; "(last item)" outputs after done.
- Rule field picker (Condition, Switch): a "Loop item" section and a "Steps above" section of comparable outputs, from the same list.
- Settings › Run history: "Items per run in For each" number field (10–5,000).

### Run detail grouped per item, paged
- `GET /runs/{id}` returns top-level rows as today; a container row gets `items: { count, page: 1, pages, rows: [ { index, steps } ] }` with the first 20 items, its body rows nested under each item (nested loops nest the same way).
- `GET /runs/{id}/items?row=<container row id>&page=N` returns one page of one container's items. Query: rows of the container's body step ids whose `path` is the item's path or starts with it + `.`.
- **The container's running row:** while the run is running, the loop line reads "On item N" (N from the run's `position.frames`); while the run waits inside it, "Waiting in item N"; when the run ended, its status as the row has it. No spinner for a waiting run.
- `RunDetailSheet`: the loop line with "N items" and a collapsible list "Item 1 … Item 20" (each opens its steps, first open by default), Previous / Next pages. Item label: "Item N"; the item's own name is out of scope.

### Upgrade test (1.0 → this branch)
`./run.sh check-upgrade --wp-env` from `/Users/imac/yaymatik-submitted/`, Lite → Lite, Pro → Pro, Lite → Pro. Today's checks stay (1.0 workflows open and save unchanged, unsubscribe, waiting 1.0 run resumes on its path, Controls). Added:
- DB version 10; `run_steps.path` and its index exist; `KEY run_id` is gone; 1.0 rows keep `path` NULL, iteration 0, no handle; row counts unchanged.
- **Loop run:** a new workflow Order created → For each `order.items` → body: Set variable (item total, money) → Switch (case `loop.item.quantity` ≥ 2 → Add order note "{{ loop.index }}: {{ loop.item.name }}"; Otherwise → Wait 1 minute) → done: Send internal email with `{{ steps.<loop>.count }}`. On an order with 3 items (quantities 2, 1, 3): the run waits in item 2, is woken (wait_until moved back, worker run), completes; rows grouped by path `1`, `2`, `3`; notes for items 1 and 3; the email says 3. Pro: an A/B split inside the body, each item's stored path equals `AbSplit::pick()` with its `run.path`.
- Limit: `loop_item_limit` 10 and an order with 12 items → count 10, the note on the loop row, the run completes.

## Checkpoints
1. ✅ **Runtime: list sources, For each, limit, item path** (cedf58b) — Risk: 3 — `ListSource`, `RefList`, `ListSources`, `CartItemData` + resolver + `cart.line_items`, `ForEachItem` in `YayMatikModule`, `Container::item()`, Scope `loop` section, body outputs cleared per pass, `count`, page-boundary yield, `loop_item_limit` + note, `run_steps.path` (DB 10). Tests (`ExecutorTest`, new `ForEachItemTest`, `ListSourcesTest`): order items and cart items in order; empty list; `loop.item` / `loop.index` per pass; skipped body step doesn't leak to the next item; count after done; last pass value of Set variable after done; Stop in item 2 ends the run with the loop row completed; Switch / A/B in the body per item (A/B by `run.path`); Wait in item 2 resumes in item 2; cancel while waiting closes the loop row; limit hit (single and nested); gone cart line skips; an order with 51+ items reads two pages through `RefList`'s cursor and yields at the boundary; two cart lines of one product with different meta stay apart, in cart order; an order item deleted during a Wait in the body → its remaining body steps Skipped, the loop goes on; a 1-item loop; a body that spans an Executor slice resumes in the right item; cancel while waiting in the body through Deactivate and through Apply leaves no `running` row; DB 10 drops `KEY run_id`; every runtime-core and control-steps test unchanged.
2. ✅ **Field-source seam, Validator, variables** (39d57e6) — Risk: 2 — `FieldSource`, `context_error()` signature, Criteria / CriteriaPro / SwitchCases on it, `Validator::variables()` / `reach()` for `loop.*` and after-loop outputs, catalog `container` / `for_each` meta, `./run.sh meta-fixture`. Tests: rules on `loop.item.quantity`, `loop.index`, `steps.<id>.value` (number, money, text) validate and match; refused outside a body; a step output that isn't above is `ruleVariable`; `variables.json` For each cases; `pnpm test:php:lite`.
3. ✅ **Editor: For each step, container card, pickers, settings** (f93c9be) — Risk: 2 — TS step, body region, `placeChildren()` descendants fix, `availableVariables()` loop section and "(last item)", rule field picker sections, settings field. Tests: Vitest parity (`variables.json`), `graph.test.ts` (add under body / done centred with `nodeWidth()`; a Switch path change moves a For each and its body; dragging a For each moves its body steps in one edit; no React Flow `parentId` on canvas nodes), `containerBounds()`, picker sections, `pnpm test:lite`. `/wcheck` steps for Jack.
4. ✅ **Run detail per item, paged** (b8e1a05) — Risk: 2 — `RunPresenter` items, `/runs/{id}/items`, running / waiting loop line, `RunDetailSheet` item list and pages. Tests: presenter grouping incl. nested loops and 1.0 rows (path NULL), page 2 of 45 items, running / waiting labels; `RunDetailSheet.test.tsx`.
5. ✅ **Upgrade check + docs** (9490690) — Risk: 3 — `check-upgrade.php` additions above, three paths; docs: `workflow-core-design.md` (For each, list sources, field source, item path, limit), `workflow-core-decisions.md` (the decisions below), ROADMAP-dev V11.1; summary `for-each-summary.md`; README row 3 ✅.

## Left out of the asked scope (proposed)
- Reading an outer loop's item inside a nested loop (`loop.item` is the innermost only).
- An item's own label in run detail ("Item 3 · Hoodie"): "Item N" only.
- Sum / append across items (a running total step), and "skip to next item".
- Query sources (Get orders, customers, …): plan 4, through `ListSources::from()`.
- Template graphs with a For each: `TemplateBuilder` refuses a container until plan 10 ("Step \"x\": a For each can't be used in a template yet.").

## Out of Scope
- Get data, query layer (plan 4); Interval trigger (plan 5); retries and replay (plan 6).
- Extension API: plugins can't declare containers or list sources in 1.1.

## Decisions (Dec 9, Jack)
1. After the loop a step reads `steps.<loop>.count` and the body steps' outputs as "(last item)"; body outputs are cleared at each pass start, so "last item" means the last pass only — confirmed
2. Item grouping from a new `run_steps.path` column (DB 10), not derived from iteration numbers; DB 10 also drops the redundant `KEY run_id` on `run_steps` (check-upgrade asserts it's gone) — confirmed, extended
3. Item limit per run counts every body pass (nested too) on `position.iterations`; default 500, range 10–5,000; hitting it completes the loop with a note on its row and the run goes on through `done` — confirmed
4. Cart items are a `cart_item` entity read live from the saved cart, Ref by WooCommerce's cart item key (lines of one product with different meta stay apart), in cart order; a gone line skips the step — changed, confirmed
5. Field-source seam: `context_error()`'s `?Trigger` parameter becomes `FieldSource`; rules on `loop.item.*` / `steps.*` with a fixed value are Free — confirmed
6. Container card = the loop card plus a computed body region behind its steps; positions stay absolute (graph `parentId` never given to React Flow); dragging a For each moves its body in one edit — confirmed, extended
7. `loop.item` is the innermost loop's only — confirmed
8. `RefList` pages by size; its cursor is the last item read (ref key + position), the position only a fallback when that item is gone; a frame holds at most one page — added in review, changed after CP1

## Deviations
- CP1: `Container` also gains `batch_read( $state )`: whether `next()` read a new page to reach the state, so the Executor ends the slice there. A container's `run()` is its result when the list is empty (For each: `count` 0, path `done`).
- CP1: `cart_item` has name, quantity and total, no `product` relation: core has no product entity (order items have none either). Review nit, kept.
- CP1: `CartSnapshot` lines now keep WooCommerce's cart item `key`. A line saved by 1.0 has none: its key is `md5( line_key ) . '-' . <place in the cart>`, as two lines of one product with different add-ons look the same without their cart item data (review fix).
- CP1: a For each source is a core data field marked `for_each` (`order.items`, `cart.line_items`), not any `list<entity>` field: other plugins' list fields stay out (review fix).
- CP1: the item limit is checked after `next()`, so a list that ends exactly at the limit has no note (review fix).
- CP1: `Schema` drops `KEY run_id` after the table check, so a failed dbDelta keeps its own error in the log (review fix).
- CP1 fix (Jack's review): `RefList`'s cursor is `<position>|<ref key>` of the last item read. Page 2, read again from the live list after a Wait, starts right after that item, and at its position only when the item itself is gone: a line removed or added on page 1 during the Wait skips none and runs none twice (order items and cart lines). Supersedes decision 8's "keyset on position".
- CP1 review, skipped: `cart.line_items` and `cart.items` share the label "Cart items"; `line_items` is neither a merge tag nor comparable, so only the For each list select shows it.
- CP1: Switch inside the body is tested with a rule on `order.total`; rules on `loop.item` come with the field-source seam (CP2).
- CP1: Deactivate / Apply while waiting in a body is checked on a real DB in `check-runs` (12b), beside the Executor's own cancel test.
- CP1: a minimal TS `defineStep( 'for_each' )` keeps catalog parity; its form and card come in CP3. Step counts in `src/lite/steps.test.ts`, `src/pro/steps.test.ts`, `src/lite/teaser.test.tsx` count it.
- CP2: no `FieldSource::at()`; the walk is `Validator::fields( $graph, $node_id, ?Trigger )`, next to `variables()` which shares it (`readable_in_order()`). TS mirrors it as `fieldsAt()` / `fieldSource()`, and the step's `trigger` string argument (`firstIssue`, `firstError`, `summary`, `contextIssue`) becomes the `FieldSource`; `Scope::fields()` defaults to the data items and the trigger's facts.
- CP2: a loop the step is in has no outputs yet: `steps.<loop>.count` is readable after `done` only, not in the body.
- CP2: the item entity's fields reach the admin app as `yayMatikMeta.automation.entities` (`DataRegistry::entities_to_client()`): the entities read only through a list (`order_item`, `cart_item`).
- CP2: a `steps.<id>.<key>` rule keeps its step id through `Criteria::field_key()` (node ids hold `-` and capitals).
- CP2: the TS For each gets `loopItem( config )` (the source field's `list<entity<…>>` item), mirroring `Container::item_type()`.
- CP2 review fixes: a date step output isn't comparable (the runtime has no moment for it); an enum output without options gets an empty list; the readable walk builds each step's containers once; the template preview names rules with the step's fields; the panel's fields follow output type and name changes.
- CP2 review, skipped: a pinned graph without `edges` (only earlier dev data).
- CP2, open for CP4: a run's step summary (run history) names `loop.*` / `steps.*` rules with a placeholder, as `RunDetail` has no graph; CP4's item rows get the field names.
- CP3: the body box is a canvas node (`loopBody`, id `body:<container>`, behind the edges, no pointer events), first in `toFlowNodes()`; the read-only canvas redraws it when the cards are spaced out after measuring.
- CP3: `moveNode()` takes where the canvas drew the step (`from`): a For each drawn lower than stored (`spacedPositions()`) moves its body by the drag only. A body step dragged along with its For each in one selection moves once (review fix).
- CP3: the For each form is its catalog select (`source`), as every list source is offered; a source the trigger doesn't give is the step's issue (`context_error`).
- CP3: the rule picker offers the loop item's own fields, `loop.index` and the comparable outputs of the steps it can read (under "From earlier steps"), from `scope.fields`.
- CP3 review, skipped: relation sections inside "Loop item" would read their raw key; neither `order_item` nor `cart_item` has a relation.
- CP4: `GET /runs/{id}` lists rows outside loops (`path IS NULL`) and sends the pinned `graph`; a loop's row brings its first page of items (`items`, 20 a page) and `currentItem`, a loop inside an item brings `items: null` and reads its own from `GET /runs/{id}/items?row=&page=` when the item is shown. Run history summaries name `loop.*` / `steps.*` rules from that graph (closes CP2's open point).
- CP4: the loop line's count is its `count` output, not its item rows: a body that ran no step still says "3 items" (review fix). The item limit note is the row's `error` on a completed loop, shown muted.
- CP4 review fixes: a run whose version graph is gone lists every row flat, as before; the pager shows a loading state and its error, and pages in SQL (`LIMIT` / `OFFSET`, `COUNT(DISTINCT path)`); a loop in an item reads its items lazily; a 404 isn't retried; run history walks each step's fields once per graph.
- CP5: the loop check's order has lines "Loop 1…3" at 10 each (quantities 2, 1, 3). After the loop a Set variable reads `{{ steps.loop.count }}` and the staff email says `{{ steps.count.value }}`: the check reads the Set variable's value, as the email is sent in another process. On Pro the A/B split sits under the Switch's "Many" case (items 1 and 3).
- CP5: the limit order has 12 lines of quantity 2, all on the note path, so no item waits.
- CP5, open (closed in Jack's review, item 3): a loop row that ended after its last item stored no handle.
- CP5 review fixes (ce31d69): the TS For each `uses` its list's data item, so the editor shows PHP's missing-data issue for a list the trigger doesn't give; a canvas drag measures each move from the last drawn position, so two moves before a render don't move the body twice; docblocks.
- Jack's browser review (F1–F10 pass), fix 1 (696ac9e): card, read-only canvas and run detail summaries name `{{ loop.index }}` ("Item number"), `{{ loop.item.<field> }}` (the item entity's field label) and `{{ steps.<id>.<key> }}` (the output's label, "(last item)" after a loop) through `FieldSource::label()`; `variableNames()` takes the step's `FieldSource` instead of the trigger. Run detail reads the config the step ran with, never rendered text (SV).
- Jack's review, fix 2 (884c6d9): Next → Previous → Next left Next disabled. On page 1 the sheet shows the page the run brought and the page query is off, but `keepPreviousData` still gives it the last page read as a placeholder, so `isPlaceholderData` was true. The pager now waits only while the page shown isn't the page asked.
- Jack's review, fix 3 (971e1c2): a container that ends after its last item, or at the limit, stores its one non-body handle (`done` for For each); one with several stores none. check-upgrade asks for `done` again, on the limit row too.

## Meta
- Dev: Jack
- Target branch: feature/v11-for-each
- Base branch: develop
