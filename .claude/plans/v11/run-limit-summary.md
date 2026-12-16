# Summary: v11/run-limit

Plan: [run-limit.md](run-limit.md). Branch `feature/v11-run-limit`.

| CP | Commit | Delivers |
|---|---|---|
| 1 | 4978b84 | `workflows.settings` (DB 11, checked at install), rolling hour and day limits in `start_run()`, capped count, locked refusal counter, `settings` in PUT / PATCH and every workflow response |
| 2 | 6964f79, f8d5b36 | Run limit dialog, limit and refused-runs lines, replay refreshes the workflow detail |
| 3 | 0c09336 | `check-run-limit`, `check-upgrade` DB 11 checks, docs |

A workflow can limit its started runs per hour (last 60 minutes) and per day (last 24 hours). Over the limit a start is refused: no run, the workflow stays on, the overview says "Skipped N runs over the limit, last <time>." Soft limit: requests at the same moment may go slightly over.
| Review fixes | f8d5b36, d29a0e7 | RUN_LIMIT_MAX private; counter lock waits 100 ms; docs on retried claims |

## Verification

See the report in the PR text; red checks are listed there with their exact lines.

## Follow-ups

- An Interval action run twice for one refused tick counts the refusal twice.
- `check-upgrade` asserts 1.0 shapes (no step handle, no loop frames) that a DB 10 source (develop) breaks by design; the 10 → 11 path needs those three assertions to read the source's version.
