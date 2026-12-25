# Due dates, PR b: summary

What PR b built: a waiting run follows its item's date when the date moves or the item goes away. Also where to look when a run moved, held or ended. Plan: [due-dates-moves.md](due-dates-moves.md). PR a: [due-dates-summary.md](due-dates-summary.md). See also design §3 "Due dates" (Links, Move, Following a waiting run, Hook and job, Sweep and live runs), decisions "DD" (Moves), and extension-api.md §5.3 "Report a change".

## Flows

1. **Link.** `Dispatcher::due()` writes one `due_runs` row per started run: `run_id`, `workflow_id`, `item_hash` = sha256(trigger | item), `due_on`. It is written after `create_run()` and before `queue_run()`. `RunStore::delete_with_steps()` deletes it with the run. `due_on` always equals the run scope's `due_date`, because only `DueRunStore::move()` changes either, both in one transaction with the claim.
2. **Report.** A plugin fires `do_action( 'yaymatik_due_changed', $trigger_id, $item_id )`.
   - `Core/Runtime/DueChanges::report()` checks the id and the active trigger ids, with no query, and collects the item in memory.
   - At `shutdown`, last (`PHP_INT_MAX`, so a plugin's own shutdown handler can still report), or every 500 items once `init` ran, `flush()` keeps registered due triggers. It looks the items up in `due_runs` joined to live runs, one query per 200, and drops items no run follows.
   - For the rest it schedules `yaymatik_due_change` [trigger, ≤ 50 ids, find tries, busy tries] for now.
3. **Change job.** `DueChangeJob::run()` reads the items' live runs in one query and calls `find` once per item:
   - gone → every waiting run ends at once (`Cancellation::due_gone`, "Reward expiry is no longer due.");
   - a waiting run → `DueFollow::move()` (flow 5);
   - a queued or running run, or LOST → the item comes back after 60 s, up to 5 times;
   - `find` throws, or a move FAILED → the item comes back after 2, 5 and 15 minutes, then is dropped;
   - past 20 s → the rest goes to a new job.
4. **Sweep.** Before its claims, `Dispatcher::due()` reads the page's live links of the workflows that take today's fire day, in one query.
   - A waiting run of the same workflow and item whose `due_on` differs goes through `DueFollow::move( …, swept: true )`.
   - A run on the same date, or busy, is left alone, and no second run starts.
   - Only a far move that ENDED lets the page claim and start the new run in the same pass.
   - An unread lookup makes `due()` return null: the chain stops without marking the day swept, and the next sweep catches up.
5. **Follow** (`DueFollow::move()` on the locked `waiting` row). `DueMove::state()` tells Wait, hold and backoff apart. Then:
   - same date → SAME;
   - no longer ahead → ends *past*;
   - far → ends *moved*. Far means d ≥ 28 with the new fire day still to come; in the sweep of the new fire day, d ≥ 28 alone;
   - else it shifts by d store days at the same time of day. A Wait goes through `Step::moved_wait()`, Wait until to its next allowed time, never before now. A hold moves its `wait_until`;
   - a backoff, or no wait → LEFT.
   - After MOVED, `Queue::reschedule()` replaces the run's job.
6. **Move** (`DueRunStore::move( run, expect, build )`). One transaction:
   - `SELECT … FOR UPDATE` on the runs row; LOST when the status isn't `expect`;
   - `build( run, has step rows )` decides on the locked row;
   - then the new claim (`INSERT IGNORE`: 0 rows → TAKEN), delete the old claim, upsert the link, save the run, update the row.
   - Answers: MOVED, SAME, ENDED, LEFT, LOST, TAKEN, FAILED.
   - Lock order: runs row → `trigger_claims` → `due_runs` → `run_steps`.
7. **Start check with step rows** (a recovered or replayed run). Gone ends it with the claim kept. Moved goes on unsaved and without `READ`, so the check before the next action decides.
8. **Check before an action** (`DueCheck::before_action()`):
   - gone → the row and the run end *gone*;
   - earlier and ahead → move, run the action;
   - earlier and not ahead → end *past*;
   - far later → end *moved*;
   - later → **hold**. In the same move, the run waits d days more and the row waits with `position.retry = { row, hold: true }`; its try isn't counted. After the commit come the active and stop checks, then `reschedule()`. On wake the check runs again.
   - No queue → the row and the run fail, "This run can't wait: Action Scheduler is not available."
9. **Run detail.** A held row carries `held` (`until`, label, new date) and shows "Reward expiry moved to 2027-03-30. This step waits until Mar 28, 2027 at 8:00 AM so it doesn’t run early, then checks the date again." It shows no try count and no next try.

## move() answers

| Answer | Start check (`running`) | Check before an action (`running`) | Change job (`waiting`) | Sweep (`waiting`) |
|---|---|---|---|---|
| MOVED | The new scope into `$run['scope']`, goes on with `READ` | The new `due_date`, facts and `claim_key` into the Executor's `Scope`. Earlier-ahead: the action runs. Hold: active and stop checks, then `reschedule()` | `reschedule()` | `reschedule()`; not counted as started |
| SAME | Can't happen | Can't happen | Nothing | Nothing |
| LOST | Stops the slice, returns the run's status | Closes its row cancelled, stops the slice | Busy: back after 60 s, up to 5 times | Left to the run's check; no claim, no run |
| TAKEN | Ends *taken*, key released (no step rows) | Row and run end *taken*, key kept | Ends *taken*, key kept with step rows | Ends *taken*; no new run |
| ENDED | Not asked | Not asked | Nothing more | Claims and starts the new run |
| LEFT | Not asked | Not asked | Nothing: its next check decides | Nothing |
| FAILED | Waits on `UNAVAILABLE_BACKOFF` | The row waits on `UNAVAILABLE_BACKOFF` | Back on the find backoff | Starts and claims nothing |

## Files

- `includes/Workflow/Core/Storage/`: `Schema` (DB 21, `due_runs`, `DUE_SINCE` 21); `DueRunStore` (`hash`, `link`, `live_for_items`, `move`, `write_move`, `end`); `RunStepStore::update()`; `RunStore::delete_with_steps()` (links). `TriggerClaimStore::rekey()` is gone.
- `includes/Workflow/Core/Runtime/`:
  - `DueMove` (state, days, far, shifted, reasons);
  - `DueFollow`, `DueChanges`, `DueChangeJob`;
  - `DueCheck` (`move_due`, hold, decision 7);
  - `Executor` (HOLD, LOST, NO_QUEUE outcomes, `held()`, `position.retry.hold`);
  - `Dispatcher::due()` (links, `follow_live()`);
  - `DueSweep` (null counts stop the chain), `Cancellation::due_gone()`;
  - `DueTiming::shift()` (capped at 9999-12-31);
  - `Queue::reschedule()` (`ActionSchedulerQueue`);
  - `RunRepository::move_due()` / `live_due()`;
  - `RunPresenter` (`held`).
- `includes/Workflow/Core/Steps/Step::moved_wait()`; Pro `WaitUntil::moved_wait()`.
- Admin: `apps/admin-page/src/routes/workflows/pages/overview/runResults.ts` (`heldLine`), `packages/types/src/workflow.ts` (`RunStepRow.held`).
- Dev:
  - `dev/example-extension/acme-rewards.php`: `use` and `extend` report; `extend --no-report`.
  - `dev/scripts/due-changes.{sh,php}` (new).
  - `due-sweep` prints moves, `due-reset` prints run links.
  - `lib/due-dev.php`: pretended Waits, dev queue `moved`.
  - `check-due-dates` (EXPLAIN, reports, storm, hold, two-connection lock); `check-extension` (the hook).
- Tests: `DueRunStoreTest`, `DueMoveTest`, `DueFollowTest`, `DueChangesTest`, `DueCheckTest`, `DueActionTest`, `WaitUntilTest`, `RunPresenterTest`; `tests/Contract/DueListContract.php` (`reporting_trigger()`).

## Options, jobs, data

- Table `due_runs` (`run_id` PK, `KEY item (item_hash, workflow_id)`). Uninstall drops it.
- Action Scheduler (group `yaymatik`):
  - `yaymatik_due_change` [trigger, ids, find tries, busy tries]. Deactivating the plugin unschedules it.
  - A run's own job is replaced by `reschedule()` on each move or hold.
- Run `position.retry.hold` = a held action row. The run's `wait_until` is the hold's end.

## Limits

- Reports reach runs in the next Action Scheduler pass, usually within a minute, not in the same request.
- A report lost with its process (killed, not a PHP fatal) waits for the sweep of the new fire day or the next check. A run on a long Wait may wake at its old time first; its next action check then holds or ends it.
- A run queued or running when its item is reported moved is looked at again 5 times, a minute apart. After that it follows at its next check. A gone item's busy run ends at its next check.
- A far move (28 days or more) ends the run; the fresh run repeats the earlier steps.
- Only the current Wait moves. For each frames and later Waits count from when they start.
- A job's `find` budget is 20 s; the rest goes to the next job.
- `check-due-dates` on wp-env:
  - a page of 200 took 0.57 s;
  - 5,000 reports with no run took 0.06 s and queued 0 jobs;
  - 200 reports of one item made 1 job and 1 move.
  - MySQL picks `KEY item` for a job's 50 items. For 200 items it reads the day's live runs by `status` and each link by its PRIMARY key. No table is read in full.

## "Why did my run move, hold or end?" step by step

1. **Open the run** (Workflows → the workflow → Runs → the run). The trigger data shows the date the run follows now (Reward expiry …).
2. **Cancelled with "<label> is no longer due."** `find` returned null: the item was used, settled or deleted. It came through the plugin's report (the change job), the start check, or the check before an action.
3. **Cancelled with "<label> moved to a day already past."** The new date is no longer ahead for this workflow's timing. For "before" and "on", the day has passed.
4. **Cancelled with "<label> moved to <date>."** The date moved later by 28 days or more, and its fire day is still to come. The sweep of that fire day starts a fresh run: look for a newer run of the same item.
5. **Cancelled with "…moved to a date this workflow already handled."** Another run of this workflow already holds that item and date.
6. **A step reads "<label> moved to <date>. This step waits until … then checks the date again."** That is a hold: the date moved later after steps ran. The step runs at the shown time if the date is still the same; a further move holds or ends it again. It uses no retry.
7. **A Wait ends at a different time than its setting.** The date moved while the run waited: the Wait moved by the same number of days, at the same time of day. Wait until moves to its next allowed time.
8. **Nothing moved after the plugin changed the date.**
   - Did the plugin fire `yaymatik_due_changed` with the trigger id and the item id? Check its code, or its contract test with `reporting_trigger()`.
   - WooCommerce → Status → Scheduled Actions, group `yaymatik`: a `yaymatik_due_change` action for the trigger, done or pending. None means no live run was linked to the item, or the trigger was inactive.
   - Was the run queued or running? It follows at its next check, or when the job comes back after a minute.
   - Was the run in a retry or check backoff? Its next check decides.
   - Logs (source `yaymatik`): "Could not queue due-date changes", "Could not read due runs", "could not follow its due date".
9. **Two runs for one item.** Check `due_runs` for both run ids. A run with no link (a crash between start and link) gets one at its start check. The sweep skips an item with a live linked run of the same workflow.
10. **On a dev site**, reproduce with `wp acme-rewards extend <id> <Y-m-d> [--no-report]`, then `./run.sh due-changes --wp-env <Y-m-d>` or `./run.sh due-sweep --wp-env <Y-m-d>`. Both print each run's move or end.

Browser test (Jack, Dec 25, wp-env, Pro): the 15 browser steps of the plan pass. The free edition can't be opened on wp-env; Lite is covered by PHPUnit Lite, `check-edition` and the free `check-upgrade` runs.

## Follow-ups

- `yaymatik_fire` has the gap `yaymatik_due_changed` had: `Dispatcher::flush()` runs at `shutdown` priority 10, so an event a plugin fires later in shutdown (a later priority, or 10 but added after ours) is lost with no log. Not fixed here.
