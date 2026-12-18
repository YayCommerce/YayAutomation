# Summary: v11/run-limit

Plan: [run-limit.md](run-limit.md). Branch `feature/v11-run-limit`.

| CP | Commit | Delivers |
|---|---|---|
| 1 | 4978b84 | `workflows.settings` (DB 11, checked at install), rolling hour and day limits in `start_run()`, capped count, locked refusal counter, `settings` in PUT / PATCH and every workflow response |
| 2 | 6964f79, f8d5b36 | Run limit dialog, limit and refused-runs lines, replay refreshes the workflow detail |
| 3 | 0c09336 | `check-run-limit`, `check-upgrade` DB 11 checks, docs |
| Review fixes | f8d5b36, d29a0e7 | RUN_LIMIT_MAX private; counter lock waits 100 ms; docs on retried claims |
| Review 2 fixes | b006942, dcbf779, 9229aa0, f329cd0, 7fc56fe | Counter reads its option fresh under the lock (`OptionCache`); `check-retries`, `check-catalog`, `check-run-limit` cleanup; `check-upgrade` reads the source DB version; typographic apostrophe |

A workflow can limit its started runs per hour (last 60 minutes) and per day (last 24 hours). Over the limit a start is refused: no run, the workflow stays on, the overview says "Skipped N runs over the limit, last <time>." Soft limit: requests at the same moment may go slightly over.

## Verification

`test:php` 1802, `test:php:lite` 1542, `pnpm test` 743, `test:lite` 622; lint, lint:php, build, `check-lite-zip` clean. `check-run-limit`, `check-retries`, `check-catalog`, `check-upgrade` (Lite→Lite, Pro→Pro, Lite→Pro, 10 → 11) and `check-all --wp-env` pass. No check is red.

Browser test (Jack, Dec 18): passed. A limit saves at once, with no draft and no version; 0 and 100001 are refused; a second order over 1 per hour is skipped and counted; clearing the limit removes both lines; the button works on inactive and draft workflows.

## Follow-ups

- An Interval action run twice for one refused tick counts the refusal twice.
