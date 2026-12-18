# Summary: v11/call-workflow

Plan: [call-workflow.md](call-workflow.md). Branch `feature/v11-call-workflow`.

| CP | Commit | Delivers |
|---|---|---|
| 1 | 726e96b | Called by workflow trigger, `Trigger::configured()`, typed inputs (text, number, yes/no, email), `inputs` / `input_values` fields, `Template::sole_tag()` |
| 2 | b1c590d | `Dispatcher::call()`, `CallResult`, `start_run()` refusal text, `run_by_subject()`, `call:` subjects in one `recent_counts()` bucket |
| 3 | d57f319 | Call workflow action, `check-call-workflow` |
| 4 | 2842149 | Call step warnings (no N+1), merge-tag checks on mapped inputs |
| 5 | 1d755ed | Editor: config-aware trigger facts (`factsOf`), Called by form, shared key cases |
| 6 | 3c256ad | Editor: Call workflow form |
| 7 | 8270a2e | Run detail both ways, erase check |
| 8 | dab85e6 | `check-upgrade` call phase, docs, summary |
| Fixes | 0c8fbdf | phpcs on the new tests and check script |

A free "Called by workflow" trigger declares up to 10 typed inputs; a "Call workflow" action starts such a workflow with mapped values and goes on without waiting. The child run has the subject `call:<caller step key>`, so a replayed Call finds its child and starts none, and a For each of calls is never paused by the per-subject loop limit. No DB change (stays 11).

An unmapped required input (no default) is a warning, `call_inputs_changed`, not refused on save; the Call step is Skipped at run time.

## Verification

`test:php` 1861, `test:php:lite` 1601, `pnpm test` 764, `test:lite` 643; lint, lint:php, build, `check-lite-zip` clean. `check-call-workflow` (150 calls from one run: 0.6 s, 11 queries each), `check-upgrade` Lite→Lite, Pro→Pro, Lite→Pro (new `call` phase), `check-all --wp-env` pass.

## Browser test

Passed (Jack, 10/10): typed inputs incl. raw number from `{{ order.total }}` (30, not "$30.00"), keys `coupon_percent` / `reason` / `email_1`, default 10 when the mapping is empty, target off → Skipped + panel warning, Call inside For each over 3 order items → 3 children (target stays Active), F5 keeps the picker, inputs-changed warning and a removed input dropped at run time, deleted target → "Workflow deleted" + Skipped, one `GET /workflows` on the list, `check-call-workflow` replay lines PASS.

## Follow-ups


- Free text mapped into a text input is not blanked by erase (same gap as Set variable text); the tags plan covers it through `root_run_id`.
- A run list with many `call:` children reads each caller (two queries a row), as `run:` rows do.
- The step card reads "Call workflow #<id>", not the name: `summaryValues` is a plain function with no access to the workflows query cache (the client is local to `App.tsx`). Showing the name needs that client reachable from a module.
- The Default value field in the Called by form has no visible label.
- The card summary shows "#id" / "#Not set" instead of the workflow name.
