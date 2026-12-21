# Plan: Loop actions

## Goal
Inside a For each body, `order` and `customer` (the data items an action or a rule reads) are the loop item's, so Add order note, Change order status, Generate coupon, Send email and the Pro order / customer actions act on each item of Get orders / Get customers. The editor, the Validator and the runtime agree on it; a big loop can't pause unrelated workflows. 1.0 workflows, runs and data are unchanged; no schema change (`db_version` stays 10).

## Research: what the code says (develop 36573c6)
Your list holds, with these corrections and additions:
- **`Scope::resolve()`** rewrites `order.*` to `trigger.order.*` only when the trigger's stored section has the key (`array_key_exists`). `set_loop()` holds one `[item, index]`; `Executor::set_loop()` reads only `end( $frames )`. Nested loops are allowed today (item limit counts nested passes, rows carry `3.1` paths), but `Validator::context()` and `FieldSource` know only the direct parent.
- **Actions never read the trigger by name** except `RunAdapter` (`order()`, `user()`, `customer_email()`, `item()`) and `trigger.<fact>`. Every core and Pro action loads through `$scope->entity( OrderData::ID | CustomerData::ID )` or `{{ customer.email }}`, so one change in `Scope` serves them all; no action class changes.
- **`Executor::available()`** (run time) is trigger refs + `ALWAYS`; `ForEachItem::context_error()` and `Criteria::context_error()` / `uses()` check against it. It needs the loop's items too, or a nested For each over `order.items` inside a Get orders loop fails at run time.
- **`customer` is `Ref( customer, 'order:<id>' )`** on an order (billing details: guests work). A Get customers item is `Ref( customer, 'user:<id>' )`. Standalone data items are `order`, `customer`, `cart`, `refund`, `review`, `site`; `product`, `coupon`, `order_item`, `cart_item` are list-only (`standalone() === false`) and have no relation to a standalone item.
- **Dispatcher:** `CEILING` counts **all** runs of the workflow started in 60 s, chained ones too, and at the limit **deactivates** that workflow (`deactivate()`). Workflow A's loop changing 1,200 orders starts 1,200 runs of workflow B (Order status changed) and turns B off. `LOOP_LIMIT` (100) counts chained runs per **subject**: one per order, so a loop never trips it. `in_chain()` silently drops A's own re-trigger. `For each` limit (`loop_item_limit`, 10–5,000, default 500) bounds passes per run, not events.
- **Idempotency today:** a row that exists already ran; a `running` row found on resume becomes Failed "Interrupted" and is not run again; a finished row's stored result applies. Keys (`StepKey::of( row id, run start )`) are per row, so per item. No action checks its key before acting (plan 6 adds that). Generate coupon's meta holds `run_id` and `node_id`, the same for every item.
- **Send email** already checks the unsubscribe store for the actual recipient address and builds the unsubscribe link per recipient; the delivery mark is the step key, so each item has its own delivery status.
- **Run detail** shows a loop's items as "Item N" only. No row stores which entity the item was: the frame (with the item refs) is gone when the loop ends.
- **Privacy:** the `emails` index is written on every step finish (output, error, input), so `output.to` of a Send email in a loop is already indexed and found by export / erase. Rows that name a person only through an item ref hold an id, not personal data.
- **Extension API** is already `1.1.0` (`key()`); this plan adds one behaviour note to that same version.
- **Interval** provides nothing, so today Interval → Get orders → For each cannot hold an order action.

## Decisions (answers to your three questions)

### 1. The rule: shadowing, no "Act on" setting
**Recommendation: inside a For each body, a data item id (`order`, `customer`) resolves to the nearest enclosing loop whose item provides it, else to the trigger. The trigger's stays reachable as `trigger.<id>.*`.**

| | Shadowing (recommended) | "Act on: trigger / loop item" per step |
|---|---|---|
| Editor | No new field. The picker, rules, merge tags and action all mean the same order. One cue: the loop's item card says what it provides. | A field on 8+ core and Pro actions and on every extension action; email text and rules would still read `order.*`, so a step could act on one order and print another. Two sources of truth. |
| Run detail | Item header names the order / customer; every step in it acted on that item. | Each row would need its setting shown to be read. |
| AI catalog (v1.2) | Declarative: a container provides what its item type provides; a step `requires` data. Nothing per step to choose. | The AI must pick a value per step and keep text consistent with it. |
| Workflows since for-each | For each is unreleased (1.0 has none). Only dev builds hold loops; only loops over Get orders / Get customers change (order actions there acted N times on the trigger's order, or were invalid). Order item and cart line loops provide nothing: unchanged. 1.0 graphs have no loop: unchanged. | Same. |

The one case shadowing can't do: inside a loop, act on the **trigger's** order. Put that step after the loop's `done` handle. Stated in the step's help and the docs.

### 2. What each item type provides
Derived from the data declarations, never a hand-written table: an item type provides itself if it is a standalone data item, plus each relation field that points at a standalone data item. One function, `DataRegistry::loop_provides( $type )`, returns `id => relation key | ''`; its ids ship in the catalog (`provides` on each entity in `meta.data` / `meta.entities`), so TS never re-derives it.

| Loop item | Provides | Notes |
|---|---|---|
| order (Get orders) | `order`, `customer` (its `customer` relation) | Guest order: the customer is the order's billing details; email works. Account actions (Update customer meta, Change customer role) skip "This customer has no account." as today. |
| customer (Get customers, accounts) | `customer` | Account deleted after the list was read: the step is Skipped "The customer was deleted."; the loop goes on. |
| product, coupon, order item, cart item | nothing | Only `loop.item.*`. `order` / `cart` stay the trigger's (or an outer loop's). |

Gone item: the step that reads it is Skipped with the existing messages (`GoneEntity`); steps that don't read the item still run; the loop goes on (as for order items today).

### 3. Nested loops
Allowed today; stays allowed. **Nearest enclosing loop that provides the id wins.** Get orders → For each → For each over `order.items`: inside the inner body `order` is still the outer order (the inner item, an order item, provides nothing), and `order.items` as the inner list is the outer order's items. Innermost-only would silently act on the trigger's order. `Scope` keeps the stack of loop items; `loop.item` / `loop.index` stay the innermost's. `Validator::context()` returns `loops` (item types, innermost first, from the existing `enclosing()`) next to today's `loop`, and a derived `provided` (ids).

## Approach

### Runtime (CP1)
- `DataRegistry::loop_provides()` and the `provides` key in the client meta (`DataItemMeta`, `localize.d.ts`).
- `Scope::set_loop( array $items, int $index )`: the stack of item refs, outermost first, and the innermost index. `resolve()`: for a root that is a data item id, find the innermost loop item whose type provides it; start from that Ref (and its relation key) instead of `trigger`. Else unchanged (`trigger.` shortcut, explicit `trigger.<id>.*` untouched). `Scope::loop_provides(): string[]` for the Executor.
- `Executor::set_loop()` passes all frames' items; `Executor::available()` adds `Scope::loop_provides()`.
- Step rows stay per iteration (`path`, `iteration`), so keys stay per item. Proof tests for Generate coupon and Send email, below.

### Validator PHP (CP2)
- `context()` gains `loops` and `provided`. `errors()` computes `$available` per node: trigger provides + `ALWAYS` + `provided`. `step_error()`, `tag_messages()`, `variables()`, `reach()` read it.
- `reach()`: a path written `trigger.<id>.…` is checked against the trigger's provides only (it reads the trigger even in a body); other item paths against trigger + `provided`. Without this `trigger.order.id` would validate under Interval and read nothing.
- `ForEachItem::context_error()` and `Criteria` use the per-node set (nested lists, rules on `order.total` in a body).
- `variables()`: inside a body the loop group, then the items including the loop-provided ones (`order.*`, `customer.*`) once. The shadowed trigger item isn't listed; `trigger.order.id` is typed and valid.
- Message: `missingData` says where it could come from: "Order data isn’t available at this step. Choose a trigger that gives it, or put the step inside a For each over Get orders." The Get data names come from the Get data steps whose item type provides the data (`Lists::entity_type()`), so a new Get data step extends it. `StepPicker`'s disabled text gets the same hint.

### Editor TS (CP3)
- `availableData( graph )( nodeId )`: base + `provides` of each enclosing container's item type (`stepOf( data ).loopItem( config )` through `parentId`, the same ancestors PHP walks). `StepPicker` already takes `available`, so Add note etc. un-dim in a body; outside, unchanged.
- `reachProblem()`, `availableVariables()`, `variableScope` / `VariablePicker` (loop-provided items grouped like trigger items, tinted as the loop), `fieldsAt()` / `fieldSource()` unchanged in shape: `fieldByKey( 'order.total' )` already finds standalone items; list-only entities stay reachable only as `loop.item.*` (a vitest case pins it, so a Get products loop can't offer `product.*` or `order.*`).
- **Editor cue:** For each's help text and its container card say "Inside this loop, Order and Customer mean each item’s." The PHP `description()` / `source` help says it generally ("For a list of orders or customers, Order and Customer inside the loop mean each item’s."); the card shows the exact line, built from the entity's `provides` (Get orders: "Order and Customer"; Get customers: "Customer"; no line for products, coupons, order items, cart items). Vitest: the line for each item type.
- Message hint as PHP. `meta-fixture` regenerated; parity: shared cases in `tests/fixtures/variables.json` plus a new `tests/fixtures/loop-availability.json` (graph, node, expected available ids, expected issue text) read by `ValidatorTest` and `validation.test.ts`.

### Extension API (CP4)
- `RunAdapter`: `order()`, `item()` read `entity( $id )` without the `trigger.` prefix, so they follow the loop; `customer_email()` reads `customer.email`; `user()` skips the `trigger.user_id` fallback when the customer is the loop's (a guest order item gives null, not the trigger's user). `item()` (a module's own data item) is never loop-provided: unchanged.
- ExtensionEmailAction: recipient `customer` is `{{ customer.email }}` → the loop's customer; consent / unsubscribe per recipient through `EmailDelivery` as for core. `requires` already adds `customer`.
- Extension API 1.1.0 changelog line, `docs/extension-api.md` §4.3 (`order()`, `user()`, `customer_email()`), stubs (`extension-stubs.sh`), `SurfaceTest` (signatures don't change; the test pins docblock text only if the fixture holds it, checked in the CP). `dev/example-extension` gets a loop case in `check-extension`.

### Dispatcher (CP5)
Today a workflow whose runs are started in bulk by another workflow's loop is deactivated at 1,000 per minute. Change:
- **Direct runs** (depth 0) keep `CEILING` (1,000 / 60 s) and its pause: `recent_counts()` returns `direct` (depth 0 in the window) and `chained` (depth > 0, per subject, as today for `LOOP_LIMIT`) plus `chained_all` (depth > 0, any subject).
- **Chained runs** get their own per-workflow cap: `CHAINED_CEILING = 5000` per workflow per 60 s. Why 5000: it equals the largest item limit, so one loop at its maximum starts a listener once per item without reaching it, while a runaway (a loop starting runs that loop again, from many roots) still stops at five times the direct ceiling. Over it, **the start is refused and logged, the workflow is never deactivated**: the workflow is the victim, not the cause.
- **Per-root backstop:** `RunRepository::tree_size( $root_run_id )` (`KEY root_run_id` exists) and `TREE_LIMIT = 10000` (twice the largest item limit): a start in a tree already that big is refused and logged, nothing turned off. It catches fan-out across several workflows, which `CHAINED_CEILING` counts per workflow only.
- **Counts memoised per request:** the first start of a workflow reads `recent_counts()` once; each started run increments it in memory (as `$paused` already is per request). The same for `tree_size()` per root. So 1,200 starts cost two count queries per workflow and one per root, not 1,200; refusals are counted in memory too. A test asserts the query count.
- **Diagnostic:** refusals are counted per root run and workflow; at the end of `flush()` the root run gets one note per workflow: "N runs of “<workflow>” were not started: chained run limit." (`<workflow>` its name; N the count, not per refusal). It is shown in run detail like the item-limit note. Proposed seam: the same note path `limit_note()` uses; the root run may already be finished, so CP5 checks that a finished run can take a note without changing its status, and stops and asks if it can't.
- **Health (optional, off unless you say):** an info line in Settings → Health "Some runs were not started because of the chained run limit" from a per-day counter. Not built by default: the root run's note is the record.
- Events: `collect()` already records the running run as parent at event time, so B's runs have `depth + 1`, `root = A's root`. `Dispatcher::$events` holds every event of the request until shutdown (5,000 small arrays at most per request; a test asserts 1,200 are collected and flushed).
- Not changed: the loop item limit (per run), `LOOP_LIMIT`, `MAX_DEPTH`, `in_chain()`, the Validator warning about an action that sets off its own trigger.

### Run detail (CP6)
- The Executor stores the loop item's ref key with each body row's output under a reserved key (like `delivery`; stripped when read), also for Skipped / Failed / Interrupted rows. No column.
- `RunPresenter` labels it when the page is built (live, never stored): Order "#1234", Customer name or email, Product / coupon name; links to the order edit screen / user edit screen where one exists; a gone entity reads "Order #12 (deleted)". Order item and cart line items get a label too, no link. Only the page's 20 items are loaded.
- TS: the item header in the run detail shows it. The run's subject column stays the trigger's.

### Privacy (stated, not built)
- Emails in loop rows (Send email `to`, errors) are in the index already: export lists and erase blanks them, row by row. A test erases one recipient of a 3-recipient loop run and checks only that row changed.
- Rows hold item refs (ids). Export doesn't list "runs where an action changed my role" when no email was sent; that and the Get data descriptor follow-up need the index to hold ref keys (`order:12`): **plan 9**, same index table, no schema change.
- No schema change here. A `run_steps.item` column was rejected: run detail reads it per page, privacy finds by the existing index, so nothing needs a lookup by item.

### Interval
Interval → Get orders → For each → Change order status / Add order note becomes valid and runs. No template (plan 10 holds container templates).

## Checkpoints
1. **Provides and runtime** — Risk: 3 — `DataRegistry::loop_provides()`, client `provides`, `Scope` loop stack and `resolve()`, `Executor::set_loop()` / `available()`. PHPUnit: provides for every entity (order → order, customer; customer; product / coupon / order_item / cart_item → none); `order.total` in a Get orders body reads the item, outside reads the trigger; `trigger.order.total` still the trigger's; guest order's customer email; a gone item skips its step and the loop goes on (steps that don't read it still run); nested loops (outer order, inner order items: `order` = outer order, `order.items` = outer's); 1.0 graph (no loop) resolves exactly as before. Per action, a loop of 2 items (each named): AddOrderNote, ChangeOrderStatus, GenerateCoupon (limit to customer), SendEmail, SendInternalEmail, SetVariable, Condition; Pro UpdateOrderMeta, ResendWcEmail, UpdateCustomerMeta, ChangeCustomerRole. Idempotency: a resumed run with an interrupted row for item 2 makes no second coupon / email for items 1–2 and goes on with item 3; three items give three distinct step keys and delivery marks. Send email: item 2's customer unsubscribed → that item Skipped, the others sent.
2. **Validator PHP and messages** — Risk: 3 — `context()` / `errors()` / `reach()` / `variables()` / `tag_messages()`, `ForEachItem`, `Messages`. PHPUnit `ValidatorTest`: Interval → Get orders → For each → Change order status valid; the same step outside the body: "Order data isn’t available… put the step inside a For each over Get orders"; Get products loop: Add order note invalid; `trigger.order.id` under Interval invalid; nested loop; a Condition on `order.total` in a body valid. The shared fixture file, PHP side. `meta-fixture` run once for CP3.
3. **Editor** — Risk: 2 — `availableData`, `StepPicker` hint, `availableVariables`, `reachProblem`, picker groups, For each help and card line. Vitest: StepPicker offers order actions inside a Get orders body and dims them outside and in a Get products body; the fixture file against `validateWorkflow`; picker lists `order.*` / `customer.*` once in the body; the PHP ↔ TS parity test passes with the new fixture.
4. **Extension API** — Risk: 2 — `RunAdapter`, docs, stubs, `SurfaceTest`. PHPUnit: `order()`, `user()`, `customer_email()` follow the loop for an extension action and an extension email action; a guest order item gives `user()` null; outside a loop identical to today; `item()` unchanged.
5. **Dispatcher** — Risk: 3 — `recent_counts()` (`direct`, `chained`, `chained_all`), `tree_size()`, `CHAINED_CEILING`, `TREE_LIMIT`, per-request memo, root-run note. PHPUnit with the fake repository: 1,000 direct runs pause the workflow as today; 1,100 chained runs from one root start and pause nothing; 5,000+ chained runs of one workflow from many roots: the over-limit starts are refused, the workflow stays active; a tree at 10,000 refuses and deactivates nothing; the root run gets one note per workflow with the right count (not one per refusal); `LOOP_LIMIT` per subject unchanged; 1,200 starts run a bounded number of count queries (a counting fake: two per workflow, one per root); 1,200 events collected and flushed.
6. **Run detail** — Risk: 2 — Executor reserved key, `RunPresenter`, TS item header. PHPUnit `RunPresenterTest` (label, link, deleted, order item has no link, stripped from outputs later steps read); vitest for the header.
7. **Checks, upgrade, docs** — Risk: 3 — `check-loop` (new), `check-upgrade` phases, `check-extension` loop case, docs, summary, README row ✅.

## Tests and checks
- PHPUnit (new / extended): `DataRegistryTest`, `ScopeTest`, `ExecutorTest` / loop tests, `ForEachTest`, `ValidatorTest`, `RunAdapterTest`, `DispatcherTest`, `RunPresenterTest`, `CriteriaTest`, per-action loop tests, `PersonalDataTest` (erase one loop recipient). Every existing For each, Dispatcher and Executor test stays unchanged.
- Vitest: `validation.test.ts`, `variables.test.ts`, `StepPicker.test.tsx`, `VariablePicker.test.tsx`, run detail. `pnpm test`, `test:lite`, `test:php`, `test:php:lite`, `lint`, `lint:php`, `build`, `check-lite-zip` (loop rule is Free; the Pro actions live under `includes/Pro/`).
- **`check-loop`** (new `dev/scripts/check-loop.sh` + `.php`, in `check-all --wp-env`), on **posts** and **HPOS** (sync off): five fixture orders (two guests, three accounts, statuses processing), workflow Interval → Get orders (processing) → For each → Add order note + Change order status → completed; tick it; every order has its own note and is completed, step rows have distinct keys, run detail items name each order, the run's subject is `interval:<tick>`. A second workflow on Order status changed started five times (chained, depth 1). **Limits:** the script inserts 1,010 chained runs of that second workflow under one root (`RunStore::create_run`, depth 1), then calls `Dispatcher::start_run()`: the workflow stays active and the run starts; 1,010 direct runs pause it (existing behaviour); 5,000 chained runs from many roots make the next start refused with the workflow still active and a note on its root run. Fixtures cleaned in `finally`.
- `check-upgrade` from the two zips in `/Users/imac/yaymatik-submitted/`, Lite → Lite, Pro → Pro, Lite → Pro: new phases after the upgrade: a 1.0 Order created → Add order note workflow still notes the trigger's order; an Interval → Get orders → For each → Add order note workflow (Pro: also Update order meta) notes every fixture order; DB 10, `run_steps.path`, the earlier loop and waiting-run asserts unchanged.
- `check-all --wp-env`; the known failures (`check-storage`, `check-settings`, flaky `check-login`) are not this plan's.

## Browser steps for Jack (wp.test)
Fixtures (run in the site root; three processing orders, two guests and one account):
```
wp eval 'foreach ( [ [ "Ann", "Lee", "ann.lee@example.test" ], [ "Bao", "Tran", "bao.tran@example.test" ], [ "Cy", "Park", "cy.park@example.test" ] ] as $p ) { $o = wc_create_order(); $o->set_billing_first_name( $p[0] ); $o->set_billing_last_name( $p[1] ); $o->set_billing_email( $p[2] ); $o->set_status( "processing" ); $o->save(); echo $o->get_id() . "\n"; }'
```
1. Editor: new workflow, trigger Interval (every 1 day). Add Get orders (status Processing), then For each over it: its card says "Inside this loop, Order and Customer mean each item’s." (a For each over Get products shows no such line). Inside the body, open the step picker: Add order note, Change order status, Send email are enabled. Add one after the loop's `done`: they are dimmed with "…put the step inside a For each over Get orders" (or the trigger message).
2. In the body add Add order note: "Checked for {{ order.billing_first_name }}"; the Insert variable list shows Order and Customer groups. Add Send email to `{{ customer.email }}`. No red issues; name it "Loop test: note per order", Activate.
3. Run the tick: `wp db query "UPDATE $(wp db prefix)yaymatik_workflows SET activated_at = activated_at - INTERVAL 2 DAY WHERE name = 'Loop test: note per order'"`, then `wp action-scheduler action run $(wp action-scheduler action list --hook=yaymatik_interval_tick --status=pending --format=ids)`; if the queue has more to do: `wp action-scheduler run`.
4. Run detail of the run: three items, each header names its order ("#<number>") with a link that opens that order; each order has the note with its own first name; Mailpit shows three emails, one per address.
5. Unsubscribe `bao.tran@example.test` (the link in its email), put a new processing order for that address, run again: Bao's item says Skipped (unsubscribed), the others are sent.
6. Delete one fixture order from Orders → Trash → Delete permanently between Activate and the tick: its item shows "Order #… (deleted)" and Skipped, the rest finish.
7. A workflow "Loop test: listener" on Order status changed → Add order note, active, before step 3: after the tick it has three runs (depth 1, parent the loop's run); Settings → Run history shows them under their parent; it is still active.
8. Pro, same workflow: swap Add order note for Update order meta (key `loop_test`, value `{{ order.id }}`): each order's custom field holds its own id.
9. Outside the loop, the Order created trigger (no loop) and Add order note still note the new order only.

## Risks for code review
- `Scope::resolve()`: shadowing must never apply outside a loop or to `trigger.`-prefixed, `steps.`, `run.`, `site.` and `loop.` roots; the loop stack must be reset between slices and between passes (a stale item acting on the previous order is the worst failure).
- Nearest-match in nested loops: `Executor::set_loop()` order of frames, and the Validator's `loops` order, must agree (innermost first in PHP, same in TS).
- `Executor::available()` and `Validator` `$available` must give identical sets for the same node (a step valid in the editor failing at run time, or the reverse).
- `reach()` and the `trigger.` prefix: explicit `trigger.order.*` checked against the trigger only.
- `recent_counts()` signature change: every `RunRepository` implementation and fake; `CEILING` must still stop a real runaway of depth-0 runs; `CHAINED_CEILING` and `TREE_LIMIT` refusals never deactivate.
- The per-request memo: counters must reset per `flush()`/request like `$active`, never carry between Action Scheduler actions in one process (a stale count refuses starts for good, or never refuses); refusal counts and the root note written once.
- A note on a finished root run must not change its status, `finished_at` or the run history filters.
- `collect()` runs mid-loop: the parent captured at event time is the loop's run, not stale after a slice boundary.
- Gone-item skip: a step that doesn't read the item must not be skipped; a Wait inside the body resumes on the same item after a refresh.
- `RunAdapter::user()` fallback for a guest loop item; Extension API behaviour note matches the code.
- The reserved row key: stripped everywhere outputs are read (`outcome()`, run detail, steps' output reads), and not indexed as an email.
- Free code importing Pro: none (`check-lite-zip`).
- Memory: events held until shutdown for a 5,000-pass loop.

## Left out of the asked scope (proposed)
- **A template** (Interval → Get orders → For each): plan 10 holds container templates.
- **Listing shadowed trigger data in the picker** (`trigger.<id>.*`): follow-up. Typed and validated today; a "trigger" group would collide with the facts group.
- **Preview / Send test of an email inside a body**: it uses the trigger's sample (or made-up data) as for any step; a per-item preview needs a picked item (plan 8, Test run).
- **Export of runs that acted on a person with no email sent**, and the Get data descriptor erase: plan 9 (ref keys in the existing index).
- **Coupon meta per item** (`key()` stored with the coupon) and key checks before acting: plan 6 (retries) adds them; today a finished or interrupted row never runs again.
- **`Add tag` per loop item**: plan 9 lands the actions; they work on loop items through this rule with no further core change.
- **Act on the trigger's order inside a body**: after the loop's `done`.
- **A total cap on events per request** in the Dispatcher: bounded by the item limit, `CHAINED_CEILING` and `TREE_LIMIT`.

## Out of Scope
Segments (v1.2), connectors, Call workflow, retries and replay, manual runs, tags and consent, the template registry, any schema change.

## Decisions
Defaults stand unless you change them.
1. Shadowing, nearest enclosing loop that provides the id; no "Act on" setting.
2. Provides derived from data declarations: an item type provides itself when standalone, plus standalone relations (order → order, customer; customer → customer; the rest nothing).
3. Nested loops stay allowed; `loops` list in `Validator::context()`.
4. `trigger.<id>.*` reads the trigger inside a body; not listed in the picker.
5. Extension API: `order()`, `user()`, `customer_email()` follow the loop, noted in 1.0 → 1.1.0 docs; `item()` doesn't.
6. Dispatcher: `CEILING` (1,000 / 60 s) counts depth-0 runs and pauses as today. Chained runs have `CHAINED_CEILING` = 5,000 per workflow per 60 s (the largest item limit) and `TREE_LIMIT` = 10,000 per root as backstop; over either the start is refused and logged, never deactivated. Counts memoised per request; a refused start adds one note per workflow to the root run ("N runs of “…” were not started: chained run limit"). Health info line: not built unless you ask.
7. Run detail: loop item ref stored with each body row's output under a reserved key; labels and links built when read.
8. No schema change; `db_version` stays 10. Privacy: emails already indexed; ref-only export gap goes to plan 9.
9. Test coverage on posts and HPOS (sync off) in `check-loop`; the four-store matrix stays in `check-query`.

## Deviations
- **CP3, StepPicker:** a step that needs data the loop doesn't give reads `missingDataText` (the same sentence as the Validator's), not a separate "Requires …" message. One text, one test.
- **CP5, `recent_counts()`:** it takes no subject and returns `direct` (depth 0), `chained` (depth > 0) and `subjects` (subject => its chained runs), not `direct` / `chained` / `chained_all`. `LOOP_LIMIT` is per subject, and reading one count per subject made 1,200 starts cost 1,200 queries; the grouped read keeps it at two count queries per workflow plus one per root. `CEILING` applies to depth-0 starts only; `LOOP_LIMIT` still applies to every start.
- **CP5, existing tests:** `FakeRunRepository::$recent` now takes `direct`, `chained`, `subjects` (was `all`, `chained`); three `DispatcherWorkerTest` cases changed keys and one was renamed (`…across_all_depths…` → `…on_direct_runs…`), and the `recent_counts` store test was rewritten. The behaviour they pinned is the one this plan changes.
- **CP5, note on a finished root run:** written to the root run's `error` column with `save_run( id, [ 'error' => … ] )`; `status` and `finished_at` stay. It adds to an error the run already has, one line per workflow. No stop needed.
- **CP6, where the item ref lives:** in the row's `input` under `RunStepStore::ITEM_KEY`, not in `output`. `input` is written once when the row starts; every `finish_step` rewrites `output` (an interrupted or failed row gets `[]`), so an output key would be lost on exactly the rows run detail most needs it for. The presenter strips the key from the input it returns.
- **CP7, `check-upgrade` `query-finish`:** its notes ("Q n") were read from the trigger's order; they are now read from each item's order, because a loop over orders acts on its items. The assertions (a note for every item, each once; the count after the loop on the trigger's order) are otherwise the same.
- **CP4, ExtensionEmailAction:** no test of its own. Its `customer` recipient renders `{{ customer.email }}` through the same template path the Send email loop tests cover.

## Meta
- Target branch: feature/v11-loop-actions
- Base branch: develop
