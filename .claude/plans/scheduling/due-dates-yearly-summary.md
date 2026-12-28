# Due dates, PR c: summary

What PR c built: a due trigger whose date comes back every year (a birthday, a membership anniversary), sent once a year per workflow and person. Also where to look when a yearly run did or didn't start. Plan: [due-dates-yearly.md](due-dates-yearly.md). PR a: [due-dates-summary.md](due-dates-summary.md). PR b: [due-dates-moves-summary.md](due-dates-moves-summary.md). See also design §3 "Due dates" (Yearly dates, Yearly limits), decisions "DD" (Yearly dates), and extension-api.md §5.3 "Yearly dates".

## Flows

1. **Declare.** A trigger's `due` has `type` `yearly`. `Declaration` refuses a yearly trigger that declares the fact key `due_years` and adds the fact `due_years` (number, "Years") to it.
2. **List.** The sweep asks `list` for a month-day range: `from`, `to` are `MM-DD`, inclusive, never across New Year, with `after` and `limit` as for dates and no UTC keys. On 28 February of a common year the range ends at `02-29`.
   - Each item is `[ id, due => 'MM-DD', year => ?int, args ]`. `DueList` checks the month-day and the year (1 to 9999, or null or absent) and keeps the item unresolved: `md`, `year`, no `day`.
   - `DueList::page()` resolves each item in the swept due day's year (`DueList::resolve()`; 29 February → 28 February in a common year). An item whose `due_years` would be below 1 is skipped with no diagnostic. An item that resolves to another day gets the usual "outside the range asked for" diagnostic.
3. **Start.** `Dispatcher::due()` as for dates, with three differences:
   - the claim comes from `DueTiming::claim()`: `due:` + sha256( trigger | item | `YYYY` ), expiring on 2 January of the year + 2 (capped at 9999-12-31);
   - the live-run lookup keeps only runs whose `due_on` is in the swept year, so a waiting run of last year neither blocks nor moves this year's run;
   - the run's trigger data gets `due_date` (the occurrence, `Y-m-d`) and, with a `year`, `due_years`.
4. **Checks.** Every `find` caller (start check, check before an action, change job, `DueFollow`) resolves the answer in the year of the run's own `due_date`, never today's. A run started for 2027 and checked in 2028 still reads its 2027 occurrence. The far rule (28 days) is skipped for yearly runs: a moved run waits for the new day however far it moved.
5. **Move.** A date edited inside the year moves a waiting run as in PR b. The claim key and its expiry stay the same; only the link, the scope and the wait change. A run always resolves in its own `due_date`'s year, so its key never changes; the other year's occurrence gets its own claim from its own sweep.
6. **Test run.** `DueList::first()` asks today to `12-31` in this year's occurrence. If no good item comes back, and today isn't 1 January, it asks `01-01` to yesterday in next year's occurrence. At most two `list` calls.
7. **Editor.** The trigger card reads "3 days before Birthday, every year", "On the day of Birthday, every year" or "1 day after Birthday, every year" (`model/due.ts` `dueSummary()` reads `type` from the trigger meta).

## Files

- `includes/Workflow/Extension/Run/DueList.php`: `YEARLY`, `YEARS`, the month-day range, item checks, `resolve()`, `facts()`, `first()` in two ranges.
- `includes/Workflow/Extension/Register/Declaration.php`: the type message, the `due_years` refusal and fact.
- `includes/Workflow/Extension/Register/ExtensionTrigger.php`: test run args with the facts.
- `includes/Workflow/Core/Runtime/DueTiming.php`: `claim()`.
- `includes/Workflow/Core/Runtime/Dispatcher.php`, `DueCheck.php`, `DueFollow.php`, `DueChangeJob.php`: per-run resolve, claim helper, no far rule, same-year match.
- `apps/admin-page/src/routes/workflows/model/due.ts`, `apps/admin-page/src/types/localize.d.ts`: the card line.
- `tests/Unit/Core/Runtime/DueYearlyTest.php`, `tests/Unit/Extension/DueListTest.php`, `DueTimingTest.php`, `DueTestRunTest.php`, `DeclarationTest.php`, `DueRunStoreTest.php`.
- `tests/Contract/YearlyDueListContract.php` and `tests/Unit/Extension/YearlyDueListContractTest.php`: the contract a plugin copies.
- `dev/example-extension/acme-rewards.php`: Customer birthday, Membership anniversary, the Birthday coupon template, table `{prefix}acme_customer_dates`, `wp acme-rewards birthday` and `member`.
- `dev/scripts/lib/due-dev.php`, `due-changes.php`, `due-reset.php`, `check-due-dates.php`, `check-extension.php`: the three example triggers, the yearly check parts.

## Options, jobs, data

No new option, job, table or hook; DB stays 21. Yearly claims are `trigger_claims` rows with `expires_on` set, deleted by the daily Cleanup. The example plugin's table `acme_customer_dates` (kind, user_id, md, since_year) is dev only.

## Limits

- A date edited from 30 December to 2 January is sent for both years, days apart.
- A moved run can stay parked for months on its pinned workflow version (no far rule).
- A yearly claim row lives one to two years: about 100,000 rows (~20 MB) for 50,000 customers on one birthday workflow.
- A date edited to a day whose fire day has passed, with no run, is not sent that year (the sweep looks back one day only).
- After a plugin update changes a trigger from `date` to `yearly`, an item whose date run completed that year can be sent once more if its date then moves later that year.
- Plain dates (PR a, corrected): a claim expires 2 days after the later of its old due day and fire day; a timing changed to a fire day after that expiry sends again.
- `check-due-dates`: a page of 200 birthdays took about 0.6 s on wp-env; `EXPLAIN` uses the `md` key.

## "Why did or didn't my yearly run start?" step by step

1. **Open the workflow's runs.** Each run's trigger data shows the occurrence it follows (`due_date`, Birthday …) and, for an anniversary, the years.
2. **No run this year.**
   - Is the workflow active, and was it activated before 08:00 on the fire day? A fire day before activation never fires.
   - Does the plugin list the person? Its `list` gets `MM-DD` ranges; try `wp acme-rewards birthday <login> <MM-DD>` on a dev site, or the trigger's Test run.
   - Was the date edited to a day whose fire day had already passed? It isn't sent that year.
   - Is there a claim for this year? A run already started for the person this year holds it, even if the date moved since: one run per workflow, person and year.
   - For an anniversary: was the member since this year? Years below 1 aren't due.
3. **Two runs for one person.** Check their `due_date` years. A waiting run of last year (a long Wait or a parked move) doesn't block this year's: both can be live at once.
4. **A run waits far longer than its Wait.** The date moved later inside the year; the run follows it however far, with no "moved" end.
5. **Sent twice in a few days around New Year.** The date was edited from late December to early January: one occurrence per year.
6. **On a dev site**, reproduce with `wp acme-rewards birthday <login> <MM-DD>` or `member <login> <Y-m-d>`, then `./run.sh due-sweep --wp-env <Y-m-d>`, `./run.sh due-changes --wp-env <Y-m-d>` and `./run.sh due-reset --wp-env`.
