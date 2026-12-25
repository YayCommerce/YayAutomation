# Plan: Yearly due dates (SC3, PR c)

## Contradictions with the code

None found. Each decision was checked against develop eb98d8e2 (it contains 6c78837b):

- Y5 "write_move() already skips an equal key": `DueRunStore.php:160` (`if ( $key !== $old_key )`). Confirmed. CP2 adds a test for it.
- Y6, the far rule's three places: `DueFollow.php:109` (job and sweep), `DueCheck.php:208` (before an action). The start check has no far rule (`DueCheck.php:117` is PR a's "later, fire day still to come"), which matches Y6.
- Y2, page args: `DueSweep::PAGE_HOOK` args are `[ trigger, run day, due day, after due, after id ]` (`DueSweep.php:21`). The due day stays `Y-m-d`.
- Why #3: `Dispatcher::follow_live()` moves any waiting run whose `due_on` differs from the swept day (`Dispatcher.php:791`), and the far rule ends it (`DueFollow.php:109`, `$swept`). Confirmed.

## Goal

A plugin lists a month-day (birthday, anniversary). YayMatik starts a workflow N days before, on or after it, once a year per item, and never acts on a stale date.

## Approach

- **Contract.** A third due type, `'yearly'`. Items give `'due' => 'MM-DD'` and an optional int `'year'`, the base date's year (Y1). `list()` gets a month-day range (Y2).
- **Resolution.** `DueList` validates a yearly item but leaves it unresolved, with no `day`. `DueList::resolve()` turns it into a dated item for one occurrence year. The sweep resolves in the swept due day's year. A run resolves in the year of its own `due_date` (Y4).
- **Claims.** `DueTiming::claim()` picks key and expiry by type (Y5). For yearly the key hashes the year, not the day, so an edit inside the year keeps the claim.
- **Runtime.** The rest is PR b, with three changes: the far rule is skipped for yearly (Y6), the sweep matches live runs of the same year only (Y7), and a new fact `trigger.due_years` (Y8).
- **Unchanged.** `date` and `datetime` triggers keep their behaviour and tests. There is no schema change (DB 21) and no new hook.

## Decisions

The decisions Y1–Y13 in the brief are settled; each line says what it gains and costs. The **Design** rows (marked **D-c**) are mine, for what the brief left to this plan.

**Y1. API: `type` `'yearly'`.** Gains: one new value, no new key. A plugin gives what it stores (a month-day), not a date it computed. Costs: a third item shape that every core reader must resolve.

**Y2. Month-day range.** `from`, `to` are `'MM-DD'`, inclusive, never wrapping the year; `after` and `limit` as today; no `from_utc` / `to_utc`. Gains: one index on (month-day, id) serves every page. Costs: a plugin that stores full dates needs a month-day column (or a generated one) to stay indexed.

**Y3. 29 February → 28 February in a common year.** Gains: a leap-day birthday is sent every year. Costs: on 28 February of a common year the swept day asks `'02-28'` to `'02-29'`.

**Y4. Core computes the occurrence.** In the sweep it is the swept due day. For a run it is the item's month-day in the year of the run's own `due_date`. Gains: an "after 300" run checked the next year still reads its own occurrence (Why #1). Costs: `find` answers are resolved per run, not per call.

**Y5. One claim per workflow, item and year.** Key `due:` + sha256( trigger `|` item `|` `YYYY` ). It expires on 2 January of the year + 2, capped at 9999-12-31. One helper serves Dispatcher, DueCheck and DueFollow. Gains: an edited date never starts a second run that year (Why #2). Costs: claims live one to two years (Limits).

**Y6. No far rule for yearly** (job, sweep, check before an action). A run with no step rows keeps PR a's start-check rules. Gains: the kept claim doesn't lose the rest of the year's steps. Costs: a moved run can stay parked for months on its pinned version.

**Y7. The sweep matches a live run only of the same year.** Gains: a 2027 run still waiting doesn't block or move 2028's (Why #3). Costs: two live runs of one item can overlap.

**Y8. `trigger.due_years`.** `year` given: occurrence year − year; below 1, not due (skipped in the list with no diagnostic, gone in `find`). No `year`: due every year, fact empty. Core owns the key. Gains: "7 years with us" with no plugin math. Costs: one more reserved fact name on yearly triggers.

**Y9. Privacy.** The docs say never pass `year` for a birthday. Gains: erase keeps no birth date (erase keeps dates and numbers). Costs: a birthday email can't say the age.

**Y10. The item id is the person.** Gains: the once-a-year rule holds across edits. Costs: a plugin keyed by row must map to the user id.

**Y11. Test run.** First good item from today to `'12-31'`; if none, `'01-01'` to yesterday (at most two `list` calls). It shows the next occurrence on or after today. Gains: a test any day of the year. Costs: a second call on a quiet list.

**Y12. Editor.** ", every year" on the card, as whole translatable sentences. Gains: the owner sees it repeats. Costs: six new strings.

**Y13. Free, DB 21, no new hook.** Gains: no upgrade step. Costs: none.

**D-c1. Unresolved item shape and resolver.** `DueList` returns a yearly item as `[ id, due, md, year, at => null, args ]`, with no `day`:
- `due` is as given;
- `md` is `'MM-DD'`;
- `year` is an int, or null when the plugin gave none (absent or null).

`DueList::resolve( ExtensionTrigger $trigger, array $item, string $day ): ?array` gives the item for the occurrence year of `$day` (any `Y-m-d` of that year). It adds `day`, the occurrence, and `years`, an int or null. It returns null when `years` < 1.
- For `date` and `datetime` it returns the item unchanged.
- `DueList::facts( array $item ): array` returns `[ due_date => day ]`, plus `[ due_years => years ]` when `years` is set. It is the one place args get the core facts.
- Gains: an item with no `day` can't reach `ahead()` or a claim unresolved. A missing key is a PHP warning, which PHPUnit fails on. Resolution stays in the class that owns the item shape.
- Costs: every `find()` caller must call `resolve()`. The reader table lists each one.

**D-c2. Validation.** Each bad item is skipped with a diagnostic, as today:
- `due` must be a string matching `/^\d{2}-\d{2}$/D` (the `D` modifier: `$` would accept `"03-10\n"`) that is a real day in 2000 (`checkdate`). Else: `Item "7" has a "due" that is not a month and day, MM-DD; it was skipped.`
- `year` absent or null counts as no year: due every year, no diagnostic. A plugin with a nullable column returns null as it is (the example's `since_year` is NULL for a birthday).
- A present, non-null `year` must be an int from 1 to 9999. A numeric string is refused, as `due` and `id` must be strings. Else: `Item "7" has a "year" that is not a whole number from 1 to 9999; it was skipped.`
- A `find` that gives a bad item throws `DueUnavailable` ("It gave an answer that can’t be read."), as today.
- The declaration refusal reads `"due" "type" must be "date", "datetime" or "yearly".`
- A yearly trigger that declares the fact `due_years` is refused: `"due_years" is the number of years YayMatik adds to a yearly trigger; use another fact key.`
- Gains: one strict rule, the same as for ids. Costs: a plugin must cast `$wpdb` strings (the example shows `(int)`).

**D-c3. A test run skips an item not due on the occurrence it resolves to.** The first range (today to `'12-31'`) resolves to this year; the second (`'01-01'` to yesterday) to next year.
- A member who joined earlier this year has a month-day before today, so it is in the second range: next year's date, `years` 1, found.
- Only a base day of today, or a base date still ahead this year, is in the first range with `years` 0, and is skipped. Its next year's occurrence isn't looked for.
- Gains: still at most two calls. Costs: a list whose only items joined today, or have a base date still ahead, gets "Nothing is due in the next year."

**D-c4. Example extension shape.** One table, `{prefix}acme_customer_dates`:
- columns `kind` varchar(16) ('birthday' | 'member'), `user_id`, `md` char(5), `since_year` smallint NULL;
- `PRIMARY KEY (kind, user_id)`, `KEY md (kind, md, user_id)`;
- two triggers over one list method that takes the kind.

Gains: the smallest example that covers both shapes and one indexed range. Costs: a real plugin would keep a birthday in user meta, which has no index; the docs say so.

**D-c5. A separate contract file.** `tests/Contract/YearlyDueListContract.php`. Its `make_items()` takes `[ 'MM-DD', ?year ]` pairs, so it can't share the date contract's signature. Gains: a team copies only what its type needs. Costs: two files to keep in step.

**D-c6. Changing a trigger's type in a plugin update.**
- `date` → `yearly` while runs wait:
  - A run's `due_date` is a Y-m-d. Its checks resolve the new `'MM-DD'` in that year. The same date means it goes on, keeping its date key.
  - A move inside the year writes the yearly key: the keys differ, so the claim is re-keyed (insert new, delete old).
  - The sweep matches the run by year.
  - A completed date run's key doesn't block the yearly key of the same occurrence. That occurrence's fire day has passed, and the sweep never looks back past yesterday, so it is never swept again.
- `yearly` → `date`: `find` gives Y-m-d, `resolve()` is the identity, and runs compare as today.
- After a `date` → `yearly` change, an item whose date-keyed run already completed that year can be sent once more: if its date is then edited to a later day the same year, the yearly key is free, so the sweep of the new fire day starts a run. Accepted (Limits).
- Tested both ways in CP2. Gains: no migration. Costs: a run started on a date key keeps it until it moves; the one extra send above.

## Readers of `item['day']`, `due_date` and `due_key()`

| File:line (develop) | Today | After |
|---|---|---|
| `Extension/Run/DueList.php:95` `page()` | `$item['day'] !== $day` → skip with diagnostic | yearly: `resolve( $item, $day )`; null (years < 1) → skip, no diagnostic; resolved `day` ≠ `$day` → skip with diagnostic as today |
| `DueList.php:132` `first()` | one call, today → +365 days | yearly: Y11, two calls, each item resolved (this year, then next) |
| `DueList.php:179` `find()` | dated item | yearly: unresolved item (no `day`) |
| `DueList.php:234` `range()` | from/to + UTC | yearly: `'MM-DD'` from/to, no UTC keys; 02-28 of a common year → to `'02-29'` |
| `DueList.php:279` `item()` | unsets `due_date` | also unsets `due_years` on a yearly trigger |
| `Core/Runtime/DueTiming.php:97` `ahead()` | reads `day` | unchanged; given resolved items only |
| `DueTiming.php:106` `expires()` | used by four callers | called only inside the new `claim()` |
| `Extension/Register/ExtensionTrigger.php:70` `test_args()` | `[ due_date => day ] + args` | `DueList::facts( $item ) + args` |
| `Core/Runtime/Dispatcher.php:682` `due()` | `$args[ FACT ] = day` | `DueList::facts()` |
| `Dispatcher.php:688`, `:705` | `due_key( …, $due_day )`, `expires( $due_day, $fire )` | `DueTiming::claim( type, trigger, item, $due_day, $fire )` |
| `Dispatcher.php:791` `follow_live()` | every live run of the workflow | yearly: only runs whose `due_on` year = `$due_day` year (Y7); others neither block nor move |
| `DueCheck.php:84–135` `start()` | `find` → compare `day` with `due_date` | `resolve( find, due_date )`; null → *gone*; key/expiry via `claim()` |
| `DueCheck.php:185–222` `before_action()` | same, far rule at 208 | `resolve( find, due_date )`; null → *gone*; far skipped for yearly; `claim()` |
| `DueCheck.php:282` `scope()` | `$args[ FACT ] = day` | `DueList::facts()` |
| `DueCheck.php:303` `go_on()` link | resolved `day` | unchanged |
| `DueFollow.php:83–124` `plan()` | far at 109; `due_key`, `expires` | far skipped for yearly; `claim()`; item comes resolved from its caller |
| `DueChangeJob.php:99–111` | one `find`, the same item for every run | one `find`; per run `resolve( item, run.due_on )`; null → that waiting run is in the *gone* list |
| `Storage/TriggerClaimStore.php:67` `due_key()` | `trigger|item|day` | unchanged; `claim()` passes `YYYY` for yearly |
| `Storage/DueRunStore.php:160` `write_move()` | skips an equal key | unchanged; tested for a yearly move |
| `Core/Runtime/RunPresenter.php:282` | scope `due_date` | unchanged (the occurrence) |
| `dev/scripts/check-upgrade.php:966` | `due_key` of a date trigger | unchanged |
| `dev/scripts/lib/due-dev.php:228` `yaymatik_due_dev_moved()` | scope `due_date` | unchanged |

## Outcomes (yearly)

Words as in [due-dates-moves.md](due-dates-moves.md#outcomes):
- **Resolved** = `find`'s month-day in the run's own `due_date` year.
- **Gone** = `find` null, or resolved null (`years` < 1).
- **d** = resolved day − `due_date`, store days, −365…+365.
- **End** keeps the claim with step rows and releases it with none.
- There is no "far later" column: the far rule doesn't apply.

### Change job, per live linked run

| Run state | Gone | Same | Earlier, ahead | Earlier, not ahead | Later (any d) |
|---|---|---|---|---|---|
| On a Wait | End *gone* now | Nothing | Move; Wait − d; past → now | End *past* | Move; Wait + d |
| On a hold | End *gone* now | Nothing | Move; hold − d; past → now | End *past* | Move; hold + d |
| Backoff | End *gone* now | Nothing | Left to its next check | Same | Same |
| Queued or running | Left to its next check | Back after 1 min, ≤ 5 times | Same | Same | Same |

Two runs of one item in different years are each resolved in their own year.

### Sweep, per item × workflow that takes today's fire day

| Live run of this workflow and item | Same year, same date | Same year, moved | Other year |
|---|---|---|---|
| On a Wait or a hold | Nothing, no claim | Move by d (no far end) | Ignored: claim and start this year's run |
| Backoff, queued or running | Nothing | Left to its check; no run, no claim | Ignored, as above |
| None | Claim (year key), start, link | — | — |

### Start check

| | Gone | Same | Earlier, ahead | Earlier, not ahead | Later, fire day after today | Later, fire day today or past |
|---|---|---|---|---|---|---|
| No step rows | End, released | Ahead: go on; else end "already past", released | Move (same key), go on | End *past*, released | End *moved*, released: the sweep starts it | Move (same key), go on |
| Step rows | End, kept | Go on | Go on unsaved, no `READ` | Same | Same | Same |

### Check before an action with effects

| Gone | Same | Earlier, ahead | Earlier, not ahead | Later (any d) |
|---|---|---|---|---|
| Row and run end *gone* | Run the action | Move (same key), run the action | Row and run end *past* | Hold d days on the row (same key) |

TAKEN can't happen inside a year: the key doesn't change. It can still happen once, for a run moving off a date key after a type change (D-c6).

## New Year and leap years (tests in CP2)

- **Fire day in December for a January occurrence.** Before 3, sweep 2027-12-30. The due day is 2028-01-02, the list is asked for `'01-02'`, and the occurrence and key are 2028, expiring 2030-01-02.
- **Catch-up on 1 January.** Yesterday's sweep didn't finish, and the run day is 2028-01-01.
  - The catch-up fire day is 2027-12-31.
  - *after 1*: due 2027-12-30, key 2027.
  - *before 3*: due 2028-01-03, key 2028.
  - *on*: due 2027-12-31, not ahead, so not read.
- **Before 365 across a leap day.** Occurrence 2028-03-10 fires 2027-03-11 (366 days between 2027-03-10 and 2028-03-10). Occurrence 2029-03-10 fires 2028-03-10. Every due day has one fire day and every fire day one due day, so nothing is doubled or lost.
- **After 365 across a leap day.** Occurrence 2027-12-31 fires 2028-12-30. Its claim (year 2027) expires 2029-01-02, after the catch-up of 2028-12-31.
- **29 February.**
  - 2027-02-28 asks `'02-28'`–`'02-29'`; both items resolve to 2027-02-28.
  - 2028-02-28 asks `'02-28'`, and 2028-02-29 asks `'02-29'`.
  - Before 365 of 2028-02-29 fires 2027-03-01.
  - A run of 2027 whose `find` gives `'02-29'` resolves to 2027-02-28: the same date.
- **Year 9998.** Claim expiry 10000-01-02 is capped at 9999-12-31.

## Limits (accepted; recorded in design § Due dates and extension-api §5.3)

- A date edited from 30 December to 2 January is sent for both years, days apart.
- A moved run can stay parked for months on its pinned workflow version (no far rule).
- A yearly claim row lives one to two years. For 50,000 customers on one birthday workflow, up to about 100,000 rows: this year's and last year's, plus next year's January claims from late December. At about 200 bytes a row with its two indexes, that is about 20 MB per workflow.
- A date edited to a day whose fire day has passed, with no run, is not sent that year (the sweep looks back one day only).
- After a `date` → `yearly` change in a plugin update, an item whose date-keyed run already completed that year can be sent once more if its date is then edited to a later day the same year (D-c6).
- **Plain dates** (from D4/D5, corrected): a claim expires 2 days after the later of its old due day and fire day. What counts is whether the new fire day comes after that expiry, not when the owner changes the timing. "1 day after" → "10 days after", changed on the same day, sends again on the new fire day; so does "3 days before" → "10 days after". Lowering N doesn't: the new fire day comes while the claim lives. This wording goes into due-dates.md D4/D5, due-dates-summary.md line 42, design § Due dates and extension-api §5.3.

## Departures for Mike

1. "Computed dates" are dropped. An expiry is a plain `date`; "N months after" is a date the plugin computes and lists.
2. There is no core account or first-order anniversary trigger. `wp_users.user_registered` has no index, so it would be a daily full scan.
3. The birthday data slot (one birthday shared by plugins) is left for later.
4. A moved yearly date never ends a waiting run as "far". The run waits for the new day, so the rest of that year's steps still run.

## Checkpoints

✅ **CP1. Contract and DueList** (6e33c1b7, fix c47f0e96) — Risk: 2
- `DueList`:
  - `YEARLY` in `TYPES`, and `YEARS` = `'due_years'`;
  - `range()` by type;
  - `item()` (D-c1, D-c2);
  - `resolve()`, `facts()`;
  - `page()` resolves in the swept day's year.
- `Declaration`:
  - type check and message;
  - adds the fact `due_years` (number, "Years") to yearly triggers;
  - refuses a yearly trigger that declares it.
- `ExtensionTrigger::test_args()` uses `facts()`. `client_meta()` already passes `type`.
- `SurfaceTest` gains `keys['due_types']` (`DueList::TYPES`). Run `./run.sh extension-stubs`; `StubsTest` should be unchanged, since no class or method is added.
- Tests:
  - `DueListTest`: yearly range for a day; 02-28 in 2027 asks to 02-29, in 2028 not; 02-29 in 2028; bad `due` (`'2-3'`, `'13-01'`, `'02-30'`, `'2027-03-10'`, `"03-10\n"`); bad `year` (`'1990'`, 0, 10000, 1.5); `year` null and absent both due every year with no diagnostic; `year` = occurrence year skipped with no diagnostic; future `year` skipped; `due_years` dropped from the payload; cursor of `'MM-DD'` passed back; `resolve()` for date/datetime is the identity.
  - `DeclarationTest`: yearly accepted with the `due_years` fact; `due_years` declared → refused; the type message. **This expectation changes:** `DeclarationTest.php:449` key text gains `"yearly"`.
  - `SurfaceTest` fixture: a new key only.

✅ **CP2. Runtime** (41d8cf8b, fixes e9cd1ca5, 5e930d9c) — Risk: 3
- `DueTiming::claim( string $type, string $trigger_id, string $item_id, string $due_day, string $fire_day ): array` → `[ key, expires ]`.
- `Dispatcher::due()` (facts, `claim()`, Y7 filter in `follow_live()`'s input).
- `DueCheck::start()` / `before_action()` (`resolve()` on the run's `due_date`; far skipped for yearly).
- `DueFollow::plan()` (far skipped; `claim()`).
- `DueChangeJob::run()` (resolve per run; *gone* per run).
- Tests (`DueSweepTest`, `DueCheckTest`, `DueActionTest`, `DueFollowTest`, `DueTimingTest`, `DueRunStoreTest`, with a yearly fake list):
  - **Why #1:** a yearly "after 5" run whose `find` gives `'03-10'` while today is 2027-03-15 goes on and sends. A run with Wait 30 days past its day acts at the next action.
  - **Why #2:** an item edited after its run completed → the sweep of the new fire day starts none (one claim for 2027).
  - **Why #3:** a 2027 run waiting on a long Wait when 2028's day is swept → it is not moved, and one new 2028 run starts.
  - Every cell of the four Outcomes tables.
  - A move inside the year keeps key and claim row (`write_move()` writes no claim: query log).
  - A move of 60 days in the job, the sweep and before an action → moves or holds, never ends *moved*.
  - A start check with no rows, later, fire day to come → ends, releases the year key, and the sweep of the new fire day starts one run.
  - Claim expiry 2 January + 2 for each `when`, and the 9998 cap.
  - The New Year and leap cases above.
  - `trigger.due_years` 7 for year 2020 in 2027, empty with no `year`.
  - D-c6 both ways.
- No `date` / `datetime` test expectation changes: the existing `Due*Test` files run unchanged.

✅ **CP3. Editor and test run** (f472e992) — Risk: 2
- `DueList::first()` for yearly (Y11, D-c3).
- `due.ts` `dueSummary()` takes `type` and gives "3 days before Birthday, every year", "1 day after Birthday, every year" and "On the day of Birthday, every year": whole sentences, `_n` for days.
- `localize.d.ts` `type: 'date' | 'datetime' | 'yearly'`; `NodeCardView` passes it.
- Tests:
  - `DueTestRunTest`: two calls only when the first has no good item; today 2027-01-01 makes one call; the second range ends at yesterday, so 2027-03-01 asks to `'02-29'`; the shown date is the next occurrence; a base earlier this year → found on next year's date with years 1; a base of today → skipped (years 0); a throw on either call → "Couldn’t read …".
  - `due.test.ts`: the three yearly lines and the date lines unchanged.
- `./run.sh meta-fixture`: no diff expected (no core step or message changes).
- `tests/fixtures/due-timings.json` unchanged: a timing doesn't depend on the type.

✅ **CP4. Example, scripts, checks, docs, upgrade** (2b79031a, fixes 3a5ea02e, d2e2a669, c438c777) — Risk: 2
- Example (`dev/example-extension/acme-rewards.php`, D-c4):
  - triggers `acme_rewards_birthday` ("Customer birthday", due label "Birthday", no `year`) and `acme_rewards_member_anniversary` ("Membership anniversary", due label "Membership anniversary", `year` = `since_year`);
  - `provides: [ 'customer' ]`; item id = user id;
  - template "Birthday coupon": 3 days before, Generate coupon, Send email with `{{ trigger.due_date | date }}`;
  - WP-CLI `wp acme-rewards birthday <login> <MM-DD> [--[no-]report]`, printing "Customer 5 has a birthday on 03-10." (plus " (not reported)"); it fires `yaymatik_due_changed` unless `--no-report`;
  - `wp acme-rewards member <login> <Y-m-d>`, printing "Customer 5 is a member since 2020-05-20.".
- Dev scripts:
  - `lib/due-dev.php`: `YAYMATIK_DUE_TRIGGER` becomes `YAYMATIK_DUE_TRIGGERS` (the three ids); `yaymatik_due_dev_name()` prints "(reward N)" for the reward trigger and "(customer N)" for the yearly ones;
  - `due-changes` and `due-reset` loop over the list;
  - `due-reset` also deletes `acme_customer_dates` rows and prints "N customer date(s)" after the rewards;
  - `due-sweep` and `wake-run` already handle any trigger.
- `tests/Contract/YearlyDueListContract.php` (D-c5, no YayMatik class), plus `tests/Unit/Extension/YearlyDueListContractTest.php` over an in-memory list. It checks: month-day range, order (due, id), cursor, 02-28 → 02-29 range, `year` an int, null or absent, `find` null when settled, the hook on `move()` when `reporting_trigger()` is set.
- `check-due-dates` (yearly part):
  - 20,000 `wp_users` rows bulk-inserted with the fixed login prefix `check-due-y-`, each with a birthday over 30 month-days, and a before-3 workflow;
  - the sweep of a fake day starts one run per item due;
  - claims expire on 2 January + 2;
  - a second sweep starts none;
  - the same day next year starts one per item again;
  - `EXPLAIN` of the list query uses `md`; page time under 1 s;
  - the bulk users and their `acme_customer_dates` rows are deleted in the script's existing `cleanup` phase (`check-due-dates.sh`'s EXIT trap), by the login prefix, so a failed run leaves none.
- `check-due-dates`, on real MySQL, yearly follow-ups:
  - (a) a birthday edited after its run completed: the sweep of the new fire day starts none;
  - (b) a waiting run moved by 60 days inside the year: still waiting, one claim row with the same key and `expires_on`, `due_runs.due_on` on the new day;
  - (c) a waiting run of last year is neither moved nor ended by this year's sweep, which starts one new run.
- `check-extension` covers both triggers in the catalog (type `yearly`, the `due_years` fact), a birthday edit firing the hook, and a run's `due_years`.
- Docs:
  - `docs/extension-api.md` §5.3: yearly type, range, `year` (an int from 1 to 9999, or null or absent for none), `due_years`, Y9, Y10, the trap for a plugin computing yearly dates as `date` (its `find` must keep answering the occurrence its id stands for, not the next one from today), the example and the contract; §16 the 1.1.0 line.
  - `docs/workflow-core-design.md` § Due dates: occurrence, claim key and expiry, no far rule, Y7, Limits; the `trigger_claims` row text.
  - `docs/workflow-core-decisions.md` "DD": Y1–Y13, the D6 line replaced.
  - `due-dates.md`: D6 replaced by a link to this plan; D4/D5 corrected (plain-date claim expiry).
  - `due-dates-summary.md` Limits line 42 corrected.
  - `scheduling-roadmap.md` SC3 row: the plan link in CP4; `done` only after Jack's browser test, on this branch.
  - The PR summary `due-dates-yearly-summary.md`.
- Upgrade: `./run.sh check-upgrade --wp-env` 8 → 21 from `/Users/imac/yaymatik-submitted/` (Lite→Lite, Pro→Pro, Lite→Pro). There is no schema change, so no 21 → 21 run.
- Then `check-all --wp-env` and `--wp-env-min`.

## Browser steps for Jack (after CP4, one pass, Pro on wp-env)

The scripts run as if today were the given date, at 08:00 store time, and queue no Action Scheduler job for a run. Run `ychanges` right after the command that reports, before opening an admin page. Dates are 2027–2028; both workflows are activated before them.

Paste these functions first (zsh). `R` keeps the last run id a sweep or change job printed:

```
yw() { pnpm wp-env run cli wp "$@" }
yid() { pnpm -s wp-env run cli wp user get "$1" --field=ID 2>/dev/null | tr -d '\r' | grep -E '^[0-9]+$' | tail -1 }
yrun() { local out; out=$("$@" | tr -d '\r'); print -r -- "$out"; R=$(print -r -- "$out" | sed -n 's/^Run \([0-9][0-9]*\).*/\1/p' | head -1) }
ysweep() { yrun ./run.sh due-sweep --wp-env "$@" }
ychanges() { yrun ./run.sh due-changes --wp-env "$@" }
ywake() { ./run.sh wake-run --wp-env "$@" }
```

1. `./run.sh seed --wp-env` → "Success: Seeded. Customer login: yay-seed-customer / yay-seed-customer".
2. `yw user create yay-leap yay-leap@example.test --role=customer` → "Success: Created user <n>." Then `C=$(yid yay-seed-customer); L=$(yid yay-leap); echo $C $L` → two numbers.
3. Run:
   ```
   yw acme-rewards birthday yay-seed-customer 03-10
   yw acme-rewards birthday yay-leap 02-29
   yw acme-rewards member yay-seed-customer 2020-05-20
   ```
   → "Customer <C> has a birthday on 03-10.", "Customer <L> has a birthday on 02-29.", "Customer <C> is a member since 2020-05-20.".
4. Birthday workflow:
   1. YayMatik → **New workflow** → **Choose a trigger** → search "birthday" → pick **Customer birthday**.
   2. **When**: type 3, choose "days before". The card reads "3 days before Birthday, every year".
   3. Under the trigger add **Wait** (1 day), then **Generate coupon** (any amount), then **Send email**. In its message, **Insert variable** → Birthday, and the coupon's Coupon code.
   4. **Activate**.
5. **Test run**. The run detail reads "Test run — nothing was sent or changed". The trigger data shows Birthday 2027-02-28: yay-leap's 29 February, the first birthday after today, in a common year.
6. 29 February in 2027: `ysweep 2027-02-25; LEAP=$R` → "1 run(s) started for 2027-02-25, 0 moved.", "Run <LEAP> (customer <L>): waiting until 2027-02-26 08:00.". Then `ywake $LEAP 2027-02-26` → "Run <LEAP> (customer <L>): completed.". **Workflow runs** → that run: Birthday 2027-02-28; the email shows it and a coupon code (coupon 1).
7. 3 days before: `ysweep 2027-03-07; A=$R` → "1 run(s) started for 2027-03-07, 0 moved.", "Run <A> (customer <C>): waiting until 2027-03-08 08:00.". `ywake $A 2027-03-08` → "Run <A> (customer <C>): completed."; the email shows 2027-03-10 (coupon 2).
8. A second sweep: `ysweep 2027-03-07` → "0 run(s) started for 2027-03-07, 0 moved.".
9. Edited after its run: `yw acme-rewards birthday yay-seed-customer 03-20` → "Customer <C> has a birthday on 03-20.". `ychanges 2027-03-07` → "0 change job(s) run." (no live run). `ysweep 2027-03-17` → "0 run(s) started for 2027-03-17, 0 moved.". In **Marketing → Coupons**, the newest coupon is still coupon 2.
10. Anniversary workflow:
    1. **New workflow** → **Choose a trigger** → search "anniversary" → pick **Membership anniversary**.
    2. **When**: "On the day". The card reads "On the day of Membership anniversary, every year".
    3. Add **Send email**; in its subject, **Insert variable** → Years.
    4. **Activate**.
11. `ysweep 2027-05-20; M=$R` → "1 run(s) started for 2027-05-20, 0 moved.", "Run <M> (customer <C>): completed.". Run detail: trigger data Membership anniversary 2027-05-20, Years 7; the email subject shows 7.
12. Next year: `ysweep 2028-03-17; B=$R` → "1 run(s) started for 2028-03-17, 0 moved.", "Run <B> (customer <C>): waiting until 2028-03-18 08:00.".
13. Edited by 42 days while waiting: `yw acme-rewards birthday yay-seed-customer 05-01` → "Customer <C> has a birthday on 05-01.". `ychanges 2028-03-17` → "Run <B> (customer <C>): moved to 2028-05-01, waits until 2028-04-29 08:00.", "1 change job(s) run.". In run detail the trigger data shows Birthday 2028-05-01, and the Wait waits until Apr 29, 2028 at 8:00 AM. A date run would have ended here.
14. `ywake $B 2028-04-29` → "Run <B> (customer <C>): completed."; the email shows 2028-05-01 (coupon 3). Then `ysweep 2028-04-28` → "0 run(s) started for 2028-04-28, 0 moved." (2028 is claimed).
15. Settings → **Health check**: no stuck-run row, and no "The daily due-date check isn’t running on time" row.
16. Run:
    ```
    ./run.sh due-reset --wp-env
    yw user delete yay-leap --yes
    ```
    → "Deleted 2 workflow(s), 5 run(s), 4 run link(s), 3 coupon(s), 0 reward(s), 3 customer date(s), 4 due-date claim(s), 2 sweep marker(s), 0 diagnostic(s)." and "Success: Removed user <L> from <site URL>.".
    - Runs: LEAP, A, M, B and the test run (never linked).
    - Claims: LEAP 2027, A 2027, B 2028, M 2027.
    - A reward or sweep marker left on the site before step 1 adds to the counts.

## Risks for review

- A `find()` caller that skips `resolve()` reads a missing `day`. The reader table lists them all, and CP2's tests run each path with a yearly list.
- `DueTiming::claim()` now builds every due key. Date keys must hash exactly as before: CP2 pins a date key and expiry from PR a's tests.
- Y7's year filter sits in `Dispatcher::due()`, and only for yearly. A date trigger must still match every live run.
- No far rule means holds of up to a year. Run detail's held line already shows the date and time.
- The test run's two calls double the cost of a quiet list (20 items each).

## Out of scope

Core triggers, the birthday data slot, computed dates, changing plain-date claim expiry, the `yaymatik_fire` shutdown gap, YayLoyalty's own code.

## Deviations

- CP2: the yearly runtime tests are in one new file, `tests/Unit/Core/Runtime/DueYearlyTest.php` (sweep, start check, change job, check before an action on one fake pipeline), not spread over the six `Due*Test` files; the claim tests are in `DueTimingTest`, the yearly move in `DueRunStoreTest`. The existing files are unchanged.
- CP2: the Outcomes cell "Queued or running × Same" reads "Nothing", but the change job, as since PR b, treats any queued or running run as busy and looks again after a minute. The test pins what the code does; the table now says so.
- CP3: `dueSummary()` reads the type from the `meta` it already gets (`stepDef.due`, which has `type`), so `NodeCardView` needs no change.
- CP4 review: the example plugin also deletes a deleted customer's dates and reports them (`forget_dates()` on `deleted_user`), so a gone customer's runs end; `check-extension`'s yearly phase refuses to run beside another active due-date workflow, as `check-due-dates` does for all three triggers.
- Browser steps dry-run on wp-env (Dec 25): every output as written; step 16's wp-cli line reads "Removed user <L> from <site URL>." (wording corrected).
- Browser test passed on Dec 25, 2026: steps 1–16, on Pro (wp-env).

## Meta

- Target branch: feature/scheduling-due-dates-c
- Base branch: develop (eb98d8e2, contains 6c78837b)
- DB version: 21 (no change)
