# Plan: Due dates (SC1–SC4, SC11)

## Goal
An extension lists its due dates; YayMatik starts a workflow N days before, on or after each one, once, at a set store hour, and never acts on a date that has moved or gone.

## Approach

YayMatik owns time, extensions own facts (meeting 2026-12-18 §2). A trigger declares a `due` key with two callbacks: `list` (what is due in a date range, by cursor) and `find` (one item now). Core adds the timing setting (before / on / after, whole days), sweeps once a day at 08:00 store time in pages of 200, claims each (workflow, item, due date) with an expiry, and asks `find` again when the run starts and before every action with effects.

Three PRs, each with its own `/wplan` after the first:

| PR | Rows | Delivers | Ships alone? |
|---|---|---|---|
| a | SC1, SC2, SC4 (+ SC11's checks) | `due` key, sweep, claims with expiry (DB 15), the `find` check at start and before every action with effects, editor row, example extension, dev scripts | Yes: a gone or moved date never reaches an action; a run that already ran steps ends instead of acting on the old date |
| b | SC11 | Table `due_runs` (DB 16), hook `yaymatik_due_changed`, moved runs follow the date (shift, hold, go on) instead of ending, the sweep moves a live run instead of starting a second | Needs a |
| c | SC3 | Yearly and computed dates; its own `/wplan` decides the details | Needs a |

Nothing is released between a and b, so b adds its table with its own bump; neither b nor c changes a key, callback parameter or return meaning that a defines (D10).

## Public contract (Extension API 1.1.0, not released)

### Declaration

```php
$m->trigger( 'acme_rewards_reward_expires', [
    'label'       => __( 'Reward expires', 'acme-rewards' ),
    'description' => __( 'Starts a set number of days before, on or after a reward expires.', 'acme-rewards' ),
    'category'    => 'customer',
    'provides'    => [ 'customer', 'acme_rewards_reward' ],
    'facts'       => [ 'points' => [ 'label' => __( 'Points', 'acme-rewards' ), 'type' => 'number' ] ],
    'due'         => [
        'label' => __( 'Reward expiry', 'acme-rewards' ),   // "3 days before Reward expiry"; also the label of {{ trigger.due_date }}
        'type'  => 'date',                                   // 'date' (a store calendar day) or 'datetime' (a UTC time)
        'list'  => [ $this, 'due_rewards' ],
        'find'  => [ $this, 'find_reward' ],
        'when'  => [ 'before', 'on' ],                       // optional: the choices offered; default all three
    ],
] );
```

- `due` makes it a **due trigger**. `label`, `type`, `list`, `find` are required; a missing or wrong one refuses the trigger (§9 diagnostic). `once_per` is ignored on a due trigger (core claims per item and date). `provides` follows the usual rule (`Declaration.php:119`): at least one data item a payload gives.
- **`list( array $range ): array`** — items due in the range, open only (D2). Keys of `$range`:
  - `from`, `to`: store dates `Y-m-d`, both inclusive.
  - `from_utc`, `to_utc`: the same range as UTC `Y-m-d H:i:s`, half-open (`from_utc` ≤ due < `to_utc`), for a `datetime` list that stores UTC.
  - `after`: `null` for the first page, else `[ 'due' => …, 'id' => … ]`, exactly as the plugin returned them for the page's last item: return only items after it in the plugin's own (due, id) order.
  - `limit`: 200. More are dropped with a diagnostic.
  - Core only appends keys (§3).
- **Item** = `[ 'id' => string, 'due' => string, 'payload' => array ]`.
  - `id`: the plugin's key for the item, 1–64 characters of `[A-Za-z0-9_.:-]` (no `@`, so never an email). Stable while the item lives.
  - `due`: `Y-m-d` for `date`, UTC `Y-m-d H:i:s` for `datetime`. Core counts days on the store date of it (`wp_timezone()`).
  - `payload`: what `yaymatik_fire` takes (§5.3): ids, `email`, declared facts; no `event_id`. Mapped by the same `ExtensionTrigger::args()`.
  - **Order** is the plugin's own: by `due`, then `id`, as its SQL sorts them (a numeric id sorts as a number, not as text). Core never compares ids; it passes the cursor back as received.
  - **Cursor**: the last item of a page, even one core skipped as bad (bad payload, bad id characters), as long as its `due` and `id` are strings; core sends them back unchanged. When the last item has no string `due` or `id`, core can't go on: that list ends for the day, unfinished, with a diagnostic. A page that returns the cursor item again (same `due` and `id`) or a `due` that sorts before the cursor's ends it the same way (no endless loop).
  - A bad item is skipped with a diagnostic; the rest of the page goes on.
- **`find( string $id ): ?array`** — the item now: `[ 'due', 'payload' ]`, or `null` when it is gone or settled (coupon used, quote accepted, points spent). Same validation as a list item.
- **Errors and time** (`Guard::call`):
  - A throw in `list` ends that trigger's sweep for the day, unfinished (D3: the next sweep catches up).
  - A throw in `find`, at the start check or before an action, never loses the run: it waits 2, 5 and 15 minutes (the consent backoff, generalized, D12), then, past the step's own Retries if it has more, ends Failed with "Couldn't check Reward expiry: <message>", and can be replayed.
  - A `list` page over 10 s or a `find` over 2 s writes a "slow" diagnostic (Health check › Extensions). PHP can't stop a slow callback; the 20 s slice budget counts it.
- **`yaymatik_fire` on a due trigger**: no run, diagnostic "is a due-date trigger; it starts from its list". `is_trigger_active()` works as for any trigger.
- **Core fact** `trigger.due_date` (type `date`, labelled with `due.label`) in every run of a due trigger; prints in the store date format. A due trigger that declares a fact `due_date` is refused.
- **Settings core adds**: stored beside `config` as `data.due = { when, days }` (as `data.retries` is for actions, `GraphSchema.php:104–105, 124`), never inside `config`: a plugin's setting keys can be anything, `matches( $payload, $config )` never sees them. Kept when the trigger's plugin is off, as `retries` is. Template steps take a `due` key: `[ 'id' => 'trigger', 'step' => 'acme_rewards_reward_expires', 'due' => [ 'when' => 'before', 'days' => 3 ] ]`.
- Hook added by PR b: `do_action( 'yaymatik_due_changed', string $trigger_id, string $item_id )`. No date: core reads the truth through `find`.

### What core does

- **Subject** stays the payload's (`user:5`, `order:12`, `yaypricing_rule:7`, `RefMap::subject()`): privacy, Cancellation and the run list work as today. The claim key is separate (D5); the run's trigger scope keeps `due_item`, `due_date` and `claim_key`.
- **Fire day** of an item for a workflow: due day − N (`before`), due day (`on`), due day + N (`after`). N is 1–365; `on` has no N.
- **Still ahead**: a `before` or `on` item is still ahead when its due day is today or later (`date`) or its due time is after now (`datetime`); an `after` item always is. Nothing starts or acts for an item that isn't still ahead.
- **Start check** (`Worker::start()`, which runs whenever `position.queue` isn't saved, `Worker.php:126`: a new run, a recovered run whose first slice crashed after some steps, a replay with no saved place, `Replay.php:121`). Whether a step has run is read from the run's step rows (`RunRepository::steps()`, as `release_claim()` does, `Worker.php:220`), never from the missing queue.
- **Start check, no step rows**. `find`:
  - `null` → run ends `cancelled`, "Reward expiry is no longer due.", claim released.
  - same due day → go on with the refreshed facts.
  - moved later, new fire day after today → ends `cancelled`, "Reward expiry moved to 2027-01-04.", claim released: the sweep starts it on the new fire day.
  - moved later, new fire day today or earlier → go on with the refreshed date; claim re-keyed (D5).
  - moved earlier and still ahead → go on with the refreshed date; claim re-keyed. Ending it would send nothing, as the new fire day may be past.
  - moved earlier, no longer still ahead → ends `cancelled`, "Reward expiry moved to a day already past.", claim released.
  - throws → waits (Errors and time).
- **Start check, step rows** (recovered or replayed): the claim is never released, so the sweep can't start the item again on its old date and repeat a coupon or an email. The kept claim blocks only the old date: for a moved item the sweep still starts one run on the new date's fire day (browser step 12). In PR a that new run can repeat a coupon or an email the ended run already made; PR b removes that by moving the run instead (D7). `null` → ends `cancelled`, "Reward expiry is no longer due."; same due day → goes on, facts refreshed; moved → PR a: ends `cancelled`, "Reward expiry moved to 2027-01-04."; PR b: D7's rules for "steps have run"; throws → waits.
- **Before every action with effects** (`Action::has_effects()` true: Send email, Generate coupon, Change customer role, extension actions, HTTP request in CN4; not Wait, Set variable, Get data, For each, Stop): `find`, on the step's own row. Same due day → refresh `trigger.due_date` and the facts in the scope, then run the step. Gone → the row and the run end `cancelled` ("Reward expiry is no longer due."). Moved → the row and the run end `cancelled` ("Reward expiry moved to 2027-01-04."; PR b replaces this, D7). Throws → the row waits (Errors and time). One `find` per slice is reused for the slice's later steps; a new slice asks again. Runs for every due list, so a plugin that never reports a change is still right (SC11 "checked again").

## Decisions (Jack, in place of Mike's requirements)

**D1. API shape (SC1).** Confirmed. Options: (a) a `due` key on the trigger; (b) a separate `$m->due_list()` plus a generic core "Date reached" trigger that names the list. Choice: (a). Picker, `provides`, `facts`, `matches`, templates and `feature( triggers )` work unchanged; one id per date. (b) adds a list picker inside a trigger and a second id that `feature()` and privacy must know. Both callbacks required: `find` is what makes the start check and the check before actions right. Cost if wrong: a plugin with two dates on one object declares two triggers (two ids); a later generic trigger can still be added as MINOR.

**D2. Before / on / after and "if nothing happened" (SC2).** Confirmed. Whole days only. "If nothing happened" = the list returns only open items and `find` returns `null` once settled; core has no event engine (SC5, SC7). Settings in `data.due`, not reserved names in `config`: `config` keys belong to the plugin and are stored ids (§3), so a later core key would collide with a released plugin key. Cost if wrong: a plugin that can't tell "settled" sends after-messages to customers who acted; its own `find` is the fix.

**D3. Sweep time (SC4).** Confirmed with changes.
- Calendar days in the store zone, not a rolling 24 h. One pending Action Scheduler action `yaymatik_due_sweep` at the next 08:00 store time, rescheduled by itself (Interval's pattern, decisions IT). **Always kept scheduled**, as InactiveSweep is (`DailyJobs` / `Cleanup::ensure()`): a workflow activated at 07:55 is in that day's sweep; with no active due trigger the job returns at once. 08:00 is computed with `WallClock::at()`: never in a DST gap in any zone today; if one ever is, it moves forward; a repeated hour takes the first.
- Each sweep takes **today's fire day, and yesterday's when yesterday's sweep of that trigger didn't finish**, but only for items still ahead: an `on` item of yesterday's catch-up was due yesterday and is skipped; a `before` item due today is still sent.
- **`on` with `datetime`**: an item whose due time today is before the moment its page is read is already over and is skipped (not sent, not claimed). An owner who needs it before an early time picks "1 day before".
- **One chain per trigger**: its due days (one per distinct fire-day → due-day pair its workflows need) are read one after another in ascending order, each one indexed range, pages of 200 by cursor. A page passes the due day itself, never an index into the list: an Activate, Update or Deactivate between two pages changes the list. When a due day is done, the next one is the first later due day the active workflows still need, recomputed then. A due day added behind the current one (an Update between pages that lowers N) is not read in this chain: its items are not swept that day, as with an Update after the sweep (D4's cost). The next page comes 2 minutes later (≤ 100 starts a minute per workflow, far under `Dispatcher::CEILING` 1000 / 60 s), `Dispatcher::flush()` per page. Triggers run in parallel chains.
- **Finished** is written by the chain's last page into the trigger's own option `yaymatik_due_swept_<trigger id>` (not autoloaded), and only moves forward: `add_option()` when missing, else one conditional `UPDATE {options} SET option_value = run day WHERE option_name = … AND option_value < run day` (`Y-m-d` sorts as text), then the option's cache is dropped. Today's chain and a slow chain of yesterday may both run (today's then also reads yesterday, claims stop a double start); whichever ends last, yesterday's can't overwrite today's. A chain that ends unfinished (a throw, a bad cursor) writes nothing.
- A start the run limit refuses gives its claim back and is counted as refused (design §3 Run limit); it is not retried, since that fire day is not swept again.
- Cost if wrong: 20,000 items due on one day take 100 pages, about 3 h 20 min, so the last messages go near 11:20; a store wanting a later hour waits for SC10. A slow list delays only its own trigger.

**D4. Activation never fires for the past.** Confirmed. A workflow takes fire day F only if F's sweep time (08:00 on F) is after its `activated_at`. Activated at 07:00 → today's sweep includes it; at 10:00 → its first fire day is tomorrow; a catch-up of yesterday never reaches a workflow activated after yesterday 08:00. Deactivate then Activate sets `activated_at` again (`WorkflowStore.php:376`): days it was off are not caught up; claims from before still block a second message for the same item and date. Update (Apply) keeps `activated_at` (`WorkflowStore.php:411–428`): a new N applies from the next sweep and reaches only today's fire day (and a missed yesterday); items already claimed for that due date get nothing again, whatever N or `when` became. Cost if wrong: an owner who changes 3 → 5 days before loses the items whose new fire day is already past.

**D5. Claims (DB 15).** Confirmed. Key = `due:` + sha256( trigger id `|` item id `|` due day ), always hashed (68 characters): one shape, never over 100, no plain email even if an id rule slips (`INSERT IGNORE` cuts silently, `TriggerClaimStore.php:21`). Per workflow, as all claims. New column `trigger_claims.expires_on date NULL` + `KEY expires_on`: a due claim expires 2 days after the later of its due day and fire day (look-back is 1 day; 2 > 1, so no swept day can find an item whose claim is gone). Daily `Cleanup` deletes rows with `expires_on` before today (store date), in batches. `NULL` = never: every other claim (Customer inactive, milestones, login, Review posted, `once_per`) gets `NULL` and is never touched by this cleanup. Customer inactive keeps its own sweep. The key is kept in the run's trigger scope as `claim_key` (milestones' precedent, `Worker.php:222`), so the Worker releases the right one. **Re-key** (a moved date in a run that goes on; the new expiry is 2 days after the later of the new due day and fire day): the old claim may be gone, as it expires 2 days after its fire day and a run can wait up to a year. Three cases, told apart by the unique key, not by a matched row count, in one `Storage\Transaction::run()` with the save of the run's scope (`claim_key`, `due_date`, facts): `INSERT IGNORE` the new key with its expiry; 1 row → the new key was free: delete the old row if it is still there (**free**, or **old one expired** when there is none), save the scope, commit; 0 rows → the new key is really **taken** (date moved A → B → A, or another run holds B): nothing is written, the callable records "taken" and returns true so the empty transaction commits without a "Could not" log (`Transaction.php:19–33` logs every false); the run holding the key stays and the moving run ends `cancelled`, "Reward expiry moved to a date this workflow already handled.", releasing its own key. A query that returns `false` (insert, delete or scope save) rolls the whole re-key back: that is "can't read it now", which waits on the shared backoff (D12), never "taken". Not an `UPDATE` first: an update onto a held key is a duplicate-key error, which the store can't tell from a failed query, and an update that matches no row would read the expired case as taken. One transaction, because a crash after the insert alone would leave the recovered run's scope on the old key, so it would find its own new key "taken" and cancel itself; with the transaction, a crash leaves either nothing (the run re-keys again) or the new key and its scope together (the run goes on). Cost if wrong: the same item and date can never be sent twice by one workflow, even when the owner wants a repeat (a second workflow can).

**D6. Yearly and computed dates (SC3, PR c).** Direction only; PR c's `/wplan` decides the details. Direction: core computes the occurrence from a base date the list gives; the claim's due day is the occurrence, so one per year; a birthday from two plugins is a data slot (meeting §3). Measured for that plan: order dates have an index (HPOS `date_created_gmt`; posts `type_status_date`); `user_registered` (no index on `wp_users`), any post / user meta value and WooCommerce coupon `date_expires` (post meta) do not; YayLoyalty's `birthday_month` / `birthday_day` have no key (YayLoyalty `CustomersTable.php:50–51`).

**D7. Date moved or gone (SC11, PR b).** Confirmed with changes. `yaymatik_due_changed( trigger, item )` → core runs `find`, then for each live run linked to the item (D8), under the link row as lock (`UPDATE due_runs … WHERE due_on = old`: two reports at once act once):
- **Waiting on Wait**: `wait_until` moves by the difference in store days, keeping its wall-clock time (`WallClock`); link, claim (re-key, D5) and the scope's `due_date` and facts are updated in the same save. Moved earlier with the wait already past → queued now (`enqueue( now )`); the old job later finds the run not waiting and does nothing (`Worker.php:115–117`). Moved later → the old job wakes early and waits again (`Executor.php:647–652`). Wait until (Pro): shifted by the days, then moved to the step's next chosen time and weekday (`WaitUntil::next_time()`); its `until` output is rewritten. For each frames are untouched. A run whose item is no longer still ahead → `cancelled`, "Reward expiry moved to a day already past." Compared with ending the run and letting the sweep start it again: restarting repeats every step before the wait (a second reminder, a second coupon), and a new fire day already past is never swept.
- **Not waiting on a Wait** (queued, running, or in a retry or consent / check backoff, `position.retry`, never shifted): the hook only refreshes the link; the run's next check decides ("no step has run" = the run has no step rows, as at the start check):
  - no step has run, date later: ends, claim released; the sweep starts it on the new fire day (when that day is today or earlier, it goes on instead: sending then is not early).
  - no step has run, date earlier and still ahead: goes on with the refreshed date, claim re-keyed (already in PR a).
  - steps have run, date later: before the action, holds the difference in store days on the step's row (the retry marker with no attempt counted and no error, so on wake the row is reopened, not completed as a Wait would be, `Executor.php:641–655`), then checks again. Never acts early.
  - steps have run, date earlier and still ahead: goes on with the refreshed date, claim re-keyed.
  - not still ahead: ends `cancelled`, "Reward expiry moved to a day already past."
- **The sweep finds a live run** of the same workflow and item (through `due_runs`, for a plugin that reported nothing): it moves that run by the rules above instead of starting another; no second claim.
- **No live run**: the claim stays on the old date; the new date is a new item for the sweep (an extended coupon gets its own reminder).
- **Gone**: waiting runs end `cancelled` at once ("Reward expiry is no longer due."); queued and running ones at their next check. Claims stay until they expire. **Gone, then back**: same date → its claim still blocks a second run; a new date → a new item.
- Cost if wrong: a run waiting inside a later step (a second reminder) shifts too, so a series follows the date as a whole.

**D8. How a moved item finds its runs (PR b).** Confirmed with changes. New table `due_runs` in PR b, DB 16: `run_id` (PK), `workflow_id`, `item_hash` char(64) (sha256 of trigger id `|` item id), `due_on` date, `KEY item (item_hash, workflow_id)`. Written right after `create_run()` and before `queue_run()`; deleted with the run by `RunStore::delete_with_steps()`. Not a search in `runs.scope`. `start_run()` has no transaction (`RunStore::create()` is a plain insert, `RunStore.php:56–86`): a crash between the run and its link leaves a queued run with no link and no job, which the stuck-run recovery queues later. PR b treats a run with no link as unlinked, not broken: its checks read `due_item` and `due_date` from its scope, so it never acts on a stale date, and its first check writes the missing link. Until then the hook and the sweep don't see it: the sweep may start a run for the new date, and when the unlinked run's check finds that key held it ends by D5's re-key rule. Cost if wrong: one small row per due run.

**D9. Edition.** Confirmed. Engine, due triggers, the checks and SC11 are Free: one API in Free and Pro (design P1, decisions VS1). Customer inactive stays Pro. Cost if wrong: none for the API; a later Pro-only timing option is a new key.

**D10. Split.** Confirmed. a) SC1 + SC2 + SC4 + SC11's checks, b) SC11's moves and `due_runs`, c) SC3. SC1 + SC4 alone would ship code nothing uses. a ships alone: a gone or moved date never reaches an action with effects; a run that already ran steps ends, and the sweep starts the new date on its fire day. b adds a hook, a table and run behaviour; c adds keys; neither changes what a defines.

**D11. First users.** Confirmed with changes.
- `dev/example-extension/`: a reward has an expiry in a table it creates (`{prefix}acme_reward_expiry`: `reward_id` PK, `user_id`, `expires_on` date, `KEY expires_on (expires_on, reward_id)`), so the example shows the one indexed range query; trigger `acme_rewards_reward_expires`, a template "Reward expires in 3 days", `find`, WP-CLI `wp acme-rewards expire | use | extend` for checks, and (PR b) `yaymatik_due_changed` when a reward is extended or used.
- YayLoyalty (scaffold `dev/ecosystem/yayloyalty/` and its repo, PR #263): `yayloyalty_points_expiring` stays as it is (its own job chooses the moment, `days_left` fact, `ExpiryReminders` claims through `is_trigger_active()`). A new due trigger `yayloyalty_points_expire` lists `customers.expires_at` (`KEY expires_at`, type `datetime`, item id = user id; `find` → `null` when the balance is 0 or `expires_at` is empty). No double send: two triggers, two workflows only if the owner makes both; the points-expiring feature lists both ids in `feature( triggers )`, so either overlaps and Hand over makes `is_replaced()` stop the plugin's own email. The plugin's reminder claim keeps reading only the old trigger, so a workflow on the new one doesn't spend its reminders. Its `feature()` is not declared yet (TL3 example, Dylan).
- YayPricing: a real due date (a rule's or campaign's end, "sale ending"). It declares its own data item `yaypricing_rule` and provides it, so the subject is `yaypricing_rule:<id>` (`provides: []` is refused, `Declaration.php:119`; no API change). No customer in the run: an internal alert, or a For each over Get customers. The team provides the list over its rules (few rows: no index needed).
- YayWholesale: no due date today; invoice due comes with payment terms (plugin not chosen).
- YayMail, YayMagic, YaySMTP: none (steps and email delivery only).

**D12. Also.** Confirmed with changes.
- **One wait for "can't read it now"**: `StepResult::unavailable()` (today the consent read, `StepResult.php:74`) is the signal for any check core can't read; the Executor's branch (`Executor.php:702–707`) and its delays (`CONSENT_BACKOFF`, `Executor.php:54`) are renamed for it (`UNAVAILABLE_BACKOFF`, 2, 5, 15 minutes, then the step's Retries if it has more), so consent and `find` share one path. The check before an action runs on the action's row, so it waits there. The **start check has no row** (the queue starts at the trigger's children, `Executor.php:368`): the Worker saves the run `waiting` with `wait_until` and `position = { check: n }` (no `queue`), so the wake-up goes through the start check again; after the last delay the run ends Failed through `RunFailure::finish()`. Replay already restarts a run with no rows from the trigger (`Replay.php:120–124`); it drops `check` as it drops `retry` (`Replay.php:86`), so the replay tries three times again.
- **Test run**: `test_pick()` is `''`; `test_args()` takes the first item `list()` gives from today to a year ahead (limit 1); none → refused, "Nothing is due in the next year." Never claims.
- **Privacy**: due claims hold a hash, a workflow id and dates, expire within days, and are found by no email: not exported or erased. `due_runs` rows (PR b) go with their run. A moved run's refreshed facts follow the facts rule (no personal data but emails, §5.3).
- **Uninstall**: options `yaymatik_due_swept_%`; actions `yaymatik_due_sweep` and `yaymatik_due_page` unscheduled; PR b adds `due_runs` to `Uninstaller::TABLES` and Schema's list.
- **Health check**: `DailyJobs::add( 'due_sweep', … )`, late after 26 h, reported only while an active workflow uses a due trigger; slow or failing lists under Extensions.
- **Plugin deactivated between sweep and action**: its trigger isn't registered, so `find` can't run: every action with effects is Skipped, "Can't check Reward expiry: Acme Rewards isn't active." (design §10 rule); the sweep skips triggers that aren't registered.
- **1.0 site while DB 15 installs**: `Schema::due_ready()` (`>= 15`, as `tags_ready()`) gates the sweep and the claim expiry; until then the sweep returns and the next one catches up yesterday. 1.0 claims get `expires_on NULL` and stay.

## Departures from SC4 and the Dec 18 meeting

1. Claims expire 2 days after the later of the due day and the fire day, not "a day after their due date": for "N days after", the fire day comes after that, so the claim would be gone before its own send and a catch-up could send twice.
2. Catch-up is by store day (today, and yesterday when it didn't finish), not "at most 24 hours": a rolling 24 h window loses items whenever a daily job runs late.

## Departures from SC11's requirements (for Mike)

1. "Waiting runs move to it": a run whose new date is already past (before / on) is cancelled, not moved (D7).
2. "When it reports the item gone, they end": waiting runs end at once; queued and running runs end at their next check, not at the report.
3. A run that already finished keeps its claim on the old date, so a new date is sent again (D7 "No live run"); the requirement doesn't say.
4. "Checked again right before the message" applies to every list and to every action with effects, also for plugins that report changes.
5. "An upgrade-safe test per extension": YayMatik ships one contract test (`tests/Contract/DueListContract.php`, runs against the stubs and a fake clock) that each team runs in its own repo; YayMatik doesn't hold a test per extension.
6. In PR a, a run that already ran steps ends when its date moved, instead of moving.

## Checkpoints (PR a)

1. ✅ **Storage, DB 15** (b7634069, fix bdfdf077) — Risk: 3 — `trigger_claims.expires_on` + `KEY expires_on`; `Schema::DB_VERSION` 15, install checks the new column, `due_ready()`; `TriggerClaimStore::claim( …, ?string $expires_on )`, `due_key()`, `rekey()`, `delete_expired( $limit )`; `Cleanup::run()` deletes expired claims after orphans. Tests: PHPUnit for key shape and length, expiry before / on / after the date (`NULL` untouched), re-key in its three cases (free, taken, old one expired), each with the new expiry, and a failed query (insert, delete or scope save returning `false`: rolled back, reported as "can't read it now", not "taken"); `./run.sh check-upgrade --wp-env` 8 → 15 from `/Users/imac/yaymatik-submitted/` (Lite→Lite, Pro→Pro, Lite→Pro) and 14 → 15 from a b1cbab2 build: claims and waiting runs kept, `expires_on` NULL.
2. ✅ **Declaration and contract** (6acdcf6c, fix 71597d9a) — Risk: 2 — `due` in `Declaration::TRIGGER_KEYS` with its checks; `Extension/Run/DueList` (calls `list` / `find` through `Guard`, validates items, the cursor rule, limit, timing diagnostics); `yaymatik_fire` refused on a due trigger; core fact `due_date`; catalog `due` per trigger; `GraphSchema` keeps `data.due` for a due trigger, and for a kept node whose plugin is off; template step `due`; docs `extension-api.md` §5.3 "Due-date triggers" and §16; `./run.sh extension-stubs`, `SurfaceTest`, `StubsTest`, `./run.sh extension-core`, `./run.sh meta-fixture`. Tests: `DeclarationTest`, `DueListTest` (bad id / due / payload, bad last item keeps the cursor, last item with no string due or id ends unfinished, cursor repeat, numeric id order passed back as given, over limit, throw, `date` vs `datetime` on the store day), `FireTest`, `GraphSchemaTest` (`data.due` kept with the plugin off).
3. ✅ **Sweep and start check** (7a1b4213, review fixes da598030, 32b08451) — Risk: 3 — `Core/Runtime/DueSweep` (08:00 store time, always scheduled, one chain per trigger: `yaymatik_due_page` [trigger, run day, due day, after due, after id], next due day recomputed when one is done, `yaymatik_due_swept_<trigger>` written by the last page and moved forward only); `Dispatcher::due()` (shares one helper with `dispatch()` for the active list, Pro filter and listens; then `matches`, fire day, still ahead, D4, claim with expiry, `start_run`, release on refusal); the Worker's start check with every outcome above, reading step rows for "no step has run", claim released whenever it ends a run with no step rows and never when it has rows, the `{ check: n }` wait and Failed after the last delay; Replay drops `check`; `DailyJobs` row; gated by `due_ready()`. Tests: PHPUnit on a fake clock: fire days for before / on / after, DST spring and autumn (Europe/Berlin, America/New_York), late sweep (same day), missed sweep (yesterday caught up for before and after, not for on, not the day before), `on` with a `datetime` before the page, unfinished chain writes nothing, two triggers finish without overwriting each other, a slow chain of yesterday ending after today's leaves today's day, an Activate / Update / Deactivate between two pages (the chain goes on with the due day it passed and the next later one still needed; a day added behind is not read), activation at 07:00 / 07:55 / 10:00, Deactivate → Activate, Update changing N, run-limit refusal releases the claim, two workflows on one trigger, start check gone / same / later (fire day after today, today) / earlier (still ahead, past), `find` throwing three times then Failed, replay of that run, a crash between the re-key's insert and the scope save (rolled back), then recovery: the run re-keys and goes on, a recovered run with step rows and no queue (gone: ends, claim kept, no later sweep starts the item; moved: ends, claim kept, no later sweep starts it on the old date, and the sweep on the new date's fire day starts one run), a replayed run with step rows and no saved place (the same).
4. ✅ **Check before actions** (6a4ab03f) — Risk: 2 — before each action with `has_effects()` in a due run, on its row: `find` (one per slice), refresh `due_date` and facts; gone / moved ends row and run; throws → `StepResult::unavailable()`; `CONSENT_BACKOFF` → `UNAVAILABLE_BACKOFF` shared with consent; plugin inactive → Skipped. Tests: PHPUnit with a fake list: Generate coupon before Send email is cancelled for a gone item and makes no coupon; Wait and Set variable don't call `find`; two actions in one slice call `find` once, a new slice calls it again; a Send email after a Wait prints the refreshed facts; consent tests unchanged.
5. ✅ **Editor** (b64a094f) — Risk: 2 — trigger panel row for `data.due` (planned labels: "When", "days before", "On the day", "days after"; number 1–365; choices from `due.when`); card summary "3 days before Reward expiry"; Validator issue when missing; `due_date` in Insert variable; Test run through `test_args()`. Tests: Vitest for the row, summary, validation and parity; `StepPanel.test.tsx`.
6. **Example, dev scripts, checks, docs** — Risk: 2 — `dev/example-extension/` reward expiry table, trigger, template, `find`, WP-CLI `wp acme-rewards expire <login> <Y-m-d>`, `use <id>`, `extend <id> <Y-m-d>`, option `acme_rewards_find_fails` (its `find` throws while set); dev scripts `./run.sh due-sweep --wp-env <Y-m-d> [--queue-only]` (runs the sweep's chains to the end as if today were the date, at 08:00, then the runs it started, unless `--queue-only`; prints each run id and status; with `--queue-only` the runs stay queued with no Action Scheduler job, so the site's own cron can't run them before a step changes their date), `./run.sh wake-run --wp-env <run id> [<Y-m-d>]` (ends the run's wait now and runs it, as if today were the date; prints its status and reason; a run that is no longer queued or waiting is left as it is, and its status is printed) and `./run.sh due-reset --wp-env` (deletes the workflows on `acme_rewards_reward_expires`, the example's rewards and expiry rows, the coupons those workflows' runs made, every `due:` claim and the `yaymatik_due_swept_*` options; prints what it deleted); `./run.sh check-due-dates --wp-env` (new; in `check-all --wp-env`): a before-3 workflow, 20,000 rewards over 30 days, the sweep on a fake today, one run per item, claims with expiry, a second sweep starts none, `EXPLAIN` uses `expires_on` on the example table and on `trigger_claims`, page time under 1 s; `./run.sh check-extension --wp-env` covers the new trigger; `tests/Contract/DueListContract.php` for other repos; docs: design §3 "Due dates", decisions doc "DD" (D1–D12), `extension-api.md`.

## Browser steps for Jack (after CP6, one pass, Pro on wp-env)

The dev scripts run as if today were the given date, so dates are fixed in 2027 and every workflow is activated before them (D4). Run ids are the ones the scripts print. Each sweep below finds only the rewards named in its step: every other reward is claimed, used or due on another fire day.

1. `./run.sh seed --wp-env` → "Seeded. Customer login: yay-seed-customer / yay-seed-customer".
2. `pnpm wp-env run cli wp acme-rewards expire yay-seed-customer 2027-03-10` and `pnpm wp-env run cli wp acme-rewards expire yay-seed-customer 2027-03-11` → "Reward A expires 2027-03-10.", "Reward B expires 2027-03-11." (A, B: the printed ids).
3. YayMatik → **New workflow** → **Choose a trigger** → search "Reward expires" → pick it. In its panel, **When** = "days before", 3 → the card reads "3 days before Reward expiry".
4. Under the trigger add **Generate coupon** (any amount), then **Send email**; in its message, **Insert variable** → Reward expiry and the coupon's Coupon code.
5. **Save** → **Activate**.
6. **Test run** → **Run test** → a test run on the first item due from today: reward A. Its detail reads "Test run — nothing was sent or changed"; the trigger data shows Reward expiry 10 March 2027; Generate coupon and Send email are marked as tests; **Marketing → Coupons** has no new coupon; no email went out. It claims nothing, so step 7 still starts a run for A.
7. `./run.sh due-sweep --wp-env 2027-03-07` → one run for reward A, completed. **Workflow runs** → that run: Generate coupon and Send email completed; the email shows 10 March 2027 and a coupon code (coupon 1).
8. The same command again → no run started (A is claimed).
9. **When** = 4 days before → **Update**. `./run.sh due-sweep --wp-env 2027-03-07` → one run for reward B, completed (coupon 2); none for A.
10. Add a **Wait** of 1 day between the trigger and Generate coupon → **Update** (no run is waiting, nothing is cancelled). `pnpm wp-env run cli wp acme-rewards expire yay-seed-customer 2027-03-14` → reward C. `./run.sh due-sweep --wp-env 2027-03-10` → one run for C, waiting on the Wait.
11. Gone before the coupon: `pnpm wp-env run cli wp acme-rewards use C`, then `./run.sh wake-run --wp-env <C's run> 2027-03-11` → cancelled, "Reward expiry is no longer due." In run detail the Wait is completed and Generate coupon is cancelled with that reason; **Marketing → Coupons** still has only coupons 1 and 2.
12. Moved after a step (PR a): `pnpm wp-env run cli wp acme-rewards expire yay-seed-customer 2027-03-15` → reward D; `./run.sh due-sweep --wp-env 2027-03-11` → one run for D, waiting. `pnpm wp-env run cli wp acme-rewards extend D 2027-03-20`, then `./run.sh wake-run --wp-env <D's run> 2027-03-12` → cancelled, "Reward expiry moved to 2027-03-20." (the Wait had run, so its claim is kept). `./run.sh due-sweep --wp-env 2027-03-16` → one new run for D (due 2027-03-20, a new key), waiting.
13. Moved earlier before any step: `pnpm wp-env run cli wp acme-rewards expire yay-seed-customer 2027-03-24` → reward E; `./run.sh due-sweep --wp-env 2027-03-20 --queue-only` → one run for E, queued, no step rows and no Action Scheduler job, so nothing runs it before the next command. `pnpm wp-env run cli wp acme-rewards extend E 2027-03-23`, then `./run.sh wake-run --wp-env <E's run> 2027-03-20` → waiting on the Wait; its trigger data in run detail shows Reward expiry 23 March 2027.
14. `find` failing: `pnpm wp-env run cli wp option update acme_rewards_find_fails 1`, then `./run.sh wake-run --wp-env <E's run> 2027-03-21` → waiting; Generate coupon waits with "Couldn't check Reward expiry: …" and a next try in 2 minutes. `pnpm wp-env run cli wp option delete acme_rewards_find_fails`, then `./run.sh wake-run --wp-env <E's run> 2027-03-21` → completed (coupon 3); the email shows 23 March 2027. If more than 2 minutes passed, the site's real retry may already have run it: `wake-run` then prints "completed" and changes nothing, which is a pass too.
15. Settings → **Health check**: the due-date sweep row (planned label "Due-date sweep") is not late.
16. Plugin off: `pnpm wp-env run cli wp acme-rewards expire yay-seed-customer 2027-03-28` → reward F; `./run.sh due-sweep --wp-env 2027-03-24` → one run for F, waiting. `pnpm wp-env run cli wp plugin deactivate acme-rewards`, then `./run.sh wake-run --wp-env <F's run> 2027-03-25` → completed; Generate coupon and Send email skipped, "Can't check Reward expiry: Acme Rewards isn't active." Then `pnpm wp-env run cli wp plugin activate acme-rewards`.
17. Clean up: `./run.sh due-reset --wp-env` → deletes the workflow, rewards A–F, coupons 1–3, the `due:` claims and the `yaymatik_due_swept_*` options (they hold 2027 dates, which would hide a missed sweep in a later check). D's waiting run from step 12 ends with its workflow's delete (Q8). **Marketing → Coupons** no longer lists coupons 1–3.

## Risks for review

- A fatal error in a plugin's `list` stops that trigger's chain (recovery mode); other triggers' chains go on.
- `Dispatcher::due()` and `dispatch()` share one helper for the active list, Pro filter and listens; review that they can't drift.
- Hashed claim keys can't be read back: debugging a "why no run" needs the run limit counter, the sweep log and the diagnostics.
- One `find` per slice of every due run that reaches an action with effects; a slow `find` slows every such slice.
- Renaming the consent backoff to a shared one touches the consent path: its tests must pass unchanged.
- The start check runs for recovered and replayed runs too: reading step rows (not the queue) decides whether it may release the claim; a wrong read repeats a coupon or an email.
- The start-check wait saves a position with no `queue`: every reader of `position` (Replay, run detail, the stuck-run check) must accept `{ check: n }`.
- DB 15 touches `trigger_claims`, which 1.0 sites use for Customer inactive and milestones: the upgrade test must show those claims unchanged.

## Out of scope

- SC5–SC10 (goal stop, replenishment, wait for an event, wait until a run date, any-event inactivity, send window).
- PR c's details (D6).
- Hours or minutes before a date; a per-workflow sweep hour (SC10).
- Moving Customer inactive onto this engine.
- YayLoyalty's and YayPricing's own code (their teams, after PR a).

## Deviations

- CP1: check-upgrade's seed writes the 1.0 unsubscribe with a raw insert: `UnsubscribeStore` is gone in a DB 14 build, so the 14 → 15 seed fataled.
- CP2 (review): a payload key `due_date` is dropped before the facts are read (core owns the fact); a template's `due` is refused on a trigger without dates and when `prepare()` drops it (bad `when` or `days`); a diagnostic never repeats an id that breaks the id rule.
- CP2 (review, rejected as written): comparing ids on the same `due` to catch a list that swaps two cursors. Core never compares ids (the contract passes them back as given), so a chain instead stops once its run day is before yesterday (CP3).
- CP3: `CONSENT_BACKOFF` → public `UNAVAILABLE_BACKOFF` moved here from CP4: the start check's wait uses it.
- CP3: the health check id is `due_sweep_job` (ids of daily jobs end in `_job`, `HealthCheckId`); its row is core's, in both editions.
- CP3: a start check that saves a refreshed scope also clears a `{ check: n }` wait's position and error.
- CP3 (review): a start-check wait keeps the run's saved place (a replay's marker survives it); "still ahead" compares with the store day of now, not the run day (a page past midnight); Cancellation (Update, Deactivate) releases the claims of due runs with no step rows.
- CP4 (review, rejected): a condition after a Wait reads the facts as the last action check left them (the plan limits `find` to actions with effects); refreshed facts aren't checked against `matches` again (not in the contract); a check that can't read the item spends the action's Retries (the path consent shares, D12); an item moved earlier during a Wait ends the run (PR a's rule; D7 replaces it in PR b). Open points for Jack: the first two.
- CP5: a test run on a due trigger takes the first item due from today to a year ahead, with no picker (`testPick` ''), and is refused with "Nothing is due in the next year." when there is none. A shared fixture (`tests/fixtures/due-timings.json`) drives the PHP and TS parity tests.

## Meta
- Target branch: feature/scheduling-due-dates-a
- Base branch: develop
- Plan branch: plans/v11-scope-scheduling
