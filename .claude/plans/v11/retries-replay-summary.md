# Summary: v11/retries-replay

Plan: [retries-replay.md](retries-replay.md). Branch `feature/v11-retries-replay`. PR A: the run limit and DB 11 are the next plan ([run-limit.md](run-limit.md)).

| CP | Commit | Delivers |
|---|---|---|
| 1 | 9267177, fbb0034 | `fail( $reason, true )`, `Step::retryable()`, `data.retries`, backoff, retry wait with the marker, `check-retries` |
| 2 | 83926fa, 7d001fc | Second-try effects: email mark on the row, coupon and note found by step key, Resend marked through its headers |
| 3 | eed3a19 | Retries select in the step panel; tries and next try in run detail |
| 4 | 686499a, 22b3322 | Replay: `POST /runs/<id>/replay`, one conditional UPDATE, marker, loop rows reopened, button in run detail |
| 5 | 583e5b6 | Workflow run failed trigger (Free), `RunFailure`, `run:<id>` label in run detail |

Only a step that asks (`fail( …, true )`) retries: Send email, Send internal email, extension email actions and Generate coupon's save, plus extension actions that declare `'retry' => true`. Waits are 1 min, 5 min, 15 min, 1 h, 3 h; a step takes 0–5 tries. "Interrupted" is never retried by itself; replay runs it by hand. No schema change; `db_version` stays 10.

## Verification

| Check | Result |
|---|---|
| `pnpm test:php` / `test:php:lite` | 1728 / 1468 tests OK |
| `pnpm test` / `test:lite` | 720 / 599 pass |
| `lint:php`, `lint`, `build` | clean |
| `check-retries --wp-env` | all pass: retry timing, mail mark, coupon, note, replay incl. For each and "Interrupted", REST route, alert run and second alert after a failed replay |
| `check-upgrade`, `check-all`, `check-lite-zip`, `check-edition` | see the PR text |

## Follow-ups

- Resend WooCommerce email marks have no `to`, so a late delivery report for them is dropped.
- A crash between an effect and its mark can still repeat the effect (the window in `workflow-core-design.md`).
- `reopen_containers` runs after the replay UPDATE and its result isn't checked.
- Run limit and DB 11: [run-limit.md](run-limit.md).
