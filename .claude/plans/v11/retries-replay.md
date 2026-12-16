# Plan: Retries, replay, failed-run trigger

## Goal
A step that fails for a passing reason (`fail( $reason, true )`) tries again on a backoff, on the same row and key; a failed run can be replayed from its failed step; a "Workflow run failed" trigger fires once per final failure. 1.0 workflows, waiting runs and failed runs keep working. No schema change: `db_version` stays 10. The run limit and DB 11 are the next plan, [run-limit.md](run-limit.md), its own branch and PR.

## Research: what the code says (develop 5dbdf37)
Your list holds, with the file:line below. Nothing contradicts decisions A–F or the review's corrections.

| Claim | Where |
|---|---|
| `run_steps.attempt` smallint default 1, also in 1.0 (tag `v1.0.0-wporg-r2`). `RunStepStore::start()` never sets it; `decode()` and `RunPresenter::step()` already return it; TS `RunStepRow.attempt` exists | `Schema.php:12,163`; `RunStepStore.php:44,300`; `RunPresenter.php:446`; `packages/types/src/workflow.ts:281` |
| DB 10 on develop, 8 on 1.0 | `Schema.php:12`; `git show v1.0.0-wporg-r2:…/Schema.php` |
| `StepKey::of( row id, run started_at )` | `StepKey.php:15` |
| `outcome()`: waiting row past `wait_until` → Completed; waiting row with no `wait_until` → Failed "Interrupted."; running row → Failed "Interrupted." with output `[]`; failed row → stored failure | `Executor.php:496-528` |
| `fail()` saves position + scope, then `close_steps( failed )`. 1.0's `fail()` saved `{ queue }` + scope and closed no rows | `Executor.php:711-725`; 1.0 `Executor.php:397` |
| `Executor::run()` catch and `Worker::run()` catch save status + error only | `Executor.php:101-111`; `Worker.php:134-146` |
| `RunStore::save()` sets `finished_at` on a finishing status, never clears it | `RunStore.php:384-410` |
| ProUsage check runs only when the step has no row | `Executor.php:198` |
| Delivery mark is in memory (`DeliveryStatus::$running`) until `finish()`; `set_delivery()` refuses a row without `output.to` or a status that doesn't `replaces()` | `DeliveryStatus.php:55,86-95,153`; `RunStepStore.php:140-152` |
| `GraphSchema::prepare()` rebuilds `data` from `block` and `config` only; a kept node (plugin off) keeps its config; `same()` runs `prepare()` on both | `GraphSchema.php:106-112,243-257` |
| Apply, Deactivate and a cart's order cancel waiting runs (`Cancellation`), which also cancels their open rows (`running` and `waiting`) | `Cancellation.php:50-72`; `RunStepStore.php:195` |
| Name change applies at once | `RestAPI.php:391-440` |
| Loop guard: `LOOP_LIMIT` 100 chained runs per subject (or `''`) in 60 s turns the workflow off; `MAX_DEPTH` 5; `in_chain()` | `Dispatcher.php:19-26,163-190,437` |
| `Dispatcher::collect()` drops an event whose trigger + args + event id equal one still held; the list is emptied only at `flush()` (shutdown) | `Dispatcher.php:118-133,136-148` |
| `OrderCreated::claim()`, `OrderPaid::claim()` and `CartTrigger::claim()` (`CartStore::start_series()`) mark their subject before `start_run()` | `OrderCreated.php:68`; `OrderPaid.php:53`; `CartTrigger.php:83` |
| A mailer that short-circuits `pre_wp_mail` (the dev mail log) never fires `wp_mail_succeeded` | `dev/wp/mu-plugins/yay-mail-log.php:14` |

Additions:
- **`position()` drops unknown keys** (`Executor.php:288-302`) and recomputes the queue when `queue` is missing. A marker must survive both.
- **`Worker::run()` calls `start()` only when `position` is null** (`Worker.php:124`). A run requeued with a marker has a position, so its start checks would be skipped; the condition becomes "no saved queue".
- **"Interrupted" wipes the delivery mark** (`finish_step( row, FAILED, [], … )`, `Executor.php:503`).
- **Reopening skips the Pro check** (line 198) unless the reopen path runs it.
- **`RunStepStore::finish()` only sets `finished_at`**; a reopened row needs it NULL.
- **Every `failed` ends in `Executor::fail()`, the Executor catch or the Worker catch**: the three ends.
- **Interval's busy check counts `waiting`** (`RunStore.php:240`): a retry wait already makes ticks skip, counted.
- **Action Scheduler jobs for a waiting run are scheduled at `wait_until`**; moving `wait_until` in the database alone does not make the job due (scripts and browser steps run the pending `yaymatik_run` action by its id).

## Decisions I took (change any; "Decisions" at the end)
1. **Backoff:** 1 min, 5 min, 15 min, 1 h, 3 h; a step with `retries = N` uses the first N; cap 3 h (4 h 21 min in total); no jitter.
2. **A retry wait is a normal wait:** run `waiting` + `wait_until`, row `waiting` with the last error, marker `position.retry = { row, replay }` (replay false for a retry). Deactivate, Apply and a cart's order cancel it with no new code.
3. **The marker means only "this step has not started its next try".** On wake: reopen the row (`attempt` + 1, or 1 for a replay), **save the run's position without the marker**, then run the step. A crash or timeout during that try finds a `running` row and no marker: "Interrupted", never run again by itself. Test: attempt 2 sends the mail, the process dies, recovery runs → no second mail, run Failed "Interrupted.".
4. **Retry wait writes, in this order:** the step returns `fail( …, true )` → `save_run( waiting, wait_until, position + marker, scope )` → conditional `UPDATE` row `running` → `waiting` (only if still `running`) → then the `is_active` / `stop_reason` checks → enqueue. A Deactivate between the first and second write cancels the run and its open `running` row; the row `UPDATE` then matches nothing, and the run stays Cancelled. A crash before the run write leaves a `running` row with no marker: "Interrupted".
5. **No queue = no retry and no replay.** A retry is final; the replay is refused with "Action Scheduler isn’t available."
6. **Who can retry:** `Step::retryable(): bool` (default false) → catalog `retryable`. Core: Send email, Send internal email, extension email actions (failure "Couldn’t send the email."), Generate coupon (only "Couldn’t save the coupon."). Extension action: action key `'retry' => true`, validated as bool. A step that returns `retry = true` without it, or a node with `retries` on a non-retryable step, is a permanent failure (`GraphSchema` writes no `retries` for a known non-retryable step).
7. **Failed trigger starts chained** (parent = the failed run): `in_chain()` and `MAX_DEPTH` stop loops. A failed run at depth 5 starts no alert (refused as today, one `Logger::error`). The `error` fact has every `x@y` replaced by `[email]` at event time; the failed run's own `error` stays indexed and erased as today.
8. **Replay reopens, never resets:** finished rows stay. `attempt` goes back to 1 on the replayed row.
9. **Interval:** ticks skip while a retry waits; at 3 h that is about 17 ticks of a 15-minute Interval, counted. The "one run at a time" rule stays.

## Approach

### 1. Retry engine and API (CP1)
- `StepResult::failed( string $message, bool $retry = false )`, `retry(): bool`. `Extension\Step::fail( string $reason, bool $retry = false )`, `RunAdapter::fail()`. A class implementing `Step` (a test double) must add the parameter. Examples use positional `$step->fail( 'Timed out.', true )` (PHP 7.4).
- `Step::retryable()`; catalog `retryable`; `Declaration` key `retry`.
- `GraphSchema`: `data.retries` int 0–5, written only when > 0, read from the incoming node on all three paths of `prepare()` (registered retryable step, kept node, unknown step), dropped for a known non-retryable step. `same()` sees it. Absent = 0: a 1.0 graph round-trips unchanged, no draft.
- `Executor`: a failed + `retry()` result on a node whose `retries` > `row.attempt - 1`, with a queue and an active workflow, becomes a retry wait (decision 4). `position()` reads and keeps `retry`.
- Wake (decision 3): `outcome()` finds `position.retry.row === row.id` → `RunStepStore::reopen( row, attempt )` → `save_run( position without marker )` → the step runs through the normal path, `ProUsage` check included (cancel "Needs YayMatik Pro."), `DeliveryStatus::start()` on the same key. Final failure (tries used up, no queue): the stored failure applies and `on_error` decides, in a loop too.
- A `waiting` row without a marker keeps today's meaning (a finished Wait, or "Interrupted" without `wait_until`).
- `Scope::set_current_step( …, reopened )` / `Scope::reopened()`: true when the row was reopened (retry or replay). Not in the Extension API.
- Docs: README line (done in this plan), `extensions-roadmap.md` D29, `workflow-core-design.md`.

### 2. Effects on a second try or replay (CP2)

| Action | On a second try / replay | How |
|---|---|---|
| Send email, Send internal email, extension email actions | **key-checked** | mark on the row once the mail is accepted; a `sent` mark means no second mail |
| Generate coupon | **key-checked** | step key in coupon meta `_yaymatik_step_key`, looked up only on a second try; a 1.0 coupon (no key meta) is matched by run + node, **only for a row outside a loop** |
| Add order note | **key-checked** | step key in the note's comment meta |
| Resend WooCommerce email (Pro) | **key-checked via the mark**, else may repeat | mark through `woocommerce_email_headers` during `trigger()`; **may repeat** on a WooCommerce version where the filter doesn’t reach `wp_mail()` |
| Change order status | idempotent | compares first; on a second try the `from` output is the new status |
| Change customer role (Pro) | idempotent | sets a role; on a second try the `from` output is the new role |
| Update order / customer custom field (Pro) | idempotent | same value isn’t written again; the note is added only on a change |
| Wait, Wait until (Pro), Switch, Condition, Set variable, Stop, A/B split | pure / n/a | deterministic on the path |
| Get data, Get orders / customers / products / coupons | read-only | a second try re-reads |
| For each | n/a | never retried; a replay re-enters it at its saved frame, or from the container's own row when it failed on entry |
| Extension actions | **may repeat** | they get `$step->key()` (D28) and keep their own ledger |

- **Email mark.** Saved twice: on `wp_mail_succeeded` for a running step (new `RunStepStore::mark_sent()`: merges `delivery` into the row's output, creating it, no `to` needed), and right after `EmailDelivery::send()` returns true (writes `to` too). A mailer that short-circuits `pre_wp_mail` fires no hook, so the second write is what covers it. `to` keeps each action's declared type: string for Send email, list for Send internal email (the value its `run()` passes to `send()`); the hook path never writes `to`. `dev/wp/mu-plugins/yay-mail-log.php` fires `wp_mail_succeeded` (with the mail's arguments) when it stores a mail, as a real mailer would. `finish_step()` merges the step's output into the stored one; the Interrupted branch keeps the row's output.
- **Second try.** `EmailDelivery::deliver()`, when `Scope::reopened()`, reads the row: a mark at stage `sent` or later → `StepResult::ok( [ 'to' ] )`, no send; a `failed` mark is removed first (`replaces()` would refuse a later `sent`) and the mail goes again; no mark → sends.
- **Coupon.** `CouponWriter::find( $key, $run_id, $node_id, $in_loop )`: the key meta first; without a match and outside a loop (`path` empty), run + node meta of a coupon with no key meta (made by 1.0). In a loop, no key match means create. The hit returns the stored code, amount and expiry. Test: a loop of 3, item 2 fails before its coupon is saved, replay → item 2 gets its own coupon, not item 1's.
- **Order note.** Verify in CP2 whether WooCommerce takes `comment_meta` through `woocommerce_new_order_note_data` (no window); if not, `add_comment_meta()` follows `add_order_note()` in one request. A customer note also emails the customer; the lookup is what stops a second email.
- **The window that remains:** a crash between "mail accepted / coupon or note saved" and the mark's write (one statement in the same request); a mail plugin that queues and fails later (`sent` = accepted by `wp_mail()`); Action Scheduler running one job twice at once (the claim is the lock); an extension action with no ledger; a 1.0 run interrupted mid-email (1.0 wiped its output).

### 3. Retry UI and run detail (CP3)
- **Editor:** `StepPanel` shows a **Retries** select (No retries, 1–5 times) under the form for a step whose catalog entry has `retryable`; help: "If this step fails for a passing reason, try again after 1 minute, 5 minutes, 15 minutes, 1 hour, then 3 hours. The run waits meanwhile." `data.retries` written only when > 0 (TS node type and save checked).
- **Run detail:** a waiting retry row: "Tried 1 of 4 times. Next try at <time>." with the last error under it; a final failure: "Tried 4 of 4 times" and the error. `RunPresenter::step()` adds `retries` (from the pinned node) and `nextTryAt` (the run's `wait_until` when the marker names the row).

### 4. Replay (CP4)
- `POST /runs/<id>/replay` (`can_manage`). Flow: refusals first → read the run's position → build the marker → **one** `UPDATE … SET status='queued', error=NULL, finished_at=NULL, wait_until=NULL, position=<with marker> WHERE id=%d AND status='failed'` (`RunStore::requeue()`); 1 row = this call won, a double click starts one. The winner then reopens the container rows of `position.frames` (innermost last, `step( id, frame.step, outer iteration )`, as `end()` finds them) and enqueues. The step row itself is reopened by the worker on wake, the same path as a retry (decision 3), with `replay: true` → `attempt` 1.
- **Marker:** `{ row, replay: true }`, naming the row at `queue[0]` when that row is `failed`. It never names a row that failed with `on_error: continue` (such a row is behind the queue; with no saved queue the row must be the highest failed row and its error equal the run's error, else no marker).
- `position()` keeps the marker when there is no saved queue; `Worker::run()` runs `start()` for a run with no saved queue, so the off / deleted / `stop_reason` checks still apply.
- **Refused with a reason** (409 `yaymatik_replay_refused`): workflow off or deleted, version gone, `ProUsage::of( graph )` on this edition, no queue. Run detail carries `canReplay` / `replayBlocked`.
- **Cases:** normal failure; 1.0 failed run (queue-only position, rows already closed); "Interrupted" (row failed, its mark kept, CP2 lookups apply); no saved position (marker or plain requeue; rows that exist return stored results); failure in a container's `next()` (queue empty, container row reopened, `next_item()` runs again); **a container that fails on entry** (`next()` with no item yet): `queue[0]` is the container, its row failed, the marker names it and the normal path enters it again; the refused-runs note in a root run's `error` is cleared with the error (said in the dialog).
- UI: **Replay run** in the run detail header for a Failed run; text: "Run again from the failed step. Emails already sent and coupons already made are not repeated; a custom step may do its work again."

### 5. Workflow run failed trigger (CP5)
- `RunFailure::finish( $runs, $id, $fields )`: `UPDATE … WHERE id = %d AND status <> 'failed'`; on 1 row, `do_action( 'yaymatik_run_failed', $id )`. `Executor::fail()`, the Executor catch and the Worker catch call it: one failure fires once. A retry wait, a failed step with `on_error: continue` and a cancelled run fire nothing; a replay that fails again fires again.
- **Dedupe:** the event args carry a per-process failure counter beside `run_id`, so a run that fails, is replayed and fails again inside one long process isn't dropped by `Dispatcher::collect()`. Test: two failures of one run before a `flush()` give two alerts.
- `Triggers/RunFailed.php` (Free, `YayMatikModule`): skips a failed run whose `trigger_id` is this trigger (any workflow on it); facts `workflow_name`, `step`, `error` (redacted), `run_url`; subject `run:<id>`; no settings.
- `RunPresenter::subject()`: `run:<id>` → "Run #<id> of “<workflow>”" + link (`admin.php?page=yaymatik#/workflows/<workflow>?run=<run>`), "(deleted)" when the workflow is gone.
- Privacy test: an address in a failed run's error, alert fired, person erased → `[deleted]` in the failed run, `[email]` in the alert's scope.
- End of PR A: `check-upgrade` on three paths, `check-all --wp-env`, `check-lite-zip`, `check-edition`, docs (`workflow-core-design.md`, `workflow-core-decisions.md`, `extension-api.md` §5 and the existing 1.1.0 changelog entry, `extensions-roadmap.md` D29, ROADMAP-dev V11.7 text), `retries-replay-summary.md`, PR text. The README ✅ waits for your final prompt.

### 6. Interval and upgrade
- Interval: no code (decision 9); `check-retries` asserts the counted skip.
- `check-upgrade` from `/Users/imac/yaymatik-submitted/` (Lite and Pro 1.0.0, DB 8) to this branch's zips (DB 10): Lite → Lite, Pro → Pro, Lite → Pro. New phases: on 1.0 seed a failed Order paid run (queue-only position, a Send email row completed) and a waiting run; after the upgrade: the waiting run resumes, the 1.0 graph shows no draft, the failed run replays and sends no second email for its completed row, a workflow with `retries` 2 saves and reads back.

## Checkpoints
1. ✅ **Retry engine and API** (9267177, fbb0034) — Risk: 3 — section 1. PHPUnit: backoff table; retry then success (same row, `attempt` 2, same key, marker gone from the saved position before the step runs); tries used up → `on_error` stop fails, continue goes on, in a For each the next item runs; non-retryable never retries; no queue is final; marker survives a slice; **attempt 2 sends, the process dies, recovery → no second mail, Failed "Interrupted."**; crash before the run write → "Interrupted"; **a Deactivate between the run write and the row write leaves the run and the row Cancelled and the row `UPDATE` matches nothing**; Apply and a cart order cancel the wait; `GraphSchema` three paths, 0 not written, `same()`; extension `fail( 'x', true )` and `retry` validated; Pro step cancelled on retry without license. `SurfaceTest` fixture, stubs (`extension-stubs`), `dev/example-extension` if it implements `Step`. `check-retries` (new, WP-bound, real Action Scheduler): failing Send email with `retries` 2 → one pending `yaymatik_run` job about now + 60 s; the script runs that run's pending action by its id after moving `wait_until` (moving the date alone does not make the job due). **`/code-review high` after CP1.**
2. ✅ **Effects on a second try** (83926fa) — Risk: 3 — section 2. PHPUnit with fakes: mail accepted then death → replay sends nothing; failed mark → resend, new `sent` kept; no mark → sends; hook path and post-`send()` path both write the mark; `to` string / list kept; mailer that short-circuits `pre_wp_mail` still gets a mark; coupon second try returns the first (key, 1.0 run + node outside a loop, never in a loop); loop of 3 with item 2 failing before its coupon is saved → replay gives item 2 its own coupon; note second try adds none; Resend mark; idempotent `from` outputs. `check-retries`: crash after send, replay; coupon and note counts by SQL. **`/code-review high` after CP2.**
3. ✅ **Retry UI and run detail** (eed3a19) — Risk: 2 — section 3, `meta-fixture`. Vitest: select only for retryable; 0 not written; value kept through save; run detail lines; parity test.
4. ✅ **Replay** (686499a) — Risk: 3 — section 4. PHPUnit: one conditional UPDATE (second call false, changes nothing); marker written in that UPDATE; no queue refuses; each refusal; the cases above each with asserts (rows reopened, `finished_at` / error NULL, version, `started_at`, key unchanged, `attempt` 1); marker never names a continue-failed row; no saved queue still runs `Worker::start()` checks; container failing on entry; replay in For each continues at the failed item; a failed replay fails again. `check-retries`: replay, and replay inside For each over three orders (item 2 fails). **`/code-review high` after CP4.**
5. ✅ **Failed trigger, checks, docs** (583e5b6, 54c9942, e54409e, 57f7a31) — Risk: 2 — section 5. PHPUnit: once for each of the three ends; not for retry wait, `continue`, cancelled; again after a failed replay; second failure in one process not dropped; never for any run of a workflow on the trigger; depth 5 not started; redaction; erase test. `check-retries` fires one alert. Then the end-of-PR gate above.

## Tests and checks
- PHPUnit: `ExecutorTest`, `GraphSchemaTest`, `StepResultTest`, `EmailDeliveryTest`, `DeliveryStatusTest`, `GenerateCouponTest`, `AddOrderNoteTest`, `ResendWcEmailTest`, `RunStoreTest` / `RunStepStoreTest`, `ReplayTest` (new), `RunFailureTest` / `RunFailedTest` (new), `DispatcherTest`, `WorkerTest`, `RunPresenterTest`, `SurfaceTest`, `DeclarationTest`, `PersonalDataTest`. Fakes: `FakeRunRepository`, `FakeQueue`, `FakeStep`, a `Step` double.
- Vitest: `StepPanel`, `RunDetailSheet`, graph save, parity.
- Per CP: `pnpm test:php`, `test:php:lite`, `pnpm test`, `test:lite`, `lint`, `lint:php`, `build`.
- **`check-retries`** (new `dev/scripts/check-retries.sh` + `.php`, in `check-all --wp-env`).
- **Dev mail switch:** `yay-mail-log.php` gets option `yaymatik_dev_mail_fail` (N = fail the next N mails, `all` = every mail). **It counts only mails with the `X-YayMatik-Mark` header**, so WooCommerce's own order emails don't use it up. A failing mail fires `wp_mail_failed` and returns false; off by default; scripts clear it in `finally`.
- Known failures not this plan's: `check-storage`, `check-settings`; the release script's php-scoper step.

## Browser steps for Jack (localhost:8910)
Every command runs as `npx wp-env run cli wp …` from the plugin root; orders come from `./dev-order.sh`. Quoted button names are the proposed ones (**Retries**, **Replay run**); I copy the final text from code at CP3 and CP4. Commands are checked while building and corrected in the report.

1. Editor (`http://localhost:8910/wp-admin/admin.php?page=yaymatik`): new workflow "Retry test", trigger Order paid, Send email to `{{ customer.email }}`, **Retries** = 2. Activate.
2. Fail the next 3 YayMatik mails: `npx wp-env run cli wp option update yaymatik_dev_mail_fail 3`. Pay an order without running the queue: `NO_RUN=1 EMAIL=ann.retry@example.test ./dev-order.sh 1`, then run the queue: `npx wp-env run cli wp action-scheduler run`.
3. Run detail: Waiting; the Send email row says it tried 1 of 3 times, next try about a minute away, "Couldn’t send the email."
4. Make the retry due and run its job by id:
```
npx wp-env run cli wp eval 'global $wpdb; $wpdb->query( "UPDATE {$wpdb->prefix}yaymatik_runs SET wait_until = UTC_TIMESTAMP() - INTERVAL 1 SECOND WHERE status = \"waiting\"" ); foreach ( as_get_scheduled_actions( [ "hook" => "yaymatik_run", "status" => "pending", "per_page" => -1 ], "ids" ) as $id ) { ActionScheduler::runner()->process_action( $id ); }'
```
Tried 2 of 3, waiting 5 minutes. Repeat once: tried 3 of 3, run **Failed**.
5. **Replay:** `npx wp-env run cli wp option delete yaymatik_dev_mail_fail`; in the failed run click **Replay run**, confirm, then `npx wp-env run cli wp action-scheduler run`. The run is Completed, one email in Tools → Mail log, no second one on a further replay (no button on a Completed run).
6. **Success after a retry:** repeat 2 with `yaymatik_dev_mail_fail` = 1 and step 4 once: the email goes once.
7. **Deactivate cancels the wait:** repeat 2 with `all`, Deactivate "Retry test": the waiting run is Cancelled "The workflow was deactivated."
8. **Failed trigger:** workflow "Failure alert", trigger Workflow run failed, Send internal email "Failed: {{ trigger.workflow_name }} / {{ trigger.step }}: {{ trigger.error }}", Activate. Fail "Retry test" for good (Retries none, `yaymatik_dev_mail_fail` 1, `NO_RUN=1 … ./dev-order.sh 1`, queue run): the alert run's subject reads "Run #… of “Retry test”" with a link; its email shows `[email]`. Fail "Failure alert" itself: no second alert.
9. A 1.0 site (after `check-upgrade` keeps it, or a Lite 1.0 zip install): workflows open with no draft; a waiting run resumes; a Failed run shows **Replay run**.

## What 1.0 sites see differently
Nothing until a user sets Retries or builds a failure alert. A Failed run gets **Replay run**; a step's row may read "Tried N of M". No schema change. Waiting and failed runs, graphs and templates are untouched. A run interrupted on 1.0 mid-email has no mark, so its replay may send that email again; the dialog says a step "may do its work again".

## Risks for code review
- **Marker lifetime:** cleared (position saved) before the step runs; a stale marker would rerun a finished step; `position()` round-trips it, also with no saved queue.
- **Row status vs marker:** `waiting` + marker = retry; `waiting` alone = finished Wait; `running` + marker = not started; `running` alone = Interrupted. One place decides (`outcome()`).
- **Retry-wait race:** write order and the conditional row UPDATE (decision 4).
- **Reopen keeps every guard:** `ProUsage`, `stop_reason`, active check, `DeliveryStatus::start()`.
- **Email:** two mark writes, `to` type per action, `replaces()` rule, failed mark cleared, `finish_step()` merge, Interrupted keeps output, the short-circuiting mailer.
- **Coupon fallback** never matches in a loop.
- **`GraphSchema` three paths** treat `retries` the same; a 1.0 graph shows no draft.
- **Replay race:** the single UPDATE is the gate; container reopen and enqueue only by the winner; `Worker::start()` for no saved queue.
- **`RunFailure` once-only** (`status <> 'failed'`), never for any run of a workflow on the trigger, `collect()` dedupe key, parent set at the Worker catch, depth 5.
- **Redaction** over-redacts, never leaves an address.
- **Interface change:** `Extension\Step::fail()`: `RunAdapter`, test doubles, `dev/example-extension`.
- **Free code importing Pro:** none (`check-lite-zip`).

## Left out of the asked scope (proposed)
- **Retrying "Interrupted" by itself:** decision A.
- **Retry for Get data, Pro actions, other core failures:** a step opts in with `retryable()` later.
- **Alert at depth 5, a per-workflow filter on the failed trigger, a digest of alerts:** no user yet.
- **Replay from an earlier step, of a cancelled or completed run, bulk replay:** failed runs only, one button.
- **Keeping the refused-runs note after a replay:** cleared.
- **Run limit, DB 11, `workflows.settings`:** [run-limit.md](run-limit.md).
- Unused code seen outside the task goes in the final report.

## Out of Scope
Run limit (next plan), Call workflow, manual runs, tags and consent, template registry, segments, connectors, AI, Wait for event, Action Scheduler settings.

## Decisions
Confirmed by Jack (Dec 15) with the review's corrections 1–13 applied above.
1. Backoff 1 min, 5 min, 15 min, 1 h, 3 h; retries 0–5.
2. A retry wait is a normal wait with marker `{ row, replay }`; tries = `attempt - 1`; replay writes `attempt` 1.
3. Wake: reopen, save position without the marker, then run; a crash in the try is "Interrupted".
4. Retry write order and conditional row UPDATE; checks after the write.
5. No queue = no retry, no replay.
6. Retryable: email send, coupon save; extensions opt in with `'retry' => true`.
7. Email mark on `wp_mail_succeeded` and after `send()`; coupon key, 1.0 run + node outside loops only; note key; Resend via header filter.
8. Replay: marker in the requeue UPDATE; worker reopens the row; container rows reopened by the request.
9. Failed trigger: chained, redacted `error`, `run:<id>`, deduped by a failure counter, never for runs of workflows on the trigger, none at depth 5.
10. Interval ticks skip while a retry waits.
11. PR A = this plan (DB 10); the run limit is its own plan and PR.

## Deviations
- No `/code-review` for CP3 (Risk 2): the one-pass instruction lists CP1, CP2 and CP4 only. CP5 got none for the same reason.
- Resend WooCommerce email: the mark has no `to`, so a late delivery report for it is dropped.
- Order note: the key goes in `comment_meta` through `woocommerce_new_order_note_data` (removed after its first call and in `finally`), so it is saved with the note and before WooCommerce emails a customer note. First built with `add_comment_meta()` after the insert; changed in review.
- CP5: no new depth-5 test (the refusal is `start_run`'s existing `MAX_DEPTH`, covered by `DispatcherChainedTest`) and no erase test (the alert holds only `[email]`; erasing the failed run's own `error` is the existing `RunStore::anonymize`, whose index `RunStore::fail` now feeds).
- `check-runs` now ignores the `delivery` key when comparing a step's output with its declared outputs: the mail mark is a system key.

## Meta
- Target branch: feature/v11-retries-replay
- Base branch: develop
