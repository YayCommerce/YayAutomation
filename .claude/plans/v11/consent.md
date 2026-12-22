# Plan: Consent

## Goal
The unsubscribe store holds consent per channel (`email` in 1.1). An opt-in mode (off by default) lets marketing email go only to customers who ticked a checkbox at checkout. A workflow can be marked transactional-only. An Unsubscribe action joins template 8. Privacy erase reaches what v1.1 runs hold about a person beyond whole emails: ref keys in the index, Set variable text, rule values, loop rows and Call workflow children. Free. DB 14. Branch `feature/v11-consent` from develop b270b83 (plan 9 tags merged).

## Research (develop b270b83)
Your list holds. Corrections and additions:

- **Table.** `unsubscribes`: `id`, `email varchar(190)`, `created_at`, `UNIQUE KEY email (email)` (`Schema.php:212-218`). `DB_VERSION '13'` (`:13`), `TAGS_SINCE` / `tags_ready()` (`:17`, `:53-56`). `drop_index()` (`:112-120`) runs `ALTER … DROP INDEX` and checks nothing afterwards; its only caller is `install()` (`:102`), and the version is saved right after (`:103`).
- **`UnsubscribeStore`** (`UnsubscribeStore.php`): `has()` (`:14-22`) is fail-open: `get_var()` returns null on a query error, read as "not unsubscribed". `find()` (`:28-33`). `add()` (`:41-50`) is `INSERT IGNORE` and returns true for an ignored row. **With a status column this would lose an unsubscribe:** an address with a `subscribed` row would hit the duplicate key, be ignored, and the page would say "You're unsubscribed". `add()` must become an upsert.
- **Readers** (every `UnsubscribeStore` call): `EmailDelivery::deliver()` (`EmailDelivery.php:43-46`, customer audience only); `CartTrigger::skip_reason()` (`CartTrigger.php:103`) and `stop_reason()` (`:140`); `CustomerData` `unsubscribed` (`CustomerData.php:117-121`, billing email), shared by `CustomerProData` (`:17`, `:35`); `UnsubscribePage` (`:52` state, `:103` write); `PersonalData` export (`:77`) and erase message (`:131`). `SendEmail` (`:28`) and `ExtensionEmailAction` (`:34`) only pass the callable through. Five templates guard with `customer.unsubscribed is false`: `review-request`, `first-order-thank-you`, Pro `win-back`, `cross-sell-upsell` (TS), and every extension template copied from §7 of the API doc.
- **No marketing / transactional split.** `EmailDelivery::deliver()` gets a step, config and `Scope`; `Scope` has no workflow or settings (`Scope.php:20-53`). The Executor builds the scope per slice (`Executor.php:176-181`) and already reads the workflow there (`is_active()`, `:189`).
- **Unsubscribe link and headers.** `SendEmail::footer('')` prints nothing (`SendEmail.php:193-199`); `headers('')` adds no List-Unsubscribe (`:175-186`). `ExtensionEmailAction::compose_email()` reads `null` as Preview / Send test (`:117`) and `''` as a staff send (`:118`): a Preview of a transactional email can't be told apart with today's argument. Preview reads only the posted graph (`RestAPI.php:433-448`), on a route under the workflow id.
- **Claim once per event.** `Dispatcher::dispatch()` calls `claim()` / `skip_reason()` before the per-workflow loop (`Dispatcher.php:600-612`).
- **CartTracker** registers its order hooks only while tracking is on (`CartTracker.php:34-44`); `order_status_changed` (`:32`) is the only hook before that return.
- **WooCommerce 11.0** (`yaymatik.php:14`): `woocommerce_register_additional_checkout_field` is there. No checkout hook in core today besides CartTracker's.
- **Workflow settings.** `WorkflowSettings::read()` gives `runLimit` and `replaces` (`WorkflowSettings.php:17-28`). `Validator::prepare_run_limit()` refuses any key but `runLimit` (`Validator.php:96-108`); `update_workflow()` writes it at once (`RestAPI.php:640-642`). Settings apply at once, not per version.
- **Settings.** One option, `Settings::defaults()` (`Settings.php:21-31`); booleans and text already handled by `read()` / `check()`. Settings UI: `EmailsSection.tsx` holds "Unsubscribe page text".
- **Erase today.** `RunStore::about()` (`RunStore.php:630-641`) finds runs by `run_emails` (email and guest claim key) and, **for erase, by subject only when waiting** (`$waiting_subjects`). So a finished order run is not found today at all; it would be found, and match forever, the moment erase matches it by subject, because the scrub doesn't change the subject (`PersonalData.php:149-156` then stops with "Some workflow runs could not be erased"). Export finds finished runs by subject (`for_export`, `$waiting_subjects` false).
- **Person lookup.** `PersonSubjects::for_email()` (`PersonSubjects.php:18-67`) adds `user:N` for accounts whose **billing** email is the address (`:31-37`) beside `get_user_by( 'email' )` (`:38`), and reviews by those accounts' ids (`:46-49`). Erase matches those subjects on waiting runs only, but **export** (`for_export`, `$waiting_subjects` false) lists every run of such an account today: an account that typed someone else's address as its billing email has its runs exported to that person. Tags (T9) already read only the `user_email` account.
- **Retries.** The Executor retries a failed step only when the result asks for it, the step is `retryable()`, and the row's `attempt` ≤ the node's `retries` (`Executor.php:670-672`), on `BACKOFF` 1, 5, 15, 60, 180 minutes (`:49`). Conditions are not retryable; a step with Retries 0 never retries.
- **Test runs** are already exported and erased like live runs: `about()` has no `mode` filter. Only a test is added. `started_by` goes with retention (manual-runs §8); no change.
- **Loop rows.** Each body row's input holds `__item` = the item's ref key (`Executor.php:646`, `RunStepStore::ITEM_KEY`). A waiting Interval loop that emailed a person is found today through the index and **cancelled whole** by that person's erase (`PersonalData.php:139-147`), which stops it for everyone else in the loop.
- **Call children.** `Dispatcher::call()` (`Dispatcher.php:479`), subject `call:<caller step key>`; the inputs' rendered text sits in the child's scope (`CallWorkflow::given()`, `CallWorkflow.php:144-156`).
- **Set variable** stores the rendered text in its row output and the run scope (`SetVariable.php:117-120`). **Get data** stores `match / rules / sort / max_id / as_of` in its output and scope (`GetData.php:154-168`); rule values are fixed values typed by the admin, also in the row's input (config). Condition and Switch rows hold their rule values in their input too.
- **Uninstall** deletes `_yaymatik_%` order meta on both stores (`Uninstaller.php:63-67`). A block checkout field saves as `_wc_other/<namespace>/<name>`, which the pattern misses.
- **Index writes.** Every scope / input / output / error write calls `RunStore::index_emails()` (9 call sites); `emails_in()` / `json_emails()` (`RunStore.php:782-821`) collect emails and claim keys only.

## Approach

### C1 Schema (DB 14): one table, consent per channel
Keep `unsubscribes` (the name stays; renaming a table on 1.0 sites buys nothing). Add:

| Column | Type | 1.0 rows read as |
|---|---|---|
| `channel` | `varchar(20) NOT NULL DEFAULT 'email'` | `email` |
| `status` | `varchar(20) NOT NULL DEFAULT 'unsubscribed'` (`unsubscribed` \| `subscribed`) | `unsubscribed` |
| `source` | `varchar(20) NOT NULL DEFAULT ''` (`link`, `checkout`, `account`, `workflow`; `''` = before 1.1, the link) | `''` |
| `updated_at` | `datetime NULL` | null (read `created_at`) |

New `UNIQUE KEY email_channel (email,channel)`; drop `email`. The defaults make 1.0 rows right without an UPDATE. `install()`: dbDelta adds the columns and `email_channel`; then `drop_index( UNSUBSCRIBES, 'email' )`; then **check**: the four columns exist, `email_channel` exists and `email` is gone (`SHOW INDEX`), else log and keep the old version, as the column check does today. Without that check a leftover `email` key makes the second channel's insert a silent duplicate. `CONSENT_SINCE = 14`, `consent_ready()` as `tags_ready()` (`>=`).

The class becomes `ConsentStore` (table constant unchanged): `status( $email, $channel = 'email' ): ?string` (null = no row; **throws `ConsentUnavailable`** when not ready or the query fails), `unsubscribe( $email, $source )`, `subscribe( $email, $source, $lift )` (both upserts; `false` when not ready or the write failed), `find( $email )` (every channel's row, for export), `delete_subscribed( $email )`. One `Consent` service on top: `marketing_block( $email ): ?string` (null = may send, else the Skipped reason; throws as above) and `unsubscribe( $email, $source )` (the store write plus `Cancellation::carts()`, moved out of `UnsubscribePage::unsubscribe()`).

**Compared with a new `consents` table plus a copy:** the copy must be idempotent, survive a load that dies halfway, and readers would need to read both tables during the install window; the uninstaller, lifecycle check and privacy code would list one more table. Same result on 1.0 sites, more ways to lose a row. Rejected.

**What 1.0 sites see:** every unsubscribe still blocks (`email`, `unsubscribed`); opt-in off; no workflow transactional; mail, links and headers as before.

### C2 Fail closed, then retry
- A consent read that throws `ConsentUnavailable`, or `consent_ready()` false (another load is installing: `maybe_install()` returns on its lock and new code runs on the old schema), never sends and never reads as "no record".
- **It always retries, whatever the step's Retries setting.** Any step that meets it (Send email and extension email actions through `EmailDelivery`, a Condition or Switch reading `customer.unsubscribed` / `customer.subscribed`, the Unsubscribe action) ends with a new `StepResult::unavailable( 'Couldn't check the customer's email consent.' )`. The Executor catches `ConsentUnavailable` from any step and turns it into that result, so no step can read it as false. Such a result retries on its own fixed delays, `CONSENT_BACKOFF` 2, 5, 15 minutes, while the row's `attempt` ≤ 3, ignoring `retryable()` and the node's `retries`; then the step is Failed and the run replayable. The row's `attempt` is the one counter: a send failure after consent retries still retries while `attempt` ≤ the node's `retries`, as today. A test run never retries (fails at once, as now); with no queue the step fails at once.
- `CartTrigger::skip_reason()`: a failed read is a skip reason ("Couldn't check the shopper's email consent."), so `claim()` refuses and no series starts; `series_at` stays empty, so the next abandon tries again (a claim is per event, not a step, so it has no retry). `stop_reason()`: a failed read returns null (a slice must not cancel on a blip); delivery fails closed anyway.
- Unsubscribe page: POST writes or shows the error state ("We couldn't unsubscribe you just now", 500); never "You're unsubscribed" for an unsaved row. GET reads the state; a failed read shows the confirm button (harmless).
- Erase: a failed consent read or delete is `items_retained` with a message, as tags.

### C3 Opt-in mode
- Settings `marketing_opt_in` (bool, false) and `opt_in_label` (text; empty = "Email me news and offers"; up to 1,000 chars as `unsubscribe_text`). In **Settings › Emails**: a switch "Only email customers who opted in" and the checkbox text. Turning the switch on opens a dialog that lists what it blocks: active workflows that email customers and are not transactional-only (the `Handovers` capability scan: an `EmailStep` with audience customer), cart workflows ("Cart reminders reach only shoppers who opted in on an earlier order"), and the number of opted-in addresses ("0 customers have opted in so far"). REST `GET /settings/opt-in-impact`.
- **Marketing** = every customer-audience email step (core and extension) in a workflow that is not transactional-only.
- **Who opt-in applies to.** The opt-in check applies only when the recipient is **the run's customer**; the unsubscribe check applies to every customer-audience recipient, as today. `EmailDelivery` tells them apart by address, not by how `To` was written: after rendering, it compares the normalized recipient with the normalized `customer.email` in the step's scope (the billing email; inside a For each over orders or customers, the loop item's customer, as Loop actions resolve it). Equal → the customer: unsubscribe and opt-in. Different, or the run has no customer (an Interval run outside a loop) → a fixed address typed in `To` (a partner, a supplier): unsubscribe only. If `customer.email` can't be read (a deleted customer), the recipient counts as the customer (strict). An extension email action is treated the same way: recipient `'customer'` renders `{{ customer.email }}` and is always the customer; a recipient from its own setting goes through the same comparison. The opt-in dialog and the Send email **To** help both say "Use Send internal email for staff and partners."
- **Checkbox.** Shown only while the mode is on. Classic: printed at `woocommerce_review_order_before_submit`, read in `woocommerce_checkout_order_created` (inside WooCommerce's nonce-checked processing). Block: `woocommerce_register_additional_checkout_field` `yaymatik/marketing-opt-in`, type checkbox, **location `order`** (a `contact` field is saved to the customer and prefilled, so it would be pre-ticked next time), read in `woocommerce_store_api_checkout_order_processed`. Registered on `init` from `Consent`'s own boot, **whether cart tracking is on or off**.
- **Order meta, both checkouts.** The block field saves `_wc_other/yaymatik/marketing-opt-in` itself; the classic checkout saves **the same key and value shape** (ticked / not ticked, as the block stores a checkbox) on every order placed while the mode is on, so every such order records its tick. The order screen shows it **read-only** in the order details ("Marketing emails: opted in at checkout" / "not ticked"); orders from before the mode have no line. If WooCommerce 11 renders the `order`-location field as an editable input on the admin order screen, that input is removed (the CP checks WooCommerce's admin rendering and names the hook); an admin edit could never write consent anyway, as consent rows come only from the checkout hooks, the page and the action.
- **Writes** (only when ticked; not ticked = no change, never a withdrawal):
  - An account (logged in at checkout): its `user_email` → `subscribed`, source `checkout`, **lifting** an unsubscribe of that address (its own address).
  - The order's billing email, when not the account's `user_email`, or for a guest: `subscribed` only if the address has no row or a `subscribed` one; **an `unsubscribed` row stays** (anyone can type an address).
- **Opting in later.** A later order's checkbox, and **"Subscribe again"** on the unsubscribe page's done state (the signed link proves the address; nonce button, source `link`, lifts the unsubscribe). My account is left out: it is its own form, nonce and save path, and a customer with an account opts in on their next order.
- **Delivery** (opt-in on, not transactional): `unsubscribed` → Skipped "The customer unsubscribed from these emails." (as today); no row or not `subscribed` → Skipped "The customer hasn't opted in to marketing emails.". Off: only `unsubscribed` blocks, as today.
- `customer.subscribed` (boolean, "Customer opted in to marketing emails", channel email, billing email as `unsubscribed`). Needed because a template makes a coupon before its email: with opt-in on, a guard on `unsubscribed` alone makes coupons for customers who then get no email. The five templates gain the guard in plan 10 (template registry); this plan adds the field and the dialog says so.

### C4 Cart claim with opt-in on
`CartTrigger::skip_reason()` asks `Consent::marketing_block()` (one read covers unsubscribe and opt-in), so a refused cart records Skipped runs with the reason and **starts no series** (no coupon, no 7-day block on the email). `stop_reason()` asks it too: turning the mode on stops series already running for shoppers who never opted in. **A guest cart with no earlier order has no consent:** with the mode on it is skipped every abandon ("The shopper hasn't opted in to marketing emails."); the checkbox is submitted only with an order, so there is nothing to read at capture. The dialog says so. Cart workflows are always marketing (C5).

### C5 Transactional-only workflows
- `workflows.settings.transactional` (bool, default false): `WorkflowSettings::read()` gains it, `with_transactional()`; `Validator::prepare_changes()` accepts `settings.transactional` beside `runLimit`. Applies at once, like the run limit: a waiting run reads the flag when it resumes.
- **Refused on cart triggers** (`CartTrigger`: its claim runs once per event for every workflow, so one transactional workflow would make the claim skip consent for all): `Validator` error `transactionalCart` on the live graph and the draft; the settings PATCH is refused (400) when either graph has a cart trigger; Activate / Apply refuse a draft that moves a transactional workflow to a cart trigger.
- **Runtime.** The Executor puts the flag on the `Scope` (`set_transactional()`), read with the workflow it already loads per slice. `EmailDelivery` skips the consent read and passes no link: no footer, no List-Unsubscribe; an extension's `unsubscribe_url()` is `''` and core adds no footer.
- **Preview / Send test match.** The preview routes read the workflow's stored flag. `EmailStep::compose_email()` gets its mode explicitly (`preview`, `test`, `send`) and the link separately, so a transactional Preview keeps sample data and shows no link (internal interface; `SendEmail`, `SendInternalEmail`, `ExtensionEmailAction`).
- **UI.** On the workflow Overview, beside **Run limit**: a switch "Transactional emails only" with the risk line "Customers who unsubscribed or didn't opt in still get this workflow's emails, with no unsubscribe link. Use it only for order and account messages, never for offers." Off for cart triggers, with the reason.
- **Test runs unchanged:** a test of a transactional workflow sends nothing, as every test.

### C6 Unsubscribe action
- `unsubscribe_customer` ("Unsubscribe customer", category `customer`, needs `customer`): `Consent::unsubscribe( customer.email, 'workflow' )` on channel email (billing email, the address workflow emails go to), cancelling the address's waiting cart runs. Output `changed` (false when already unsubscribed). No settings: one channel in 1.1.
- `has_effects()` true. `precheck()`: no customer email → Skipped "The customer has no email address."; not ready or a failed write → `unavailable` (C2). A test run writes nothing. Free, in `WoocommerceModule` beside the tag actions; TS step folder with no custom form.
- **Template 8** (`dev/ecosystem/yaysmtp`): after Add customer tag, `unsubscribe_customer`, behind the same `api_version() >= 1.1` gate; its "before" line changes to say the address gets no marketing email.
- **No Subscribe action in 1.1:** consent must come from the person; a step would let any workflow opt people in without asking (and lift nothing it can prove). Left out.

### C7 Readers after this plan

| Reader | Channel / status it reads | Does |
|---|---|---|
| `EmailDelivery::deliver()` | email; `unsubscribed` for every customer-audience recipient, `subscribed` when opt-in on and the recipient is the run's customer | C3 delivery; transactional skips it; throws → `unavailable`, fixed retries (C2) |
| `CartTrigger::skip_reason()` / `stop_reason()` | email; as delivery | C4 |
| `customer.unsubscribed` | email; `unsubscribed` | boolean as in 1.0; throws on failure (C2 retry) |
| `customer.subscribed` (new) | email; `subscribed` | boolean; throws on failure (C2 retry) |
| `UnsubscribePage` | email; `unsubscribed` | done state iff `unsubscribed`; upsert; Subscribe again |
| Unsubscribe action | email | upsert `unsubscribed` |
| Checkout capture | email | C3 writes |
| `PersonalData` export / erase | every channel | C8 |
| Opt-in impact route | email; `subscribed` | count |
| Order screen | order meta, not the table | read-only tick line (C3) |
| `Uninstaller` | — | drops the table as today; plus the opt-in order meta (C8) |

### C8 Consent in export, erase and uninstall
- Export: one item per row: channel, status, source, created and updated dates.
- Erase: `unsubscribed` rows are kept (the store must keep honouring them; message as today); `subscribed` rows are deleted (counted as removed). A failed read or delete is retained with a message.
- The order meta `_wc_other/yaymatik/marketing-opt-in` (block and classic, C3) is order data: it stays with the order and follows WooCommerce's own order eraser setting, like the billing fields. `YAYMATIK_REMOVE_ALL_DATA` uninstall deletes that exact meta key on both order stores beside `_yaymatik_%`.
- Policy text: one paragraph on the checkbox and what is kept.

### P1 Ref keys in the privacy index
`emails_in()` also collects **ref keys**: a `__ref` of type `order`, `cart` or `review` gives `type:id`; a `customer` ref gives its id (`order:N` or `user:N`); an `__item` value of those shapes as it is. Same table and column (`run_emails.email`, 190 chars; a ref key holds no `@`, so it never meets an email). Every existing write path indexes them; nothing else changes.

### P1b Whose keys
The person's keys are strict, as tags (T9): `user:N` only for the account whose `user_email` is the address (`get_user_by( 'email' )`); `order:N` for orders whose billing email is the address; `cart:N` for carts with that email; `review:N` for reviews with that author email or by that account. **Never an account found only by its billing email.** `PersonSubjects` splits:
- `for_email()` — the strict set: export (finished and waiting runs by subject, and by ref key) and every ref-key lookup in erase.
- `waiting_for_email()` — the strict set plus accounts found by billing email and their reviews, used **only** to match waiting runs by subject in erase, as today. It stays because those runs send to the address: a welcome or review run for an account whose billing email is the address mails the requester when it wakes, and stopping mail to the address is what the request asks. It is safe there because it exports nothing, blanks nothing of the account (anonymize replaces only the requester's address string), and only cancels mail that would have gone to the requester.

Export stops listing runs of billing-email-only accounts: a change from 1.0, where `for_export` used the wide set (Research).

### P2 Erase paging through index rows
`about()` matches the person's strict keys of those shapes **through the index** for finished runs too; the waiting set keeps matching waiting runs directly by subject (a 1.0 waiting run has no ref rows). `anonymize()` deletes the index rows of the keys it used for each run it handled, so the next page doesn't find them: erase ends. Module subjects (`privacy_subjects`) keep matching waiting runs by subject only, as today.

### P3 Set variable text and rule values
In each run erase handles, it also blanks, as `[deleted]`: Set variable **text** values (row output and `scope.steps.<id>.value`), and string rule values of any `rules` list in a row's input or output (Condition, Switch cases, Get data, and the Get data descriptor in scope). Numbers, money, yes/no, dates and keys stay. The walker is one function over `rules` / groups, so v1.2 segments reuse it. Rule values typed in the workflow's graph stay: the graph is the admin's configuration, not a record about the person.

### P4 Loop rows
A run "covers others" when the person's link to it comes only from loop rows (its subject is not one of the person's, and it has body rows). In such a run erase blanks only the rows whose `__item` is one of the person's ref keys, and a body step's value in `runs.scope` only when that step's last row (highest id) is the person's. Waiting runs that cover others are **not cancelled**: the person's finished rows are blanked, the run goes on, and erase reports "A workflow run about several customers is waiting; erase again after it ends." (later passes may still act on the person's order if WooCommerce keeps it, as any new run would). A run about the person alone is handled as today.

**Over-erase in the person's own run.** In a run whose subject is the person's (an Order paid run for their order with a For each over Get orders inside it), erase blanks every row, loop rows about other people included. That loses some history about others and never leaves the person's data behind; it is accepted (privacy-safe) and documented in the decisions doc, not narrowed.

### P5 Call workflow children
`Dispatcher::call()` takes the keys the child is about and indexes them on the child when it starts: the caller's loop item key when the Call is in a loop body, else the caller's trigger ref keys. One Interval run over 500 orders gives 500 children, each linked to its own order. Erase finds a child through those rows and blanks its text inputs (Called by trigger facts of type text, in `scope`) and, through P3, its own Set variable / rule values. Email inputs are already found as emails. `root_run_id` is not used (one root covers every child).

### P6 No backfill
1.0 has no Set variable, loops or Call workflow; its runs hold whole emails (indexed) and refs to orders whose waiting runs are found by subject as today. Nothing to backfill. **1.1 dev data** written before this plan lacks ref rows: its finished order runs, loop rows and Call children are not found by erase. Dev sites reset (`./run.sh reset-data`); this is noted in the PR text.

### E Extension API (MINOR, 1.1.0, before it ships)
- Core action `unsubscribe_customer` and data key `customer.subscribed` in §12 and `extension-api-core.md` (`./run.sh extension-core`, `CoreStepsTest`).
- §5.5: an email action's send passes the consent check: unsubscribe for every recipient, opt-in (when on) when the recipient is the run's customer (C3); a consent read failure retries (C2). In a transactional-only workflow it skips the check, `unsubscribe_url()` is `''` and core adds no footer or List-Unsubscribe. No new declaration key: the workflow decides, not the action.
- No new public class or method: `SurfaceTest` is unchanged. §16 changelog lists the core action and data key.

## Checkpoints
`check-consent.{sh,php}` (`--wp-env`, in `check-all`'s wp-env-only list, cleans up in a trap / `finally`) is created in CP1; every CP adds its cases and runs on posts and HPOS. Every privacy case has **two people in one run**. `/code-review high` on every Risk 3 CP (fix, commit `fix:`, go on).

Consent:
1. ✅ **Schema DB 14, `ConsentStore`, `Consent`, fail closed** (7fda39eb, test ad20b2f0) — Risk 3 — columns, `email_channel`, `drop_index` + check before the version is saved, `consent_ready()`; every reader moved to the store; `add()` → upsert; fail closed in delivery, cart claim and stop, conditions, page. PHPUnit: `SchemaTest` (14, the key swap: old key gone, two channels kept; install keeps 13 when the old key survives or a column is missing), store per method incl. upsert over `subscribed`, not ready and query error throw, each reader's not-ready / error path (claim refuses with the reason, stop returns null, page error state), `UnsubscribePageTest`. **C2 retries**, for a Send email step with Retries 0 and with Retries 5, and for a Condition on `customer.unsubscribed`: `unavailable` retries at 2, 5, 15 minutes (fake clock), then Failed and replayable; consent back mid-way → sent once; a send failure after a consent retry still follows the node's Retries; a test run fails at once; no queue fails at once. `check-consent`: the 1.0 shape built by hand then installed (rows read `email` / `unsubscribed`), a second channel row inserted, a simulated install (`yaymatik_db_installing` set, `db_version` 13): an order email waits for a retry and is not sent, then sends after the install finishes and the retry runs; the page POST shows the error.
2. ✅ **Unsubscribe action, template 8** (3cf60d25, fix 4eb1e802) — Risk 2 — action, module line, TS step folder and registry line, `meta-fixture`, yaysmtp template. PHPUnit: changed true / false, no email, not ready, test run writes nothing, cart runs of the address cancelled, For each over customers. vitest: parity. `check-consent`: the action on an account and a guest; `check-ecosystem` (1.1 and stubbed 1.0).
3. ✅ **Transactional-only workflows** (ecb3a6cc, fixes 658ca06c, e2664ffc) — Risk 3 — `WorkflowSettings`, `Validator` (`transactionalCart`, settings key), PATCH, Activate / Apply, `Scope`, Executor, `EmailDelivery`, `compose_email()` mode, preview routes, Overview switch. PHPUnit: an unsubscribed address gets a transactional email with no footer, no List-Unsubscribe and an extension `unsubscribe_url()` of `''`; a marketing one is skipped; Preview and Send test match; cart trigger refused on PATCH, Activate and Apply; a waiting run reads the new flag on resume; a test run sends nothing. vitest: switch, risk line, cart refusal. `check-consent`: an order email to an unsubscribed address, both ways.
4. ✅ **Opt-in capture** (dd1180bf, fix 46255f65) — Risk 3 — settings keys, classic and block checkbox, writes and the account / guest rules, the classic order meta and the read-only order screen line, Subscribe again, hooks registered with cart tracking off. PHPUnit: every write rule (account lifts its own, guest never lifts, billing ≠ account email, not ticked = no change, not ready = no write and logged, never blocks the order); classic saves the block's meta key and value shape, ticked and not. `check-consent`: a real classic checkout POST and a Store API checkout (`/wc/store/v1/checkout` with `additional_fields`), guest and account, ticked and not, cart tracking on and off, HPOS and posts; both orders carry the same meta; the order screen HTML shows the line and no editable input for it; the block field is not prefilled on a second checkout.
5. **Opt-in enforcement** — Risk 3 — delivery (customer vs fixed recipient), cart claim and stop, `customer.subscribed`, impact route, Settings switch, dialog and label field, the Send email **To** help line, `meta-fixture`. PHPUnit: the delivery table (mode × status × transactional × audience × recipient: the customer, a fixed address, a fixed address equal to the customer's, no customer in the run, a loop item's customer, unreadable customer × core and extension email action incl. extension recipient `'customer'` and a setting); the cart claim refuses with no series, no coupon and the Skipped runs; stop cancels a running series when the mode turns on; a guest cart with no order is skipped. vitest: dialog lists, count, label field, "Use Send internal email for staff and partners" in the dialog and the To help. `check-consent`: a cart abandoned by an opted-in and a not-opted-in shopper with the mode on (one series, one Skipped).
6. **Consent export, erase, uninstall** — Risk 3 — export items, erase keeps `unsubscribed` and deletes `subscribed`, order meta on remove-all uninstall, policy text. PHPUnit: both statuses, a failed read retained, `UninstallerTest`. `check-consent`: WordPress's export and erase tools; the order meta on both stores after a remove-all uninstall.

Privacy:
7. **Ref keys in the index, strict keys, erase paging** — Risk 3 — P1, P1b, P2. PHPUnit: extractor shapes (order, cart, review, customer by order and by user, `__item`; no product or coupon); `PersonSubjects` strict and waiting sets; **two accounts, A with `user_email` = the address and B with only its billing email = the address: A's finished and waiting runs are exported and erased; B's finished runs are neither exported nor erased (no row blanked, no ref row deleted), and B's waiting run that mails the address is cancelled with only the address replaced**; `about()` SQL; anonymize deletes the used ref rows; a person with 120 finished order runs erases in three pages and ends; two people's orders in one run: the other's ref row stays; test runs found and erased; `started_by` untouched. `check-consent` and `check-privacy-index` (index never finds less than the old scan + the ref rows equal the refs).
8. **Set variable text and rule values** — Risk 3 — P3. PHPUnit: text blanked in row and scope, numbers kept; Condition, Switch, Get data values and the descriptor blanked; a run about two people (an order run whose Get data filters name the other): both found, each erase blanks. `check-consent`: an order run with Set variable `Contact {{ customer.full_name }}` erased by billing email.
9. **Loop rows** — Risk 3 — P4. PHPUnit: Get orders → For each over two people's orders with Set variable: erase of one blanks only its rows and the scope value only when its row is last; a waiting loop covering others is not cancelled and reports retained; a run about one person alone is cancelled as today; a run whose subject is the person's blanks the other person's loop rows too (over-erase). `check-consent`: the same on a real Interval run (posts and HPOS).
10. **Call workflow children** — Risk 3 — P5. PHPUnit: a Call in a loop over two people's orders: each child indexed with its own item; a Call outside a loop indexed with the trigger refs; erase of one blanks only its child's text inputs; a replayed Call starts no child and indexes nothing twice. `check-consent`: a real chain.
11. **Extension API, docs, upgrade, summary** — Risk 2 — E; `docs/workflow-core-design.md`, decisions "CN. Consent" (C1–C8, P1–P6 and the rejected options), SV / QG / LA / CW cost lines updated, `extension-api.md` §5.5 / §12 / §16, roadmap lines, `./run.sh extension-core`, `CoreStepsTest`, `meta-fixture`. `check-upgrade` from `/Users/imac/yaymatik-submitted/` (Lite→Lite, Pro→Pro, Lite→Pro; DB 8 → 14) with unsubscribes rows: rows read `email` / `unsubscribed`, the old key gone, a second channel insertable, opt-in off, workflows not transactional, waiting runs resume; and 13 → 14 from a develop b270b83 build. Then `test:php`, `test:php:lite`, `pnpm test`, `test:lite`, lint, `lint:php`, build, `check-lite-zip`, `check-edition`, `check-privacy-index`, `check-all --wp-env`; `consent-summary.md`; PR text `.claude/local/plans/dev/consent-pr.md`; README row 9b ✅ with the last code hash.

## Jack's browser steps (wp-env, `http://localhost:8910`; Pro or Lite)
Labels marked * are fixed by this plan; /wdev replaces them with the built text before handing over. Mail goes to **Tools → Mail log** (the dev mail log). Use an order store, then repeat steps 5, 9 and 13–18 on the other one (**WooCommerce → Settings → Advanced → Features**).

Setup
1. **WooCommerce → Settings → Payments**: turn on **Cash on delivery**, save.
2. **Pages → Checkout → Edit**: the page holds the **Checkout** block (List view shows "Checkout"). If it holds the `[woocommerce_checkout]` shortcode, delete it, add the **Checkout** block, **Save**.
3. **Users → Add New User**: username `optacct`, email `optacct@consent.test`, role **Customer**, set a password you note, **Add New User**.
4. Open `http://localhost:8910/wp-admin/admin.php?page=yaymatik`, **Create workflow**, from scratch: trigger **Order paid**, action **Send email** (To left as `{{ customer.email }}`, subject `Thanks`, message `Hello`). Name it `Consent A`, **Save**, **Activate**.

Unsubscribe, as in 1.0
5. **WooCommerce → Orders → Add order**, billing email `optout@consent.test`, status **Processing**, **Create**. In **Tools → Mail log** open the mail: it has an **Unsubscribe** link at the bottom. Open the link in a private window, click **Unsubscribe**: "You're unsubscribed".
6. On the same page expect **Subscribe again***. Click it: expect "You're subscribed again"* (copy as built). Open the email's link again, click **Unsubscribe** again.
7. **Add order** for `optout@consent.test`, Processing. Open `Consent A` › runs: the email step is Skipped, "The customer unsubscribed from these emails."
8. **Add order**, customer `optacct` (billing email `optacct@consent.test`), Processing. Open its mail in **Tools → Mail log**, follow **Unsubscribe**, click **Unsubscribe**.

Transactional-only
9. Open `Consent A`'s overview. Next to **Run limit**, switch on **Transactional emails only***; read the risk line; confirm. **Add order** for `optout@consent.test`, Processing: the mail is in **Tools → Mail log** with no Unsubscribe link, and its headers have no `List-Unsubscribe`.
10. Open `Consent A` in the editor, click the Send email step, **Preview**: no Unsubscribe link. Switch **Transactional emails only*** off on the overview; Preview shows the link again.
11. **Create workflow**, from scratch, trigger **Cart abandoned**, name it `Consent cart`, **Save**. On its overview the switch is off and disabled, with the reason.

Opt-in mode
12. **Settings › Emails**: switch on **Only email customers who opted in***. The dialog lists `Consent A`, says 0 customers have opted in and "Use Send internal email for staff and partners"*. Confirm, **Save changes**.
13. In the private window (logged out) add a product to the cart, go to **Checkout**: the checkbox **Email me news and offers*** is unticked. Place the order as guest `optin@consent.test` **with** the box ticked (**Cash on delivery**), then another as `nooptin@consent.test` without it. Cash on delivery orders start Processing; mark any that reads On hold as Processing. `optin@`'s mail is in the Mail log; `nooptin@`'s run is Skipped "The customer hasn't opted in to marketing emails."*.
14. Open the `optin@` order in wp-admin: the order details read "Marketing emails: opted in at checkout"* and it can't be edited; the `nooptin@` order reads "not ticked"*.
15. Guest checkout as `optout@consent.test` with the box ticked, mark Processing: still Skipped "The customer unsubscribed from these emails." (a guest tick never lifts an unsubscribe).
16. In the private window log in as `optacct`. Check out with the box ticked; mark the order Processing: its mail is in the Mail log (an account lifts its own unsubscribe). Go to **Checkout** again: the box is unticked.
17. **Pages → Checkout → Edit**: replace the Checkout block with a Shortcode block `[woocommerce_checkout]`, **Save**. Repeat step 13 for `optin-classic@consent.test` (ticked); step 14 shows the same line on its order. Put the **Checkout** block back, **Save**.
18. **Settings › Cart tracking** off, **Save changes**; repeat step 13 for `optin-off@consent.test` (ticked): its mail arrives. Cart tracking back on.
19. Open `Consent A` in the editor, click Send email: the **To** help reads "Use Send internal email for staff and partners"*. Change To to `partner@consent.test`, **Save**, **Apply**. Guest order as `nooptin@consent.test` again, Processing: the mail to `partner@consent.test` is in the Mail log (a fixed address isn't held back by opt-in). Set To back to `{{ customer.email }}`, **Save**, **Apply**.

Unsubscribe action
20. With the YaySMTP scaffold loaded, **Browse templates**, plugin filter YaySMTP, use **Email bounced → tag the customer**: the chain ends with **Unsubscribe customer***. **Activate**. Run `./run.sh ecosystem-fire yaysmtp_email_bounced --wp-env` with email `optin@consent.test`: the run shows Add customer tag and Unsubscribe customer Completed. Guest order as `optin@consent.test`, Processing: `Consent A`'s email is Skipped.
21. **Test run** the template workflow: Unsubscribe customer shows held back, nothing written.

Privacy
22. **Create workflow** `Consent B`: trigger **Manual**, **Get orders** (no filter), **For each** over its orders, inside **Set variable** (Text, `Contact {{ customer.full_name }}`). **Save**, **Activate**, **Run now**. **Tools → Export Personal Data** for `optin-classic@consent.test`: a consent item (email, subscribed, checkout) and the run.
23. **Tools → Erase Personal Data** for `optin-classic@consent.test`: finishes with no "could not be erased" line. In `Consent B`'s run, the item for `optin-classic@`'s order shows `[deleted]`; the item for `nooptin@`'s order still shows the name. Erase again: nothing left to do, no error.
24. Erase `optout@consent.test`: the message says the unsubscribe record is kept; a new order for it is still Skipped.

Cleanup
25. **Settings › Emails**: opt-in off, **Save changes**. Delete the workflows `Consent A`, `Consent B`, `Consent cart` and the template workflow. **Users**: delete `optacct` (delete its content). **WooCommerce → Orders**: trash the `@consent.test` orders. `./run.sh reset-data --wp-env` if you want the consent rows gone.

## Risks for code review
The key swap (dbDelta adds, `drop_index` drops, the check sees both before the version is saved; MySQL and MariaDB `SHOW INDEX`); every reader through the store (a leftover `INSERT IGNORE` or `has()`), and the upsert never turning `unsubscribed` into `subscribed` except the account's own address and the signed page; fail closed in all five readers, incl. the claim leaving `series_at` empty; the `unavailable` retry path ignoring `retryable()` and Retries but never running in a test, and the shared `attempt` counter; the customer-vs-fixed recipient comparison (normalization, loop item customer, unreadable customer = strict); strict person keys everywhere except the waiting-run subject match, and export no longer using the wide set; classic meta equal to the block's and no editable admin input; `consent_ready()` as `>=`; the checkout hooks never failing an order (wrap and log), registered with tracking off, block field location `order`; the classic read inside WooCommerce's nonce; transactional refused on cart triggers on every path that can join the two (settings PATCH, save, Activate, Apply); the flag read per slice; `compose_email()` mode change in three implementations and Preview / Send test; the ref-key extractor matching what erase deletes (else erase loops again); loop and Call blanking only the person's rows; waiting runs that cover others never cancelled, a person's own still cancelled; `/code-review high` per Risk 3 CP.

## Out of Scope
Channels other than email (SMS, push: v1.2 connectors); My account consent box; a Subscribe action; double opt-in (a confirmation email); importing consent; consent in Get customers filters and segments (v1.2, the table is queryable by `email_channel`); guards in the five existing templates (plan 10); a per-action transactional flag; Condition rule values in workflow graphs; backfilling ref rows; `YayMatik::may_email_marketing( $email )` for a plugin's own marketing mail (a MINOR to add when a product plugin asks for it).

## Decisions
Reviewed by Jack (Dec 22): 1–11 approved, 12 changed; 13–16 added from the review.
1. **C1** keep `unsubscribes`, add columns, swap the key; class renamed `ConsentStore`. Rejected: a new table plus a copy.
2. **C2** fail closed everywhere. *Revised in review:* a consent failure always retries on its own delays (2, 5, 15 minutes), whatever the step's Retries, then Failed and replayable.
3. **C3** one setting for the mode, the checkbox only while it is on. Rejected: a separate "show checkbox" setting to collect consent before enforcing (a store that wants that turns the mode on and accepts a quiet period; the dialog shows the count).
4. **C3** opting in later: a later order and "Subscribe again" on the unsubscribe page; no My account box.
5. **C3** add `customer.subscribed`; template guards wait for plan 10.
6. **C4** a guest cart with no earlier opt-in is skipped with opt-in on; nothing read at email capture.
7. **C5** settings `transactional`, applies at once; refused on cart triggers; Overview switch.
8. **C6** `unsubscribe_customer` with no settings; no Subscribe action in 1.1.
9. **C8** keep `unsubscribed`, delete `subscribed`; the block field's order meta stays with the order and goes only on remove-all uninstall.
10. **P3** blank string values in every `rules` list (Condition, Switch, Get data), not only Get data.
11. **P4** waiting runs that cover others are not cancelled; erase reports them retained.
12. **E** *Changed in review:* no `YayMatik::may_email_marketing()` in 1.1 (no real caller; no code for later). Out of scope.
13. **P1b** (review) strict person keys as tags T9; the billing-email account lookup stays only for cancelling waiting runs that mail the address; export no longer lists those accounts' runs.
14. **C3** (review) opt-in applies to the run's customer, told apart by comparing the rendered recipient with `customer.email`; unsubscribe applies to every customer-audience recipient.
15. **C3** (review) classic saves the block field's meta key; the order screen shows the tick read-only.
16. **P4** (review) a run whose subject is the person's is blanked whole, other people's loop rows included (over-erase, documented).

## Deviations
- CP1: `Consent::delivery_block( $status )` (customer wording, for delivery) beside `marketing_block( $email )` (shopper wording, for the cart claim); the plan named one method for both.
- CP1 (review): a consent failure past its three tries (2, 5, 15 minutes) still retries while the row's `attempt` ≤ the node's Retries, on the step backoff; Retries 0 fails at attempt 4 as planned.
- CP1 (review): consent reads go through `$wpdb->query()` (false = failed), so a query a filter drops or a lost connection fails closed too; an export that can't read consent returns a `WP_Error` (WordPress reports it failed; run again).
- CP1 (review): `CartTrigger::claim()` keeps its refusal reason for the Dispatcher's `skip_reason()` right after, so a second consent read can't lose the Skipped runs.
- CP2: `docs/extension-api-core.md` and its fixture regenerated with the action (CoreStepsTest needs them); §12 prose stays in CP11.
- CP3: `compose_email( $config, $values, $mode, $unsubscribe )`: the mode (`EmailStep::MODE_PREVIEW` / `MODE_TEST` / `MODE_SEND`) and the link are separate arguments, the link `''` for none; a test run composes in `MODE_SEND` (the extension's `is_test()` reads the scope). `EmailPreview::render()` / `send_test()` take the flag as a last argument.
- CP3: the PATCH refusal (400 `yaymatik_transactional_cart`) checks the body's graph, the live graph and the draft; the issue code is `transactional_cart` (server-only, kept by the editor like `cart_tracking_off`).
- CP3 (review): a run is transactional only when its workflow and every run that called it have the switch on and none began with a cart trigger (`Executor::transactional()`): closes a cart workflow calling a transactional one, and a run pinned to a cart version of a workflow switched on later.
- CP4: the checkout side is its own class, `OptIn`, booted from `YayMatik.php` beside the cart tracker, not from `Consent`. The block field registers on `woocommerce_init`, which WooCommerce requires, not on `init`. An unticked order's screen line reads "Marketing emails: not ticked at checkout". The Settings switch and label field come with CP5's dialog.
- CP4 (review): only an account that existed before this checkout lifts its own unsubscribe. One opened at checkout writes as a guest (`woocommerce_created_customer`), since anyone can open one with another person's address. The block checkout records only an order placed from a draft in this request, so paying an older order never replays its tick. The classic box sits after the billing form (`woocommerce_after_checkout_billing_form`), outside the order review that WooCommerce redraws and that would untick it. `check-consent` opens an account at checkout with an unsubscribed address on both forms. Paying an older order is covered by PHPUnit only.
- CP2 (review): an address longer than 190 characters is never stored (`ConsentStore::MAX_EMAIL`); Unsubscribe customer skips it ("This customer’s email is too long to store an unsubscribe for.").

## Reviews
- Dec 22, Jack (plan): decisions 1–11 approved, 12 dropped; strict person keys (P1b), opt-in for the run's customer only (C3), consent failures always retry (C2), classic order meta + read-only order line (C3), over-erase in the person's own run documented (P4), browser steps setup / `.test` addresses / cleanup.

## Meta
- Target branch: feature/v11-consent
- Base branch: develop (b270b83)
