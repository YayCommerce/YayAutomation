# Summary: v11/steps-and-triggers

Plan: [steps-and-triggers.md](steps-and-triggers.md). Branch `feature/v11-steps-and-triggers`, base develop 928f8e44, develop merged in 5fb2e12b (1d433fa9). Plan 10c of 10a–10d. See also decisions ST1–ST6.

| CP | Commit | Delivers |
|---|---|---|
| 1 | d72bce2c | `ProductData` as a data item with `admin_url`; `StockChanges`, `StockTrigger` and the three stock triggers; the "Products" category; product subjects in run history; `Trigger::pauses_at_ceiling()` and the Dispatcher's refusal and log; check-stock |
| 2 | b3b17890 | `NoteData` and its `RefResolver` loader; Order note added `provides` / `refs`; `order.payment_url`, `order.payment_button` |
| 3 | 1f94e7ad | `CouponOutputs` (moved out of `GenerateCoupon`), `CouponWriter::lookup()`, `FindCoupon`, `SearchSelect` `single` |
| 4 | 0688a56c | `StopWaitingRuns`, `PersonSubjects::for_stop()`, `RunStore::waiting_for_person()`, `Cancellation::stopped_by()` / `stopped_by_step()`; check-stop |
| 5 | d68df5c3 | `insertNode()`, the `setNodeStep()` relinks, `StepPicker` `hasNext`, the `insertable` edge and `AddStepMenu` |
| 5 | ac1a1642 | Delete relinks one path (`removeNode()`); the dialog warns when steps lose their link |
| 5 | b1c4bdb9 | `deleteEffects()`: the dialog also says a branching step's steps will then run every time |
| 4 | 3b956147 | Stop waiting runs names how many workflows, on its card and in run history |
| 4 | 4fd1894f | At 50 ticked workflows the other boxes are disabled, with the limit as help |
| 6 | 4893a6a1 | check-catalog's run jobs are never stored, so the site's runner can't take them |
| 7 | 4fc68155 | Docs; check-upgrade `steps-seed` / `steps-verify` |
| fix | 5e7601bf | A variation is told by its type, not its parent id |
| fix | 1b38c61e | Find coupon reads a code's `&` as typed, not `&amp;` |
| fix | 9a18f282, 513f8e9c | phpcs layout in tests and check scripts |
| fix | ea283950, 2b72e585 | check-stop measures 1 order against 200; the ceiling log counted once and reset per flush |
| fix | c3c0a7b4, ca7021f9 | check-stock syncs a variable parent as WooCommerce does at shutdown; check-stop's milestone run is a started due run |
| fix | e7be41da, 391ad801 | check-consent's Called by input keyed `memo`; check-upgrade's seed reads output without 1.0's missing `path` column |
| review fix | ebc14e32 | Find coupon treats a cached coupon id that is no longer published as not found |

## What changed for a store owner

- **Three stock triggers**, under a new **Products** heading: **Low stock**, **Out of stock**, **Back in stock**. No settings. They start when stock crosses the line, after an order or an edit. A new product, a draft, a rename or a product that already sat below the line starts nothing. A variation is its own subject; a variable parent that doesn't manage stock never starts. Emails can insert **Product** data, including **Product admin URL** (the parent's edit screen for a variation). Run history names the product and links to it.
- **Order note data.** Order note added gives **Order note** → **Note text** and **Note type**. The run keeps only a reference: a note deleted during a Wait skips the later step with "Order note no longer exists."
- **Payment link and button.** Order data has **Payment link** and the **Pay for order button** block. Both are read when the step runs, so after a Wait a paid or cancelled order gives nothing.
- **Find coupon.** Picks an existing coupon in the coupon search box and gives the same outputs as Generate coupon: code, amount, expiry and the coupon box. It saves nothing. A draft or trashed coupon fails with "is no longer published.", an expired one with "expired on …", a used-up one with "has been used up.", a missing one with "no longer exists.".
- **Stop waiting runs.** Ends the customer's waiting runs in up to 50 chosen workflows, found by email and account. The stopped run reads "Stopped by “<workflow>” (run #N)." The card reads "In N workflows"; run history "Stopped N waiting runs in M workflows". A test run says "Would stop …" and ends nothing. A deleted workflow shows as "Workflow #N (deleted)" and is ignored.
- **Insert a step.** A "+" on each link in the editor, on hover or keyboard focus, tooltip "Insert step". An inserted Condition, Switch or A/B split takes the steps below on its first path; For each on **After the last item**. Stop is dimmed where steps follow. Read-only canvases show no "+".
- **Delete links the flow again.** Deleting a step with one link in and one path in use links the step above to the step below, in the deleted step's place, so insert then delete gives back the same workflow. The dialog warns when steps will lose their link, and when a branching step's steps will then run every time.

## What changed for a developer

| Contract | Before | After |
|---|---|---|
| `Trigger::pauses_at_ceiling()` | — | `bool`, true. `StockTrigger` returns false: over 1,000 direct starts in 60 s its starts are refused, one log line per workflow per flush, and the workflow stays on. Every other trigger, extension ones included, pauses as before |
| `product` | An entity only (`meta.entities`), read as `loop.item.*` | A data item (`standalone()` default true), supplied by the stock triggers and by a For each over Get products. New field `admin_url` |
| `note` | — | Data item `NoteData` (`text`, `type`), a Ref to the order-note comment. Order note added `provides` it |
| `order.payment_url`, `order.payment_button` | — | Free order fields, `conditional` false; Pro lists them after `admin_url` |
| Trigger category `product` | — | "Products" in `Catalog::categories()`. `Declaration::TRIGGER_CATEGORIES` is unchanged |

- **`Core/Data/StockChanges`**: one static recorder for all three triggers, hooked once per request. It records only what a save changes (`get_changes()`), nothing for a product with no stored `_stock_status`, and the event is `{ product_id, from_qty, to_qty }` or `{ product_id, from_status, to_status }`. `woocommerce_low_stock` and `woocommerce_no_stock` aren't used (ST1).
- **`Core/Coupon/CouponOutputs`**: `outputs()`, `box()`, `amount_text()`, `expiry_text()`, `free_shipping_text()` for Generate coupon and Find coupon; the texts didn't change. `CouponWriter::lookup( $code )` returns null, `[ 'published' => false ]` or the coupon's fields. `WcCouponWriter` ignores a cached id whose post isn't `publish`.
- **`PersonSubjects::for_stop( $email, $user_id )`**: orders by email and account (`customer => [ email, id ]`, at most 500), the account, carts, reviews, modules' `privacy_subjects()` and the guest claim key. Privacy erase keeps the strict `for_email()`.
- **`RunStore::waiting_for_person( $subjects, $workflows, $run_id )`**: one SELECT on the `subject (subject, status)` index, at most `STOP_MAX` (500), never the run itself.
- **`Cancellation::stopped_by( $run_ids, $reason )`** ends them through the private `cancel()`: one conditional UPDATE on `status = waiting`, unstarted due claims released, other claims kept. `stopped_by_step()` writes the reason.
- **`insertNode( graph, edgeId, kind, id, block? )`**, one edit: the new step takes the target's place and `parentId`, the steps below move down a row, a condition links the target to its first handle. **Relink rules**: `setNodeStep()` fits links to the new step in every swap (never a handle-less edge on a step with handles, two edges from one path, or a `parentId` to a non-container). `removeNode()` relinks a step with one link in and one path in use; For each counts its done path only. `deleteEffects( graph, ids )` gives the dialog's `cuts` and `unconditional` warnings.
- **Extension API 1.1.0**, §12 and §16: the three triggers, `find_coupon`, `stop_waiting_runs`, `product.*`, `note.*`, the two order fields, category `product`. Extensions may call `data_fields( 'product', … )`; extension triggers still can't supply `product` or `note`.
- Side effect: `product` and `note` are reserved Called by input keys (a new input "Note" gets `note_1`).

## Known limits

- **Stock:**
  - Two orders at once on one product can start Low or Out twice.
  - A stock change that bypasses WooCommerce's product objects isn't seen.
  - Several changes to one product in one request start once per crossing; two identical crossings in one request start once.
  - With backorders allowed, 0 is "on backorder": neither Out nor Low starts.
  - Raising the low amount, turning on stock management at a low quantity, or publishing a draft that is already low starts nothing.
  - Over 1,000 starts in 60 s the rest are refused and logged.
  - No Test run for stock triggers.
- **Order note added:** still offers no Test run.
- **Find coupon:** `fixed_product` reads "$5.00 off". A coupon with both an amount and free shipping shows the amount only. Limit per user and email restrictions are left to checkout. The card shows the code lower-case.
- **Stop waiting runs:**
  - A person with more than 500 orders: runs about older orders aren't found.
  - Over 500 matching runs, the first 500 end.
  - A run that wakes between the SELECT and the UPDATE isn't ended.
  - A guest's orders under another email aren't found.
  - Called, webhook, interval, manual and scheduled runs are never stopped.
  - A stopped due run that never started releases its claim, so the sweep may start the item again.
- **Editor:**
  - After a For each is deleted, its unlinked body steps keep their place.
  - Deleting a step with two or more paths in use leaves the steps below unlinked.

## Upgrade

No schema change: DB stays 21. Saved 1.0 Order note added workflows match as before; runs started after the upgrade get a `note` ref, and waiting 1.0 runs are pinned to graphs that never read it. Generate coupon keeps its outputs and box, and the golden template files didn't change. 1.0 triggers keep pausing at the ceiling. No stored graph changes on read.

## How to check it

- PHPUnit: `StockTriggersTest`, `DispatcherWorkerTest`, `RunPresenterTest`, `OrderNoteAddedTest`, `TriggerRefsTest`, `OrderDataTest`, `FindCouponTest`, `GenerateCouponTest`, `CoreTemplatesTest`, `StopWaitingRunsTest`, `PersonSubjectsTest`, `TestRunTest`, `ValidatorTest`, `CalledByTest`, `CoreStepsTest`.
- Vitest: `graph.test.ts`, `forEachGraph.test.ts`, `StepPicker.test.tsx`, `InsertableEdge.test.tsx`, `flow.test.ts`, `SearchSelect.test.tsx`, the new steps' `index.test.tsx`, `runResults.test.ts`, `validation.test.ts`, `parity.test.ts`.
- wp-cli, in `check-all --wp-env` and `--wp-env-min`: `check-stock` (both stores, the ceiling with 1,001 products), `check-stop` (both stores, phase `measure`), `check-catalog` (note, payment link, Find coupon including a cached id set to Draft or trashed).
- `./run.sh check-upgrade --wp-env`, phases `steps-seed` and `steps-verify`.

## Verification

After df6f11b6 and the merge of 1d433fa9 (Dec 30):

| Check | Result |
|---|---|
| `test:php` | 2803 (6 skipped) |
| `test:php:lite` | 2310 (4 skipped) |
| `pnpm test` / `test:lite` | 902 / 760 |
| tsc, `lint:php`, lint, build | clean |
| `check-all --wp-env` / `--wp-env-min` | all PASS (check-consent after e7be41da) |
| `check-stock` / `check-stop` | 69 / 42 PASS on each site |
| `check-upgrade` Lite → Lite / Pro → Pro / Lite → Pro | 146 / 166 / 154 PASS, 0 FAIL, from the submitted 1.0 zips |
| `pnpm e2e` | 12/12, in the Docker image |
| `check-lite-zip`, `check-wporg` on the Lite zip | pass, 34 names, gate 8 included |
| Stop waiting runs queries | 13 with 1 order, 13 with 200, HPOS and posts, both sites |

After ebc14e32: `test:php` 2803, `test:php:lite` 2310, `lint:php` clean, `check-catalog` 398 PASS on `--wp-env` and `--wp-env-min`.

Browser test: Jack, Dec 30, all steps, Pro on wp-env.
