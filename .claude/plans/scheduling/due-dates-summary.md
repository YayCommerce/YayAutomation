# Due dates, PR a: summary

What PR a built, how a run gets from a plugin's date to an email, and where to look when one doesn't. Plan: [due-dates.md](due-dates.md). Design §3 "Due dates", decisions "DD", extension-api.md §5.3 "Due-date triggers".

## Flows

1. **Sweep.** At 08:00 store time Action Scheduler runs `yaymatik_due_sweep` (`Core/Runtime/DueSweep::sweep()`). Its run day is the last store day whose 08:00 has passed (a job run late at 00:30 sweeps the day before). It schedules tomorrow's sweep first, then for each active trigger with a `due` key it works out the due days its active workflows need today (`due_days()`): the due day for today's fire day, plus yesterday's when `yaymatik_due_swept_<trigger>` is before yesterday; a fire day counts only when its 08:00 is after the workflow's `activated_at`, and a `before` / `on` due day already past is dropped. It queues the first page, `yaymatik_due_page` [trigger, run day, first due day, '', '']. No due day → it marks the run day swept.
2. **Page.** `DueSweep::page()` calls the plugin's `list` for one store day after the cursor, 200 items (`Extension/Run/DueList::page()`, which validates each item and writes diagnostics). It hands the items to `Dispatcher::due()`, then queues the next page 2 minutes later: the same day after the last item, else the next later due day, else it marks the run day swept (forward only). A throw or a run day before yesterday ends the chain unfinished; a full page with no next cursor, or one ending on or before its own, starts its good items first, then ends it the same way. Tomorrow's sweep catches up.
3. **Claim and run.** `Dispatcher::due()`, per item and per workflow that takes it (same active list, Pro filter and listeners as `dispatch()`): `matches`, still ahead, then `INSERT IGNORE` the claim `due:` + sha256(trigger | item | due day) with `expires_on` (due or fire day, whichever is later, + 2). A held claim → skip. Then `start_run()` with `due_item`, `claim_key` and `due_date` in the trigger scope; a refused start (run limit, loop guard) releases the claim.
4. **Start check.** The Worker's first slice (or a recovered or replayed run with no saved queue) calls `DueCheck::start()` → `find(item)`:
   - null → cancelled "<label> is no longer due."; claim released only if the run has no step rows.
   - same day, still ahead → goes on with the refreshed facts.
   - same day, no longer ahead (`before` / `on`, the run starts after its day) and no step rows → cancelled "<label> is already past.", claim released. With step rows `find` alone decides: a Wait may pass the date on purpose.
   - later, new fire day after today → cancelled "<label> moved to <date>." (claim released when no rows); the sweep starts the new date.
   - later with a fire day today or earlier, or earlier and still ahead → re-key in one transaction with the scope save, then goes on; a held new key → cancelled "…moved to a date this workflow already handled."
   - earlier and past → cancelled "…moved to a day already past."
   - with step rows (recovered / replayed), any move → cancelled, claim kept.
   - throws → the run waits with `position.check` (2, 5, 15 min, `Executor::UNAVAILABLE_BACKOFF`), then Failed "Couldn’t check <label>: <message>".
5. **Check before an action.** Before each action with `has_effects()` (Generate coupon, Send email, extension actions…), `DueCheck::before_action()` calls `find` once per slice: same day → refreshes `due_date` and facts in the scope; gone or moved → the row and the run end cancelled; throws → the row waits on the same backoff (then the step's Retries); the trigger's plugin off → the step is Skipped "Can’t check <label>: <plugin> isn’t active." Wait, Set variable, Get data, For each and Stop never call it.

## Files

- `includes/Workflow/Core/Runtime/`: `DueTiming` (days, fire day, still ahead, expiry, 08:00), `DueSweep` (job, chain, swept marker), `DueCheck` (start check, check before an action), `Dispatcher::due()` / `listening()`, `Worker` (start check, claim release), `Executor` (check before actions, `UNAVAILABLE_BACKOFF`), `Replay` (drops `check`), `Cancellation` (releases unstarted due claims), `Cleanup` (expired claims).
- `includes/Workflow/Core/Storage/`: `Schema` (DB 20, `trigger_claims.expires_on` + key, `due_ready()`), `TriggerClaimStore` (`due_key`, `claim(…, expires_on)`, `rekey`, `delete_expired`), `RunStore::unstarted_due_claims()`.
- `includes/Workflow/Extension/`: `Register/Declaration` (the `due` key), `Register/ExtensionTrigger` (`due()`, `test_pick()`, `test_args()`), `Run/DueList` (`page`, `find`, `first`), `Run/DueUnavailable`, `Run/Fire` (refuses due triggers), `Register/TemplateBuilder` / `TemplateCheck` (template `due`).
- `includes/Workflow/Core/Definition/`: `GraphSchema` (keeps `data.due`), `Validator` + `Messages` (`dueRequired`).
- Editor: `apps/admin-page/src/routes/workflows/model/due.ts`, `pages/editor/DueField.tsx`, `StepPanel.tsx`, `shared/canvas/NodeCardView.tsx`, `model/validation.ts`, `settings/HealthPanel.tsx` (`due_sweep_job`).
- Dev: `dev/example-extension/acme-rewards.php` (reward expiry), `dev/scripts/{due-sweep,wake-run,due-reset,check-due-dates}`, `dev/scripts/lib/due-dev.php`; tests `tests/Contract/DueListContract.php`, `tests/fixtures/due-timings.json`.

## Options, jobs, data

- Action Scheduler (group `yaymatik`): `yaymatik_due_sweep` (one pending, daily 08:00 store time, kept by `DailyJobs` / `Cleanup::ensure()`), `yaymatik_due_page` (the chains). Deactivating the plugin unschedules both.
- Options: `yaymatik_due_swept_<trigger id>` (not autoloaded, `Y-m-d`, forward only).
- `trigger_claims`: `due:` rows with `expires_on`; Cleanup deletes those before today. Other claims keep `NULL`.
- Run trigger scope: `due_item`, `due_date`, `claim_key`. Run `position.check` = the start check's wait count.
- Health check: `due_sweep_job` (late after 26 h, only while an active workflow uses a due trigger); a slow or failing `list` / `find` under Extensions.

## Limits

- 200 items a page, a page every 2 minutes per trigger: 20,000 items due one day take ~3 h 20 min (last start near 11:20). `check-due-dates`: a page of 200 took 0.46 s on wp-env.
- Whole days only; one sweep hour (08:00) for every store.
- An Update that raises N loses items whose new fire day already passed. An item already claimed for a due date gets nothing again while its claim lives (2 days after the later of its old due day and fire day); a timing changed to a fire day after that expiry ("1 day after" → "10 days after") sends again.
- A moved item whose run already ran steps ends; the new date's run may repeat a coupon or an email (PR b moves the run instead).
- One `find` per slice of each due run that reaches an action with effects.

## Decisions after review (Dec 24)

- A condition after a Wait reads the facts as the last action check refreshed them.
- Facts refreshed by `find` are not asked of `matches` again.
- `{{ trigger.due_date }}` prints `Y-m-d`, as every date fact; `| date` gives the store format.
- "Still ahead" limits the sweep and the start check of a run with no step rows, not a later action.

## "Why did no run start?" step by step

1. **Is the workflow active, and was it activated before 08:00 of the fire day?** A workflow activated after 08:00 starts with the next day's sweep (Deactivate → Activate resets this).
2. **Is the timing set?** The trigger card reads "3 days before <label>". Without it Activate refuses.
3. **Is the fire day today?** Fire day = due day − N (before), the due day (on), due day + N (after), on the store calendar (Settings → General → Timezone).
4. **Did the sweep run?** WooCommerce → Status → Scheduled Actions, group `yaymatik`: `yaymatik_due_sweep` pending for the next 08:00; past `yaymatik_due_page` actions for today; Settings → Health check has no "due-date check isn’t running on time" row. `wp option get yaymatik_due_swept_<trigger>` should be today once its chain finished.
5. **Did the list return the item?** Health check → Extensions shows a `list` that threw, was slow, or returned a bad item (bad id, due or payload; a cursor that didn't move). The list must return open items only, in (due, id) order, after the cursor.
6. **Is the item still ahead?** A `before` or `on` item whose day is past is never started; an `on` item with a `datetime` earlier than its page is skipped.
7. **Does the trigger's `matches` accept it** with this workflow's settings?
8. **Is it claimed already?** One run per workflow, item and due day, ever: a test run doesn't claim, but a live run (even cancelled after a step ran) does. Claims expire two days after the later of the due and fire day.
9. **Was the start refused?** Workflow overview: run limit refusals; the loop guard; WooCommerce → Status → Logs, source `yaymatik` ("Could not start due-date runs…", "Due-date sweep of … stopped…").
10. **Did a run start and end at once?** Workflow runs, Cancelled: "<label> is no longer due.", "moved to …", "moved to a day already past" come from `find` at the start check or before an action; "<label> is already past." means the run started after its day (a queue days late) with its date unchanged.
11. **On a dev site**, reproduce with `./run.sh due-sweep --wp-env <Y-m-d>`; it prints each run it started and its status.
