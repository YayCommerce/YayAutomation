# Summary: v11/claims-and-stops

Plan: [claims-and-stops.md](claims-and-stops.md). Branch `feature/v11-claims-and-stops`, base develop dd4e59ab, develop merged in 6d572101 and 8eda8541 (776155e1, #117). Plan 10b of 10a–10d. See also decisions C11, M6, CT D4–D5 and CN.

| CP | Commit | Delivers |
|---|---|---|
| 1 | 435c1693 | The two trigger signatures with every override and test double; `claim_days()`; the Dispatcher passes the config and the expiry and writes `claim_key` into the run; the Worker releases that key; Executor `$config` / `$woke`; Order status changed **Run once per order** |
| 2 | 8d38b304 | `claim_aliases()`, `RunRepository::claimed_any()` / `TriggerClaimStore::any()`, `CustomerStats::accounts()`, `CustomerMilestone::claim_aliases()` |
| 3 | 079dd13a | `LastOrder` (moved out of `InactiveSweep`), Customer inactive **Stop when the customer orders again**, `CustomerInactive::stop_reason()`, `Cancellation::customer_ordered()` |
| 4 | a3c97dfa | `Consent::accepts_marketing()`, both blocks through it, the `customer.accepts_marketing` field |
| 5 | 7ed6d837 | Extension API 1.1.0 keys, check-upgrade `claims-seed` / `claims-wait` / `claims-verify`, the query measurements, docs |
| review fix | 724d0b3e | Customer inactive's TS normalize reads `stop_on_order` with `!!`, as PHP does |
| review fix | 0c78c8be | phpcs on tests and dev scripts; `CustomerStatsTest` from the deliberate breaks |
| review fix | 57b8fd03 | A 1.0 run without `claim_key` releases its subject when turned off before its first step |
| review fix | bfe1ae0d | `TriggerClaimStore::any()` writes its IN placeholders inline: #117 removed `Schema::in()` |

## What changed for a store owner

- **Run once per order.** Order status changed has a **Run once per order** toggle, off by default. With it on, an order that reaches the chosen statuses again starts nothing. An order is remembered for a year. Orders that started the workflow before the setting was on can start it once more.
- **Milestones once per person.** Customer order count reaches starts once per person, whether they ordered as a guest first or with an account first. Cancelled or refunded orders don't let a person start again.
- **Customer inactive stops when the customer orders.** A new toggle, **Stop when the customer orders again**, is on for a newly picked trigger and off for workflows saved before. When a waiting run resumes and the customer has placed a real order since the trigger order, the run ends Cancelled: "The customer placed order #N." Pending payment, failed, cancelled, draft and anonymized orders don't count.
- **A new condition field.** **Customer can receive marketing emails**: No when they unsubscribed. With **Only email customers who opted in** on, Yes only for those who opted in. It is the same rule email delivery and cart reminders follow.
- Neither toggle shows on the trigger card. Both cards read as in 1.0. Opening a 1.0 workflow makes no draft.

## What changed for a developer

| Contract | Before | After |
|---|---|---|
| `Trigger::claims_per_workflow` | `(): bool` | `( array $config ): bool`, the trigger node's config. `OrderStatusChanged` returns `! empty( $config['once_per_order'] )` |
| `Trigger::stop_reason` | `( string $subject ): ?string` | `( string $subject, array $config, bool $woke ): ?string`. `$woke`: the first check of a slice that began with a stored position (a resume, a recovery, a replay or a yield) |
| `Trigger::claim_days()` | — | `int`, 0 = never expires. `OrderStatusChanged` returns 365. The expiry is written only when `Schema::due_ready()` |
| `Trigger::claim_aliases( array $args )` | — | Other claim keys of the same person, read and never written. Called lazily, once per event, after the first match |

- **`claim_key` in the run.** After `claim_subject()` succeeds, the Dispatcher adds the claimed key to that workflow's run refs only. `Worker::release_claim()` releases exactly that key. A run without one (queued by 1.0, or a trigger that doesn't claim) falls back to `claims_per_workflow( [] )` and the subject, as before. Why: the Dispatcher's cached graph and the pinned version can differ after an Update during a flush.
- **Aliases.** `RunRepository::claimed_any( $workflow_id, $keys )` makes one `SELECT 1 … subject IN (…) LIMIT 1`. `CustomerStats::accounts( $email )` gives the account ids with orders billed to the email in any status, on HPOS and posts. A failed alias read skips that workflow and logs it, and never counts as "no claim".
- **"Ordered" has one definition.** `Pro/Workflow/Core/Data/LastOrder`: `real_statuses()`, `latest()`, `newer()` and `is_newer()` (by date, then by id). The inactive sweep uses it too.
- **`customer.accepts_marketing`**, both editions: `Consent::accepts_marketing( $status, $opt_in )`. `CustomerData` takes a new `$opt_in` callable (null means `OptIn::on()`). A failed consent read throws `ConsentUnavailable`, as `subscribed` does.
- **Extension API 1.1.0**, §12 and §16: `order_status_changed.once_per_order`, `customer_inactive.stop_on_order` (both read as off when missing), `customer.accepts_marketing`. Extensions still declare `once_per`; they never subclass `Trigger`.
- **Stored configs.** `WorkflowStore::decode_graph()` sanitizes every config on read, so a GET returns a missing toggle as `false`. The stored JSON keeps no new key until the workflow is saved.

## Kept as they are (Jack, Dec 28)

- The help text says "after a Wait", but the check also runs after a retry pause, a hold and a replay.
- A run with no Wait can end Cancelled after a yield: `$woke` is true on any slice with a stored position.
- An account order checks only its own billing email's claim.
- An anonymized latest order hides an older real order placed after the trigger order.
- An expired claim keeps blocking until the daily cleanup deletes it.

## Upgrade

No schema change: DB stays 21. Runs waiting or queued at upgrade are pinned to 1.0 versions, which have neither key: they take no claim, release nothing and never stop. Claims stored by 1.0 keep their keys and no expiry, and a milestone claim now blocks from both sides with no migration.

## How to check it

- PHPUnit: `DispatcherWorkerTest`, `TriggerClaimStoreTest` (the real `any()` with `FakeWpdb`), `CustomerMilestoneTest`, `CustomerStatsTest`, `CustomerInactiveTest`, `LastOrderTest`, `ExecutorTest`, `ReplayTest`, `ConsentTest`, `CustomerDataTest`, `CoreStepsTest`.
- Vitest: `summary.test.ts` and `customer-inactive/index.test.tsx` (the card with each setting on and off, normalize reads a missing key as off), `StepPanel.test.tsx` (opening a 1.0 workflow makes no draft; swapping an untouched trigger asks nothing), `defineStep.test.ts`.
- wp-cli, in `check-all --wp-env`: `check-catalog` (once per order and milestones both ways, on HPOS and posts), `check-winback` (stop on order, both stores, a replay included), `check-consent` (the field with opt-in mode on and off).
- `./run.sh check-upgrade --wp-env`, phases `claims-seed`, `claims-wait`, `claims-verify`.

## Verification

After bfe1ae0d and the merge of 776155e1 (Dec 29):

| Check | Result |
|---|---|
| `test:php` | 2740 (6 skipped) |
| `test:php:lite` | 2247 (4 skipped) |
| `pnpm test` | 854 (852 passed, 2 skipped) |
| `test:lite` | 737 (711 passed, 26 skipped) |
| tsc, `lint:php`, build | clean |
| `check-all --wp-env` | 26 checks + both PHPUnit suites PASS |
| `check-upgrade` Lite → Lite / Pro → Pro / Lite → Pro | 135 / 155 / 143 PASS, 0 FAIL, from the submitted 1.0 zips |
| `check-lite-zip` | pass, 34 names |
| `check-wporg` on the Lite zip | pass, gate 8 (SQL readable with no ignore) included |

After CP5: `pnpm e2e` 12/12, run in the Docker image. Query counts are in the plan's Deviations.

Browser test: Jack, Dec 29, all steps, Pro on wp-env.
