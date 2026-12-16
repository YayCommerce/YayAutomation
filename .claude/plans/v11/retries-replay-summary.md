# Summary: v11/retries-replay

Plan: [retries-replay.md](retries-replay.md). Branch `feature/v11-retries-replay`. PR A: the run limit and DB 11 are the next plan ([run-limit.md](run-limit.md)).

| CP | Commit | Delivers |
|---|---|---|
| 1 | 9267177, fbb0034 | `fail( $reason, true )`, `Step::retryable()`, `data.retries`, backoff, retry wait with the marker, `check-retries` |
| 2 | 83926fa, 7d001fc | Second-try effects: email mark on the row, coupon and note found by step key, Resend marked through its headers |
| 3 | eed3a19 | Retries select in the step panel; tries and next try in run detail |
| 4 | 686499a, 22b3322 | Replay: `POST /runs/<id>/replay`, one conditional UPDATE, marker, loop rows reopened, button in run detail |
| 5 | 583e5b6 | Workflow run failed trigger (Free), `RunFailure`, `run:<id>` label in run detail |
| Review fixes | bb1f36b, 9829e0c, e10ab96, d6bba8f, d5c8f01 | Note key in `comment_meta` through `woocommerce_new_order_note_data`; Pro re-check tests for a retry wake and a replayed row; the failed step read as one row; a failed row write still queues the next try; `fail()` only takes a run still going, a throw while closing steps still announces |
| Check scripts | 57f7a31, 80848e8, d15ab45 | `check-runs` (mail mark is not a declared output), `check-settings` (`loopItemLimit`), `check-storage` (scope only on email: runs, both sides asserted) |

Only a step that asks (`fail( …, true )`) retries: Send email, Send internal email, extension email actions and Generate coupon's save, plus extension actions that declare `'retry' => true`. Waits are 1 min, 5 min, 15 min, 1 h, 3 h; a step takes 0–5 tries. "Interrupted" is never retried by itself; replay runs it by hand. No schema change; `db_version` stays 10.

## Verification

| Check | Result |
|---|---|
| `pnpm test:php` / `test:php:lite` | 1736 / 1476 tests OK |
| `pnpm test` / `test:lite` | 720 / 599 pass |
| `lint:php`, `lint`, `build` | clean |
| `check-retries --wp-env` | all pass: retry timing, mail mark, coupon, note, a customer note whose mail crashes (kept once with its key, replay adds no second note or mail), replay incl. For each and "Interrupted", REST route, alert run and second alert after a failed replay |
| `check-upgrade` Lite→Lite, Pro→Pro, Lite→Pro | 94 / 106 / 102 PASS, 0 FAIL |
| `check-lite-zip` | no Pro code (23 names) |
| `check-all --wp-env` | all 20 pass (phpunit pro and lite, 18 checks incl. `check-edition`, `check-retries`) |

Browser test (Jack, Dec 16): passed. A step retried to its last try, the failure alert, Replay run, replay blocked while the workflow is off, Deactivate during a retry wait, and a replay inside For each.

## Follow-ups

- Resend WooCommerce email marks have no `to`, so a late delivery report for them is dropped.
- A crash between an effect and its mark can still repeat the effect (the window in `workflow-core-design.md`).
- `reopen_containers` runs after the replay UPDATE and its result isn't checked.
- `check-catalog`'s "a fresh request has listeners for the active triggers only" failed once in a full `check-all` and passed in 8 later runs; occasionally flaky, cause unknown.
- After Replay run, the overview's "Last run" still says Failed until a reload, while the runs table says Running. Fix in 6b run-limit.
- Run limit and DB 11: [run-limit.md](run-limit.md).
