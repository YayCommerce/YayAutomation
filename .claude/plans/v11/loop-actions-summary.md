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

## Browser test

Passed (wp-env, Pro): the picker enables order steps inside a For each over Get orders and dims them after the loop with the hint; the card line "Inside this loop, Order and Customer mean each item’s." shows on the outer loop only; Interval → Get orders → For each → note / Send email / Change status acted on each order (notes and emails per item, all Completed); a listener on Order status changed got 3 chained runs and stayed active; a nested loop over order items kept the outer order and the outer item header; the "(deleted)" item label; Update order custom field with {{ order.number }} per item; a plain Order created workflow is unchanged. The root run's refused note is covered by `check-loop` only (it needs more than 5,000 chained runs).

## Follow-ups

- Two max-size loops (5,000 items each) in one minute make a listener miss runs past `CHAINED_CEILING`; it is noted on the root run.
- Privacy: rows that name a person only by an item ref (`order:12`) are found when the index holds ref keys (plan 9).
- The picker does not list `trigger.<id>.*` inside a loop.
- A Health info line for refused chained runs was not built (the root run's note is the record).
- `Messages` hint text and `StepPicker` use one sentence; a "Requires …" variant was dropped.
- The refused-runs note lives in the root run's `error` column and is replaced if that run later ends by Stop / fail / cancel; a long loop adds one note line per flush (could be merged per workflow).
- Step picker search matches labels only: "meta" doesn't find Update order custom field (its description says meta).
