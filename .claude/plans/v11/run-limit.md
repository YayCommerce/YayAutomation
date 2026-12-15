# Plan: Run limit per workflow

## Goal
A workflow can limit its started runs per hour and per day. Over the limit a start is refused, the workflow stays on, and the overview counts the refusals. Stored in a new column `workflows.settings` (DB 11), applied at once, outside the graph. Branch `feature/v11-run-limit` from develop after [retries-replay.md](retries-replay.md) is merged. Plan 9's transactional-only flag reuses the column.

## Research (carried from retries-replay, develop 5dbdf37)
- `Dispatcher::start_run()` is the one place runs start (`Dispatcher.php:162`); `counts_of()` memoises per flush (`:239`); `finally` releases a once-per claim when `start_run()` returns 0 (`:344-351`).
- `Interval`: `IntervalJob::start()` goes through `Dispatcher::start()` → `start_run()` (`IntervalJob.php:143`); its busy-skip counter is an option read by the overview (`:100-124`).
- Triggers that mark their subject before `start_run()`: Order paid (`OrderPaid.php:53`), Order created (`OrderCreated.php:68`), and every cart trigger through `CartStore::start_series()` (`CartTrigger.php:83`). A refused run for one of these never starts later for that subject.
- `Schema::install()` checks tables only (`Schema.php:70-79`); `WorkflowStore::to_array()` builds the workflow array (`:533`); a rename applies at once through `update_live( $id, $name, null )`.
- No copy-workflow feature exists; a template creates a workflow with no settings.

## Approach
- **Column:** `workflows.settings` text NULL, JSON `{ "run_limit": { "hour": int|null, "day": int|null } }`; `db_version` 11. After `dbDelta()`, `Schema::install()` runs `SHOW COLUMNS` for it and keeps the old version if it is missing, before `update_option()`. `WorkflowStore::to_array()` returns `settings` (null → `{}`); a load that races the install lock reads it as null.
- **API:** `PATCH /workflows/<id>` accepts `settings` beside `name`, applied at once: no draft, no version, no cancelled runs.
- **Count:** `RunRepository::started_since( $workflow_id, $seconds )`: `COUNT(*) … WHERE workflow_id = %d AND status <> 'skipped' AND started_at >= %s` (index `workflow_id,started_at`). Direct and chained runs; never skipped rows; retries and replays aren't starts.
- **`start_run()`:** after the loop checks, before `create_run()`; memoised per `flush()` with local increments, so a 5,000-event flush costs two reads per workflow. A soft limit: two requests at once both read the count before either inserts, so a few runs over the limit can start. The dialog says so.
- **Over the limit:** returns 0; the workflow stays on; the `finally` releases once-per claims; one counter option `yaymatik_run_limit_refused_<id>` (`since` = activation, `count`, `last`; not autoloaded; reset like Interval's skips) instead of a row per refusal; `Logger::error` once per workflow per flush.
- **Refuse vs delay.** Delaying needs a new queued state, a cap on the backlog, a rule for data that ages while a run waits, and counting at creation vs start: new core. Refusing needs none and matches the existing pause. **Recommend refusing.** The UI text covers every trigger that marks its subject before the run starts: "Over the limit, new runs are not started and are not run later. Order paid, Order created and the cart triggers won't start for that order or cart again."
- **Interval:** a refused tick is consumed (the next is already scheduled), counted here and not in "Skipped ticks".
- **UI:** overview, beside Activate / Deactivate: **Run limit** button → dialog (per hour, per day, empty = none, whole numbers 1–100,000, the soft-limit help). Summary line "Run limit: 100 per hour" and, when counted, "N runs were not started over the limit, last <time>." (a `RefusedStarts` line like `SkippedTicks`). Not in the editor: the editor saves a draft and Apply.

## Checkpoints
1. **Column, API, count, `start_run()`** — Risk: 3 — PHPUnit: no setting unchanged; 2 per hour → third refused, workflow still active, nothing created, claim released; hour + day together; skipped rows, retries and replays not counted; chained counted; per-flush memo (counting fake: two reads per workflow); counter once per burst; Interval tick refused → counted, next tick scheduled; install keeps `db_version` 10 when the column is missing; `FakeWpdb` / `FakeRunRepository` updated. A cart trigger refused: `start_series()` stays marked (stated, tested).
2. **UI** — Risk: 2 — dialog, line, `meta-fixture`, vitest (empty = none, validation, line).
3. **Upgrade, checks, summary** — Risk: 2 — `check-upgrade` from `/Users/imac/yaymatik-submitted/` on three paths, DB 8 → 11 and a site first on PR A's build (10 → 11): column exists, a limit of 1 per hour refuses the second start, 1.0 graphs and waiting runs unchanged; `check-all --wp-env`, `check-lite-zip`, `check-edition`; docs; `run-limit-summary.md`; PR text.

## Risks for code review
Memo reset per flush; `status <> 'skipped'` index use at 24 h on a large table (EXPLAIN in a check); counter reset on activation; claim release; install column check before `update_option`; the dialog text names every marking trigger.

## Out of Scope
Delaying runs, per-trigger limits, a limit in the graph, a copy feature.

## Decisions
Refuse, not delay; counter, not rows; soft limit; overview not editor; DB 11 column checked at install.

## Deviations
(none yet)

## Meta
- Target branch: feature/v11-run-limit
- Base branch: develop (after retries-replay is merged)
