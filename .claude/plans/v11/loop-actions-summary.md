# Summary: v11/loop-actions

Plan: [loop-actions.md](loop-actions.md). Branch `feature/v11-loop-actions`.

| CP | Commit | Delivers |
|---|---|---|
| 1 | 281d026, 1e9cb11 | Loop items provide `order` and `customer` to their body (`Scope`, `Executor`, `DataRegistry::loop_provides()`) |
| 2 | 66ce7cd | Validator knows what a loop's items provide and where missing data could come from |
| 3 | 45580f0 | The editor offers order and customer steps inside a loop over orders; shared PHP ↔ TS fixture |
| 4 | 830609c | Extension `Step::order()`, `user()`, `customer_email()` follow the loop item |
| 5 | a015326 | Chained runs have `CHAINED_CEILING` / `TREE_LIMIT`: refused and noted on the root run, never a pause |
| 6 | 4d688b0 | Run detail names the order or customer each loop item was |
| 7 | bda15aa, check-upgrade commit | `check-loop` (posts and HPOS), `check-upgrade` phases, docs, 1.1.0 changelog |

Inside a For each over orders or customers, `order` and `customer` are the item's; `trigger.<id>.*` reaches the trigger's. No schema change; `db_version` stays 10.

## Follow-ups

- Two max-size loops (5,000 items each) in one minute make a listener miss runs past `CHAINED_CEILING`; it is noted on the root run.
- Privacy: rows that name a person only by an item ref (`order:12`) are found when the index holds ref keys (plan 9).
- The picker does not list `trigger.<id>.*` inside a loop.
- A Health info line for refused chained runs was not built (the root run's note is the record).
- `Messages` hint text and `StepPicker` use one sentence; a "Requires …" variant was dropped.
- The refused-runs note lives in the root run's `error` column and is replaced if that run later ends by Stop / fail / cancel; a long loop adds one note line per flush (could be merged per workflow).
