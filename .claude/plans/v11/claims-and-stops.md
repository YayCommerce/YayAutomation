# Plan: v11 10b claims-and-stops

## Goal

An Order status changed workflow can start once per order; a milestone starts once per person whether they were a guest or an account first; Customer inactive can end a waiting run when the customer orders; conditions get `customer.accepts_marketing`.

## Research (develop dd4e59ab, Dec 28)

- `origin/develop` is still dd4e59ab: nothing moved.
- Claims: `Dispatcher::dispatch()` (Dispatcher.php:740) runs `matches()` and then, when `claims_per_workflow()`, `claim_subject( workflow, claim_key( $args ), claim_cooldown( $config ) )` per workflow. If the run doesn't start, it releases the claim in `finally`. `TriggerClaimStore::claim()` writes `expires_on` only when it gets one (the column may be missing during the install). `Schema::due_ready()` is `>= 21` (`DUE_SINCE = 21`, "gives `trigger_claims` its `expires_on` column").
- Release: `Worker::release_claim()` (Worker.php:221) runs only when the workflow is off at the start check. It releases if the run has no steps and the trigger claims (`claims_per_workflow()`, which takes no config) or it's a due run, by `scope.trigger.claim_key`, else by the subject. `Cancellation::cancel()` releases only due runs' claims.
- Overrides of `claims_per_workflow()`: `ReviewPosted`, `ExtensionTrigger` (`once_per: subject`), `CustomerInactive`, `CustomerMilestone`, `CustomerSession`. Overrides of `stop_reason()`: `CartTrigger` only. Test doubles in `tests/Unit/Core/Runtime/{DispatcherWorkerTest,DispatcherRunLimitTest,ExecutorTest,ConsentRetryTest}`, `tests/Unit/Extension/{DeclarationTest,FireTest}`, `tests/Unit/Pro/Workflow/Triggers/*`.
- Stop checks: `Executor::stop_reason( $run, $steps )` (static). It is called by `Worker::start()` (fresh and replayed runs, before refs load), by `Executor::slice()` **before every step** (Executor.php:239) and after a Wait, a hold or a retry pause is saved (`wait()`, `held()`, `retry_wait()`). Test runs skip it. A fresh run has `position` null; a resumed or recovered one has `position.queue`; a replay has a marker and no queue.
- `Trigger::configured( $config )` exists for facts only; `Executor::slice()` already reads the pinned trigger config (`GraphSchema::trigger( $graph['nodes'] )['data']['config']`).
- Toggle trap, confirmed: `Field::sanitize()` returns `(bool) $this->default` for a missing toggle (Field.php:475). TS `defineStep` normalize is `{ ...defaults(), ...keep(config) }`, so a missing key opens as the default. `OrderNoteAdded.skip_yaymatik` and `GenerateCoupon` already use `default( true )`. `OrderStatusChanged` has its own `sanitize()` (`! empty`) and TS `normalize`. `customer-inactive/index.tsx` has its own `normalize` (`days` only).
- Templates pass a raw config to `TemplateBuilder` (no defaults filled), so Win-back's `customer_inactive` and Review request / First order's `order_status_changed` keep reading the new keys as missing. The golden files don't change.
- Milestones: `CustomerMilestone::claim_key()` is `user:<id>`, else `TriggerClaimStore::email_key( billing email )`; `refs()` stores it as `claim_key`; `context()` calls `CustomerStats::totals( user_id, email )`, where a person is account OR billing email over paid statuses.
- Inactive: `InactiveSweep::is_last_order()` checks the latest real order by billing email and by account (`date ID DESC`, `NOT_REAL` = pending, failed, cancelled, checkout-draft), and skips an anonymized or email-less order. Both helpers are private.
- Consent: `Consent::delivery_block( $status, $opt_in )` (EmailDelivery.php:56, `$opt_in` = `OptIn::on()` and the recipient is the customer) and `Consent::marketing_block( $email )` (carts) each repeat the rule. `CustomerData` reads `ConsentStore::status()` through an injected callable; `ConsentUnavailable` thrown by a condition becomes `StepResult::unavailable` (Executor.php:882), which retries.
- Privacy: erase calls `TriggerClaimStore::delete_keys( $email )`, which removes `email:<hash>` rows only; export lists them (`find_keys`). `order:N` and `user:N` claim rows are never exported or erased.
- Extension API §12 lists config keys per core trigger; `tests/fixtures/extension-api-core.json` holds steps' config keys and data keys with their tier.

## Approach

### 1. Seams: per-config claims and stops (answers "how they reach the runtime")

Two base signatures change. Neither is Extension API: extensions declare `once_per` and never subclass `Trigger`.

| Method | Before | After |
|---|---|---|
| `Trigger::claims_per_workflow` | `(): bool` | `( array $config ): bool`, the trigger node's config |
| `Trigger::stop_reason` | `( string $subject ): ?string` | `( string $subject, array $config, bool $woke ): ?string`; `$woke` = this is the first check after the run resumed from a pause (Wait, hold, retry), a recovery or a replay |

- Overrides that take `$config` and ignore it: `ReviewPosted`, `ExtensionTrigger`, `CustomerMilestone`, `CustomerSession`. `CustomerInactive` keeps `true`. New: `OrderStatusChanged` returns `! empty( $config['once_per_order'] )`.
- `CartTrigger::stop_reason` takes both new params and ignores them: carts still check before every step, as today. New: `CustomerInactive::stop_reason`.
- Callers:
  - `Dispatcher::dispatch()`: `claims_per_workflow( $node['data']['config'] )`, the live graph's config, which it already holds.
  - `Worker::release_claim()`: no config. It releases the run's `claim_key` (§2); a run without one falls back to `claims_per_workflow( [] )` and the subject, as before.
  - `Executor::stop_reason( $run, $steps, array $config, bool $woke )`:
    - `Executor::slice()` passes the pinned config it already loads. `$woke` is true on the loop's first pass when the slice began with a stored position (`position` not empty: a queue or a replay marker), and false after that and in `wait()`, `held()` and `retry_wait()`. The slice keeps both in two private properties, like `due_checked`.
    - `Worker::start()` passes `[]` and `false`: it runs on fresh and replayed runs before the graph is read. The cart check there is unchanged, and the replay's first slice does the woke check.
- Why params, not `configured()`: `configured()` would return per-workflow clones of registry singletons that the Dispatcher, Worker and Executor would each have to build. Two explicit params are visible at every call, and only 8 internal overrides and the test doubles change. All of them change in one commit, as PHP refuses an incompatible override.

### 2. How the Worker knows a run took a claim

The run names the claim it took. After `claim_subject()` succeeds, the Dispatcher adds `claim_key` (the key it claimed) to a copy of the event's refs for that workflow's run only; refs that already carry one (milestones, due runs) keep it. The Worker releases exactly that key. A run without `claim_key` took no claim under this build: it keeps today's release, `claims_per_workflow( [] )` and the subject, which covers runs queued by 1.0 (Customer inactive, the login triggers, Review posted, extension `once_per`; Order status changed never claimed in 1.0).
- Why not the pinned version (the plan's first answer, changed in CP1 review): the Dispatcher decides from the graph it cached for the flush, while `start_run()` pins the live version it reads fresh. An Update between them would make the Worker keep a claim for a year or free another run's claim.
- What it stores: `claim_key` = `order:N` in the run's trigger scope, as milestones already do. It holds no email, so the privacy index (`email:` keys and refs only) and export / erase don't change; run detail doesn't list trigger scope keys that aren't facts or refs. Test runs never claim (`start_test` doesn't) and `Worker::start()` skips release for them.

### 3. A. Run once per order (`order_status_changed.once_per_order`)

- Field: `Field::toggle( 'once_per_order', __( 'Run once per order' ) )->help( __( 'Starts at most once for each order, even if it reaches these statuses again. Orders that started this workflow before you turned this on can start it once more; an order is remembered for a year.' ) )`. Default false, so a missing key reads as off in `Field`, in the step's own `sanitize()` (`! empty`) and in TS `normalize` (`!!config.once_per_order`).
- The claim key is the subject, `order:<id>`, per workflow, whatever the status. With several "to" statuses the first match claims it. The claim is taken after `matches()`, as today.
- Lifetime: new `Trigger::claim_days(): int`, 0 by default (never expires). `OrderStatusChanged` returns 365. The Dispatcher passes `expires_on` = store date + `claim_days()` only when `Schema::due_ready()`. Before that it passes null: a claim taken during the install window never expires, which is the claim store's existing guard (the INSERT without the column).
- Release: unchanged. A start that fails (`finally`) or a run turned off before any step (§2). `Cancellation` never releases these.
- Not on the trigger card, like `only_checkout`: `renderSummary()` prints the italic "Not set" for a `summaryValues` entry that returns `''`, so an off setting would read as missing on every workflow. The summary msgid stays as it is.
- In CP1, the stale comment in `TriggerClaimStore::claim()` ("while DB 20 installs") becomes DB 21, matching `Schema::DUE_SINCE`.

### 4. B. Milestones: one start per person, both ways

- New base `Trigger::claim_aliases( array $args ): array`, `[]` by default: other claim keys of the same person, looked at but never written. The Dispatcher calls it lazily, at most once per event, after the first workflow whose `matches()` passed. Per matched workflow it then checks `RunRepository::claimed_any( workflow_id, aliases )` (one `SELECT 1 … WHERE workflow_id = %d AND subject IN (…) LIMIT 1`). A hit means no start, no claim and no skipped run. Ordinary orders that cross nothing pay nothing.
- `CustomerMilestone::claim_aliases()`:
  - Account order: `[ email_key( billing email ) ]`. No query to build it.
  - Guest order: `user:<id>` for each id in new `CustomerStats::accounts( $email )`, the distinct `customer_id > 0` of the `shop_order` orders billed to that email **in any status**. HPOS: one query on `wc_orders` (`billing_email`). Posts: the `_billing_email` postmeta list joined to `_customer_user`, with no status filter.
  - Why any status, unlike `totals()`: `totals()` counts money, so only paid orders count. `accounts()` finds the person. A cancelled or refunded order is exactly how a person falls back below the target, so a paid-only lookup would miss the account just when it matters. Reproduced: an account reaches count 2 (one run), both orders are refunded, then two guest orders with the same email start a second run.
- A failed alias read (`CustomerStats` throws) starts nothing, and the event is logged like a failed `totals()`. A database error must not read as "no other claim" (CT D3).
- The claim key, `refs.claim_key` and release stay as in 1.0. Claims stored by 1.0 count from both sides with no migration.

### 5. C. Customer inactive: stop when the customer orders (`customer_inactive.stop_on_order`)

- Field: `Field::toggle( 'stop_on_order', __( 'Stop when the customer orders again' ) )->default( true )->help( __( 'Ends a waiting run when the customer places a new order (any status except pending payment, failed, cancelled or draft). Checked when the run resumes after a Wait. Runs already waiting keep the setting they started with.' ) )`.
- Missing key = off everywhere:
  - `CustomerInactive::sanitize()` sets `stop_on_order` to `! empty( $raw['stop_on_order'] )` after `Field::sanitize_all()`.
  - TS `normalize` sets `stop_on_order: config.stop_on_order === true`.
  - `stop_reason()` reads `! empty( $config['stop_on_order'] )` from the pinned config, never through `Field`.
  - Only a newly picked trigger gets `defaults()`, so it is on.
- Not on the trigger card, for the same reason as `once_per_order` (§3). The summary msgid stays.
- One definition of "ordered": new Pro class `Pro/Workflow/Core/Data/LastOrder` (static) with `real_statuses()` and `latest( array $person ): int` moved from `InactiveSweep`, and `newer( \WC_Order $order ): int`, the id of a real, non-anonymized order newer than `$order` by billing email or by account, else 0. "Newer" means a later `date_created`, or the same second and a higher id: a pure `is_newer( [ts, id], [ts, id] )`, PHPUnit-tested. An older latest order (the trigger order was cancelled since) is not newer. `InactiveSweep::is_last_order()` uses `latest()` and keeps its own anonymized and email-less skip.
- `CustomerInactive::stop_reason( $subject, $config, $woke )`: null unless `$woke` and the setting is on. Then it loads the trigger order (`order:N`). A gone or anonymized trigger order gives null: the next step's refs skip the run. `newer()` > 0 gives `Cancellation::customer_ordered( $id )`, "The customer placed order #%s.", so the run ends Cancelled and the run detail names the order. `wc_get_orders()` returns `[]` on a failed query, which reads as 0, so a failed read never cancels.
- Can the check be skipped for a run that never waited? Yes: a fresh run has `position` null, so `$woke` is false on every check and it costs nothing. A Customer inactive → Send email run pays 0 queries. A run with a Wait pays one check per wake, not per step.
- Replays: a replay's first slice starts with its marker, so `$woke` is true there. Replaying a failed Customer inactive run whose customer has ordered since ends it Cancelled with "The customer placed order #N." Tested in `ExecutorTest` (a replay marker with the setting on and a newer order → Cancelled with that reason; the same without a newer order → runs) and in check-winback on a real failed run.

### 6. D. `customer.accepts_marketing`

- `Consent::accepts_marketing( ?string $status, bool $opt_in ): bool` = not `UNSUBSCRIBED`, and `SUBSCRIBED` when `$opt_in`. `delivery_block()` and `marketing_block()` both decide through it and keep their messages. That makes one rule for conditions, email delivery and carts.
- `CustomerData` field `accepts_marketing` (boolean, both editions):
  - Label `Customer can receive marketing emails`.
  - Help `No when they unsubscribed. With "Only email customers who opted in" on, yes only for customers who opted in; with it off, yes for everyone else.`
  - Value: `Consent::accepts_marketing( ( $this->consent )( email ), ( $this->opt_in )() )`. New constructor callable `$opt_in`, null = `OptIn::on()`, read at the moment the field is read. A failed consent read throws `ConsentUnavailable`, as `subscribed` and `unsubscribed` do.
  - Sample `true`. No `query` key: Get customers can't filter on it.
- The label differs from "Customer opted in to marketing emails" in its verb ("can receive" vs "opted in"), and the help says how they differ.

### 7. E. Public keys, no DB change

DB stays 21. `once_per_order`, `stop_on_order` and `customer.accepts_marketing` are public in Extension API 1.1.0: §12 rows, §16 changelog, `tests/fixtures/extension-api-core.json`, `./run.sh extension-core`, `CoreStepsTest` snapshot, meta fixtures (`./run.sh meta-fixture`, Lite and Pro).

### Upgrade, and switching on a live workflow

- Runs waiting or queued at upgrade are pinned to 1.0 versions, whose configs have neither key: no claim, no release, no stop. A waiting Customer inactive run goes on even if the customer orders. Milestone claims from 1.0 keep their keys and now block from the other side too.
- Switching once per order on saves a new version. Runs queued on the old one don't release anything. An order that ran before has no claim, so its first repeat starts once more and claims; the help text says so. Switching it off leaves the claims, which expire within a year, and starts per status change again.
- Switching stop on order on applies to runs started on the new version only; the help text says so. Off → on → off on a live workflow follows each run's pinned version.
- Opening a saved 1.0 workflow on either trigger in the editor, without changing anything, makes no draft and shows no unsaved change. `normalize` adds the new key (off) to the form's initial values only, and `StepForm` calls `onChange` only when a field changes. Tested in Vitest: the editor opens a 1.0 graph on each trigger, no save request goes out, the pill doesn't show "Draft changes", and the stored config keeps no new key.
- Both trigger cards read exactly as today. Vitest: the summary of `order_status_changed` with `once_per_order` on and off, and of `customer_inactive` with `stop_on_order` on and off, equals the summary of the config without the key.

### Queries added (measured in CP5 with `$wpdb->num_queries` around one dispatch / one slice, HPOS and posts store, logged under Deviations)

| Path | When | Expected HPOS | Expected posts |
|---|---|---|---|
| Order status changed event | setting off | 0 | 0 |
| | on, matched, per workflow | 1 INSERT | 1 INSERT |
| Milestone event | no workflow matched | 0 | 0 |
| | account order, per matched workflow | 1 SELECT on `trigger_claims` | same |
| | guest order | +1 per event (`accounts()`, indexed `billing_email`) | +1 per event (unindexed `_billing_email` meta, as `totals()`) |
| Customer inactive run | fresh slice, or setting off | 0 | 0 |
| | per wake, setting on | 2 `wc_get_orders` (limit 1) + up to 1 order load + 1 load of the newer order | same, meta queries |
| Worker start check | any run | 0 (config not read) | 0 |
| Worker release | workflow off at start | +1 version read | +1 |

### What privacy erase leaves for a milestone

Erase by email deletes that email's `email:<hash>` claims, as in 1.0. The account's `user:<id>` claims stay: an account id, not the email; they go when the workflow is deleted.
- If WooCommerce anonymized the person's orders, their billing email is a placeholder. The totals for that email start from zero, and `accounts()` finds no order billed to it, in any status. A later guest crossing can start again as a new person.
- If the orders were kept, `accounts()` still finds the account through any order billed to that email, paid, cancelled or refunded, and the account's claim blocks a guest crossing, even one after refunds took the count back below the target.
- `order:N` claims of Order status changed hold no personal data and expire within a year; erase doesn't touch them.

### Which test goes red

| Break | Test |
|---|---|
| A default of true leaks into a saved workflow | PHPUnit `CustomerInactiveTest`: `sanitize( [ 'days' => 90 ] )['stop_on_order'] === false`; `stop_reason` with a config without the key, `$woke` true and a newer order gives null. Vitest `customer-inactive`: `normalize({ days: 90 }).stop_on_order === false` while `defaults().stop_on_order === true`. `ExecutorTest`: a pinned graph without the key is never cancelled. check-upgrade `claims-verify`: the 1.0 waiting run completes after a newer order |
| The claim is taken before `matches()` | `DispatcherWorkerTest`: once per order on, `to` = completed; an event to processing records no `claim_subject` call; then to completed claims and starts; a second completed is refused |
| Release by a run that didn't claim | `DispatcherWorkerTest`: R1 on a version with the setting off, R2 on one with it on that claimed → R1 releases nothing, R2 releases `order:N`; one event, two workflows (on, off) → only the first run has `claim_key` and only its claim goes; the setting differs between the cached graph and the pinned version, both ways → the Worker releases exactly what was claimed; a test run releases nothing |
| Only one direction of B fixed | `CustomerMilestoneTest` + Dispatcher test, two cases: a `user:5` claim, then a guest order whose `accounts()` gives 5 → no run; an `email:<hash>` claim, then an account order with that billing email → no run. Both with 1.0-shaped rows in check-upgrade |
| `accounts()` filtered by status | wp-cli on HPOS and posts: an account reaches count 2 (one run), both orders refunded, then two guest orders with that email → no second run; `accounts()` returns the account when its only orders billed to the email are cancelled or refunded |
| A replay skips the stop | `ExecutorTest`: a replay of a failed Customer inactive run, setting on, newer order → Cancelled, "The customer placed order #N." |
| Opening a 1.0 workflow writes the new key | Vitest editor test: no save request, no "Draft changes" |
| A setting shows on the card | Vitest: both summaries equal today's with the setting on and off |
| The alias lookup runs for ordinary orders | Dispatcher test: `claim_aliases` not called when no workflow matched |
| Pending counted as ordered | check-winback (wp-cli): a newer pending, failed, cancelled or checkout-draft order → the run goes on |
| An older order counted as ordered | PHPUnit `LastOrderTest::is_newer` (earlier second; same second lower id); check-winback: the trigger order is cancelled after the start, an older completed order exists → the run goes on |
| A newer real order missed | check-winback: a newer on-hold order (by email; then by account with another billing email) → Cancelled, "The customer placed order #N." |
| A failed read cancels | `CustomerInactiveTest` with an injected lookup returning `[]`/throwing → null |
| `accepts_marketing` ignores opt-in mode | `CustomerDataTest`: opt-in on and status null → false; on and subscribed → true; off and null → true; unsubscribed → false either way; `ConsentTest`: `delivery_block` and `marketing_block` agree with `accepts_marketing` on the same 6 cases |

## Checkpoints

1. ✅ **CP1 Seams and run once per order** (435c1693) — Risk 3 — Both signature changes and every override and test double; `claim_days()`; Dispatcher passes config and expiry (`due_ready()` guard) and names the claim in the run (`claim_key`); Worker releases that key; Executor `$config` / `$woke`; `OrderStatusChanged.once_per_order` (PHP, TS normalize; not on the card); the `TriggerClaimStore::claim()` comment DB 20 → DB 21; `Cancellation` untouched. Vitest: the card reads as today with the setting on and off; opening a 1.0 Order status changed workflow makes no draft. Tests from the table (A rows). wp-cli `check-status-flow` adds: Completed → Processing → Completed starts once with the setting on, twice off; the claim row has `expires_on` a year ahead; turned off before the first step → released. `/code-review high`.
2. ✅ **CP2 Milestone both ways** (8d38b304) — Risk 2 — `claim_aliases()`, `RunRepository::claimed_any()` (+ `DbRunRepository`, `TriggerClaimStore::any()`), `CustomerStats::accounts()` (any status; HPOS and posts), `CustomerMilestone::claim_aliases()`. Tests (B rows); wp-cli on both stores (the check that covers milestones today; `check-catalog-posts` for posts) reproducing cases 2 and 3 of the brief, and the refunded case: an account reaches count 2, both orders refunded, two guest orders with that email → no second run. `/code-review high`.
3. ✅ **CP3 Customer inactive stops** (079dd13a) — Risk 3 — `LastOrder` (moved out of `InactiveSweep`, which then uses it), `stop_on_order` (PHP sanitize, TS normalize; not on the card), `CustomerInactive::stop_reason`, `Cancellation::customer_ordered()`. Tests (C rows, the replay case); Vitest: the card reads as today with the setting on and off, opening a 1.0 Customer inactive workflow makes no draft; `check-winback` cases on HPOS and posts, a replay included; the sweep's own checks still pass. `/code-review high`.
4. ✅ **CP4 `customer.accepts_marketing`** (a3c97dfa) — Risk 2 — `Consent::accepts_marketing()`, both blocks through it, the `CustomerData` field and its `$opt_in` callable. Tests (D row); `check-consent` adds the field read with opt-in on and off. `/code-review high`.
5. ✅ **CP5 Public keys, upgrade check, measurements, docs** (7ed6d837) — Risk 2 — Extension API fixture, `extension-core`, `CoreStepsTest`, meta fixtures. `check-upgrade.php` phases `claims-seed` (on 1.0) and `claims-verify` (after):
   - All runs: an active Order status changed workflow with an order already through it.
   - Pro → Pro also seeds: a milestone (count 2) workflow with a `user:<id>` claim and an `email:<hash>` claim for one person, and a Customer inactive → Wait 1 day → Add order note run waiting.
   - After the upgrade: GET shows both settings missing and the editor normalizes them to off; a repeat status change starts again; the waiting run completes after a newer order (`finish`-style wake); a guest order and an account order of that person start nothing.
   - Three runs from `/Users/imac/yaymatik-submitted/`: Lite → Lite, Pro → Pro, Lite → Pro. Lite → Pro has no Pro triggers on 1.0, so it seeds the Order status changed part only.
   - Then measurements (table above), docs, `check-all --wp-env`, `pnpm e2e` (Docker recipe). README row 10b gets its ✅ only after Jack's browser test, not in CP5.

## Docs

- `docs/workflow-core-decisions.md`:
  - C11: claims can depend on the trigger's config (`claims_per_workflow( $config )`), can expire (`claim_days()`), and a trigger may look at other keys before claiming (`claim_aliases()`).
  - M6: a Decision line for `stop_on_order`, a Why for "off for saved workflows" and "one definition with the sweep", and the Cost line "A run doesn't stop when the customer orders during a Wait" replaced by: checked once per wake; off for workflows saved before 1.1; an order between the check and the step still gets it.
  - CT: D4 note that Order status changed repeats unless "Run once per order" (claim for a year); D5 the alias look-up, and the Cost line "a guest who later makes an account … can start twice" replaced by the remaining race (two orders of one person in two requests at once, under both keys, can both start).
  - CN: `accepts_marketing` and the one rule.
- `docs/workflow-core-design.md`: the trigger contract (signatures, `claim_days`, `claim_aliases`), the Order status changed, milestone and Customer inactive rows, `trigger_claims` `expires_on` for order claims, the customer data fields.
- `docs/extension-api.md` §12 rows (`order_status_changed` + `once_per_order`, `customer_inactive` `days`, `stop_on_order`) and §16 changelog; `docs/extension-api-core.md` regenerated.
- `.claude/plans/v11/README.md` row 10b ✅ <last code commit>, after Jack's browser test passes; `docs/ROADMAP-dev.md` rows for these backlog items ✅.

## Out of Scope

- 10c, 10d. No template changes: turning the new settings on in templates and the consent guards are 10d.
- Releasing claims on Cancellation (unsubscribe, Stop waiting runs).
- Indexing `_billing_email` on posts stores.
- A `query` column for `accepts_marketing` in Get customers.

## Decisions

A–E as settled in the brief, plus:
1. Signatures: `claims_per_workflow( array $config )`, `stop_reason( string $subject, array $config, bool $woke )`; not `configured()` clones.
2. The run names its claim in `claim_key`, written for the workflow that took it, after the claim succeeded; the Worker releases exactly that key, and a run without one keeps today's release (Jack, CP1 review).
3. Claim lifetime through `claim_days()`; null expiry before DB 21 is installed.
4. B through `claim_aliases()` + `claimed_any()`, lazily once per event after a match; a failed alias read starts nothing; a guest's accounts come from orders billed to the email in any status (Jack, Dec 28).
7. Neither setting shows on the trigger card; both summary msgids stay (Jack, Dec 28).
5. The stop check runs once per wake (`$woke`), never on a fresh run, and never on later steps of the same slice; carts unchanged.
6. "Ordered" = `LastOrder::newer()`, shared with the sweep; newer by date, then id; anonymized orders don't count.
8. Kept as they are (Jack, Dec 28):
   - The help text says "after a Wait" only, though the check also runs after a retry, a hold and a replay.
   - A run with no Wait can end Cancelled after a yield (`$woke` is true on any slice with a position).
   - An account order checks only its own billing email's claim.
   - An anonymized latest order hides an older real one after the trigger order.
   - An expired claim blocks until the daily cleanup deletes it.

## Deviations

- CP1 review: decision 2 changed from "the pinned version says whether the run claimed" to `claim_key` in the run (Jack). Reason: the Dispatcher's cached graph and the pinned version can differ after an Update during a flush. Break 3 becomes "the Worker releases by the pinned version's setting instead of `claim_key`".
- CP1 review: the "Run once per order" help text is reworded (Jack): "Starts at most once for each order, even if it reaches these statuses again. Orders that started this workflow before you turned this on can start it once more; an order is remembered for a year." The on → off → on case goes in the decisions doc: orders claimed in the first period stay claimed.
- CP1: the wp-cli once-per-order cases are in `check-catalog-triggers.php` (both stores, in check-all), not `check-status-flow`, which prints JSON for before / after diffs and isn't in check-all.
- CP1, mechanical test changes: every test double and call of `claims_per_workflow()` / `stop_reason()` takes the new parameters (`FakeTrigger`, `ConsentRetryTest`, `DispatcherWorkerTest`, `DispatcherRunLimitTest`, `DeclarationTest`, `CartTriggerTest`, `ReviewPostedTest`, `TriggerRefsTest`, the three Pro trigger tests) and so do the four calls in `check-carts.php` / `check-consent.php` (found by review). `StepConfigsTest` and `defineStep.test.ts` expect `once_per_order: false` in a sanitized / normalized config. Meta fixtures regenerated from wp-env, without two payment gateways enabled there since (`bacs`, `cheque`).
- CP1, from decision 2's change: `FireTest` (3 cases) expects `claim_key` in the trigger scope of an extension `once_per: subject` run, the key it claimed (`order:12`, `user:5`, `email:<sha256>`). The `email:` hash is already the run's subject, and erase scrubs it from the scope as it does for milestones.
- CP2 review, kept per decision B: an account order looks only at its own billing email's claim. If the account's earlier orders were billed to the guest's email and the crossing order to another one, the guest's claim isn't seen and the person can start twice. Goes in the decisions doc (CT D5 Cost) beside the race.
- CP2 review: a failed alias or claim read skips only that workflow (logged), not the event's later workflows (`Dispatcher::claimed_elsewhere()`); `claim_aliases()` is documented as for triggers without a cooldown, since `claimed_any()` ignores one.
- CP2: the both-ways wp-cli cases are in `check-catalog-triggers.php` (the milestone check, both stores).
- CP1: the extension-api fixture, `docs/extension-api-core.md` and the meta fixtures are updated in each CP that adds a key (CoreStepsTest needs them), not all in CP5.
- CP3: the replay case is in `ReplayTest` (it has the replay set-up), not `ExecutorTest`: a replayed Customer inactive run, setting on, newer order → Cancelled "The customer placed order #20."; no newer order → completed. Skipped in the Lite suite.
- CP3, mechanical: `CustomerInactiveTest` reads the sanitized config's `days` key only (sanitize now adds `stop_on_order`).
- CP3: `check-winback.sh` also runs on the posts store (`check-catalog-posts.php`), like check-catalog; the stop windows are 713 / 723 days, under the trigger's 730-day cap. The replay's newer order is an hour old: in the same second as the preview's newest order, the posts store broke the tie the other way.
- CP3 review: swapping a trigger compared its normalized config with the plain defaults, so a Customer inactive saved without `stop_on_order` (normalized off, default on) asked "Change the trigger?" though untouched. `isEdited()` now compares with the defaults of only the keys the saved config has, through the same normalize (`StepPanel.test.tsx`: `{days: 90}` swaps without asking, `{days: 30}` asks).
- CP3 review, not changed: the help text says "Checked when the run resumes after a Wait"; the check also runs after a retry pause, a hold and a replay. Kept as planned (line 71); Jack to decide.
- CP3 review, not changed: a guest milestone event reads the person's accounts before the claim insert even when its own key is held. CP2's planned order; its cost is in the CP5 query counts.
- CP4, mechanical: `tests/fixtures/variables.json` (16 key lists), `CustomerDataTest`'s free-edition key list and the meta / extension-core fixtures gain `accepts_marketing` after `subscribed`. Pro orders customer fields by `CustomerProData::ORDER`, which gets the key in the same place. phpcbf re-aligns `CustomerData::define()` and `sample()`: the new key is the longest.
- CP4: the field reads are in check-consent's `optin-cart` step (it already switches opt-in mode), both stores.
- CP4 review: Customer inactive's TS normalize read `stop_on_order` as `=== true`, PHP as `! empty`; TS now uses `!!`, like `once_per_order` (separate `fix:` commit).
- CP4 review, not changed: `$woke` is also true on a slice that follows a yield (batch read, time or memory budget), not only after a pause or a replay. That is decision 1 as planned ("position not empty"); a Customer inactive run with no Wait whose customer orders between two slices ends Cancelled. Jack to decide.
- CP4 review, not changed: `customer.accepts_marketing` is true for a customer with no billing email while opt-in mode is off. It describes consent, as planned; delivery to an empty address is skipped anyway.
- CP4 review, not changed: `LastOrder::newer()` looks at the latest real order per key; if that one is anonymized while an older real one after the trigger order isn't, the run goes on. WooCommerce anonymizes oldest first or a person's orders together, and leaving anonymized orders out of the query would change the sweep too.
- Deliberate breaks (after CP4): break 11 (a failed `accounts()` read read as none) turned nothing red, so `CustomerStatsTest` was added (both stores: any status, a failed read throws); it also catches break 5 in PHPUnit, which before only check-catalog caught. Break 6 (pending counts as real) is caught only by check-winback (wp-cli).
- CP5 `claims-verify`: the GET reads both settings as `false`, not missing. `WorkflowStore::decode_graph()` runs every stored config through its step's `sanitize()` on read, and both sanitizes read a missing key as off. The stored JSON still has no key; the check asserts "reads as off" instead of "missing".
- CP5 `claims-seed`: the Order status changed workflow listens to Processing → Completed only. On Pro the seed also saves an older order straight to Completed for the Customer inactive part, and with "any status" that order started a second run.
- CP5 review (whole branch), not changed: an order claim past its `expires_on` still blocks until the daily cleanup deletes it; `claim()` and `any()` don't read the date. Due-date claims expire the same way since DB 21.
- CP5 review, not changed: after a failed alias read, the next matching workflow of the same event reads again and logs again (one log line per workflow). A rare failure path; each workflow still starts nothing.
- CP5 review: the plan commit e112aa64 has no `docs:` prefix. Left as is (no amend or rebase).
- CP5 browser steps: steps 11 and 12 pass tomorrow's date to `wake-run`. On today's date its clock is the sweep time, before the real time it writes as the Wait's end, so a 1-day Wait waits again (found in the wp-env dry run).
- After review: develop #117 (776155e1) removed `Schema::in()`, which `TriggerClaimStore::any()` called. The merge was clean and PHPUnit stayed green (no test ran the real `any()`), but on a site an account's milestone started nothing. `any()` now writes its placeholders inline, as #117 does, with only the direct-query and no-caching ignores. `TriggerClaimStoreTest` covers the real `any()` (both keys in one query, a found row, no row, no keys, a database error). No other branch change calls a method #117 removed or changed.
- After review: check-catalog's three "refunded" checks can fail on the posts-store pass. Likely cause: that pass switches the order store only in its own process, so when the site's Action Scheduler takes a queued run first, it reads HPOS and the run is skipped with "Refund no longer exists." The fix to the script goes to 10c.
- CP5 measurements (`$wpdb->num_queries`, wp-env, whole status save + flush; before → after): HPOS / posts. Order status changed, setting on, first change: 123 → 124 / 110 → 111 (+1 INSERT); two more changes: 182 → 174 / 156 → 145 (the repeat starts nothing); setting off: 123 → 123 / 110 → 110. Milestone guest order, matched: 437 → 438 / 194 → 195 (+1, `accounts()`; no account, so no `claimed_any()`); account order, matched: 436 → 437 / 193 → 194 (+1 `claimed_any()`); no match: 426 → 426 / 183 → 183. Customer inactive fresh slice: 16 → 16 both. Woken slice: 28 → 15 / 25 → 12, as the run now ends Cancelled before its note. The stop check alone, cold object cache: 6 queries with no newer order, 9 with one, on both stores; 0 with the setting off. Above the plan's "2 lookups + up to 2 order loads" in queries, not in calls: loading an order is several queries (HPOS: order, addresses, operational data, meta; posts: post and meta), and the trigger order is usually already cached by the slice's refs.

## Jack's browser steps (Pro on wp-env, http://localhost:8910/wp-admin, one pass)

Start: `./run.sh seed --wp-env` done. No active workflow on Order status changed, Customer order count reaches or Customer inactive (deactivate any first). Shop orders are placed in a private window at http://localhost:8910/shop with Cash on delivery: the order is Processing, which counts as paid. To log in there: http://localhost:8910/my-account, **Username or email address** and **Password**, **Log in**. To log out: **My account** → **Log out**. Runs of a workflow: **YayMatik**, click the workflow's name; **Workflow runs** lists them with **Started**, **Subject** ("Order #N"), **Status**. To read a run id, click the run's **Started** time: the address ends with `?run=<id>`.

**A. Run once per order**
1. **YayMatik** → **Create workflow** → **Choose a trigger**. In **Search plugins and triggers** type `Order status`, click **Order status changed**. → The panel shows **Run once per order**, off, with the help "Starts at most once for each order, even if it reaches these statuses again. Orders that started this workflow before you turned this on can start it once more; an order is remembered for a year." Set **Status changes to** Completed, turn **Run once per order** on. → The trigger card reads as it does without the setting ("Any status → Completed"); nothing about once per order.
2. **Add step** → in **Search plugins and actions** type `Add order note` → **Add order note**, **Note** `once test`. Wait for **Saved**, click **Activate** → **Activate**.
3. Place one shop order. **WooCommerce** → **Orders**, open it, set **Status** Completed → **Update**. Then Processing → **Update**, then Completed → **Update**. → The workflow's **Workflow runs** lists one run, Subject "Order #<that order>"; the order has one "once test" note.
4. Open the workflow's editor, turn **Run once per order** off, wait for **Saved** (the change is a draft while the workflow is active). Click **Update**, then **Update** in "Update this workflow?". Set the order Processing → **Update**, Completed → **Update**. → A second run starts; a second "once test" note.

**B. Milestone both ways**
5. **Create workflow** → **Choose a trigger** → type `Customer order count` → **Customer order count reaches**, count `2`. **Add step** → **Add order note**, `milestone`. Wait for **Saved**, **Activate** → **Activate**.
6. Guest first. In the private window, logged out, check out twice as a guest with billing email `mile-guest@example.test`. → One run, on the second order. In the admin: **Users** → **Add New User**: **Username** `mileguest`, **Email** `mile-guest@example.test`, **Password** `mile-guest-pass-1`, **Role** Customer → **Add New User**. Cancel the first order (**Status** Cancelled → **Update**). In the private window log in as `mileguest` / `mile-guest-pass-1` and place an order with billing email `mile-guest@example.test`. → No new run. Log out.
7. Account first. **Users** → **Add New User**: `mileaccount`, `mile-account@example.test`, password `mile-account-pass-1`, Customer → **Add New User**. In the private window log in as `mileaccount` and place two orders. → One run. Log out. Cancel the first order. Check out as a guest with `mile-account@example.test`. → No new run.
8. Refunded. **Users** → **Add New User**: `milerefund`, `mile-refund@example.test`, password `mile-refund-pass-1`, Customer. Log in as `milerefund` in the private window, place two orders. → One run. Log out. In the admin set both orders' **Status** Refunded → **Update**. Check out twice as a guest with `mile-refund@example.test`. → No new run.

**C. Customer inactive stops**
9. **Create workflow** → **Choose a trigger** → type `Customer inactive` → **Customer inactive**. → **Days without an order** 90, **Stop when the customer orders again** on (new trigger); the card reads "When 90 days without an order", as today. **Add step** → **Wait**, **Wait for** 1 days. **Add step** → **Add order note**, `came back?`. Wait for **Saved**, **Activate** → **Activate**.
10. Place a guest order with `inactive@example.test`. In its edit screen set **Date created** to 92 days ago and **Status** Completed → **Update**. **Tools** → **Scheduled Actions**, **Pending** tab. Search `yaymatik_inactive_sweep`, hover the row whose **Hook** is `yaymatik_inactive_sweep` → **Run**. Search `yaymatik_inactive_sweep_batch`, hover its row (args `[90,1]`) → **Run**. Search `yaymatik_run`, hover the newest row → **Run**. → The workflow's **Workflow runs** lists one run, Subject "Order #<that order>", Status "Waiting until …"; click its **Started** time and note the id after `?run=`.
11. Place a new guest order with `inactive@example.test` in the private window (Processing). Run `./run.sh wake-run --wp-env <run id from step 10> <tomorrow as Y-m-d>` (the Wait is 1 day; on today's date the run only waits again). → It prints cancelled and "The customer placed order #N." (N = the new order). In the workflow's **Workflow runs** the run reads Cancelled; clicking it shows the same reason. No "came back?" note.
12. Not a real order. Place a guest order with `inactive2@example.test`; set **Date created** 92 days ago, **Status** Completed → **Update**. In **Tools** → **Scheduled Actions** → **Pending**, run the rows found by `yaymatik_inactive_sweep`, then `yaymatik_inactive_sweep_batch`, then the newest `yaymatik_run`, as in step 10. → A new run, Status "Waiting until …"; note its id from `?run=` as in step 10. **WooCommerce** → **Orders** → **Add order**: billing email `inactive2@example.test`, **Status** Pending payment → **Create**. Run `./run.sh wake-run --wp-env <that run id> <tomorrow as Y-m-d>`. → It prints completed; the old order gets "came back?".

**D. accepts_marketing**
13. Open the editor of the workflow from step 2, **Add step** → **Condition**, field `Customer can receive marketing emails` is true. → The picker lists it apart from "Customer opted in to marketing emails", with its help. Click **Test run**; in its dialog enter the order from step 3 in **Order id** → **Run test**. → The condition passes. **YayMatik** → **Settings**, turn **Only email customers who opted in** on; a dialog opens → **Turn on**, then **Save changes**. **Test run** → **Run test** again on the same order → the condition fails (that customer never opted in). Turn it back off → **Save changes**.

**Clean-up**
14. **YayMatik** list: tick the workflows made above → **Deactivate** → **Deactivate**, tick them again → **Delete** → **Delete**. **Users**: delete `mileguest`, `mileaccount`, `milerefund`. **Orders**: trash the orders made above.

## Meta

- Target branch: feature/v11-claims-and-stops (created at /wdev from develop dd4e59ab or later)
- Base branch: develop
