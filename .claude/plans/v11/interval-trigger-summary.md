# Summary: v11/interval-trigger

Plan: [interval-trigger.md](interval-trigger.md). Branch `feature/v11-interval-trigger`.

| CP | Commit | Delivers |
|---|---|---|
| 1 | 72f3755, 55fe484 | Time-of-day math in Free (`TimeOfDay`, `WallClock`), Wait until uses it; `Schedule` (minute and hour grid, every N days, DST) |
| 2 | a3c9021 | Interval trigger: settings, subject `interval:<tick>`, editor step, picker category, readers |
| 3 | 8979ea4 | `IntervalJob` sync / reconcile, `yaymatik_workflow_changed`, `deactivate_site()`, `check-interval` lifecycle |
| 4 | 921f5a3 | Tick → run (lock, idempotency, busy skip counter, catch-up), `Trigger::as_of()`, cron-off health, overview skip line |
| 5 | 8fc7e55 | Daily order digest template, checked on a real run |
| Fixes | 2054788, 31571fe, 6fac970, c320eab | phpcs on the new scripts and tests |
| Review fixes | 6884e5b, 487b788, 6523ed2, 40cc2f5 | A save keeps the overdue catch-up tick; skips read only for Interval workflows; late count beside cron-off; prettier; digest wording |

Interval (Free) starts a workflow every 15, 20 or 30 minutes, every 1–12 hours or every 1–30 days at a time, in the store zone. No schema change; `db_version` stays 10.

## Verification

| Check | Result |
|---|---|
| `pnpm test:php` / `test:php:lite` | 1605 / 1350 tests OK |
| `pnpm test` / `test:lite` | 697 / 576 pass |
| `lint:php`, `lint`, `build` | clean (3 old eslint warnings) |
| `check-interval --wp-env` | all pass (activate, deactivate, plugin deactivate, real tick, lock from a second connection, busy skip, EXPLAIN on 20,000 runs, digest run) |
| `check-upgrade` Lite→Lite, Pro→Pro, Lite→Pro | all pass, incl. a 1.0 Wait until run |
| `check-lite-zip` | no Pro code |
| `check-all --wp-env` | check-storage and check-settings fail (they fail on develop too); the rest pass |

The release script's prerelease step fails here at php-scoper (0.19 after its unconstrained `composer require`); the zips for `check-upgrade` were built with that step skipped, using the committed `vendor-prefixed/`.

Browser test: passed (form + picker, one action per workflow on Activate / Update / Deactivate, tick run with facts and subject, rerun of the same action → no second run, busy skip line kept on Deactivate and reset on Activate, cron-off note, Daily order digest end to end, Wait until unchanged, plugin deactivate / reactivate, reconcile after a cancelled action). Lite not browser-tested (covered by `test:php:lite`, `check-lite-zip`).

## Follow-ups

- Get data relative windows include both ends: an order created at exactly a tick second lands in two digests (Compiler bounds; touches every Get data filter).
- Two pending ticks with one overdue: reconcile leaves them (sync keeps the catch-up); they heal on the next tick (lock + subject give one run).
- Changing the store time zone moves ticks from the next tick on; the one pending action keeps its old time.
- `Trigger::client_meta()` sends `conditional: true` for every fact, so Interval's text facts show in Condition pickers.
- A tick that can't take the lock returns without a log line.
- 5b loop-actions (README row 5b).
- Release script: admin-shell's prerelease moves php-scoper 0.18.20 → 0.19.0, whose output has no `src/License`; `./run.sh release` fails on develop and release/1.0. Fix on release/1.0 (e.g. composer.json conflict `humbug/php-scoper >=0.19`), then merge into develop.
