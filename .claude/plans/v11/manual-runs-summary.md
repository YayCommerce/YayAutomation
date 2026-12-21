# Summary: v11/manual-runs

Plan: [manual-runs.md](manual-runs.md). Branch `feature/v11-manual-runs`.

| CP | Commit | Delivers |
|---|---|---|
| 1 | 5b647ed | `runs.mode` (DB 12); live-only readers: stats, `recent_counts`, `started_since`, `run_by_subject`, `has_unfinished`; list `mode` filter; Replay refuses a test run |
| 1 fix | b2f1089, 739e27c | Install checks `runs.mode`; the stuck-run health check reads live runs; phpcs on `SchemaTest` |
| 2 | 4f3d245 | Test run engine: `Action::has_effects()` / `test()` gate in the Executor, `test-run` row mark, Wait passes at once, no retries, no yield, 20 loop items per run |
| 2 fix | 5aaee14, adbcc52 | `Action::precheck()`, so a test skips or fails where a live run would; sample outputs only after an extension's skip; a stored-row read-back test |
| 3 | 6a26d5a | `Dispatcher::start_test()`, `Trigger::test_pick()` / `test_args()`, Manual trigger, `RunPresenter` "Started manually by …", REST `run-now`, `test-run`, `test-subject` |
| 3 fix | 2e334f0 | Run now's refusal typed as a string; `subject` param; `from` left out of a test's match; drafts hidden from the lookup; the id typed in the line |
| 4 | bd85cfd | Run now and Test run buttons (overview, editor), the id picker with its lookup line, Test badge and Test runs tab, run detail banner, marks, "Would send to", no Replay on a test, refetch while queued |
| 5 | f9c76a0, 3382828 | `check-manual-runs`; Manual and test runs in `check-edition`, `check-catalog`, `check-upgrade` (DB 12) |
| 5 fix | dffabe5 | `check-upgrade` expects the runs checksum to change; `check-run-limit` reads DB 12 |
| Review | 7625e9f, b53dcd7, 1cf44ce | A stale test run ends Failed where it is read (`StaleTest`); `test-subject` needs `can_test`; Call workflow in a test asks `Dispatcher::call_check()`; nits |

Run now starts a live, queued run of an active Manual workflow, counted by the run limit and the loop guard. Test run runs the latest saved version once, inline, on a picked order or customer (or on nothing): it reads real data and sends, writes and waits for nothing. Every held-back step is marked on its row. A test never counts toward stats, limits, claims or Interval's unfinished check.

## Verification

`test:php` 1931, `test:php:lite` 1665, `pnpm test` 777, `test:lite` 656; lint, lint:php, build, `check-lite-zip` clean. `check-manual-runs --wp-env` 40 PASS (a test of 150 orders: 0.18 s, 195 queries; a stale test run reads Failed in its detail and in the runs list). `check-call-workflow` 23 PASS, `check-edition` pass. `check-upgrade` Lite→Lite, Pro→Pro, Lite→Pro from the submitted 1.0.0 zips, and DB 11 → 12 from a develop 1b19fbe build: all pass. `check-all --wp-env`: all 23 pass.

## Browser test

Browser test (Jack, Dec 21, wp-env): 14/14 pass — Manual + Run now, test run on the draft, order test run with nothing sent or changed, filter warning, Wait, counts and Test runs tab, run limit, 20-item cap over two loops, Call workflow (wrong type Failed, target off Skipped, no child), stale test run closed, customer pick, Validator refusal, privacy erase, check-manual-runs 40 PASS.

## Follow-ups

- `effects` is in the catalog with no UI reader yet; it is for the v1.2 AI catalog (plan D).
