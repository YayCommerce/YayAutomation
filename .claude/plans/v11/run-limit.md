# Plan: Run limit per workflow

## Goal
A workflow can limit its started runs per hour and per day. Over the limit a start is refused, the workflow stays on, and the overview counts the refusals. Stored in a new column `workflows.settings` (DB 11), applied at once, outside the graph. Branch `feature/v11-run-limit` from develop (PR A of [retries-replay.md](retries-replay.md) merged, 9f1ca74). Plan 9's transactional-only flag reuses the column.

## Research (develop 9f1ca74)
- `Dispatcher::start_run()` is the one place runs start (`Dispatcher.php:139`); `counts_of()` memoises per flush and resets every `RATE_WINDOW` for `start()` outside `flush()` (`:221`); `flush()` ends with `note_refused()` and empties the memos (`:117-130`); `dispatch()` releases a once-per claim when `start_run()` returns 0 (`:263-276`). `start()` is the entry outside `flush()` (`:252`).
- `Interval`: `IntervalJob::start()` goes through `Dispatcher::start()` (`IntervalJob.php:142`); its busy-skip counter is an option read by the overview (`:85-124`) and forgotten on `yaymatik_workflow_deleted` (`:55-66`).
- Triggers that mark their subject before `start_run()`: Order paid (`OrderPaid.php:53`), Order created (`OrderCreated.php:68`), every cart trigger through `CartStore::start_series()` (`CartTrigger.php:83`). A refused run for one of these never starts later for that subject. Triggers with `claims_per_workflow()` release the claim on a refusal, so they can start later.
- `Schema::maybe_install()` → `install()` checks tables only (`Schema.php:70-79`), then `update_option()`; `WorkflowStore::to_array()` builds the workflow array (`:533`); `select()` reads `w.*`, so a missing column is just an absent key; a save of a missing column fails in `transaction()` with `yaymatik_save_failed`.
- `RestAPI::update_workflow()` (`:402`) reads `current` inside `locked()`; every workflow response gets `RunPresenter::stats( …, IntervalJob::skips() )` (`:361`, `:743`).
- `Validator::prepare_changes()` (`:51`) validates `name` and `graph` only.
- `RunRepository` is the Dispatcher's one store seam (`FakeRunRepository` in tests); `Lock::take()` does not wait (`MysqlLock`: `GET_LOCK( name, 0 )`).
- `useReplayRunMutation` (`workflow.query.ts:182`) refreshes `runs` and `list`, not `detail( workflowId )`: "Last run" stays Failed.
- No copy-workflow feature exists; a template creates a workflow with no settings.

## Approach
- **Window.** Rolling: the last 60 minutes and the last 24 hours (`started_at >= now - 3600` / `86400`), not clock hours or store days. Dialog help and docs say so.
- **Column.** `workflows.settings` text NULL, JSON `{ "runLimit": { "perHour": int|null, "perDay": int|null } }`; `db_version` 11. After `dbDelta()` and the table checks, `Schema::install()` runs `SHOW COLUMNS … LIKE 'settings'`; missing → log, return, keep the old version, before `update_option()`.
- **Shape.** `WorkflowStore::to_array()` always returns `settings: { runLimit: { perHour: int|null, perDay: int|null } }` (never `[]`). A NULL column, broken JSON, a missing column (absent key) or a value that is not a whole number 1–100,000 reads as null for that field. REST is camelCase like the other responses; the stored key names are the same, so unknown keys round-trip.
- **Save.** `PATCH /workflows/<id>` accepts `settings: { runLimit: { perHour, perDay } }` beside `name` and `graph`. `Validator::prepare_changes()` checks it: both fields present, each a whole number 1–100,000 or null, no other key; else a 400 `yaymatik_invalid_settings` with `field` (never clamped). In `update_workflow()`, inside `locked()`: equal to `current['settings']['runLimit']` → nothing written; else `WorkflowStore::save_settings( $id, $runLimit )` reads the raw column, replaces only the `runLimit` key (every other key, known or not, stays), and writes `settings` alone: no draft, no version, no cancelled runs, `updated_at` untouched (a limit is not content), no `yaymatik_workflow_changed` (Interval's pending action stays). A PATCH with only `name` or only `graph` never reads or writes the column.
- **Count.** Only when a limit is set. `RunRepository::started_since( $workflow_id, $seconds, $cap )` → `RunStore`: `SELECT COUNT(*) FROM ( SELECT 1 FROM runs WHERE workflow_id = %d AND status <> 'skipped' AND started_at >= %s LIMIT <cap> ) t` with `cap` = the limit: it stops at the limit instead of counting the day. Direct and chained runs; never skipped rows; retries and replays create no run. A query error throws; `start_run()` logs it and starts the run (fail open).
- **`start_run()`.** After the version and refs checks, directly before `create_run()`: each set limit reads its count from `counts_of()` (keys `hour`, `day`, filled lazily, reset with it), `count >= limit` → refuse. After a created run both counts rise by one. A refused start returns 0 (the `dispatch()` finally releases once-per-claims); the workflow stays on; `Logger::error` once per workflow per flush. Because the check sits after every other refusal, a start that would not have happened is never counted. Chained starts are refused the same way and add nothing to the root run's chained-limit note.
- **Refusal counter.** The Dispatcher collects refusals per workflow in memory; `flush()` writes once per workflow at its end, `start()` (Interval; runs outside `flush()`) writes at once. Written by `RunRepository::note_refused_starts( $workflow_id, $since, $count, $last )` → `RefusedStarts::add()`.
  - Options compared. (a) `get_option` + `update_option`: two requests lose counts. (b) one SQL statement `INSERT … ON DUPLICATE KEY UPDATE` with arithmetic: atomic for a plain integer only, so `since`, `count` and `last` would be three option rows with hand-made cache handling, or JSON functions MySQL 5.5 and old MariaDB lack. (c) a named MySQL lock around read-modify-write: one JSON option like Interval's, reuses `Lock`/`MysqlLock`. **Chosen: (c)**, retrying `take()` up to 5 × 20 ms (`take()` does not wait); on failure the count of that flush is dropped and logged.
  - Option `yaymatik_run_limit_refused_<id>` (`since`, `count`, `last`; not autoloaded). `since` = activation like Interval's skips; a stored `since` that differs resets the count; changing the limit does not. `RefusedStarts::of( $workflow )` reads it (null when none or stale); `RefusedStarts::forget()` runs on `yaymatik_workflow_deleted` (hooked in `Runtime::boot()`).
  - `RunPresenter::stats()` gains `refusedRuns` and `lastRefusedAt`; every workflow response carries them.
- **Interval.** A refused tick is consumed (the next is already scheduled), counted as refused starts, not in "Skipped ticks".
- **Refuse vs delay.** Delaying needs a new queued state, a backlog cap, a rule for data that ages while a run waits: new core. Refusing needs none and matches the existing pause. Refusing, confirmed.
- **Schema upgrade.** `check-upgrade.php` expects `'11'`; no other fixed DB version in tests or dev scripts (`check-storage.sh` and `check-plugin-lifecycle.php` read the constant's value from the option).
- **UI.** Overview, beside Activate / Deactivate, for active, inactive and draft workflows: **Run limit** button → dialog (per hour, per day, empty = none, whole numbers 1–100,000). Dialog help: "Runs over the limit are skipped, not delayed. An order or cart skipped this way usually won't start this workflow again. Runs that start at the same moment may go slightly over the limit." plus the rolling-window sentence. No trigger names. Summary lines: "Run limit: 100 per hour, 500 per day" and "Skipped N runs over the limit, last <time>." (`RefusedRuns` like `SkippedTicks`). Not in the editor.
- **Follow-up from PR A.** `useReplayRunMutation` also invalidates `workflowKeys.detail( workflowId )`, with a test; the line leaves the follow-ups in `retries-replay-summary.md`.
- **Docs** in `docs/workflow-core-design.md`: which triggers lose the event (Order paid, Order created, cart triggers; a refused cart is marked as having had its series, so that email is also held back for 7 days), which can start later (`claims_per_workflow`), a failure alert over its own limit is skipped too, the rolling window, and the limit sits beside `CEILING`: refused starts create no run, so they don't count toward the pause.

## Checkpoints
1. ✅ **Column, API, count, `start_run()`, counter** (4978b84) — Risk: 3 — PHPUnit:
   - no setting: unchanged, no count query; 2 per hour → third refused, workflow still active, nothing created, claim released; hour + day together; skipped rows, retries and replays not counted; chained counted and refused, no chained-limit note on the root run; a replay and a retry work at the limit.
   - window edge: 59 minutes old counts, 61 doesn't (fake and `RunStore` cutoff); query `LIMIT` = the limit; hour and day memoised (two reads per workflow per flush), reset with `counts`; a limit changed between two flushes applies to the next; query error → logged, run starts.
   - counter once per workflow per flush; two flushes add up; written at once from `start()`; since mismatch resets; delete forgets; Interval tick refused → counted, consumed, next tick scheduled, not in skipped ticks.
   - `WorkflowStore`: shape complete and typed, `[]` never in the JSON, broken JSON and missing column read as no limit, merge keeps an unknown key, equal values write nothing; REST validation 400 with field; PATCH with only name or graph leaves settings alone; install keeps `db_version` 10 when the column is missing.
   - `FakeRunRepository`, `FakeWpdb` updated. A cart trigger refused: `start_series()` stays marked (stated, tested).
2. ✅ **UI** (6964f79, f8d5b36) — Risk: 2 — dialog, lines, `meta-fixture`, vitest (empty = none, validation, lines, replay refreshes the workflow detail).
3. **Upgrade, checks, docs, summary** — Risk: 2 — `dev/scripts/check-run-limit.sh` (WP-bound, in `check-all --wp-env`): real orders over the limit, the counter, PATCH through REST, EXPLAIN uses the `workflow_id` index, an Interval tick over the limit. `check-upgrade` from `/Users/imac/yaymatik-submitted/` on three paths (DB 8 → 11) and 10 → 11 from a build of develop 9f1ca74: column exists, waiting runs, failed runs and graphs unchanged, no draft after the upgrade. Then `test:php`, `test:php:lite`, `pnpm test`, `test:lite`, lint, `lint:php`, build, `check-lite-zip`, `check-edition`, `check-all --wp-env`; docs; `run-limit-summary.md`; PR text.

## Risks for code review
Memo reset per flush; `status <> 'skipped'` index use at 24 h on a large table (EXPLAIN in a check); counter lock retry and reset on activation; claim release; install column check before `update_option`; merge by key; count only when a limit is set.

## Out of Scope
Delaying runs, per-trigger limits, a limit in the graph, a copy feature, a limit in the editor.

## Decisions
Refuse, not delay; rolling windows; counter option under a lock, not rows and not a plain get/update; fail open; soft limit; overview not editor; DB 11 column checked at install; `settings` PATCH merges by key and never touches `updated_at`.

## Deviations
- No log line per refusal (the plan had `Logger::error` once per workflow per flush): a store at its limit would log on every request. The counter is the record; a failed count and a dropped counter write are still logged.
- `RefusedStarts::of()` shows the count only while a limit is set, so the list reads no option for workflows without one.
- Settings are saved after the name or graph in one PUT, so a failed rename cannot leave a changed limit behind. The client uses PUT; the route accepts PATCH too and the check script uses PATCH.
- The install check is a PHPUnit test (`SchemaTest`, with a stub `tests/wp-admin/includes/upgrade.php`) and not only a WP-bound check.
- Review: the counter lock waits 5 × 20 ms (not 20 × 25 ms), so a busy counter holds a shutdown for at most 100 ms.
- A claim-based trigger's refused subject counts again each time its next check is refused (documented).
- An Interval action run twice for one refused tick counts the refusal twice (no run row exists to make it idempotent); rare, accepted.

## Meta
- Target branch: feature/v11-run-limit
- Base branch: develop
