# Plan: Due dates that move or go away (SC11, PR b)

## Goal

A run follows its item's due date: a moved date shifts what the run waits on, holds an action that would be early, or ends the run when the date is gone, past, or far away. A plugin can report the change, and the sweep and the run's own checks catch it when the plugin doesn't.

## Approach

PR a ([due-dates.md](due-dates.md)) ends a run that already ran steps when its date moved. PR b makes the run follow the date instead. It adds four pieces.

1. **A link table `due_runs` (DB 21).** One row per live due run: `run_id`, `workflow_id`, `item_hash`, `due_on`. The hook and the sweep use it to find the runs of an item without searching `runs.scope`. The link's `due_on` always equals the run scope's `due_date` (Decision 1).
2. **One move operation**, `Core/Storage/DueRunStore::move()`. One transaction locks the run row, checks that the run is still in the state the caller expects, and builds the new scope from the locked row. It then inserts the new claim, deletes the old one, and writes the scope, the link, `wait_until` and the waiting row's output. It replaces PR a's `TriggerClaimStore::rekey()`, so the Worker's start check, the check before an action, the hook job and the sweep all write a date change one way, in one lock order (Decision 2).
3. **Run-side rules** in `Core/Runtime/DueMove` (pure: no I/O). It tells the run's state apart (on a Wait, on a hold, in a backoff, queued or running). Then it says what a date change does to that state: shift, hold, end or leave alone. It also computes the shifted time. `DueCheck` (start check, check before an action), the hook job and the sweep call it.
4. **The hook** `yaymatik_due_changed( trigger_id, item_id )`. Reports collect in memory. At shutdown, items with no live run are dropped and the rest go to Action Scheduler jobs `yaymatik_due_change` of at most 50 items. The job calls `find` and moves each live run (Decisions 3 and 4).

The queue gets `reschedule()`, which replaces a run's pending job. A move that leaves the run waiting calls it after its commit, so a shorter wait wakes on time (correction a). A held action keeps its retry marker with `hold: true`. It wakes on the same try and is checked again (Decision 5). Wait until (Pro) shifts through a new step method that free core calls without naming the Pro class (Decision 9).

## Corrections to PR a's D5, D7 and D8, checked against the code

This plan replaces the text of D5 (re-key "taken" case), D7 and D8. Each correction below is confirmed in the code on origin/develop cc93649d.

- **a.** `ActionSchedulerQueue::enqueue()` returns true when any pending job for the run exists, whatever its time (`ActionSchedulerQueue.php:28–40`). `HealthCheck::classify()` skips a run that has any job (`HealthCheck.php:219`). D7's `enqueue( now )` would therefore do nothing while the Wait's later job is pending, and no check would report it. → `Queue::reschedule()` (CP2). `FakeQueue::enqueue()` doesn't dedupe (`tests/Support/FakeQueue.php:25`): the move tests use a queue that does.
- **b.** `RunStore::save()` writes by id whatever the status (`RunStore.php:457–471`). A link row locks nothing against the Worker or Cancellation, which write the runs row. → The move locks the runs row (`SELECT … FOR UPDATE`) and checks the status on the locked row.
- **c.** "The hook only refreshes the link" (D7) loses a move. If that run then starts a Wait, the link holds the new date and the scope the old one, and the next report sees nothing to do. → Invariant (Decision 1): no path writes the link alone.
- **d.** `Executor::position()` keeps only `retry.row` and `retry.replay` (`Executor.php:376`). The reopen adds 1 to `attempt` unless it's a replay (`Executor.php:260`). D7's hold would lose its marker and spend a try. D7 also never says when a hold saves the new date: unsaved, it would hold again on every wake. → `retry.hold`, attempt unchanged, the new date saved in the hold's transaction (Decision 5).
- **e.** `WaitUntil::next_time()` doesn't exist. `run()` calls `TimeOfDay::next()` (`includes/Pro/Workflow/Actions/WaitUntil.php:90`), and WaitUntil is Pro. → A step method (Decision 9).
- **f.** D5's "taken" case releases the moving run's own key. With step rows, that lets the old date start again. PR a's code only reaches "taken" in a run with no step rows (`DueCheck.php:92, 131–134`: with rows `$timing` is null and the run ended earlier), so PR a is safe. PR b's new "taken" paths (hook, sweep, check before an action) all have step rows. → Keep the key when step rows exist.

Also found in the code (not in the brief):

- **g.** `TriggerClaimStore::rekey()` opens its own transaction through `Transaction::run()`. In MySQL, a `START TRANSACTION` inside another one commits the outer one, so the move can't wrap `rekey()`. → `DueRunStore::move()` holds the claim writes itself, and `rekey()` is deleted (CP2).
- **h.** `Executor::retry_wait()` saves the run and then marks the row in two statements (`Executor.php:931–941`). That is fine for a retry, but a hold must save both in one transaction (Decision 5), so the hold doesn't go through `retry_wait()`.

## Outcomes

Words used below:

- d = new due day − old due day, in store days.
- **Far later**: d ≥ `DueMove::FAR_DAYS` (28) and the new fire day (run's pinned timing, `DueTiming::shift()` capped at 9999-12-31) is after today.
- **Ahead**: `DueTiming::ahead()` with the run's pinned timing.
- **End** = the run ends `cancelled` with the reason. The claim is kept when step rows exist and released when none do.
- **Move** = `DueRunStore::move()`: re-key, scope (due date and facts from the item), link. `reschedule()` runs after the commit only for a run that is `waiting` after the move (hook job, sweep, hold), never for one that stays `running` (start check, earlier-ahead move before an action). What each answer of `move()` leads to: [move() answers](#move-answers).

Reasons: *gone* "Reward expiry is no longer due.", *past* "Reward expiry moved to a day already past.", *moved* "Reward expiry moved to 2027-05-01.", *taken* "Reward expiry moved to a date this workflow already handled.".

### Hook job (`yaymatik_due_change`), per live linked run

| Run state | Gone | Same | Earlier, ahead | Earlier, not ahead | Later | Far later |
|---|---|---|---|---|---|---|
| On a Wait | End *gone* now (Cancellation) | Nothing | Move; Wait − d days, same wall-clock time; already past → now | End *past* | Move; Wait + d days | End *moved*; the sweep starts a fresh run on the new fire day |
| On a hold | End *gone* now | Nothing | Move; hold − d days; past → now | End *past* | Move; hold + d days | End *moved* |
| Retry or check backoff | End *gone* now; claim released only with no step rows | Nothing | Left to its next check | Left to its next check | Left to its next check | Left to its next check |
| Queued or running | Left to its next check | Nothing | Item comes back after 1 min, ≤ 5 times | Same | Same | Same |
| No live run | Dropped at shutdown; `find` never called | | | | | |

`find` throwing → that item comes back after 2, 5 and 15 minutes, then is dropped. The answers of `move()` (TAKEN, LOST, FAILED) are in the next table.

### move() answers

| Answer | Start check (`running`) | Check before an action (`running`) | Hook job (`waiting`) | Sweep (`waiting`) |
|---|---|---|---|---|
| MOVED | `$run['scope']` gets the new scope; goes on with `READ` | The Executor's `Scope` gets the new `due_date`, facts and `claim_key` before anything else is saved. Earlier-ahead: the action runs. Hold: the active and `stop_reason()` checks, then `reschedule()` (Decision 5) | `reschedule()` | `reschedule()`; counted as moved, not started |
| SAME | Can't happen: the caller compared dates on the same row it locked through `$build` | Can't happen, as for the start check | Nothing (a second report, or a job that came after the sweep) | Nothing |
| LOST | Stops the slice without acting; returns the run's current status (a Cancellation got in) | Stops the slice without acting; returns the run's current status | Treated as busy: the item comes back after 1 minute, up to 5 times | Left to the run's own check; no claim, no run |
| TAKEN | Ends *taken*; no step rows, so its key is released (PR a) | Ends row and run *taken*; key kept (it has step rows) | Ends *taken*; key kept when it has step rows | Ends *taken*; key kept when it has step rows; no new run for this workflow and item |
| ENDED | Not asked: the Worker ends runs as today | Not asked, as for the start check | Nothing more (the end is written) | Claims and starts the new run in this sweep (far later: Decision 6) |
| LEFT | Not asked | Not asked | Nothing: its next check decides | Nothing: no claim, no run |
| FAILED | Waits on `UNAVAILABLE_BACKOFF` (`position.check`) | The row waits on `UNAVAILABLE_BACKOFF` (then the step's Retries) | The item is requeued on the `find` backoff (2, 5, 15 minutes), then dropped | Starts nothing and claims nothing for that workflow and item |

After a rollback (FAILED), the in-memory scope stays the old one: nothing is copied into `$run['scope']` or the Executor's `Scope` until `move()` answers MOVED. Tests cover each cell that can happen (CP2 for the store, CP3 for the checks, CP4 for the job and the sweep).

### Sweep (`Dispatcher::due()`), per item × workflow that takes today's fire day

| Live run of this workflow and item | Same date (`due_on` = due day) | Moved (earlier or later) | Far later |
|---|---|---|---|
| On a Wait or a hold | Nothing, no claim | Move by d (as the hook) | End *moved* inside `move()`; only when it answers ENDED, claim and start the new run in this sweep (LOST: the old run woke first, so nothing is claimed or started) |
| Backoff, queued or running | Nothing | Left to its own check; no second run, no claim | Same |
| None | PR a: claim, start, link | — | — |

The sweep lists open items only, so it never sees *gone*. An item that isn't ahead is skipped before the live-run match, as in PR a; its run's own check decides.

### Start check (`DueCheck::start()`)

| | Gone | Same | Earlier, ahead | Earlier, not ahead | Later | Far later |
|---|---|---|---|---|---|---|
| No step rows | PR a: end, released | PR a: go on; writes a missing link | PR a: move, go on | PR a: end *past*, released | PR a: fire day after today → end *moved*, released; else move, go on | Same as Later |
| Step rows | End *gone*, kept | Go on | Go on unsaved, no `READ`: the check before the next action decides | Same | Same | Same |

### Check before an action with effects (`DueCheck::before_action()`)

| Gone | Same | Earlier, ahead | Earlier, not ahead | Later | Far later |
|---|---|---|---|---|---|
| Row and run end *gone* (PR a) | Run the action | Move (run stays `running`), run the action | Row and run end *past* | Hold d days on the row (Decision 5) | Row and run end *moved*; the sweep starts the new date |

`find` throwing → the row waits on `UNAVAILABLE_BACKOFF` (PR a).

## Decisions

Jack's decisions. Each says what it gains and what it costs.

**1. One invariant.** `due_runs.due_on` always equals the run scope's `due_date`. Both change only in one transaction, together with the claim. No path refreshes the link alone.
- Gains: the hook, the sweep and the checks read one truth. No "link new, scope old" state can hide a move (correction c).
- Costs: every date change, including the Worker's PR a re-key, now writes three tables in one transaction.

**2. One move operation**, `DueRunStore::move( int $run_id, string $expect, callable $build ): array` → `[ 'answer' => string, 'scope' => array ]`; `scope` (the trigger scope it wrote) only with MOVED.
- In one transaction it does the following:
  1. `SELECT … FROM runs WHERE id = %d FOR UPDATE`.
  2. Goes on only if the locked row is in `$expect`: `waiting` for the hook and the sweep, `running` for the Worker's checks, whose own claim made it `running`.
  3. Calls `$build( $locked_run, $steps )` (`$steps`: whether the run has step rows, read inside the transaction). `$build` decides on the locked row: the run's state, d, ahead and far are computed there, from the locked row and the item `find` or the list gave, never from a row read earlier. It returns one of:
     - a move: the new trigger scope, `wait_until`, the new claim key and expiry, and the waiting row's new output;
     - `same`: the locked row already has this date;
     - `end` with a reason (*past*, *moved*): written in the same transaction (run `cancelled` with the reason, open rows closed, the link kept with the run, the claim released only with no step rows);
     - `leave`: the run went into a retry or check backoff since the lookup.
   Gone isn't a `$build` answer: it stays in `Cancellation`. The Worker's own checks keep ending runs the way they do today (`DueCheck::end()`, the Executor's `cancel()`); their `$build` only moves or answers `same`.
  4. Inserts the new claim (`INSERT IGNORE`), deletes the old one, `INSERT … ON DUPLICATE KEY UPDATE` the link, and saves the run through `RunStore::save()`, so `index_emails()` still runs. It writes the row output through `RunStepStore`.
- Answers: `MOVED`, `SAME` (already this date: the second of two reports), `ENDED` (`$build` answered `end`, written), `LEFT` (`$build` answered `leave`), `LOST` (no longer in `$expect`), `TAKEN`, `FAILED` (a query returned false; all rolled back).
- `SAME`, `LEFT`, `LOST` and `TAKEN` commit an empty transaction, so `Transaction::run()` logs nothing. Only `FAILED` logs "Could not move a due run to its new date". What each caller does with each answer: [move() answers](#move-answers).
- **In-memory scope.** The Executor saves its whole `Scope` and position after every step (`Executor::slice()`), so a move written only to the row would be overwritten by the next save. After MOVED, the caller copies the new `due_date`, facts and `claim_key` into its in-memory scope before anything else is saved: the Worker's start check into `$run['scope']` (as PR a's re-key does), and `before_action()` into the Executor's `Scope` (`set_trigger_data()`). `move()` returns the scope it wrote, so the caller copies exactly that. After a rollback nothing is copied, and the in-memory scope stays the old one.
- **Lock order, everywhere**: the runs row, then `trigger_claims` (new key, then old key), then `due_runs`, then `run_steps`.
  - The Worker's start-check and before-action moves lock their own `running` row first too, so no path holds a claim while it waits for a runs row.
  - Two moves of one run: the second waits on the runs row, then reads `SAME` or `LOST`.
  - Two runs moving to one key: the second `INSERT IGNORE` waits on the first's new record, then reads 0 rows → `TAKEN`, or inserts if the first rolled back.
  - `Cancellation`'s single `UPDATE … WHERE status = waiting` takes only the runs row, then writes the steps and claims after it.
  - `RunStore::claim()` (the Worker taking a waiting run) waits on the lock, then reads the new `wait_until`.
- Gains: one tested path instead of four, and one winner for two hooks, or a hook and the sweep, at once.
- Costs: `TriggerClaimStore::rekey()` and `RunRepository::rekey_subject()` go away, and their tests move to `DueRunStoreTest`. A `FOR UPDATE` per move holds the run row for a few ms.

**3. Hook `yaymatik_due_changed( string $trigger_id, string $item_id )`.**
- `Core/Runtime/DueChanges` collects reports in memory, merging duplicates. When the hook fires it checks only two things, with no query and no registry:
  - the id rule (`DueList`'s pattern, made public as `DueList::valid_id()`);
  - the trigger is in `WorkflowStore::active_trigger_ids()` (autoloaded option; null on a read error counts as active, as `is_trigger_active()` does).
- It never touches `StepRegistry` or `ModuleRegistry` when the hook fires. Both cache on first use (`StepRegistry::all()`, `ModuleRegistry::modules()`), so a hook fired before `init` would build them without the modules of plugins that register later, for the whole request.
- **The flush** checks that the trigger is a registered due trigger (`StepRegistry::get()`), drops the reports of any other, then looks the items up in `due_runs` joined to live `runs`, in chunks of 200 hashes (one query each, `KEY item`). It drops items with no live run and queues `yaymatik_due_change` jobs `[ trigger_id, ids ≤ 50, find_tries, busy_tries ]` for the rest.
- The flush runs at `shutdown`, and early once 500 items are collected, so a WP-CLI import doesn't grow without limit. The early flush waits for `did_action( 'init' )`: before it, reports keep collecting.
- The shutdown handler catches every `Throwable` and logs it ("Could not queue due-date changes: …"). It never throws.
- The job:
  1. reads its items' live runs in one query;
  2. calls `find` once per item that still has one;
  3. applies Decision 4;
  4. stops after 20 s (`Clock::elapsed()`) and queues what's left as a new job.
- `find` throws → the item is requeued after 2, 5 and 15 minutes (`Executor::UNAVAILABLE_BACKOFF`), then dropped. The run's own checks still cover it.
- **Args size**: Action Scheduler 4.1.0 (bundled with WooCommerce here) allows 8,000 characters of JSON args in its DB store (`ActionScheduler_DBStore::$max_args_length`). Past 191 they go to `extended_args`. 50 ids of 64 characters ≈ 50 × 67 + a 100-character trigger id + 30 ≈ 3,500. The base store's 191 applies only to the old posts store, which WooCommerce no longer uses. The test pins 50 × 64 under 8,000.
- **Lost if the process dies before shutdown**: the reports of that request.
  - A PHP fatal error still runs shutdown functions.
  - A process killed outright (out-of-memory kill, FPM `request_terminate_timeout`, `kill -9`) doesn't.
  - Those items then follow by the sweep (when the new fire day is swept) and by the check before the next action. A run waiting on a Wait wakes at its old time and holds or ends there.
- Gains: one cheap call for a plugin. No query per call, and no job for items no run waits on (`check-due-dates`: 5,000 such items call `find` zero times).
- Costs: reports reach runs in the next Action Scheduler pass (usually within a minute), not in the same request.

**4. In the job, by run state** (state read from the locked row; see Outcomes):
- **On a Wait or a hold**:
  - moves by d store days at the same wall-clock time (`WallClock::at()` on the new store day plus the old time's seconds); already past → now;
  - not ahead → ends *past*;
  - far later → Decision 6.
- **Queued or running**: link and scope stay. The job checks that item again after 1 minute, at most 5 times (`busy_tries`), to catch a run that went into a Wait meanwhile.
- **Retry or check backoff**: never shifted; its next check decides.
- **Gone**:
  - every waiting run (Wait, hold, backoff) ends at once through `Cancellation::due_gone( $ids, $reason )`, which reuses `cancel()`, `RunStepStore::cancel_waiting()` and `RunStore::unstarted_due_claims()`, so a claim goes only with no step rows;
  - queued and running runs end at their next check.
- Gains: a waiting series follows the date as a whole; a busy run isn't raced.
- Costs: a run busy more than 5 minutes runs on its old date until its next check (which then holds or ends it).

**5. Hold.** A hold happens when steps have run, the date is later and not far, and the check before an action finds it.
- **Before holding**, the Executor checks `queue->available()`. Without a queue it fails the row and the run as `Executor::wait()` does ("This run can't wait: Action Scheduler is not available."), and the action doesn't run.
- In one `DueRunStore::move()` (`$expect` = `running`) it writes:
  - the re-key, scope and link;
  - the run `waiting` with `wait_until` = now + d store days, same wall-clock time;
  - the Executor's own position (not the locked row's: on a run's first step the stored position is still null) with `retry = { row, hold: true }`;
  - the action row `waiting`, attempt unchanged, error NULL.
- After MOVED, the Executor's `Scope` gets the new `due_date`, facts and `claim_key` (Decision 2). After the commit, and before `reschedule()`, it checks again that the workflow is active and that `stop_reason()` is null, as `wait()` and `retry_wait()` do: Cancellation only finds runs already saved as waiting. If either fails, the run is cancelled with that reason. Then `reschedule()`.
- `Executor::position()` keeps `hold`. The reopen leaves `attempt` as it is when `hold` is set.
- On wake the row reopens, the check runs again and the action runs only if the date is still the saved one.
- **Failures, neither early:**
  - A query that fails inside `move()` rolls everything back: the old date, no hold. The row waits on `UNAVAILABLE_BACKOFF` (FAILED in [move() answers](#move-answers)) and the next try checks again.
  - A process that dies after the check and before the hold commits leaves the old date and the action row `running`. Recovery ends that row "Interrupted." under the step's error policy (`Executor::outcome()`, the `running` case). A replay then reopens it, and the check before the action runs again.
- Gains: no repeated coupon or email (PR a's cost) and no early send.
- Costs: a new marker every reader of `position.retry` must know (see Risks for review).

**6. Far moves.** A date moved later by `DueMove::FAR_DAYS` = 28 store days or more, whose new fire day is after today, ends the run *moved* instead of shifting or holding it. The claim on the old date is kept if steps ran, and the sweep starts a fresh run on the new fire day. When the sweep itself finds such a waiting run (its new fire day is in this sweep), it ends that run and starts the new one in the same pass.
- Recorded as departure 7 from SC11 (for Mike).
- **Year 9999.** The far rule needs the new fire day, so it can't run before one is computed. Uncapped, `DueTiming::shift( '9999-12-31', 3 )` gives `10000-01-03`, which sorts before any 2027 day as text: an "after" run would read as not far, and its claim expiry wouldn't fit a MySQL `date`. So `DueTiming::shift()` caps its result at `9999-12-31`, which covers fire days, due days and claim expiry. A capped "after" fire day is 9999-12-31: after today, so far.
- Tested with a due date of 9999-12-31, "before" and "after": in the hook job, at the check before an action, and at the start check with no step rows (PR a's "later, fire day after today" end). No claim or expiry is ever written past 9999-12-31.
- Gains: a coupon extended by months gets a fresh series instead of a run parked for months, whose Waits and settings would be stale.
- Costs: steps that ran before the move run again in the fresh run (a first reminder sent twice, months apart).

**7. Start check with step rows.**
- Gone: ends (claim kept).
- Moved, any way: goes on without saving and without setting `DueCheck::READ`, so the check before the next action decides (hold, move, end).
- With no step rows, PR a's rules stay.
- Gains: a recovered or replayed run follows the date like any other.
- Costs: one more `find` (the start check's, then the action's).

**8. Sweep.** Before the claims, `Dispatcher::due()` looks up the live linked runs of the whole page in one query (`item_hash IN (…)` for the page's items, joined to live `runs`, workflows of `$takes`), without asking `matches` again for those.
- A live run of the same workflow and item that is waiting (Wait or hold) is moved by the job's code path; queued, running or in a backoff, it is left to its own check.
- Either way no second run and no claim.
- The timing for "ahead", fire day and far comes from the run's pinned version (`DueTiming::of_graph( graphs->graph( version_id ) )`).
- Gains: a plugin that never reports still gets runs moved, not doubled.
- Costs: one indexed query per page of 200.

**9. Wait until.** `Step::moved_wait( array $config, int $shifted, int $now, array $output ): array` returns `[ 'until' => int, 'output' => array ]`.
- Core calls it on the step of the run's waiting row. The default returns `max( $shifted, $now )` and the output unchanged.
- `WaitUntil` overrides it with `TimeOfDay::next( max( $shifted, $now ) - 1, … )`. That lands on the shifted time itself when its time and weekday are allowed, else the next allowed one, never before now. It rewrites `until`.
- The method uses `$now` from the caller's Clock, not `time()`, so tests use a fake clock.
- Gains: free core shifts any wait without naming Pro.
- Costs: a public method on the step contract (core's; extensions' actions don't wait).

**10. `due_runs` as in D8.**
- Written right after `create_run()` and before `queue_run()` in `Dispatcher::due()`, with `INSERT … ON DUPLICATE KEY UPDATE`, so a reused run id (MySQL 5.7 after a restart, `RunStore.php:88`) overwrites a stale row.
- `RunStore::delete_with_steps()` deletes links after the steps and before the runs row.
- `Schema::DUE_SINCE` becomes 21, the one gate: `due_ready()` gates the sweep, the hook's shutdown and the job.
- No backfill for DB 20 dev runs. A missing link only means a crash between `create_run()` and the link, and the start check writes it (in its scope save, or as a lone upsert when it goes on unchanged).
- Test runs are never linked.
- Gains: an indexed lookup instead of a search in `scope`.
- Costs: one small row per due run, kept until Cleanup deletes the run.

**11. Only the current Wait shifts.** The waiting row's step is shifted; For each frames, their items and later Waits are untouched (each later Wait counts from when it starts).
- Gains: no walking of loop state.
- Costs: a series whose later step depends on the date only follows it through its next check.

**12. Free edition, as D9.** `due_runs`, the hook, moves, holds and the sweep's match are free core. Only Wait until's override is Pro.
- Gains: one API in both editions.
- Costs: none.

## Checkpoints

Before CP1, build a cc93649d free and Pro zip (`./run.sh release` from a throwaway worktree on cc93649d) for the 20 → 21 upgrade check. Build it before any code change.

1. ✅ **Storage and link, DB 21** (4da599c6) — Risk: 3
   - `Schema`: `DUE_RUNS` table (`run_id` PK, `workflow_id`, `item_hash` char(64), `due_on` date, `KEY item (item_hash, workflow_id)`), `DB_VERSION` 21, `DUE_SINCE` 21, the table in the install check's list.
   - `Uninstaller::TABLES` gets `due_runs`.
   - `Core/Storage/DueRunStore`: `hash( trigger, item )`, `link()`, `live_for_items( hashes, ?workflow_ids )`, deletion in `RunStore::delete_with_steps()`.
   - `Dispatcher::due()` links after `start_run()`, before `queue_run()`.
   - The hard-coded `'20'`s move to `'21'` in `SchemaTest`, `DueSweepTest`, `DueCheckTest`, `DueActionTest`, `DueHttpRequestTest`, `check-upgrade.php` (lines 68, 905, 1768), `check-consent.php`, `check-run-limit.php`.
   - Tests:
     - `SchemaTest` (21 only with the table; missing table keeps 20);
     - `UninstallerTest`;
     - `DueRunStoreTest` (link upsert over a stale row; delete order; lookup by chunk; EXPLAIN shape string);
     - `DispatcherDueTest`: a started run is linked before it is queued; a refused start leaves no link; a test run has none.
2. ✅ **Move operation, queue and shifted waits** (4c8b9086) — Risk: 3
   - `DueRunStore::move()` (Decision 2) replaces `TriggerClaimStore::rekey()` and `RunRepository::rekey_subject()`; `FakeRunRepository` follows.
   - `RunStepStore::set_output()` for the waiting row, inside the transaction.
   - `Queue::reschedule( int $run_id, int $at ): bool`: `ActionSchedulerQueue` does `as_unschedule_all_actions( HOOK, [ run_id ], GROUP )`, then `as_schedule_single_action()`.
   - `FakeQueue` gets `$dedupe` (mirrors `enqueue()`'s pending check) and records reschedules.
   - `Core/Runtime/DueMove` (state of a run, d, ahead, far, shifted time).
   - `DueTiming::shift()` capped at 9999-12-31 (Decision 6).
   - `Step::moved_wait()` and `WaitUntil::moved_wait()`.
   - The Worker's start check uses `move()` (`$expect` running), copies the returned scope into `$run['scope']` only after MOVED, and writes a missing link.
   - Tests:
     - `DueRunStoreTest`: MOVED (returns the scope it wrote), SAME, LOST, TAKEN (with and without rows: key kept with rows), FAILED rolled back at each write, lock order (query log: `FOR UPDATE` first);
     - two moves of one run (second reads SAME);
     - `ActionSchedulerQueueTest`: reschedule replaces a later pending job; `enqueue()` alone doesn't;
     - `DueTimingTest`: `shift( '9999-12-31', 3 )` is `9999-12-31`; an "after 3" fire day and the claim expiry of a 9999-12-31 item are `9999-12-31`;
     - `DueMoveTest`: d across DST (Europe/Berlin, America/New_York), shifted Wait keeps its wall-clock time and seconds, earlier and past → now, FAR_DAYS boundary 27/28, 9999-12-31 before and after (far);
     - start check, no step rows: a date moved to 9999-12-31 ends *moved*, claim released, for "before" and "after"; FAILED → `position.check` wait and `$run['scope']` still the old one;
     - `WaitUntilTest`: an allowed shifted time is kept, a disallowed one goes to the next allowed one, never before now, `until` rewritten;
     - the PR a re-key tests now go through `move()` with their PR a expectations.
3. ✅ **Checks and hold** (49e24ba6) — Risk: 3
   - `DueCheck::start()` with rows (Decision 7).
   - `DueCheck::before_action()` returns `move` / `hold` / `cancel`.
   - Executor:
     - the earlier-ahead move on the running row, its scope copied into the Executor's `Scope` after MOVED;
     - LOST stops the slice without acting and returns the run's current status;
     - the hold: `queue->available()` first, the transaction with the Executor's own position, the `Scope` copied, the active and `stop_reason()` checks after the commit, then `reschedule()`;
     - `position()` keeps `hold`, and the reopen keeps `attempt` for a hold.
   - Replay drops `retry` as today (a held run is waiting, not failed, so it is never replayed while held).
   - Cancellation and `RunStepStore::cancel_waiting()` close a held row.
   - Health check: a held run has its rescheduled job.
   - Tests: the "Existing tests" table below, plus:
     - an earlier-ahead move before an action, then a second step: at the end of the run the saved scope, the link and the claim all hold the new date;
     - a hold saves the date, so a second wake with the same date acts;
     - a hold on the run's first step (stored position null) saves a position whose queue starts at that step;
     - a hold moved again holds by the new d;
     - a hold with no queue (`available()` false) fails the run as `wait()` does, and the action doesn't run;
     - a Deactivate during the slice that holds (the workflow reads inactive after the commit): the run ends cancelled "The workflow was deactivated.", no job is rescheduled, and the claim is kept;
     - a failed query inside the hold's `move()` (FAILED): rolled back to the old date and no hold, the row waits on `UNAVAILABLE_BACKOFF`, the Executor's `Scope` still holds the old date, and the next try checks again;
     - a process that dies after the check and before the hold commits (row left `running`, old date): recovery ends the row "Interrupted." under its error policy; a replay reopens it and the check runs again; the action never runs on the old date;
     - attempt unchanged and no "Tried" count on a held row with Retries 3;
     - a held run cancelled by Update keeps its claim;
     - far later before an action ends *moved* with the claim kept, including a date moved to 9999-12-31 with "before" and "after";
     - earlier not ahead ends *past*;
     - TAKEN before an action ends row and run, key kept; LOST (a Cancellation between the find and the lock) acts on nothing;
     - start check with rows: gone ends, moved goes on without `READ`.
4. ✅ **Hook, job and sweep** (ca248fe4) — Risk: 3
   - `DueChanges`: collect (id rule and active ids only), merge, the flush (registered due trigger, lookup, jobs of 50) at shutdown or at 500 once `init` has run, a shutdown handler that catches and logs.
   - Job `yaymatik_due_change` (one query, `find` per item, 20 s budget, find backoff 2/5/15, busy 1 min × 5).
   - `Cancellation::due_gone()`.
   - `Dispatcher::due()`'s page lookup and live-run rules (Decision 8).
   - Registered in boot; `yaymatik.php`'s deactivation list unschedules `yaymatik_due_change` (it has args, as `yaymatik_due_page`).
   - Tests:
     - `DueChangesTest`: bad id and inactive trigger ignored with no query; a hook fired before `init` doesn't touch `StepRegistry` (or `ModuleRegistry`), and 600 reports before `init` stay collected until it; a non-due trigger dropped at the flush; duplicates merged; no live run → no job and no `find`; 120 items → 3 jobs; 50 × 64-character ids under 8,000 JSON characters; flush at 500 after `init`; a throw inside the flush is logged, not thrown;
     - `DueChangeJobTest`: each Outcomes row of the hook table; the sweep moves a run between the job's lookup and its lock → the job answers SAME and ends nothing; a run that went from its Wait into a backoff in between is left alone (LEFT); a run whose item is past or far is ended inside `move()` (ENDED); MOVED reschedules; SAME does nothing; LOST requeues the item after 1 minute (busy, ≤ 5); TAKEN ends the run, key kept with step rows; FAILED requeues on the find backoff; two jobs for one item → one move; 20 s budget requeues the rest; `find` throws → 2, 5, 15, dropped; queued item rechecked ≤ 5 times; a run that entered a Wait between rechecks is moved; a 9999-12-31 date ends *moved*;
     - `DispatcherDueTest`: each Outcomes row of the sweep table; MOVED counts as moved, not started, and lands in no "started" list; LOST and FAILED start and claim nothing for that workflow and item; TAKEN ends the run; one lookup query per page; far later in this sweep ends the old run and starts one new run; far later when the old run woke first (LOST) claims and starts nothing;
     - two live runs of one item (a replayed failed run beside a new one): both move, and the second to reach a held key ends *taken*, keeping its key.
5. ✅ **Run detail, example, scripts, docs, upgrade** (2a09e346) — Risk: 2
   - `RunPresenter`: a held row gets `held: { until, label, date }`, never `nextTryAt`.
     - `until`: the run's `wait_until` (ISO).
     - `date`: the run scope's `due_date` (the new date the hold saved).
     - `label`: the trigger's `due.label`. When the trigger's plugin is off, it comes from `StepIndex`'s kept `facts.due_date` label, as `DueCheck::before_action()` reads it, and else "the due date".
   - `runResults.ts`: a held row shows *"Reward expiry moved to 2027-03-30. This step waits until Mar 28, 2027 at 8:00 AM so it doesn't run early, then checks the date again."* The date and time come from `shortDayTime()`: store zone, the year when it isn't this year, "at" before the time in the site's time format. No "Tried N of M", no "Next try at".
     - With the plugin off, the line is the same, with the kept label.
     - When the run wakes with the plugin still off, the check makes the step Skipped "Can’t check Reward expiry: Acme Rewards isn’t active." (PR a), and run detail shows that instead.
     - Vitest for both; `./run.sh meta-fixture` if meta changes.
   - Example extension:
     - `extend` and `use` fire `yaymatik_due_changed`;
     - `extend <id> <Y-m-d> --no-report` stands for a plugin that can't report;
     - `extend` prints "Reward D now expires 2027-03-30." and, with `--no-report`, adds " (not reported)".
   - Dev scripts:
     - **Pretended Waits** (in `dev/scripts/lib/due-dev.php` only; `Wait` doesn't change). `Wait::run()` counts from `time()`, but the scripts pretend a 2027 day. Each time a script leaves a run `waiting` on a Wait it started in that call, it rewrites `wait_until` to the pretended now plus the real time left (`wait_until − time()`), rounded up to the whole minute, so a 1-day Wait swept at 2027-03-07 08:00 waits until 2027-03-08 08:00. A hold and a shifted Wait already count from the pretended clock and are left as they are.
     - `Yaymatik_Due_Queue` implements `reschedule()` by recording the run in its own `moved` list, never in `now`, so a moved run is neither run nor counted as started.
     - `yaymatik_due_dev_status()` prints a waiting run's `wait_until` in store time: "Run 12 (reward A): waiting until 2027-03-08 08:00.".
     - `./run.sh due-changes --wp-env <Y-m-d>` runs the pending `yaymatik_due_change` jobs (claimed from Action Scheduler and marked complete) as if today were the date at 08:00 store time, through the dev queue. It prints one line per run: "Run 12 (reward A): moved to 2027-03-12, waits until 2027-03-10 08:00." / "Run 12 (reward C): cancelled, "<reason>"." / "Run 12 (reward A): left to its next check.", then "N change job(s) run.".
     - `due-sweep` counts moved runs apart from started ones, from `Dispatcher::due()`'s counts: "0 run(s) started for 2027-08-08, 1 moved.", then a line per started run and a "moved to …" line per moved run.
     - `due-reset` also prints "N run link(s)".
   - `check-due-dates`:
     - 5,000 changed items with no live run → `find` called 0 times and 0 jobs;
     - `EXPLAIN` of the change lookup and the page lookup uses `item`;
     - the page lookup is one query (`SAVEQUERIES`);
     - a hook storm of 200 reports for one item → one job, one move.
   - `check-extension` covers extend and use with the hook.
   - Docs:
     - `docs/extension-api.md`: §5.3 the hook (when to fire it, no date, what core does, what a lost report costs) and §16 the 1.1.0 line;
     - `./run.sh extension-stubs`, `SurfaceTest`, `StubsTest`;
     - `tests/Contract/DueListContract.php`: an optional check that a change the team makes fires the hook with the trigger id and item id;
     - `docs/workflow-core-design.md` § Due dates (moves, hold, far, link, limits);
     - `docs/workflow-core-decisions.md` "DD" (these Decisions, the replaced D5, D7 and D8);
     - the scheduling roadmap's SC11 row, and departures for Mike.
   - Upgrade:
     - `./run.sh check-upgrade --wp-env` 8 → 21 from `/Users/imac/yaymatik-submitted/` (Lite→Lite, Pro→Pro, Lite→Pro);
     - 20 → 21 from the cc93649d build: claims, waiting runs and `expires_on` kept, `due_runs` present and empty, DB 20 due runs unlinked and linked by their start check.
   - Then `check-all --wp-env` and `--wp-env-min`.

## Existing tests that expect "ends when moved"

| Test | PR a expects | PR b expects |
|---|---|---|
| `DueActionTest::test_a_moved_item_cancels_the_action_with_its_new_date` (Wait → mail, 03-10 → 03-12) | Run and mail row cancelled "moved to 2027-03-12." | Run `waiting`, mail row `waiting` with `retry.hold`, `wait_until` = now + 2 days; claim and link on 03-12; at that time the mail sends with 2027-03-12 (renamed `…_holds_the_action_until_its_new_date`) |
| `DueCheckTest::test_a_run_with_step_rows_never_moves_and_keeps_its_claim` (rows, 03-10 → 03-09) | Cancelled "moved to 2027-03-09.", claim on 03-10 | Start check goes on unsaved without `READ`; the first action's check moves it to 03-09 (claim and link) and the run completes (renamed `…_goes_on_and_its_next_action_check_moves_it`) |
| `DueCheckTest::test_a_moved_run_with_step_rows_leaves_the_old_date_blocked_and_the_new_one_to_its_sweep` (rows, 03-10 → 03-20) | Cancelled; the sweep of 03-17 starts a second run | The first action holds 10 days (claim and link on 03-20); the old date's sweep starts none; the sweep of 03-17 finds the live held run and starts none: 1 run (renamed `…_is_held_and_the_sweep_starts_no_second_run`) |
| `DueCheckTest::test_a_new_date_this_workflow_already_handled_ends_the_run` (no rows) | Cancelled *taken*, claim released | Same, through `move()` |
| `DueCheckTest::test_a_later_date_whose_day_is_still_to_come_is_left_to_its_sweep`, `…_a_date_moved_into_the_past_ends_the_run`, `…_a_failed_move_keeps_the_old_claim_and_waits`, `…_a_scope_save_that_fails_after_the_new_claim_puts_both_back` (no rows) | PR a | Unchanged; the last two through `move()` |
| `TriggerClaimStoreTest` re-key cases (free, taken, expired, failed) | `rekey()` | Moved to `DueRunStoreTest` on `move()`, same answers plus SAME and LOST |
| PR a browser step 12 (moved after a step) | Cancelled, then a second run for D | Replaced by steps 7–9 below |

## Browser steps for Jack

These run after CP5, in one pass, on Pro on wp-env. The free edition can't be opened on wp-env (admin-shell sends the page to Licenses when `yaymatik_dev_edition` is `lite`); Lite is covered by PHPUnit Lite, `check-edition` and the free `check-upgrade` runs.

- The dev scripts run as if today were the given date, at 08:00 store time, and queue no Action Scheduler job for a run.
- A Wait a script starts counts from the pretended clock: a 1-day Wait swept on 2027-03-07 waits until 2027-03-08 08:00.
- `wake-run` ends any wait, a hold included.
- `due-changes` runs the change jobs that a reward command queued. Run it right after that command, before you open any admin page, so the site's own Action Scheduler doesn't run them first at the real time.
- Ids are the ones the commands print: reward A is the first `expire`, and so on.
- Each sweep below finds only the rewards its step names.

1. Run:

   ```
   ./run.sh seed --wp-env
   ```

   → "Success: Seeded. Customer login: yay-seed-customer / yay-seed-customer".
2. Run:

   ```
   pnpm wp-env run cli wp acme-rewards expire yay-seed-customer 2027-03-10
   ```

   → "Reward A expires 2027-03-10.".
3. Build the workflow:
   1. YayMatik → **New workflow** → **Choose a trigger** → search "Reward expires" → pick it.
   2. **When**: type 3, choose "days before". The card reads "3 days before Reward expiry".
   3. Under the trigger add **Wait** (1 day), then **Generate coupon** (any amount), then **Send email**. In its message, **Insert variable** → Reward expiry, and the coupon's Coupon code.
   4. **Save** → **Activate**.
4. Run:

   ```
   ./run.sh due-sweep --wp-env 2027-03-07
   ```

   → "1 run(s) started for 2027-03-07, 0 moved.", "Run <A's run> (reward A): waiting until 2027-03-08 08:00.".
5. Later date, reported. Run:

   ```
   pnpm wp-env run cli wp acme-rewards extend A 2027-03-12
   ./run.sh due-changes --wp-env 2027-03-07
   ```

   → "Reward A now expires 2027-03-12.", then "Run <A's run> (reward A): moved to 2027-03-12, waits until 2027-03-10 08:00." and "1 change job(s) run.". **Workflow runs** → A's run: the trigger data shows Reward expiry 2027-03-12, and the Wait waits until Mar 10, 2027 at 8:00 AM.
6. Run:

   ```
   ./run.sh wake-run --wp-env <A's run> 2027-03-10
   ```

   → "Run <A's run> (reward A): completed.". Reload the run: the Wait, Generate coupon and Send email are completed; the email shows 2027-03-12 and a coupon code (coupon 1).
7. Hold (a plugin that doesn't report). Run:

   ```
   pnpm wp-env run cli wp acme-rewards expire yay-seed-customer 2027-03-28
   ./run.sh due-sweep --wp-env 2027-03-25
   pnpm wp-env run cli wp acme-rewards extend B 2027-03-30 --no-report
   ./run.sh wake-run --wp-env <B's run> 2027-03-26
   ```

   → "Reward B expires 2027-03-28.", "1 run(s) started for 2027-03-25, 0 moved.", "Run <B's run> (reward B): waiting until 2027-03-26 08:00.", "Reward B now expires 2027-03-30 (not reported).", then "Run <B's run> (reward B): waiting until 2027-03-28 08:00.".
8. Open B's run. The Wait is completed. Generate coupon is waiting and reads "Reward expiry moved to 2027-03-30. This step waits until Mar 28, 2027 at 8:00 AM so it doesn't run early, then checks the date again." There is no "Tried … times" and no "Next try at". The trigger data shows Reward expiry 2027-03-30. In **Marketing → Coupons**, the newest coupon is coupon 1: this workflow made no other.
9. Run:

   ```
   ./run.sh wake-run --wp-env <B's run> 2027-03-28
   ```

   → "Run <B's run> (reward B): completed.". The email shows 2027-03-30 (coupon 2).
10. Gone, reported. Run:

    ```
    pnpm wp-env run cli wp acme-rewards expire yay-seed-customer 2027-04-14
    ./run.sh due-sweep --wp-env 2027-04-11
    pnpm wp-env run cli wp acme-rewards use C
    ./run.sh due-changes --wp-env 2027-04-11
    ```

    → "Reward C expires 2027-04-14.", "1 run(s) started for 2027-04-11, 0 moved.", "Run <C's run> (reward C): waiting until 2027-04-12 08:00.", "Reward C used.", then "Run <C's run> (reward C): cancelled, "Reward expiry is no longer due."" and "1 change job(s) run.". In run detail the Wait is cancelled with that reason, and in **Marketing → Coupons** the two newest coupons are still coupons 1 and 2.
11. Earlier, past. Run:

    ```
    pnpm wp-env run cli wp acme-rewards expire yay-seed-customer 2027-04-24
    ./run.sh due-sweep --wp-env 2027-04-21
    pnpm wp-env run cli wp acme-rewards extend D 2027-04-20
    ./run.sh due-changes --wp-env 2027-04-21
    ```

    → "Reward D expires 2027-04-24.", "1 run(s) started for 2027-04-21, 0 moved.", "Run <D's run> (reward D): waiting until 2027-04-22 08:00.", "Reward D now expires 2027-04-20.", then "Run <D's run> (reward D): cancelled, "Reward expiry moved to a day already past."" and "1 change job(s) run.".
12. Far later. Run:

    ```
    pnpm wp-env run cli wp acme-rewards expire yay-seed-customer 2027-05-10
    ./run.sh due-sweep --wp-env 2027-05-07
    pnpm wp-env run cli wp acme-rewards extend E 2027-07-01
    ./run.sh due-changes --wp-env 2027-05-07
    ./run.sh due-sweep --wp-env 2027-06-28
    ```

    → "Reward E expires 2027-05-10.", "1 run(s) started for 2027-05-07, 0 moved.", "Run <E's run> (reward E): waiting until 2027-05-08 08:00.", "Reward E now expires 2027-07-01.", then "Run <E's run> (reward E): cancelled, "Reward expiry moved to 2027-07-01."" and "1 change job(s) run.". The last sweep prints "1 run(s) started for 2027-06-28, 0 moved." and "Run <E's new run> (reward E): waiting until 2027-06-29 08:00.".
13. The sweep moves an unreported run. Run:

    ```
    pnpm wp-env run cli wp acme-rewards expire yay-seed-customer 2027-08-10
    ./run.sh due-sweep --wp-env 2027-08-07
    pnpm wp-env run cli wp acme-rewards extend F 2027-08-11 --no-report
    ./run.sh due-sweep --wp-env 2027-08-08
    ```

    → "Reward F expires 2027-08-10.", "1 run(s) started for 2027-08-07, 0 moved.", "Run <F's run> (reward F): waiting until 2027-08-08 08:00.", "Reward F now expires 2027-08-11 (not reported).", then "0 run(s) started for 2027-08-08, 1 moved." and "Run <F's run> (reward F): moved to 2027-08-11, waits until 2027-08-09 08:00.". **Workflow runs** lists one run for reward F, and its trigger data shows Reward expiry 2027-08-11.
14. Settings → **Health check**: no stuck-run row and no "The daily due-date check isn’t running on time" row. Every waiting run waits until a 2027 time, so none is overdue.
15. Run:

    ```
    ./run.sh due-reset --wp-env
    ```

    → "Deleted 1 workflow(s), 7 run(s), 7 run link(s), 2 coupon(s), 6 reward(s), 7 due-date claim(s), 1 sweep marker(s), 0 diagnostic(s).".
    - `due-reset` deletes every reward in the example's table: a reward left on the site before step 1 adds to the 6.
    - Runs: A, B, C, D, E (old and new), F.
    - Claims: A on 03-12 and B on 03-30 (both moved, old keys deleted), C and D kept (their Wait ran), E's old 05-10 kept plus its new 07-01, F on 08-11 (moved).
    - **Marketing → Coupons** no longer lists coupons 1 and 2.

## Risks for review

- `DueRunStore::move()` replaces PR a's re-key on the Worker's path. Every PR a re-key test must pass through it unchanged.
- A `FOR UPDATE` on `runs` inside a transaction is new in this codebase. The lock order (Decision 2) must hold in every caller, and the `Transaction::run()` callable must never open a nested transaction.
- `reschedule()` cancels pending jobs by args. An in-progress job for the run isn't touched; it can't claim a run whose `wait_until` moved later, and if moved earlier it may run it first, after which the new job finds nothing.
- `retry.hold` is a new marker for every reader of `position.retry`: Executor, RunPresenter, Replay, HealthCheck, Cancellation.
- The in-memory scope: a move that skips copying its scope into `$run['scope']` or the Executor's `Scope` is silently undone by the next save. The two-step test (CP3) guards it.
- A hold must re-check the workflow and `stop_reason()` after its commit, as `wait()` does; a missing check leaves a run waiting after a Deactivate that Cancellation never saw.
- The hook may fire before `init`. Any registry read there caches a module list without later plugins for the whole request, so only the id rule and the active-ids option are read until the flush.
- `DueTiming::shift()`'s cap changes a PR a function every fire day and expiry goes through. Only results past 9999-12-31 change; PR a's DST and fire-day tests must pass unchanged.
- The dev scripts' pretended Waits differ from a real site's (real time). Only the dev scripts change: the unit tests cover the real Wait on a fake clock.
- Shutdown work runs in every request that fired the hook: one query per 200 items. A plugin firing it in a hot path still queries once per request.
- Far moves end a run whose earlier steps ran. The fresh run repeats them.
- The DB 20 → 21 upgrade adds a table only. Dev runs from DB 20 are unlinked until their start check.

## Limits to document (design § Due dates, extension-api §5.3)

- An item with no live run, moved to a date whose fire day has passed, gets no reminder (no run to move, and the sweep doesn't look back past yesterday).
- Runs started by Call workflow carry no due item: they don't follow the date.
- A date moved earlier by more than the current Wait has left makes later steps late: the Wait ends now, and later Waits count from then.
- A report is lost with its process if the process is killed before shutdown. The sweep and the next check before an action still catch the move.
- A run busy (queued or running) for more than 5 minutes after a report follows the date only at its next check.
- Fire days and claim expiry stop at 9999-12-31: an item due then is treated as far away and never fires "after" it.
- A hold needs Action Scheduler: without it, the run fails at the action as a Wait does.

## Out of scope

- SC3 (PR c), SC5–SC10.
- Shifting For each frames or later Waits (Decision 11).
- A per-workflow far threshold, or a setting for it.
- Backfilling links for DB 20 dev runs.
- YayLoyalty's and YayPricing's own calls to the hook (their teams).

## Departures from SC11's requirements (for Mike)

PR a's departures 1–5 stand. Departure 6 (PR a: a run that already ran steps ends) is removed by this PR. New ones:

7. A date moved later by 28 store days or more (fire day still to come) ends the waiting run, and a fresh run starts on the new fire day; earlier steps run again.
8. A run that is queued or running when the report comes follows the date at its next check, or when the report job comes back (1 minute, up to 5 times).
9. A report lost with its process is caught by the sweep and the next check, not at once.

## Deviations

- CP1: `DueRunStore::live_for_items()` waits for CP4, its first caller. The link tests went into `DueSweepTest` (its sweep fixture), not a new `DispatcherDueTest`; "a test run is never linked" is an assertion in `DueTestRunTest`.
- CP1 (mechanical, Jack's rule of Dec 24): `SchemaTest`'s missing-tag-table test picks `tag_links` by name instead of "all but the last table"; `UninstallerTest` feeds 20 query results instead of 19 (one per table). Their assertions are unchanged.
- CP1 (review): `delete_with_steps()` deletes links only once `Schema::due_ready()`: while DB 21 installs, the table may be missing, and a failed delete would stop Cleanup and broadcast deletes. So `RunEmailsTest`'s DELETE list stays as it was (no DB version there). `check-plugin-lifecycle` counts 16 tables.
- CP2: `RunStepStore::set_output()` became `update()` (status, error, output): the hold of CP3 writes the row's status in the same transaction. It writes only an open row, an open status, and reads 0 rows as a failure, so `move()` never reports a wait no row is in; it indexes emails as `finish()` does.
- CP2: the start check's `$build` always answers `move`: the Worker holds the `running` row, so the dates it compared still stand on the locked row (SAME can't happen there).
- CP2: `move()`'s `$build` contract (plan shapes and answers) is documented in `docs/workflow-core-design.md` in CP5, not in a long docblock (CLAUDE.md's one-line rule); the lock order is a comment in the body. The design doc's start check line already points at `DueRunStore::move()`.
- CP2 (review): `DueRunStore::end()` deletes the claim before closing the step rows, the documented lock order. `DueTiming::LAST_DAY` is private.
- CP2: `DueMove`, `Queue::reschedule()`, `Step::moved_wait()`, `RunStepStore::update()` and `move()`'s end/same/leave/row branches have their first callers in CP3 and CP4, as the plan orders; the caller search runs again after CP5.
- CP2: the moved-link tests (a run linked to its new day; a run with no link gets one) are in `DueCheckTest`.
- CP3: `before_action( $run, $scope, $position, $row )` makes the earlier-ahead move and the hold itself and answers `cancel` / `result` / `lost` / `hold` / `no_queue`; the Executor turns these into outcomes and does the after-commit checks and `reschedule()` (`held()`). `wait()` and the hold share `no_queue()`.
- CP3: the two `DueCheckTest` step-row tests of the "Existing tests" table now start from a completed `a` and a second action `b`: with only a `running` row for `a`, the row reads "Interrupted." before any check. The renamed held test's "the old date's sweep starts none" needs the sweep's live-run lookup, so it moves to CP4 (the move frees the old key; only the lookup stops a second run).
- CP3: a held run cancelled by Update keeps its claim with no code change: `Cancellation`'s claim release already reads only runs with no step rows, and a held run has some. Covered on real MySQL in `check-due-dates` (CP5). The health check needs no change: a held run has its rescheduled job.
- CP3 (review): `RunStepStore::update()` reads 0 changed rows on an open row as done (MySQL counts changed rows), checked with a `SELECT COUNT(*)`. LOST closes the row the check started (`cancelled`, with the run's reason). A run whose pinned version has no timing ends *moved* instead of *past*. The design doc's Start check and Before an action lines describe PR b. The held row's run detail (no "Tried", no "Next try at") is CP5's `RunPresenter` work.
- CP4: the job and the sweep share one move path, `Core/Runtime/DueFollow` (`$build` on the locked waiting row: state, same, ahead, far, the Wait's `moved_wait()` or the hold's shift; `reschedule()` after MOVED). Its `$swept` flag: in the sweep of the new fire day the far rule is d ≥ 28 alone, since that fire day is today (Decision 6's "ends that run and starts the new one in the same pass").
- CP4: the end reasons live in `DueMove` (`gone()`, `past()`, `moved()`, `taken()`), shared by `DueCheck`, `DueFollow` and the job; `DueCheck::scope()` is public for `DueFollow`. The lookup is `RunRepository::live_due()` over `DueRunStore::live_for_items()`; it reads null on a failed query (`last_error`, since `get_results()` gives `[]`). The job takes the gone-ender as a callable (`Cancellation::due_gone` in boot) so tests run on the fake repository.
- CP4 (mechanical, Jack's rule): `Dispatcher::due()` takes the `DueFollow` and `DueSweep`'s constructor takes one: the existing callers in `DueSweepTest`, `DueCheckTest`, `DueActionTest`, `DueHttpRequestTest` and `dev/scripts/lib/due-dev.php` pass one. What they test is unchanged.
- CP4: the plan's `DueChangeJobTest` and `DispatcherDueTest` are one `DueFollowTest` (one harness of waiting runs for the job and the sweep). `DueRunStoreTest` gained the lookup's SQL and its failure (planned in CP1, written with its first caller). The CP3-deferred "old date's sweep starts none" is back in `DueCheckTest`.
- CP4 (review): an unread page lookup makes `due()` return null and the chain stop unswept, so the next sweep catches up instead of doubling runs. The early flush at 500 goes through the catching `shutdown()`, since it runs inside the plugin's `do_action()`. A throw while one item moves puts that item on the find backoff and the job goes on. `report()`'s item id defaults to null, so a one-argument call is dropped. An item both busy and failed is queued once, on the backoff. `due()`'s `moved` count is read by CP5's `due-sweep` script.
- CP5: `Dispatcher::due()` counts only `started` and `refused`: its `moved` count had no caller but tests. `due-sweep` reads the dev queue's own `moved` list (each `reschedule()` it was given); `DueFollowTest` asserts `queue->reschedules` instead.
- CP5: `due-changes` runs the jobs it claimed once; a job they queue again (busy, backoff) goes to the real Action Scheduler at the pretended time, for the next `due-changes`.
- CP5: `extend` declares `[--[no-]report]`: wp-cli reads `--no-report` as `--report=false`, so `[--no-report]` was refused ("unknown --report parameter").
- CP5: `check-due-dates`'s EXPLAIN adds 20,000 finished runs with links (a month of a site's links) and `ANALYZE TABLE` first: with only the 667 links of the checked day, 200 lookups are a third of the table. MySQL then picks by count: a job's 50 items go by `KEY item`, 200 items by the day's 669 live runs on `KEY status` and each link by its PRIMARY key. The check asserts that no table is read in full and prints both plans, instead of "uses item" for all.
- CP5: the two-connection test runs the Worker's claim and a second move as two `wp eval-file` processes, started from inside the first move's `$build` (a `GraphSource` wrapper), and waits until `information_schema.innodb_trx` shows both in LOCK WAIT on the runs table.
- CP5: "5,000 changed items: `find` 0 times" is checked as 0 jobs queued: `find` runs only in a job.
- CP5: the contract's optional hook check is `reporting_trigger()` (null skips); `tests/stubs.php` gains `remove_action()`. Both core contract tests report.
- Final run: `check-upgrade` gains phases `due-seed`, `due-verify` and `due-link`, run only when the "from" zip has due dates (DB 20). The throwaway site maps `dev/example-extension` as acme-rewards. The generic claim checks skip `due:` claims, which have an expiry and are checked in `due-verify` (before `verify`, whose expiry cleanup deletes them). The first 20 → 21 run failed `due-link` because the seed's reward had no customer: `find` refused it, and the start check waited on its backoff (`position.check`). The seed now uses user 1, and both runs must be on their Wait.
- Review fix: `DueChanges` flushes at `shutdown` priority `PHP_INT_MAX`, not 10. A plugin that saves its items in its own shutdown handler (a later priority, or 10 but added after ours) fired the hook after the flush, and the report was lost with no log. `check-extension` phases `shutdown-report` / `shutdown-check` fire a report from a shutdown callback at priority 20 for an item a live run follows: 0 jobs at priority 10, 1 at `PHP_INT_MAX`. extension-api.md §5.3 says a report during shutdown is still taken. `Dispatcher`'s own shutdown flush has the same gap for `yaymatik_fire` and is left as it is.
- Final run: every browser step's command was run on wp-env (step 3's workflow made through `WorkflowStore`; steps 5, 8 and 14 read through the run-detail REST route and `HealthCheck`). Corrected: step 1's seed line starts "Success:"; steps 8 and 10 name the newest coupons, since a site may already have others; step 15 says a reward left on the site adds to the 6.
- Browser test (Jack, Dec 25): run on Pro, not the free edition. Free can't be opened on wp-env (admin-shell's `PluginSubmenu::redirect_to_licenses()` with `yaymatik_dev_edition=lite`, as in control-steps), so steps 1 and 15 lose the edition option commands. Lite is covered by PHPUnit Lite, `check-edition` and the free `check-upgrade` runs.

## Meta

- Target branch: feature/scheduling-due-dates-b
- Base branch: develop (origin/develop cc93649d)
- DB version: 21 (highest on any origin branch: 20)
