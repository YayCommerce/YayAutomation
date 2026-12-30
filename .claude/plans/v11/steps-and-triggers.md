# Plan: v11 10c steps-and-triggers

## Goal

Free edition gets three stock triggers, a `note` data item on Order note added, a payment link field and block, Find coupon, Stop waiting runs, "+" between two linked steps in the editor, and a check-catalog that owns its runs. No schema change (DB stays 21), no templates (10d).

## Research (develop 928f8e44, Dec 29)

`origin/develop` is 928f8e44 (#119). Each piece, what the code does today:

**1. Stock**
- No stock trigger exists. `grep stock includes/` finds only `ProductData`, the product grid, `PostEntity` (query columns) and `RestoreCart`.
- `ProductData` (`includes/Workflow/DataItems/ProductData.php:30`) returns `standalone()` false. Its docblock (line 9) says "read from a Get products list; no trigger supplies it." Fields: name, sku, price, status, stock_status, stock_quantity, created_date. No admin URL.
- `standalone()` decides `DataRegistry::items()` (`Core/Data/DataRegistry.php:32`). Today `product` is an entity only (`meta.entities`), reached as `loop.item.*` or through `order_item.product` / `cart_item.product`.
- Trigger categories: `Catalog::categories()` (`Core/Definition/Catalog.php:97`) has email, order, coupon, flow, cart, customer, review, schedule. No `product`. Extensions get `Declaration::TRIGGER_CATEGORIES` (`Extension/Register/Declaration.php:32`), a separate list.
- Run subjects: `RunPresenter::subject()` (`Core/Runtime/RunPresenter.php:73`) knows email, cart, user, review, interval, manual, hook, run, call and order. A `product:N` subject would print raw.
- The privacy index ignores products: `RunStore::ref_keys()` (`Core/Storage/RunStore.php:984`) keeps only `order|cart|review|user`.
- The ceiling: `Dispatcher::start_run()` (`Core/Runtime/Dispatcher.php:207`) turns the workflow off at `CEILING` (1,000) direct starts in `RATE_WINDOW` (60 s). This applies to every trigger. `counts_of()` reads `recent_counts()` once per flush and per 60 s.
- Test runs: `Trigger::test_pick()` returns null by default (`Core/Steps/Trigger.php:202`), which means no test run. Only `order` and `customer` can be picked.

**What changes once a trigger supplies `product`** (`standalone()` true):
- Pickers ("Insert variable") and condition fields get a **Product** group wherever `product` is available: under a stock trigger, and inside a For each whose items give a product.
- `DataRegistry::loop_provides()` (`DataRegistry.php:63`) then gives `product` to a For each over Get products (the item itself). It also gives it to a For each over `order.items` or `cart.line_items`, through their `product` relation. So inside those bodies `{{ product.name }}` becomes valid and means each item's product. Today only `loop.item.product.name` works there. TS `loopProvides()` (`steps/core/data.ts:150`) reads the same `provides` from the catalog.
- `Lists::sources( 'product' )` (`Core/Query/Lists.php:35`) then names "Get products" in the missing-data text ("Product data isn't available at this step. Add it with Get products.").
- Get products itself, `ListSources::paths()` and For each sources stay the same. `product` has no `for_each` field.
- Side effects nobody asked for:
  - `CalledBy::reserved()` (`Triggers/CalledBy.php:146`) and TS `reserved()` (`steps/triggers/called-by/schema.ts:31`) treat every `items()` id as reserved. So the input keys `product` (and `note`, piece 2) become reserved. `key_for()` gives a new input named "Product" the key `product_1`. Called by workflow hasn't shipped (v1.1), and dev data is reset.
  - `Declaration::item_ids()` (`Declaration.php:822`) reads `DataRegistry::items()`. So extensions may now add `data_fields( 'product', … )`: an Extension API 1.1.0 addition. `FIRED_ITEMS` (`Declaration.php:37`) stays customer, order, cart, review, so an extension trigger still can't supply `product`.
  - `tests/fixtures/extension-api-core.json` `data` gains `product` and `note`, and `categories` gains `product`.

**2. Order note and payment link**
- `OrderNoteAdded::context()` (`Triggers/OrderNoteAdded.php:79`) reads the note's text and type for `matches()` only. `refs()` is `OrderTrigger::refs()` (`Triggers/OrderTrigger.php:48`): order and customer. There is no `note` item.
- No test run: `OrderNoteAdded` has no `test_pick()`, so `start_test()` refuses it with "This trigger can’t start a test run." (`Dispatcher.php:456`) and the catalog sends `testPick: null`. (Corrected in CP2: the first research said every test run showed the "doesn’t match" toast; none can start.)
- A deleted entity: `RefResolver::load()` throws `GoneEntity`, and `Executor::gone_message()` (`Executor.php:936`) prints "<entity label> no longer exists." and skips the step.
- `OrderData` (`DataItems/OrderData.php:166`) has `admin_url`, but no payment URL. The block to copy is `cart.restore_button` (`DataItems/CartData.php:93`, `EmailButton::render()`). Pro sorts order fields by `OrderProData::ORDER` (`Pro/Workflow/DataItems/OrderProData.php:16`).

**3. Find coupon**
- `GenerateCoupon` (`Actions/GenerateCoupon.php`) holds `outputs()` (code, amount, expires_at, box), `box()`, `amount_text()`, `expiry_text()` and `free_shipping_text()` as its own statics. Only its own `outputs()` refers to `box` (`[ self::class, 'box' ]`). No other class calls `GenerateCoupon::`.
- **The coupon-tag check (M1.10) has no coupon code.** It is the generic merge-tag check: `stepGone` / `stepNotAbove` (`Core/Definition/Messages.php:46`, `model/messages.ts:69`), on any step output read below its step. Find coupon counts as a coupon source simply by declaring the outputs.
- The places that name `generate_coupon`:
  - `runResults.ts:104`: the run-history line, "the code". Find coupon needs its own line.
  - `TemplatePreviewPage.tsx:131`: Generate coupon's free-shipping setup warning on Use template. It reads `discount_type` from a template's config. Find coupon has no such config, and no template uses it in 10c, so this stays as is.
  - `packages/types/src/workflow.ts:28`: the `StepId` union holds 1.0's ids plus `string & {}`. v1.1 ids (`get_orders`, `call_workflow`, `stop`…) aren't in it. Find coupon needs no entry.
- The coupon search box is `SearchSelect` (`steps/core/fields/SearchSelect.tsx`). It is a multi-value chip box for **rule values**. Design §4: "a prop on the data field, not a step `Field`." Its coupon values are **codes**, published coupons only (`SearchRoutes::find_coupons()`, `Engine/API/SearchRoutes.php:149`). There is no step `Field` that searches.
- `wc_get_coupon_id_by_code()` finds published coupons only, so a draft reads as missing. Check this in CP3.

**4. Stop waiting runs**
- `Cancellation` (`Core/Runtime/Cancellation.php`) ends waiting runs per workflow (`waiting()`), per due run and per cart. Its private `cancel()` runs `RunStore::cancel_waiting()` (one conditional UPDATE, `status = waiting`) and `RunStepStore::cancel_waiting()`. It releases only claims of due runs that never started (`unstarted_due_claims`). Order claims and milestone claims are never released there.
- **`PersonSubjects` is not bounded.** `subjects()` (`Core/Runtime/PersonSubjects.php:51`) calls `wc_get_orders( limit -1 )`, `get_users()` and `get_comments()` with no number. Privacy erase finds waiting runs by subject (`RunStore::about_ids()` with `$waiting_subjects`, `RunStore.php:656`). It finds other runs through the `run_emails` index, and then leaves runs about several people to `covering_others()`.
- The `runs` indexes: `subject (subject, status)`, `status`, `workflow_id (workflow_id, started_at)` (`Core/Storage/Schema.php:222`).
- The workflow list: `useWorkflowsQuery()` (`api/workflow.query.ts:49`) runs on React Query defaults (`App.tsx:7`, staleTime 0). Call workflow's form mounts it, so the list is fetched again each time the panel opens. **The Backlog line "its workflow list loads with the editor, so a workflow made since shows only after a reload" describes the dropped 1.0 design, not today's code.**
- How a test run marks a step: `RunStepStore::TEST_MARK` (`test-run`). `runResults.ts:229` prints "Not done — test run".

**5. Insert a step**
- `AddNodeButton` (`pages/editor/WorkflowNodeCard.tsx:117`) shows "+" only under a handle with no child (`hasChild`). `addNode()` (`model/graph.ts:61`) only appends. Edges are drawn by `CurvedEdge` (`shared/canvas/CurvedEdge.tsx`), which both the editor and `ReadOnlyCanvas` use (overview, template preview). `toFlowEdges( graph, { editing } )` (`shared/canvas/flow.ts:156`) already knows which canvas is the editor. A path label (Yes / No, a case) sits at the edge's middle.
- `setNodeStep()` (`graph.ts:315`) drops the links down when the new step ends the run (Stop). Otherwise it keeps them as they are. So an action with a step below it that is swapped to For each keeps an edge with no handle, which For each doesn't have.
- `StepPicker` (`pages/editor/StepPicker.tsx:41`) dims a step only for missing data (`available`). Stop is never dimmed.
- `placeChildren()` (`graph.ts:282`) puts the steps under each path of a step whose width changed.

**6. check-catalog**
- `check-catalog.sh` runs `check-catalog.php` twice: on HPOS, then with `--require=check-catalog-posts.php`. That file switches only its own process to the posts store (`pre_option_woocommerce_custom_orders_table_enabled` → `no`, no sync). `check-winback.sh` requires the same file.
- The refunded checks (`check-catalog-triggers.php:236–257`) call `$refund()`, which flushes the Dispatcher. The flush queues each run with `as_enqueue_async_action` (`ActionSchedulerQueue::enqueue()`). The jobs stay queued until `$work()` unschedules them, so the site's own Action Scheduler runner (another process, HPOS) can take a run first. Unlike `$refund()`, `$started()` (line 82) unschedules right after its flush. That narrows the window but doesn't close it.
- Action Scheduler 3.9 (WooCommerce 11) has `pre_as_enqueue_async_action` and `pre_as_schedule_single_action`. When either returns non-null, AS returns that value and queues nothing (`woocommerce/packages/action-scheduler/functions.php:40, 91`).

## Approach

### 1. Stock triggers (`product_low_stock`, `product_out_of_stock`, `product_back_in_stock`)

**Data**
- `ProductData::standalone()` is removed (default true), and the docblock says a stock trigger supplies it.
- New field `admin_url`: "Product admin URL", string, `conditional` false. A variation gives its parent's edit screen (`admin_url( 'post.php?post=<parent>&action=edit' )`); `post.php` checks access, as `order.admin_url` does. It has no `query`, so Get products can't filter by it.

**Triggers**
- An abstract `Triggers/StockTrigger` (like `OrderTrigger`) with three subclasses in `WoocommerceModule::triggers()`:
  - Category `product`. `Catalog::categories()` gains "Products". `Declaration::TRIGGER_CATEGORIES` is unchanged.
  - Icons: `package`, `bell`, `package-check`.
  - `provides()` = `[ product ]`. No `customer`, no `order`.
  - `subject()` = `product:<id>`, a variation by its own id.
  - `refs()` = `product` → `Ref( 'product', id )`. `context()` returns null once the product is gone.
  - No settings (`fields()` = `[]`).
  - Summaries: "When a product’s stock runs low", "When a product sells out", "When a product is back in stock".
- **Listening.** One static recorder, `Core/Data/StockChanges`, is used by all three triggers. It hooks once per request, however many of them are active, and records only what a save changes (Jack's rules, checked on 22 cases on both stores):
  - `woocommerce_before_product_object_save` ( $product ):
    1. Always drop this product's recorded status first.
    2. **A product with no stored `_stock_status` meta is new: record nothing.** Add New Product in the admin makes the post first and then saves the product by id, so "id 0" holds only for code and REST. The same goes for the CSV importer's new products.
    3. Otherwise, only if `get_changes()` has `stock_status`, record `get_data()`'s status.
    4. Only if `get_changes()` has `stock_quantity`, record `get_data()`'s quantity and mark it as from a save.
  - `woocommerce_product_before_set_stock` / `woocommerce_variation_before_set_stock`: record the quantity, unless one marked as from a save is waiting. On an edit this hook already holds the new value.
  - `woocommerce_product_set_stock` / `woocommerce_variation_set_stock` consume the recorded quantity and its mark. `woocommerce_product_set_stock_status` / `woocommerce_variation_set_stock_status` consume the recorded status. With no recorded value there is no event.
  - The event: `{ product_id, from_qty, to_qty }` or `{ product_id, from_status, to_status }`. A save that only renames records nothing, so a long process (an import, Action Scheduler) never compares a later change with a stale value.
  - `woocommerce_low_stock` and `woocommerce_no_stock` are not used. Measured: the first fires on every order while stock stays low, and never on an edit.
- **Published only.** An event starts nothing unless the product, or a variation's parent, is `publish` or `private`. A draft, pending or scheduled product never starts a stock workflow.
- **Crossings** (`matches()` reads only the event; the product is reloaded only to build refs):
  - Low: the product manages stock (`get_manage_stock()` true, not `parent`). The amount is `wc_get_low_stock_amount( $product )`, which falls back from variation to parent to the store setting; the out-of-stock amount is the `woocommerce_notify_no_stock_amount` option. It starts when `from_qty > low` and `to_qty <= low` and `to_qty > out amount`. Orders and edits alike.
  - Out: `to_status === 'outofstock'` and `from_status !== 'outofstock'`.
  - Back: `from_status === 'outofstock'` and `to_status === 'instock'`. Out of stock → on backorder is not back.
  - Skipped: a variable parent with `get_manage_stock()` false. Its status follows its variations ("the last variation out sets the parent outofstock").
- **No test run.** `test_pick()` stays null, so the editor shows no Test run button (`RunButtons.tsx:49`), and the endpoint refuses with "This trigger can’t start a test run." (Jack, decision 13.)
- **Run history.** `RunPresenter::subject()` gains `product`: the product's name (a variation's full name), linked to `admin_url`. Once the product is deleted: "Product #N", no link.
- **The ceiling for stock** (one new method on `Trigger`):
  - `Trigger::pauses_at_ceiling(): bool` returns true. `StockTrigger` returns false.
  - In `start_run()`, when `$counts['direct'] >= CEILING` and the trigger doesn't pause: the start is refused with "Too many stock changes at once: this start was refused." The workflow is not deactivated and nothing goes in `$this->paused`.
  - The refusals are counted per workflow in the flush. `flush()` logs one line per workflow: "Workflow N: K stock starts refused over 1000 runs within 60 seconds. The workflow stays on."
  - Every other trigger, extension triggers included, keeps today's pause.
- **Limits, named in docs and the help text:**
  - Two orders at once on one product: each request saw its own "before", so Low can start twice, or Out twice. The before values come from objects loaded before the other request wrote.
  - A stock change that bypasses WooCommerce's product objects (direct SQL, some sync plugins) isn't seen.
  - Several changes to one product in one request start once per crossing. For example, two lines of the same product on one order: 4 → 3 → 2 with a low amount of 3 starts once.
  - With backorders allowed, 0 is "on backorder". Neither Out nor Low starts. Low would need `to_qty > out amount`.
  - Raising the low amount above today's stock starts nothing: no stock moved.
  - Turning on stock management at a low quantity starts nothing: there was no quantity before (`get_data()` holds null, which is never above the low amount).
  - Publishing a draft that is already low or out of stock starts nothing: no stock moved.
  - Imports and bulk edits beyond 1,000 starts in 60 s refuse the rest and log them. Those products start nothing.
- **TS**: three folders `steps/triggers/product-{low-stock,out-of-stock,back-in-stock}/index.ts` (`defineStep({ id, kind: 'trigger' })`), three registry lines. `parity.test.ts` checks them.

### 2. Order note item and payment link

- **`note` item**:
  - A new `DataItems/NoteData` (id `note`, label "Order note", icon `sticky-note`, Free) with `text` ("Note text", string, plain text with tags stripped, as `OrderNoteAdded::plain()`) and `type` ("Note type", enum `private` / `customer`, the same labels as the trigger's options).
  - `sample()`: "Sample note", `private`.
  - `RefResolver` loads `note:<comment id>` when the comment is an `order_note`, else null. A gone note → `GoneEntity` → the step is skipped, "Order note no longer exists." (the Executor's own text).
  - The text is read when used and never stored in the run. `context()` keeps reading it for `matches()` as today.
  - `OrderNoteAdded`:
    - `provides()` adds `note`.
    - `refs()` adds `note` → `Ref( 'note', note_id )` when `note_id > 0`. A missing id never makes `refs()` null.
    - No test run, as today (Jack, CP2).
    - Settings, `matches()` and `fires_for_own_runs()` don't change.
  - `RunStore::ref_keys()` is unchanged: a note isn't a person, and the order ref already indexes the run.
- **Payment link** (`OrderData`, Free; `OrderProData::ORDER` gets both keys after `admin_url`):
  - `payment_url`: "Payment link", string, `conditional` false. `$order->needs_payment() ? $order->get_checkout_payment_url() : ''`.
  - `payment_button`: "Pay for order button", string, `block` true, `conditional` false. `EmailButton::render( __( 'Pay for your order' ), url, $html )`, or `''` when the URL is empty.
  - Both are read live: after a Wait, a cancelled or paid order gives nothing.
  - `sample()`: `#` and the block, as the cart's.
  - The URL holds the order key, as WooCommerce's own payment emails do. It is never stored by the item; a step that renders it into an input row stores it as any merge tag does today.

### 3. Find coupon (`find_coupon`, Free, category `coupon`, icon `ticket-percent`)

- **Shared code.** A new `Core/Coupon/CouponOutputs` (final, static) takes `outputs()`, `box()`, `amount_text()`, `expiry_text()` and `free_shipping_text()` out of `GenerateCoupon`, which calls it. The texts don't change. A test compares Generate coupon's outputs and box before and after (`GenerateCouponTest` as it stands), and `CoreTemplatesTest` stays green.
- **Settings.**
  - PHP: `Field::text( 'coupon', __( 'Coupon' ) )->required( __( '{{ step }} needs a coupon.' ) )`. It holds the coupon code, as rule values and the search box do.
  - TS draws it through `StepForm`'s `own`: a single-value `SearchSelect`. A new `single` prop replaces the value instead of adding a chip, and a picked code closes the list. The label of a code no longer found reads "<code> (not found)". This is the one place a step setting uses the rule-value search (decision 5).
- **Run** (`has_effects()` false: a test run runs it for real, as Get data):
  - Find the published coupon by code (`wc_get_coupon_id_by_code`). When none is found, one more read by title in any status (`get_posts( post_type shop_coupon, title, post_status any + trash, fields ids, numberposts 1 )`) tells the two cases apart:
    - "The coupon “X” is no longer published." (draft, pending, private, future, trash).
    - "The coupon “X” no longer exists."
  - Expired: `get_date_expires()` before now → "The coupon “X” expired on <date>."
  - Used up: `usage_limit > 0 && usage_count >= usage_limit` → "The coupon “X” has been used up."
  - All four are `StepResult::failed( $reason )`, never retried. The run stops unless the step's policy is continue.
  - It never saves a coupon.
- **Outputs.** `code` is the coupon's code through `wc_strtoupper()` (a code may hold non-ASCII letters; WooCommerce stores codes lower-cased with `wc_strtolower()`). `amount`: `percent` → "10%"; `free_shipping` with amount 0 → "Free shipping"; any other type → money. `expires_at`: the coupon's last whole day, `Y-m-d` in the store's time zone (an expiry set in WooCommerce ends at 00:00 of its date, so that is the day before), or `''`. `box` is the same block.
  - Limits: `fixed_product` reads "$5.00 off". A coupon with both an amount and free shipping shows the amount only. "Limit per user" and email restrictions aren't checked: WooCommerce checks them at checkout.
- `sample_outputs()`: the sample code with the config's code when set, as Generate coupon's sample.
- `runResults.ts` gains `find_coupon: (step) => text(step.output.code)`. `TemplatePreviewPage.tsx` and `packages/types` stay as they are (Research 3).
- The coupon-tag check: a `steps.<find>.code` tag below Find coupon passes, and above it gives `stepNotAbove` with "Find coupon". Tested in `ValidatorTest` and `validation.test.ts`. No code change.

### 4. Stop waiting runs (`stop_waiting_runs`, Free, category `flow`, icon `hourglass`)

- **Settings.**
  - PHP: `Field::multiselect( 'workflows', __( 'Workflows' ), [] )`, with the step's own `sanitize()` (positive int ids, unique, at most 50) and `validate()` ("Stop waiting runs needs at least one workflow."). The empty option list keeps workflow names out of `yayMatikMeta`.
  - TS: an `own` widget, a checkbox list from `useWorkflowsQuery()`, fetched again on each opening (React Query defaults). An id that isn't in the list shows as "Workflow #N (deleted)" with a remove button. The run ignores it.
- `requires()` = `[ customer ]`.
- **Who is "the person".** From the run's customer:
  - The email: `customer.email`, normalized.
  - The account: the customer's `user:<id>`, when it is an account, or the order's `get_customer_id()`.
  - No email but an account → it goes on with the account only. Skipped only when there is neither: "The customer has no email address or account."
- **The subjects** come from `PersonSubjects::for_stop( $email, $user_id )`. Privacy erase keeps its strict `for_email()` query unchanged.
  - **Orders**: `wc_get_orders( [ 'customer' => [ $email, $user_id ], 'return' => 'ids', 'limit' => 500, 'orderby' => 'date', 'order' => 'DESC', 'type' => 'shop_order' ] )` when there is an account; `customer => $email` alone without one, `customer => $user_id` alone without an email. Both stores support the array form. `customer => email` alone misses an order the account placed with another billing email (reproduced).
  - **The rest**: the account's `user:<id>`, carts by email, reviews by email and by the account (`get_comments` with `number` 100), modules' `privacy_subjects()`, and the guest claim key `TriggerClaimStore::email_key( $email )`, a guest milestone run's subject.
  - `for_stop()` is a separate method, not a parameter on `subjects()`, as the order query differs.
- **The query**: one SELECT, placeholders inline, on the `subject (subject, status)` index:

  ```php
  $wpdb->prepare(
      'SELECT id FROM %i WHERE status = %s AND subject IN (' . implode( ',', array_fill( 0, count( $subjects ), '%s' ) ) . ') AND workflow_id IN (' . implode( ',', array_fill( 0, count( $workflows ), '%d' ) ) . ') AND id <> %d ORDER BY id LIMIT %d',
      array_merge( [ self::table(), self::STATUS_WAITING ], $subjects, $workflows, [ $run_id, self::STOP_MAX ] )
  )
  ```

  It is `RunStore::waiting_for_person( $subjects, $workflows, $run_id )`, with `STOP_MAX` = 500.
- **Runs about several people are left alone.** Only runs whose subject is one of the person's are found. Runs about no one person are never matched: interval, manual, called, webhook and scheduled runs, including a For each over customers (subject `interval:` / `manual:`). That is the "about several people" rule without `covering_others()`. Called and webhook runs aren't stopped (Jack, decision 11).
- **Ending them.** A new `Cancellation::stopped_by( int[] $ids, string $reason )` goes through the private `cancel()`: one conditional UPDATE, `status = waiting`. A queued or running run, or one its job took meanwhile, is left alone. The run itself is excluded by id and is running anyway.
  - The reason: `Cancellation::stopped_by_step( $workflow_name, $run_id )`, "Stopped by “<workflow>” (run #N)." It holds no personal data.
  - Milestone and order claims stay (`cancel()` releases only unstarted due claims, as today).
  - The step is not under the workflow lock: like `carts()`, it ends runs, not a workflow.
- **Outputs.** `count` ("Runs stopped", number). `detail()` lists the run ids for run history.
- **Test run.** `has_effects()` true. `test()` runs the same lookup and returns `ok( [ 'count' => n ] )`, cancelling nothing. `runResults.ts`: "Would stop %d waiting runs" on a row with the test mark, else "Stopped %d waiting runs" (`_n`).
- **Limits.**
  - A person with more than 500 orders (by email and account together): runs about older orders are not found.
  - More than 500 matching runs: the first 500 end, and the count says 500.
  - A run that wakes between the SELECT and the UPDATE isn't ended (the UPDATE is conditional).
  - A guest's orders under another email than the run's customer's aren't found. An account's orders are found by its id, whatever billing email they carry.
- **Measured in CP4** (`$wpdb->num_queries`, HPOS and posts, options cache warmed by one stop first): a person with 200 orders takes as many queries as a person with 1. The count isn't fixed: most queries are the cancel itself (the UPDATE and its step rows) and the customer, which don't grow with orders. Jack measured 12 on posts and 14 on HPOS; the first "at most 8" was wrong. On the Local site (Dec 29): 12 with 1 order and 12 with 200, on both stores. On wp-env and wp-env-min (Dec 29): 13 and 13, on both stores.

### 5. Insert a step between two linked steps

- **Model.** `insertNode( graph, edgeId, kind, id, block? )` in `model/graph.ts` is one pure edit, so autosave sees one change. For the edge source → target with handle h:
  - The new node sits where the target was. Its `parentId` is the target's, so in a For each body it belongs to the body, and on `done` it stays outside.
  - The edge source → new keeps h; new → target gets the new step's first path.
  - Every step under the target (`descendantsOf`, with their `containedIn` bodies) moves down by `ROW_GAP`.
  - An inserted Condition, Switch or A/B split (kind `condition`, block chosen in the menu) links the target to its first handle: Condition `then`, Switch the first case, A/B split the first variant. `placeChildren()` then centres the moved steps under that path.
- **Swaps in `setNodeStep()`.** An inserted action opens the picker as "+" does today, so For each after an insert is a swap. Every direction, today and after:

  | Swap | Today (`graph.ts:315`) | After |
  |---|---|---|
  | Plain step (with a step below) → For each | Its edge out keeps no handle. For each has `body` / `done`, so `structureErrors()` reports "Invalid connection" | The edge moves to `done`; `placeChildren()` puts the steps below under it. The body is empty |
  | For each → plain step | Data swapped only. The `body` and `done` edges keep handles a plain step lacks ("Invalid connection"), and the body steps keep `parentId` = a step that is no longer a container ("invalid container") | The `done` edge becomes the step's one edge out (no handle). The `body` edge goes. Body steps (`containedIn`) get the swapped step's own `parentId` (or none) and stay on the canvas unlinked, as `removeNode()` leaves steps |
  | For each → Stop | Every edge out is dropped (`ends`), and the body steps keep `parentId` = Stop ("invalid container") | Edges out dropped, as today. Body steps get the swapped step's `parentId` and stay unlinked. The picker dims Stop here, as the For each has a step below it |
  | Plain step → Stop | Edges out dropped | Dimmed in the picker when a step follows; `setNodeStep()` still drops them as a safety net |
  | Plain → plain, For each → For each | Fine | Unchanged |

  - Conditions are never swapped: their kind is fixed when added.
  - Rule: no swap may leave an edge without a handle on a step with handles, two edges from one path, or a `parentId` pointing at a step that isn't a container.
  - Tests in `forEachGraph.test.ts` and `graph.test.ts`: each row, then `structureErrors()` is empty, ignoring only the steps left unlinked ("not linked to the trigger" is not a structure error).
- **Stop.** `StepPicker` dims Stop where steps follow: `available` stays as it is, plus a new `hasNext` prop (the node has an outgoing edge), reason "Stop ends the run. Remove the steps below it first." This covers both an inserted step and a swap; `setNodeStep()` keeps dropping links for Stop as a safety net.
- **Canvas.**
  - A new edge type `insertable` (`shared/canvas/CurvedEdge.tsx` exports it). Only `toFlowEdges( …, { editing: true } )` uses it, so `ReadOnlyCanvas` (overview, template preview) keeps `curved`.
  - It draws the same line plus an `EdgeLabelRenderer` "+" on the straight lead into the target, below any path label. The "+" opens the same menu as `AddNodeButton` (conditions from `conditionSteps`, then "Action").
  - The control: `Button` with aria-label "Insert a step between %1$s and %2$s" (the two cards' labels, or "Choose a trigger" / "Choose an action" while empty) and tooltip "Insert step". It shows on edge hover and on focus, in tab order. Escape closes the menu.
  - No "+" on an edge out of a condition this site can't read (`canAddUnder` false).
- `WorkflowNodeCard` keeps "+" under an empty handle as today.

### 6. check-catalog owns its runs

- First, reproduce. Run `./run.sh check-catalog --wp-env` 5 times with the site's runner active, and log which process ran each refunded run (a temporary `add_action( 'action_scheduler_begin_execute' )` in a scratch file, not committed). If another process ran them, the cause is confirmed. If not, stop and report.
- **Fix.** `check-catalog.php` adds, for its own process only, `pre_as_enqueue_async_action` and `pre_as_schedule_single_action` for hook `yaymatik_run` in group `yaymatik`. Each returns the int `1`: AS stores nothing, `ActionSchedulerQueue::enqueue()` returns true, and the Dispatcher logs nothing. Every run of the check is then run only by `$work()` / `Worker::run()` in this process.
  - It goes in `check-catalog.php` (both passes), not `check-catalog-posts.php`. `check-winback` requires that file and lists the sweep's batch jobs from Action Scheduler.
  - The recover hook and the sweeps' hooks aren't filtered. No site option changes.
  - Unscheduling lines kept in check-catalog become no-ops. They are left as they are (a separate cleanup).
- Done when 5 runs in a row of `check-catalog --wp-env` pass with the site's runner on, and `check-winback --wp-env` still passes.

### Public surface (Extension API 1.1.0, §12 and §16)

| Key | Kind | Tier |
|---|---|---|
| `product_low_stock`, `product_out_of_stock`, `product_back_in_stock` | trigger, category `product`, config `[]` | lite |
| `find_coupon` | action, category `coupon`, config `coupon`, outputs `code`, `amount`, `expires_at`, `box` | lite |
| `stop_waiting_runs` | action, category `flow`, config `workflows`, outputs `count` | lite |
| `product.*` (name, sku, price, status, stock_status, stock_quantity, created_date, admin_url) | data, now a data item | lite |
| `note.text`, `note.type` | data | lite |
| `order.payment_url`, `order.payment_button` | data | lite |
| category `product` "Products" | catalog | — |

- Extensions may now call `data_fields( 'product', … )`. Extension triggers can't supply `product` or `note`.
- Each CP updates its fixtures (10b deviation): `tests/fixtures/extension-api-core.json`, `tests/fixtures/variables.json` (key lists per trigger), `apps/admin-page/src/test/fixtures/meta.json` and `meta-lite.json` (`./run.sh meta-fixture --wp-env`, keeping only this plan's changes), `docs/extension-api-core.md` (`./run.sh extension-core`).

### Lite and Pro

- All six are Free. They are in `WoocommerceModule` (stock triggers, Find coupon), `YayMatikModule` (Stop waiting runs) and core data. They show in Lite, in licensed Pro and in unlicensed Pro, which loads the free modules. Nothing goes in `ProCatalog`.
- Pro's only change: `OrderProData::ORDER` lists `payment_url` and `payment_button` after `admin_url`. Without it, Pro would put them last.
- `pnpm test:lite` / `test:php:lite`: meta-lite gets the same keys. No Lite-only check, as no Pro step is involved.

### Upgrade from 1.0

- No schema change. DB stays 21, so 22 stays free.
- Saved 1.0 Order note added workflows match as before (same settings, same `matches()`). Runs started after the upgrade get a `note` ref. Waiting or queued 1.0 runs are pinned to graphs that never read `note`.
- Generate coupon: the outputs and the box keep their texts; the golden template files don't change.
- The ceiling: 1.0 triggers keep pausing at 1,000.
- No stored graph changes on read. Inserting a step writes ordinary nodes and edges.
- 1.0 had no `product` item. A 1.0 graph can't hold a `product.*` tag (the Validator refused unknown tags).
- `check-upgrade`, new phases `steps-seed` (on 1.0) and `steps-verify` (after):
  - A 1.0 Order note added → Wait 1 day → Add order note workflow with one waiting run. After the upgrade it completes, and a new note starts a run whose refs hold `note`.
  - A 1.0 Generate coupon workflow's run output after the upgrade has the same keys and box.
  - Lite → Lite, Pro → Pro and Lite → Pro, from `/Users/imac/yaymatik-submitted/`.

### Deliberate breaks (each must turn a test red)

| Break | Test |
|---|---|
| A new product's first `instock` counts as back in stock | `StockTriggersTest`: save of an id-0 product, then `set_stock_status instock` → no event; check-stock (wp-cli): create a product in stock → no run |
| The `_stock_status` rule removed | `StockTriggersTest`: a product with an id and no `_stock_status` meta, saved with `outofstock` → no event; check-stock: admin-style new product (post first, then loaded by id and saved) with quantity 0 and with Out of stock → no run; a CSV import of a new out-of-stock product → no run |
| Recording on every save | `StockTriggersTest`: a rename (no stock change) records nothing; check-stock: rename, then sold out by another wp-cli process, then restocked in the first one → one Out run and one Back run, none compared with the rename's values |
| The draft rule removed | `StockTriggersTest`: a `draft` product's crossing → no start; check-stock: a draft edited to 0 → no run; a variation of a draft parent sold out → no run |
| The account id left out of `for_stop()` | `PersonSubjectsTest`: `for_stop( email, 5 )` passes `customer => [ email, 5 ]`; check-stop: an account's order billed to another email waits in B → stopped |
| Low keyed on `woocommerce_low_stock` | check-stock: 4 → 2 → 1 by two orders with low 3 → one run; an edit 5 → 2 → one run |
| Low below the out-of-stock amount | `StockTriggersTest`: 4 → 0 with low 3, out 0 → Low none, Out one |
| A variable parent that doesn't manage stock starts Out | check-stock: the last variation sells out → one Out run, subject the variation |
| The ceiling still pauses stock workflows | `DispatcherWorkerTest`: 1,001 stock starts with distinct args (one product id each: the Dispatcher drops events with identical args in one flush) in one window → 1,000 runs, workflow still active, one log line naming 1 refused; an `order_created` workflow at 1,001 → paused as today |
| `standalone()` left false | `CoreStepsTest` (`product.*` in the fixture); `ValidatorTest`: `{{ product.name }}` under a stock trigger is valid |
| `note.text` stored in the run | `OrderNoteAddedTest`: the run scope holds `note:<id>` only, no text; check-catalog: a waiting run whose note is deleted → the later step skipped, "Order note no longer exists." |
| `refs()` null without a note | `OrderNoteAddedTest`: `refs( [ order_id ] )` gives order and customer |
| `payment_url` cached or snapshotted | `OrderDataTest`: a pending order gives a URL; the same order cancelled → `''` and the button `''` |
| Find coupon makes or changes a coupon | `FindCouponTest` with a spy `CouponWriter`: no `create()`; check-catalog: the coupon's `date_modified` is the same after the run |
| A draft coupon read as deleted | `FindCouponTest`: a draft → "no longer published"; a trashed → "no longer published"; none → "no longer exists" |
| Generate coupon's texts change in the move | `GenerateCouponTest` (unchanged) and `CoreTemplatesTest` |
| Stop waiting runs ends a queued or running run, or itself | `StopWaitingRunsTest` (FakeWpdb): the SQL has `status = %s` with `waiting` and `id <> %d`; check-stop (wp-cli): a queued run of the same person and the step's own run stay |
| It ends another person's run | check-stop: two people, both waiting in workflow B → only the run's person's ends; an interval run with a For each over customers including the person stays |
| A test run cancels | `TestRunTest`: a test run with the step → count 1, the waiting run still waiting |
| A claim released by the stop | check-stop: a milestone run stopped → its `trigger_claims` row stays; an Order status changed once-per-order run stopped → its `order:N` claim stays |
| Unbounded lookup | `PersonSubjectsTest`: `for_stop()` passes `limit` 500 to `wc_get_orders` and `number` to `get_comments`; `for_email()` still `-1` and strict (email only) |
| Insert breaks the link | `graph.test.ts`: insert on t → a → b: edges t → n, n → b; b and its descendants y + `ROW_GAP`; one `setFieldValue` call (`WorkflowEditor` test) |
| Insert in a body leaves the body | `forEachGraph.test.ts`: insert on fe(body) → b1 → new `parentId` fe; on fe(done) → after → no `parentId` |
| Inserted Condition / Switch / For each keep a handle-less edge | `graph.test.ts`: Condition → `then`, Switch → first case id, A/B split → first variant, For each picked later → `done`; `structureErrors()` is empty after each |
| A swap leaves a bad edge or parent | `forEachGraph.test.ts`: plain → For each, For each → plain, For each → Stop, plain → Stop (each row of the swap table); `structureErrors()` empty, the unlinked steps aside |
| Stop picked with steps below | `StepPicker.test.tsx`: Stop dimmed with the reason when `hasNext`; picked without |
| "+" on a read-only canvas | `ReadOnlyCanvas` test: no button named "Insert a step between …"; template preview test the same |
| Keyboard can't reach it | `WorkflowCanvas` test: Tab reaches "Insert a step between Order paid and Add order note", Enter opens the menu, Escape closes it |
| check-catalog's runs taken by the site runner | check-catalog: before its first flush, asserts `as_enqueue_async_action( 'yaymatik_run', [ 0 ], 'yaymatik' )` returns 1 and `as_get_scheduled_actions` lists none |

## Checkpoints

1. ✅ **CP1 Stock triggers** (d72bce2c) — Risk 3 — `ProductData` standalone and `admin_url`; `StockChanges`, `StockTrigger` and the three triggers; category `product`; `RunPresenter` product subjects; `Trigger::pauses_at_ceiling()` and the Dispatcher's refusal and log; TS folders and registry lines; fixtures (extension-api-core, variables, meta, meta-lite, extension-core doc).
   - Tests: `StockTriggersTest` (the crossing table, the recorder's four rules, the draft rule, each skip), `DispatcherWorkerTest` (the ceiling, both ways), `RunPresenterTest` (product, variation, deleted), `CalledByTest` (`product` reserved → `product_1`), `ValidatorTest`, `parity.test.ts`, `CoreStepsTest`.
   - New wp-cli `check-stock.php` / `.sh` (in check-all, both stores through `--require=check-catalog-posts.php`):
     - Orders and edits on a simple product; a variation managing its own stock; restock on cancel.
     - A new product by code (id 0), and admin-style (post first, then loaded by id and saved) with quantity 0 and with Out of stock: no run.
     - A CSV import (`WC_Product_CSV_Importer`) of a new out-of-stock product: no run.
     - Rename, then sold out by another wp-cli process, then restocked: one Out, one Back.
     - A draft edited to 0: no run.
     - Parent-managed stock with variations that inherit it: one run, about the parent.
     - Backorders on at 0, then off: no Out, then one Out.
     - Stock management turned off while out of stock: no run. Turned on at a low quantity: no run.
     - 1,001 Out crossings in one process, one product each (distinct args: the Dispatcher drops events with identical args in one flush). `CEILING` is a constant, so the check makes all 1,001, then reads the workflow's status (still active), the run count (1,000) and the log line.
   - `/code-review high`.
2. ✅ **CP2 Order note item and payment link** (b3b17890) — Risk 2 — `NoteData`, its `RefResolver` loader; `OrderNoteAdded` `provides` / `refs`; `OrderData` `payment_url` / `payment_button`; `OrderProData::ORDER`; fixtures.
   - Tests: `OrderNoteAddedTest`, `TriggerRefsTest`, `OrderDataTest`.
   - check-catalog: a note's text in an order note through `{{ note.text }}`; a note deleted during a Wait → skipped; a pending order's payment link, then cancelled → empty.
   - `/code-review high`.
3. ✅ **CP3 Find coupon** (1f94e7ad) — Risk 2 — `CouponOutputs` (move), `FindCoupon`, `SearchSelect` `single`, the step's TS folder with its `own` widget, `runResults.ts`; fixtures.
   - Tests: `FindCouponTest` (each failure, each amount type, expiry in the store time zone, `wc_strtoupper()` on a code with `ß` / `é`), `GenerateCouponTest`, `CoreTemplatesTest`, `ValidatorTest` and `validation.test.ts` (tag above / below), `SearchSelect.test.tsx` (single), the step's `index.test.tsx`, `runResults.test.ts`.
   - check-catalog: a published coupon's box in an order note; draft, trash, expired and used up each fail with their reason; `date_modified` unchanged.
   - `/code-review high`.
4. ✅ **CP4 Stop waiting runs** (0688a56c) — Risk 3 — `StopWaitingRuns`, `PersonSubjects::for_stop()`, `RunStore::waiting_for_person()`, `Cancellation::stopped_by()` / `stopped_by_step()`, the TS folder with its `own` list, `runResults.ts`; fixtures.
   - Tests: `StopWaitingRunsTest`, `PersonSubjectsTest`, `TestRunTest`, the step's `index.test.tsx` (fresh list on each opening, a deleted id shown and removable), `runResults.test.ts`.
   - New wp-cli `check-stop.php` / `.sh` (in check-all, both stores): guest and account, an account's order under another billing email, an account with no email, two people, own run, a queued run, an interval run over customers, claims kept, the reason text, the measurement with 200 orders logged under Deviations.
   - `/code-review high`.
5. ✅ **CP5 Insert a step** (d68df5c3) — Risk 2 — `insertNode()`, the `setNodeStep()` re-link, `StepPicker` `hasNext`, the `insertable` edge and its menu.
   - Tests: `graph.test.ts`, `forEachGraph.test.ts`, `StepPicker.test.tsx`, a `WorkflowCanvas` test (keyboard, one edit, read-only canvases have none).
   - `/wcheck` in Chrome is Jack's (browser steps E).
   - `/code-review high`.
6. ✅ **CP6 check-catalog owns its runs** (4893a6a1) — Risk 1 — the reproduction, the two filters in `check-catalog.php`, and the assert. 5 passes in a row; `check-winback --wp-env` still passes.
7. ✅ **CP7 Upgrade check, measurements, docs** (4fc68155) — Risk 2 — `check-upgrade` phases `steps-seed` / `steps-verify` (three runs); the CP4 measurement in Deviations; docs (below). Before the bundle: `git fetch`, and if `origin/develop` moved, merge it and run `check-all --wp-env` again (PHPUnit alone missed a removed method in 10b). Then `check-all --wp-env`, `pnpm e2e` (Docker recipe), `check-lite-zip`, `check-wporg` on the Lite zip (gate 8). README row 10c gets its ✅ only after Jack's browser test.

## Docs

- `docs/workflow-core-design.md`:
  - §4: product as a data item and what For each bodies now give.
  - The `note` item.
  - The order payment fields.
  - The stock trigger rows, with their limits.
  - The ceiling exception.
  - Find coupon and Stop waiting runs in the step list.
  - §5: the insert in the editor.
- `docs/workflow-core-decisions.md`:
  - Stock crossings (why not `woocommerce_low_stock`, why the before-hooks).
  - Refuse, don't pause, for stock.
  - Find coupon stores the code.
  - Stop waiting runs matches by subject, bounded.
  - Insert re-links to the first path / `done`.
- `docs/extension-api.md` §12 rows and §16 changelog; `docs/extension-api-core.md` regenerated.
- `docs/ROADMAP-dev.md` Backlog: the four 10c lines ✅. The Stop waiting runs line loses the stale "loads with the editor" text.

## Out of Scope

- Templates (10d), chain keys, consent guards, the product published trigger, the download check, `composer.json`, admin-shell.
- A product picker in the Test run dialog.
- A Low stock setting (a threshold per workflow) or a product filter on the stock triggers.
- Free-shipping setup warning for a found coupon.
- Stop waiting runs on called, webhook or scheduled runs (decision 11).
- Removing the check scripts' now-idle `as_unschedule_all_actions` lines.

## Decisions

1. Three stock triggers, no settings. The crossing rules are as in the brief. The recorder records only what a save changes, nothing for a product with no stored `_stock_status`, and starts only for a published or private product (Jack's review, Dec 29). `woocommerce_low_stock` and `woocommerce_no_stock` aren't used.
2. Stock starts over the ceiling are refused and logged once per workflow per flush. The workflow stays on. `Trigger::pauses_at_ceiling()` is the switch, and only `StockTrigger` turns it off.
3. `product.admin_url` points at the parent for a variation. Run history names the product.
4. `note` is a Ref to the comment. Order note added keeps no test run (Jack, CP2).
5. Find coupon stores the code and uses `SearchSelect` with a new `single` prop. That is the one step setting drawn with the rule-value search (D11's search pickers stay out of 1.1).
6. Find coupon failures are plain failures (no retry), with four reasons.
7. Stop waiting runs matches waiting runs by the person's subjects, in the chosen workflows, at most 500. `PersonSubjects::for_stop()` reads orders by email and account (`customer => [ email, id ]`), at most 500; no email but an account goes on with the account. Privacy erase keeps its strict query.
8. The stopped run's reason names the stopping workflow and run. No claim is released except unstarted due claims (as `cancel()` does).
9. Insert is one edit. An inserted condition links the steps below to its first path; For each, picked after, to `done`. Stop is dimmed in the picker wherever steps follow, swaps included.
10. check-catalog short-circuits only `yaymatik_run` jobs in its own process.
11. Called and webhook runs are not stopped by Stop waiting runs (Jack, Dec 29).
12. Find coupon stores the code (Jack, Dec 29).
13. No Test run for stock triggers in 1.1 (Jack, Dec 29).
14. `setNodeStep()` re-links every swap as in the swap table: never a handle-less edge on a step with handles, never two edges from one path, never a `parentId` to a step that isn't a container.
15. Delete relinks one path (Jack, Dec 29, after the CP1–CP5 review). `removeNode()`: a step with one link in and exactly one path in use links the step above, on its same handle, to that path's step; For each counts its done path only, its body steps stay unlinked. The linked step takes the deleted step's place (centred, same row) and everything under it moves by the same amount, so insert then delete gives back the same graph. Two or more paths in use: as before, and the delete dialog says the steps below will no longer be connected and must be rebuilt. One edit; several steps at once the same.

## Deviations

Docker's file sharing hung on Dec 29 (wp-env and wp-env-min: any read of a mounted file hangs). On Jack's word, CP1–CP5 are built with unit tests only, the fixtures edited by hand, and the wp-cli checks run on the Local site (https://wp.test, HPOS, no active workflow) where the plan allows. My first `docker restart` stopped `wp-env-yayautomation-…-wordpress-1`; it stays stopped until Jack restarts Docker.

**CP1**
- Research 1 was wrong about For each: `order_item` and `cart_item` have no entity relation to `product`, so only a For each over Get products gives `product` to its body (`loop_provides( 'product' )` = `[ product ]`). Inside order items, `loop.item.*` stays the only way to read them. No code change; docs say so.
- A variation starts only when it is enabled (its own status `publish`) in a published or private parent. A disabled variation (`private`) starts nothing (review finding; the plan named only the parent's status).
- The recorder also listens to `woocommerce_after_product_object_save` and drops what that save recorded, so a save whose write changed nothing (same quantity in the database) can't leave a stale "before" for a later order in the same process (review finding).
- The out-of-stock amount is read as `abs()`, as `WC_Product::validate_props()` does (review finding).
- Two identical crossings of one product in one request (in → out → in → out) start one Out run: the Dispatcher drops events with identical args per flush. Logged as a limit in the docs.
- Mechanical test changes: `LoopProvidesTest` (product gives itself), `ModuleRegistryTest` (three triggers, 27 WooCommerce steps, `product` in `items()`), `CalledByTest` (`product` refused as an input key), `loopAvailability.test.ts` (product's loop note), `StepPicker.test.tsx` (a Products section), `get-data/schema.test.ts` (product fields are data-item fields now; the list-only case uses coupon), `pro/steps.test.ts`, `lite/steps.test.ts`, `lite/teaser.test.tsx` (17 free triggers).
- Fixtures by hand from the code: `meta.json` and `meta-lite.json` (three steps, category, `product` moved from `entities` to `data` with `admin_url`, `provides`, `sources`), `extension-api-core.json` and `docs/extension-api-core.md` (written by `yaymatik_extension_core()` on the test bootstrap, the same call `CoreStepsTest` makes), `variables.json` (a Low stock case; `Product` → `product_1` in the reserved input keys).
- check-stock on the Local site: 31 PASS on HPOS, 31 on posts; the ceiling case skipped (wp-env only). No row left.

**CP2**
- Order note added offers no test run (no `test_pick()`), so the planned `test_args()` (the order's newest note) had no caller. Jack, CP2: dropped; Research 2, CP2, decision 4 and browser step 12 corrected. The CP1 text "the Test run button says …" was wrong too: with `testPick` null the editor shows no Test run button.
- `TestStartTest` (Called by's sample inputs): an input labelled "Note" now gets the key `note_1`, as `note` is a data item (planned side effect). `CallWorkflowTest`'s target input "Note" is renamed "Memo" for the same reason.
- Order note added's match context names the note's text `note_text` (was `note`), so the key no longer reads as the `note` data item (review finding).
- A variation is told by `is_type( 'variation' )`, not by a parent id, in `StockTrigger` and `ProductData::admin_url()`: a simple product with an old grouped parent is itself (review finding on CP1 code, `fix:` 5e7601bf). The test `WC_Product` stub's `is_type()` reads its `type`.
- Mechanical test changes: `CatalogTest` (`order.payment_button` is a block field), `variables.test.ts` (the same), `ModuleRegistryTest` (`note`), `variables.json` key lists (the two payment fields after `order.admin_url`; a new Order note added case).
- Fixtures by hand: `meta.json` / `meta-lite.json` (`note` item, the two order fields, Order note added's `provides`), `extension-api-core.json` and the doc (`note.*`, the two order keys).
- Open for Jack: Pro's Send HTTP request "All trigger data" now sends `order.payment_url` (it holds the order key) on every order-triggered request, as it already sends the cart's `restore_url`. Recommendation: keep it, as the restore link sets the precedent and the body is the store's own choice of endpoint; or keep both links out of "All trigger data" in one later change.

**CP3**
- Find coupon reads through a new `CouponWriter::lookup()`, so `FindCouponTest` uses the fake writer as the planned spy (no `create()`, no `exists()`). `WcCouponWriter::lookup()` holds the WordPress reads. Its unpublished read names the statuses (draft, pending, private, future, trash): a WP_Query `post_status` of `any` plus `trash` gives the trash only.
- `StepForm`'s `own` prop had no caller: `defineStep` now takes `own` and passes it on.
- `expires_at` is the coupon's last whole day (review finding: an expiry set in WooCommerce ends at 00:00 of its date, so the box said a day the coupon already fails). It now means what Generate coupon's means. Browser step 15 corrected. "expired on" names the expiry date itself.
- The coupon setting is saved through `wc_format_coupon_code()`, as WooCommerce saves a code (review finding: `sanitize_text_field()` turned `25%deal` into `25al`).
- The failure reasons show the code upper-cased, as the browser steps show them ("FINDME10").
- A code's `&`, which WooCommerce stores as `&amp;`, is decoded in the outputs, the reasons and the sample (finding of CP4's review; the `fix:` commit after CP4). The test stub of `wc_format_coupon_code()` now encodes `&` as WooCommerce does.
- "(not found)" is for the single box only; a rule value keeps the bare code.
- Review findings not changed:
  - Ceiling refusals counted before refs: a draft or disabled variation has a null `context()`, so it never reaches the ceiling.
  - "(not found)" for a draft coupon: plan wording; the run says "is no longer published".
  - The card shows the code lower-case, as the search list does.
- Mechanical test changes: `GenerateCouponTest` calls `CouponOutputs::box()`; `ModuleRegistryTest` (`find_coupon`, 28 WooCommerce steps); `CatalogTest` (effects false); `pro/steps.test.ts`, `lite/steps.test.ts`, `lite/teaser.test.tsx` (20 free actions); `FakeCouponWriter` (`lookup()`).
- Fixtures by hand: `meta.json` / `meta-lite.json` (`find_coupon` after `generate_coupon`), `extension-api-core.json` and the doc (one row).

**CP4**
- Jack's addition is in: `for_stop()` with an account and no email reads orders by the account alone, and reads no carts or reviews by email and no `email_key('')` subject (`PersonSubjectsTest`, `StopWaitingRunsTest`, check-stop "Cid").
- The reason's workflow name comes from a new `RunStore::workflow_name()` (one join), read only when runs were found. `WorkflowStore::find()` would read the whole graph for a name.
- No `detail()` list of run ids (review finding): nothing in the app reads it for this step, and it listed every run found, even one whose job took it before the UPDATE. The count is what the UPDATE ended.
- `PersonSubjects` shares one private `reviews()` between the strict lookup and `for_stop()`. `for_email()` sends the same queries as before (`PersonSubjectsTest`).
- TS: the step has its own `schema`, `normalize` and `defaults` (ids as numbers, as PHP stores them). The catalog's multiselect check would refuse every id, since the field lists no options.
- check-stop writes its run rows straight to the run tables on inactive workflows and calls the step with a real scope. No trigger starts and no job is queued, so it needs no site workflow off. It covers every planned case but the measurement.
- Review findings not changed:
  - A stopped due run that never started gets its claim released, so the sweep may start the item again: plan decision 8 ("as `cancel()` does").
  - `stopped_by()` has the same body as `due_gone()`: the plan names it; the names say why each caller cancels.
- Mechanical test changes: `ModuleRegistryTest` (`stop_waiting_runs`, 12 YayMatik steps), `CatalogTest` (effects true), `pro/steps.test.ts`, `lite/steps.test.ts`, `lite/teaser.test.tsx` (21 free actions).
- Fixtures by hand: `meta.json` / `meta-lite.json` (`stop_waiting_runs` after `call_workflow`), `extension-api-core.json` and the doc (one row).
- check-stop on the Local site: 17 PASS on HPOS and 17 on posts, run twice. No row left (users, orders in both stores, workflows, runs, claims, pending jobs counted before and after).

**CP5**
- The `insertable` edge is `pages/editor/InsertableEdge.tsx`, since it needs the form and the editor's context. `CurvedEdge.tsx` exports `CurvedEdge` and `curvePath()` for it. The editor adds `insertable` to the edge types it gets; the read-only canvases keep `edgeTypes` without it.
- The menu is `AddStepMenu`, which the card's "+" uses too.
- The "+" sits just above the straight lead into the lower card. While hidden it takes no pointer events, so a pan or a click there reaches the canvas (review finding). It stays in tab order.
- The new step's panel opens only when the insert happened, as the link may have gone while the menu was open (review finding).
- `setNodeStep()` fits the links to the new step, whatever the old one was:
  - A step that becomes a container gets its unnamed link on `done` and keeps any named link. A step whose plugin is off, saved with `body` and `done`, keeps both (review finding).
  - A step that becomes a plain step drops `body`, turns `done` into its one link, and its body steps leave the body.
  - `placeChildren()` runs when a link changed. It now puts a step on an unnamed path under the card's centre, so after For each → plain the done step moves under the card (review finding).
- Canvas tests: ReactFlow draws no edges in happy-dom (no layout), so there is no `WorkflowCanvas` or `ReadOnlyCanvas` test.
  - `flow.test.ts`: the editor's lines are `insertable`, the read-only canvases' (overview, template preview) `curved`, and the one under a condition this site can't read is `curved` (Lite, A/B split).
  - `InsertableEdge.test.tsx`: the "+" is named "Insert a step between Order paid and Add order note", has tab index 0, Enter opens the menu and Escape closes it, Action inserts with one `setFieldValue` and opens the new step's panel.
  - Browser steps 26 and 27 cover the canvas itself.
- 18 deliberate breaks, all red. One was green at first (unlinked body steps of a For each moved by an insert above it); the test now adds one.
- Review findings not changed:
  - Deleting an inserted step leaves the steps below it unlinked, as `removeNode()` does for any step. Relinking on delete changes behaviour beyond the plan: open for Jack.
  - The Stop reason names Stop: plan wording, and Stop is the only step that ends the run.
  - `hasNext` counts a For each's body links, so with body steps only Stop is dimmed: the plan's rule (the node has an outgoing edge).
- Gates: phpcs now also runs on every changed PHP file, as the stop hook does. It found layout warnings in `FindCouponTest.php`, `check-catalog-triggers.php` and `check-stop.php`; phpcbf fixed them (`fix:` 9a18f282).
- No mechanical test change.

**CP7 (written before CP6, on Jack's word; run after CP6)**
- Docs: design §3 (the stock exception to the ceiling, the stock triggers, Stop waiting runs in place of its "dropped" line), §4 (product, note, payment link), §5 (Find coupon, inserting a step), §11 row ST; decisions ST1–ST5; extension-api §12 rows, the `product` trigger category and the 1.1.0 changelog; ROADMAP-dev's four 10c Backlog lines ✅, the Stop waiting runs line without "loads with the editor". `extension-api-core.md` was edited by hand with each CP's fixtures.
- check-upgrade: `steps-seed` after `claims-wait` (on the old build) and `steps-verify` after `claims-verify`. The seed's Generate coupon workflow keeps its own prefix (`STEPS`), and the box is compared with the code taken out. Both workflows are deactivated at the end of `steps-verify`.
- Run after CP6: the seed reads Generate coupon's output with its own query, as `$output_of()` asks for the `path` column that 1.0's step table lacks (391ad801).
- check-consent's Called by input is keyed `memo`, as `CallWorkflowTest`'s was in CP2 (mechanical, e7be41da). check-consent wasn't run in CP2: Docker was down.
- check-upgrade ends with `wp-env destroy --force` on its own throwaway site (a new temp folder, port 8930), never on wp-env or wp-env-min.
- Not this plan's: check-tags leaves one order and check-retries one product on every run (copies from earlier days are on both sites), check-query its "trashed" noise order on HPOS, e2e its orders and coupons. Today's were removed; open for Jack.

**CP6**
- The reproduction stayed green: 5 runs, no FAIL. The race showed once in the trace (the site's WP Cron ran one of the check's runs), so the cause is confirmed though it didn't fail a check this time.
- The filters go after `$ok`, so the assert prints with the check's own PASS/FAIL lines. Before the first flush, as planned.

**Follow-up 1: relink on delete (decision 15)**
- Edge ids follow the `e-<source>-<target>` convention: the relinked edge takes the incoming edge's place in the list, so insert then delete is `toEqual` the graph before, ids, order and positions included.
- The dialog's warning (`cutsFlow( graph, ids )`) also covers a For each whose body steps aren't all being deleted (review finding): they lose their link as two used paths do. It is worked out in the order the steps are removed.
- Docs: decisions ST6, the CS line "as deleting a step does" narrowed, ST's Rejected line dropped, design §5 "Inserting a step".
- Mechanical test changes: `graph.test.ts`'s first `removeNode` case (the template's Condition uses one path, so it now relinks); `validation.test.ts` makes its unlinked step by dropping the link instead of deleting the Condition.
- 9 breaks, all red after one more test (a For each moved up with an unlinked body step).
- Review findings not changed:
  - A Condition with one path in use is relinked, so its steps then run every time: decision 15 as given.
  - After a For each is deleted, its unlinked body steps keep their place and can sit under the moved done chain: they stay "as today".

**Follow-up 2: check scripts that failed on correct code**
- check-stop `measure`: the fixed limit of 8 is gone. A warm-up stop, then one person with 1 order and one with 200, each with one waiting run: the counts must be equal, and both are printed. Ran on the Local site: 12 and 12 on HPOS, 12 and 12 on posts; no row left.
- check-stock ceiling: `woocommerce_logger_log_message` runs once per log handler, so the check takes the distinct stock-refusal lines and wants exactly the one expected line.
- check-catalog "a failed order gets its pay page": the notes are decoded before comparing (a note is stored as HTML, so the link's `&` reads `&amp;`).
- Neither of the last two was run: the ceiling needs 1,001 products and check-catalog wasn't named for the Local site.

**Follow-up 3: the ceiling log resets per flush**
- `DispatcherWorkerTest`: after the refused flush, a second flush past the window starts one run and logs no refusal. Break: removing the per-flush reset of `$over_ceiling` turns it red.

**Follow-up 4: Stop waiting runs names its workflows**
- The summary system does it without new machinery. PHP `summary()` is "In {{ config.workflows }}". TS `summaryValues.workflows` writes "2 workflows" (`_n`) and the card reads "In 2 workflows". Run history shows results, not card text, so its line names them too: "Stopped 2 waiting runs in 3 workflows", or "Would stop …" on a test run.
- Fixtures by hand: the step's `summary` in `meta.json` / `meta-lite.json`. `extension-api-core` lists no summaries.
- 2 breaks, both red. The gates also caught a phpcs Yoda error in follow-up 2's check-stock line (`fix:` 513f8e9c).

**Follow-up 5: browser steps**
- Steps 19–21 read the card's and run history's workflow count. Step 24.1: delete the inserted Condition, the flow is linked again. Step 25: For each's paths by their labels ("Each item", "After the last item"); the Stop reason is a tooltip on hover.

**Follow-up 6: the dialog says a branching step's steps will run every time (Jack)**
- `deleteEffects( graph, ids )` replaces `cutsFlow()` and gives both warnings, walked in the order the steps are removed: `cuts`, and `unconditional` when a Condition, Switch or A/B split with one link in and one path in use is removed. Not for a plain step or a For each, nor with nothing under the step. Several steps: shown when it applies to any of them, after the ones removed before it.
- 5 breaks, all red after one more case (a Condition's No step deleted first leaves it one path).
- Browser step 24.1 reads the new line.

**Follow-up 7: the 50-workflow limit shows (Jack)**
- At 50 ticked, the unticked boxes are disabled and the field's help reads "You can choose up to 50 workflows."; unticking one enables them again. `WORKFLOWS_MAX` is exported from the step's `schema.ts` for it. 3 breaks, all red.

**Review fix: Find coupon and a cached coupon id**
- `WcCouponWriter::lookup()` treats an id from `wc_get_coupon_id_by_code()` whose post isn't `publish` as not found, then looks up by title as before. WooCommerce 11.0 keeps the id cached by code after a bulk or quick edit to Draft and after a move to the trash; 11.3 checks the entry itself. A coupon deleted for good still reads "no longer exists".
- check-catalog: a published coupon is looked up once, then set to Draft with `wp_update_post()`, and another trashed with `wp_trash_post()`. Both must read "is no longer published.". Without the fix both fail on --wp-env-min (WooCommerce 11.0); --wp-env (11.3) passes either way. With it: 398 PASS on each site, PHPUnit Pro 2803 and Lite 2310, phpcs clean.

### Pending on wp-env

- **CP1**
  - ✅ `./run.sh meta-fixture --wp-env` and `./run.sh extension-core --wp-env`: the hand-edited fixtures match. meta-fixture differed only by the site's payment gateways (not this plan's keys), so nothing was kept. `variables.json` isn't generated; PHPUnit and Vitest read it.
  - ✅ `check-stock --wp-env` and `--wp-env-min`, with the ceiling case (1,001 products): 65 PASS on each.
  - ✅ Break "Low keyed on `woocommerce_low_stock`" (quantity events on that hook instead of the set-stock hook): red, "an edit 10 → 3: one Low run" and "an edit 5 → 2: one Low run" fail.
- **CP2**
  - ✅ `check-catalog --wp-env` and `--wp-env-min` (392 PASS on each; new cases: `{{ note.text }}` in a later step, the run holds no note text, a note deleted during a Wait → "Order note no longer exists.", the payment link on a failed order, then empty once cancelled). Not run on the Local site (Jack named check-stock and check-stop).
  - ✅ meta-fixture and extension-core diffs, as CP1.
- **CP3**
  - ✅ `check-catalog --wp-env` and `--wp-env-min` (with CP2's run; new cases: a published coupon's box in a later note, the coupon not saved, draft / trash / expired / used up / none each fail with their reason). These also check `WcCouponWriter::lookup()`'s WordPress reads, which no unit test covers.
  - ✅ meta-fixture and extension-core diffs, as CP1.
- **CP4**
  - ✅ `check-stop --wp-env` and `--wp-env-min`, with the `measure` phase: 42 PASS on each. Measured: 13 queries with 1 order and 13 with 200, on HPOS and posts, on both sites.
  - ✅ meta-fixture and extension-core diffs, as CP1.
- **CP5**
  - `/wcheck` in Chrome: browser steps E (Jack's). No wp-cli check.
- **CP6**
  - ✅ The reproduction: 5 runs of `check-catalog --wp-env` with the site's runner active, all 392 PASS. The trace logged one `yaymatik_run` job of the check run by another process: `apache2handler`, WP Cron, run #1363. Cause confirmed. The trace mu-plugin and its log are removed.
  - ✅ The two filters and the assert (4893a6a1). 5 passes in a row with the cron loop: 394 PASS each. `check-winback --wp-env`: 162 PASS.
  - ✅ Break: the filters return the default → red, "a run job of this check is never stored…". The break's one stored job (run 0) was deleted.
- **CP7**
  - ✅ `check-upgrade` with the new phases, three runs from `/Users/imac/yaymatik-submitted/` to this branch's zips: Lite → Lite 146 PASS, Pro → Pro 166, Lite → Pro 154. The first Lite → Lite run had 3 FAIL (the seed read no Generate coupon output: 1.0's step table has no `path` column); fixed in 391ad801, then all three passed. The later phases (`finish`, `starts`) pass with `steps-verify`'s paid order before them.
  - ✅ The CP4 measurement (`check-stop --wp-env`, phase `measure`) logged under Deviations.
  - ✅ `git fetch`: `origin/develop` moved to 1d433fa9 (email hold and sent hooks, Scope's workflow id, extension output `display` / `block`, `Handovers::held_by()`). Merged with a merge commit (5fb2e12b); one conflict, the 1.1.0 changelog line in `docs/extension-api.md`: develop's sentence, then this plan's. No method this branch calls was removed or changed.
  - ✅ `check-all --wp-env` after the merge: check-consent FAIL (its Called by input keyed `note`, refused since CP2), fixed in e7be41da, then check-consent 290 PASS alone; the other 30 PASS. `check-all --wp-env-min`: all PASS (check-edition skipped, wp-env only).
  - ✅ `pnpm e2e` (Docker recipe): 12/12. `check-lite-zip` (34 names) and `check-wporg` (gate 8 included) on the Lite zip, from `./run.sh release`: pass.
  - ✅ The fixture diffs after the merge: meta-fixture differs only by the site's payment gateways (bacs, cheque), extension-core not at all. Nothing kept, no `fix:` commit.
  - ✅ README row 10c ✅ ebc14e32, after Jack's browser test (Dec 30, every step passed).
- **Before the end**
  - ✅ Deliberate breaks on wp-cli: "Low keyed on `woocommerce_low_stock`" (CP1), "check-catalog's runs taken by the site runner" (CP6), "It ends another person's run" (check-stop: 5 FAIL) red at once. Two were green at first and got a new check:
    - "A variable parent that doesn't manage stock starts Out": WooCommerce syncs a variable parent's stock status at shutdown, after check-stock reads its runs. check-stock now runs that sync inside the event, after the parent is synced in stock (c3c0a7b4). Red on both the Out and Back cases.
    - "A claim released by the stop": check-stop's milestone run had no due item and no step, so nothing could release its claim. It is now a started due run (ca7021f9). Red: "Bea: the milestone claim stays".
  - ✅ Gates after the merge and the release builds: PHPUnit Pro 2803 / Lite 2310, Vitest Pro 902 / Lite 760, tsc, phpcs, phpcs on changed files, lint, `pnpm build` (Pro bundle).
  - ✅ Browser steps' commands: `./run.sh seed --wp-env` (changes nothing on a seeded site) and `./run.sh wake-run --wp-env <id> <Y-m-d>` (usage line; "No run …" for an unknown id). Every label the steps name is in the code; "Order note no longer exists." is `%s no longer exists.` with the item's label "Order note".
  - ✅ wp-env and wp-env-min left as their baselines: no workflow, no pending run job, DB 21, HPOS as before. Removed what other checks left today: check-tags' order and check-retries' product on both sites, check-query's noise order and e2e's 5 orders and 4 coupons on main.

## Jack's browser steps (Pro on wp-env, http://localhost:8910/wp-admin, one pass)

Start: `./run.sh seed --wp-env` done. No active workflow on any trigger these steps use (deactivate any first). **WooCommerce** → **Settings** → **Products** → **Inventory**: **Low stock threshold** 2, **Out of stock threshold** 0 (the defaults). Shop orders go through a private window at http://localhost:8910/shop with Cash on delivery. Runs of a workflow: **YayMatik**, click the workflow's name, **Workflow runs** (**Started**, **Subject**, **Status**); click a run's **Started** time for its detail.

**A. Stock triggers**
1. **Products** → **Add New Product**: name `Stock check`, **Regular price** 10, **Inventory** tab: tick **Track stock quantity for this product**, **Quantity** 5, **Low stock threshold** 3 → **Publish**. Then:
   1. **YayMatik** → **Create workflow** → **Choose a trigger** → type `stock` in **Search plugins and triggers**.
      → Under a **Products** heading: **Low stock**, **Out of stock**, **Back in stock**.
   2. Click **Low stock**.
      → The card reads "When a product’s stock runs low".
   3. Click **+** (**Add step**) under the trigger card → **Action** (the menu also lists **Condition**, **Switch**, **A/B split**) → in **Search plugins and actions** type `internal` → **Send internal email**. Fill **To** `stock@example.test`, **Subject** `Low: {{ product.name }}`, **Message** `{{ product.stock_quantity }} left. {{ product.admin_url }}`.
      → **Insert variable** lists a **Product** group with **Product admin URL**.
   4. Wait for **Saved** → **Activate** → **Activate**.
2. New and draft products start nothing. First create the **Out of stock** workflow, so all three are watched:
   1. **YayMatik** → **Create workflow** → **Choose a trigger** → type `stock` → **Out of stock**. **+** (**Add step**) under the trigger card → **Action** → type `internal` → **Send internal email**: **To** `stock@example.test`, **Subject** `Out: {{ product.name }}`. Wait for **Saved** → **Activate** → **Activate**.
   2. **Products** → **Add New Product** `Stock new 1`, **Regular price** 10, **Inventory**: tick **Track stock quantity for this product**, **Quantity** 1 → **Publish**.
   → No run in either workflow.
   3. **Add New Product** `Stock new 0`, price 10, track stock, **Quantity** 0 → **Publish**.
   → No Out of stock run (a new product).
   4. **Add New Product** `Stock new out`, price 10, leave **Track stock quantity for this product** unticked, **Stock status** Out of stock → **Publish**.
   → No Out of stock run.
   5. **Add New Product** `Stock draft`, price 10, track stock, **Quantity** 5 → **Save Draft**. Then **Quantity** 0 → **Save Draft**.
   → No run (a draft).
3. Order path, crossing once. In the private window, buy 2 of `Stock check` (5 → 3).
   → One run, **Subject** "Stock check", **Status** Completed; its detail shows the email "Sent to stock@example.test".
   - Buy 1 more (3 → 2).
   → No new run (still low).
4. Edit path. Open `Stock check`, **Quantity** 10 → **Update**. Then **Quantity** 3 → **Update**.
   → One new run (10 → 3 crosses).
5. Out and back:
   1. Create the third workflow: **Create workflow** → **Choose a trigger** → type `stock` → **Back in stock** → **+** (**Add step**) under the trigger card → **Action** → type `internal` → **Send internal email**: **To** `stock@example.test`, **Subject** `Back: {{ product.name }}`. **Saved** → **Activate** → **Activate**.
   2. Set `Stock check` **Quantity** 0 → **Update**.
   → Out of stock: one run. Low stock: no run (0 isn't above the out-of-stock amount).
   3. **Quantity** 4 → **Update**.
   → Back in stock: one run.
6. Backorders. In `Stock check` set **Allow backorders?** Allow, **Quantity** 0 → **Update**.
   → No Out of stock run (stock status "On backorder"). Set **Allow backorders?** Do not allow → **Update**.
   → Out of stock: one run (on backorder → out of stock).
7. Variation:
   1. **Add New Product**, **Product data** Variable product, `Stock variable`.
   2. **Attributes**: a custom attribute `Size` with `S | M`, **Used for variations** → **Save attributes**.
   3. **Variations** → **Generate variations**.
   4. For each variation: price 10, tick **Manage stock?**, **Stock quantity** 1. Click **Publish**.
   5. Buy one S and one M in two orders.
   → Out of stock: two runs, **Subject** "Stock variable - S" and "Stock variable - M"; none for the parent `Stock variable`.
8. Run history link. Click a run's **Subject**.
   → The product's edit screen opens (the parent for a variation).

**B. Order note item and payment link**
9. Order note:
   1. **Create workflow** → **Order note added**, **Note type** Any note.
   2. **+** (**Add step**) under the trigger card → **Action** → type `wait` → **Wait**, **Wait for** 1 days.
   3. **+** (**Add step**) under the Wait card → **Action** → type `note` → **Add order note**, **Note** `Got: {{ note.text }} ({{ note.type }})`.
   → **Insert variable** lists **Order note** with **Note text** and **Note type**.
   4. **Activate** → **Activate**.
10. Open any order, **Add note** `hello note`, private → **Add**.
    → A run, **Status** "Waiting until …"; note its id from `?run=`. Run `./run.sh wake-run --wp-env <id> <tomorrow as Y-m-d>`.
    → The order gets "Got: hello note (Private note)".
11. Note gone:
    1. Add another note `gone note`; a new run waits.
    2. Delete that note on the order (**Delete note**).
    3. Run `./run.sh wake-run --wp-env <that id> <tomorrow>`.
    → In the run's detail the Add order note step is Skipped: "Order note no longer exists."
12. Open the workflow from step 9.
    → Order note added has no **Test run** button, as today.
13. Payment link:
    1. **Create workflow** → **Choose a trigger** → type `order created` → **Order created** → **+** (**Add step**) under the trigger card → **Action** → type `internal` → **Send internal email**, **To** `pay@example.test`, **Subject** `Pay {{ order.number }}`.
    2. In **Message**, **Insert variable** → **Order** → **Pay for order button**, then type ` {{ order.payment_url }}`. Wait for **Saved** → **Activate** → **Activate**.
    3. **WooCommerce** → **Orders** → **Add order**: a customer, a product, **Status** Pending payment → **Create**.
    → A run; its email detail shows the button "Pay for your order" and a URL ending in `pay_for_order=true&key=…`.
    4. **Create workflow** → **Choose a trigger** → type `status` → **Order status changed**, **Status changes to** Failed and Cancelled → **+** (**Add step**) under the trigger card → **Action** → type `internal` → **Send internal email** with the same **To**, **Subject** and **Message** as in 1 and 2. Wait for **Saved** → **Activate** → **Activate**.
    5. Create another order as in 3 (**Pending payment**), then set it **Failed** → **Update**.
    → **Tools** → **Mail log**: the email for that order shows the button and the link.
    6. Set the same order **Cancelled** → **Update**.
    → **Tools** → **Mail log**: the new email for it shows neither the button nor the link.

**C. Find coupon**
14. **Marketing** → **Coupons** → **Add coupon**: code `FINDME10`, **Percentage discount**, 10, **Coupon expiry date** next month → **Publish**.
15. Set up the workflow:
    1. **Create workflow** → **Choose a trigger** → type `order created` → **Order created**.
    2. **+** (**Add step**) under the trigger card → **Action** → type `find` → **Find coupon**. In **Coupon** type `FINDME`.
    → The search lists `findme10`.
    3. Pick it.
    → One value shows; picking another code replaces it.
    4. **+** (**Add step**) under the Find coupon card → **Action** → type `note` → **Add order note**, **Note** `{{ steps.<find step>.box }}` via **Insert variable** → the Find coupon group → **Coupon box**.
    5. Wait for **Saved** → **Activate** → **Activate**.
    6. Place an order.
    → The note reads "10% off", "FINDME10", "Expires <the day before next month's date>" (WooCommerce ends the coupon at 00:00 of its expiry date).
16. Failures:
    1. In **Coupons** set `FINDME10` to **Draft** (Status → Draft → **Update**). Place an order.
    → The run is Failed: "The coupon “FINDME10” is no longer published."
    2. Set it back to **Published** → **Update**. In the private window place an order with coupon `FINDME10` applied at checkout. Then in the coupon's **Usage limits** tab set **Usage limit per coupon** 1 → **Update**. Place one more order without the coupon.
    → That run is Failed: "The coupon “FINDME10” has been used up."
    3. Clear **Usage limit per coupon**, set **Coupon expiry date** to yesterday → **Update**. Place an order.
    → Failed: "The coupon “FINDME10” expired on <yesterday's date>."
17. The coupon-tag check. Open the workflow, click the Add order note step, copy its **Note** text. Hover the line between the trigger and **Find coupon** → **+** (**Insert step**) → **Action** → type `note` → **Add order note**, paste the text into **Note**.
    → Under **Note**: "{{ steps.… .box }} needs the Find coupon step above this one. Move it above, or remove the variable." **Activate**/**Update** is refused with that issue. Delete the inserted step.

**D. Stop waiting runs**

Before D: in the **YayMatik** list deactivate the workflows from A–C (tick → **Deactivate** → **Deactivate**). Otherwise they start on the orders below.

18. Workflow B:
    1. **Create workflow** → **Choose a trigger** → type `order created` → **Order created** → **+** (**Add step**) under the trigger card → **Action** → type `wait` → **Wait**, **Wait for** 1 days → **+** (**Add step**) under the Wait card → **Action** → type `note` → **Add order note**, **Note** `B woke`.
    2. Name it `Stop target` → **Activate** → **Activate**.
    3. Place a guest order with `stop@example.test`, and another with `other@example.test`.
    → `Stop target` lists two waiting runs.
19. Workflow A:
    1. **Create workflow** → **Choose a trigger** → type `status` → **Order status changed**, **Status changes to** Completed.
    2. **+** (**Add step**) under the trigger card → **Action** → type `stop waiting` → **Stop waiting runs**.
    → **Workflows** lists every workflow, fetched now.
    3. In a second tab **YayMatik** → **Create workflow** → **Choose a trigger** → **Order created**, name it `Made later` and wait for **Saved**, then close and reopen this step's panel.
    → `Made later` is listed.
    4. Tick `Stop target` and `Made later` → wait for **Saved**.
    → The card reads "In 2 workflows".
    5. **Activate** → **Activate**.
20. Test run:
    1. **Test run** → **Order id** the `stop@example.test` order → **Run test**.
    → The step reads "Would stop 1 waiting run in 2 workflows" and "Not done — test run".
    2. Open `Stop target`'s runs.
    → Both still waiting.
21. Live:
    1. Set the `stop@example.test` order to Completed → **Update**.
    → In `Stop target` that run is Cancelled, "Stopped by “<A's name>” (run #N)."; the `other@example.test` run still waits.
    2. Open A's run.
    → "Stopped 1 waiting run in 2 workflows".
22. Deleted workflow in the list:
    1. In the **YayMatik** list delete `Made later` (tick it → **Delete** → **Delete**).
    2. Open A's editor and click **Stop waiting runs**.
    → A row "Workflow #N (deleted)" with a remove button; `Stop target` still ticked.
    3. Place another guest order with `stop2@example.test` (it waits in `Stop target`), then set it Completed → **Update**.
    → That run is Cancelled as in step 21; A's run is Completed (the deleted id is ignored).

**E. Insert a step**
23. Open `Stop target` (deactivate it first) and hover the line between **Wait** and **Add order note**.
    → A "+" on the line, tooltip "Insert step".
    1. Click it → **Action** (not **Condition**, **Switch** or **A/B split**) → type `note` → **Add order note**, **Note** `inserted`.
    → The new card sits where Add order note was; Add order note moved down one row; still one line from Wait to the new card and one to Add order note; **Saved** once.
24. Hover the line between the trigger and **Wait** → **+** (**Insert step**) → **Condition**.
    → Wait and everything below sit under **Yes**; **No** has its own "+".
    1. Hover the Condition card → its delete button.
    → The dialog says "The steps below it will then run every time, whatever the condition says. This can’t be undone."
    2. **Delete**.
    → The trigger links to **Wait** again, one line, and Wait and everything below are back where they were before step 24.
25. Hover the line between **Wait** and **inserted** → **+** (**Insert step**) → **Action**.
    → The picker shows **Stop** dimmed. Hovering it shows the tooltip "Stop ends the run. Remove the steps below it first."
    - Pick **For each**.
    → The steps below hang under **After the last item**; **Each item** is empty, with its own "+".
26. Keyboard. Click the canvas, press Tab until a line's "+" is focused (the screen reader reads "Insert a step between Wait and inserted…").
    → It shows when focused. Enter opens the menu; Escape closes it.
27. Read-only. Open `Stop target`'s overview page, and any template's preview (**Create workflow** → **Browse templates**, open one).
    → No "+" on any line.

**Clean-up**
28. Wrap up:
    1. **YayMatik** list: tick every workflow made above → **Deactivate** → **Deactivate**, tick them again → **Delete** → **Delete**.
    2. **Products**: trash `Stock check`, `Stock new 1`, `Stock new 0`, `Stock new out`, `Stock draft`, `Stock variable`.
    3. **Coupons**: trash `FINDME10`.
    4. **Orders**: trash the orders made above.

## Meta

- Target branch: feature/v11-steps-and-triggers (created at /wdev from origin/develop 928f8e44 or later)
- Base branch: develop
