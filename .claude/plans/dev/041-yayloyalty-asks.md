# Plan 041: Fixes from the YayLoyalty integration (Y1–Y5)

Status: done (2026-12-03), not pushed. PR text in `041-pr.md`.

## Goal

YayLoyalty's real extension works on YayMatik as its scaffold promised: tier names in emails and previews, no workflow turned off by a normal fan-out, and `check-ecosystem` testing a Pro build.

## Meta

- Base: `develop` at `62ac956`. Target branch: `jack/fix/041-yayloyalty-asks`, created when the build starts.
- This file is local only (`.claude/local` is gitignored; `.claude/plans/` is now the team's committed folder).
- Waiting on this: the YayLoyalty PR for P-13.

## Facts checked on 62ac956

- **Y1.** `Scope::text()` prints a fact with `Template::to_text( fact_value() )`: no option lookup. The run detail is already right: `RunPresenter::facts()` uses `DataItem::display()`, and `RunPresenterTest` covers an enum fact. No change there.
- **Y1, core output.** The only non-extension trigger with facts is Pro's `CustomerSession` (`time`, a date). No core trigger declares an enum fact.
- **Y1, filters.** A tag with a filter reads `get()`, so `{{ trigger.tier | default: "x" }}` prints the raw key. Data fields do the same today. See Out of scope.
- **Y3.** There are two sample paths:
  - `ExtensionTrigger::sample_facts()`, read by `EmailPreview` and `ecosystem-fire.php`.
  - `SampleValues::sample()`, for fields. It prints a scalar enum sample raw, so falling back to the first key alone would show "3". It needs the label too.
- **Y3, core output.** Every core enum sample is already `[ value, text ]`, so a change to scalar samples only touches extensions.
- **Y4.** `RunStore::recent_counts()` filters on `workflow_id` and `started_at`, which is the index `workflow_id (workflow_id, started_at)`. It already reads each row for `depth`.
- **Y2.** YayLoyalty's `Declarations.php` has the description and `setup_issue` from the brief, with `setup_issue` after `sample_facts`.
- **PHPStan.** The repo has no PHPStan config or dependency, only the API stubs for extensions (`StubsTest`). See Verify.
- **`ecosystem-fire`.** It prints the payload (raw keys, correctly) and step statuses, not the email. On the scaffold `silver` is a valid option, so the payload stays `"tier":"silver"`. The label shows in the sent email, which wp-env keeps in the mail log (`yay_mail_log` posts).

## Decisions

- **D1 (Y1).** In `Scope::text()`, a fact of type `TYPE_ENUM` goes through `DataItem::display()`, as `RunPresenter::facts()` does. The tag and the run detail then always agree, and unknown values and escaping follow one rule. `get()` and `fact_value()` don't change.
- **D2 (Y3).** New `DataItem::sample_value( array $field, $value )`:
  - For an enum field with a scalar value that isn't an option key, it returns the first option key as a string.
  - Anything else, or no options, comes back as it is.
  - Callers: `ExtensionTrigger::sample_facts()` and the scalar branch of `SampleValues::sample()`. That branch also prints an enum's label.
  - It runs when a sample is read, not at registration, so a product's options callback (a tiers query) isn't called on every request.
- **D3 (Y4): count per subject, not per chain.** `chained` becomes the workflow's runs with `depth > 0` and the same `subject` within 60 s.
  - A loop inside one chain can't happen: `in_chain()` and `MAX_DEPTH` stop it. A per-root limit would mostly catch one run that fans out to 100 customers, which isn't a loop.
  - The loop those two miss is one that loses its parent on the way (for example an event raised later from another plugin's own job). Each lap has a new root but the same subject, so only a per-subject count sees it.
  - A runaway over many subjects still hits `CEILING` (1000 runs in 60 s), unchanged.
  - A run with an empty subject (`RefMap::subject()` with no entity) isn't grouped with the other empty ones: it uses the old count, all the workflow's chained runs (Jack, review).
- **D4 (Y4): no new index.** The subject test is one more column on rows the query already reads, inside the same `(workflow_id, started_at)` range. No schema change.
- **D5 (Y5).** For each product, the script looks for `<slug>` and `<slug>-pro`:
  - One installed: it uses that one.
  - Both installed, one active: it uses the active one.
  - Both installed, none active: it uses `<slug>-pro`.
  - Both active: it stops with a message before changing anything, because "product off" cells would be wrong.

## Checkpoints

1. ✅ **CP1 Enum labels and samples (Y1, Y3)** (74fd6e0) — Risk: 2
   - Code: `Core/Data/Scope.php`, `Core/Data/DataItem.php`, `Core/Data/SampleValues.php`, `Extension/Register/ExtensionTrigger.php`.
   - Docs: `docs/extension-api.md`, one line each at `facts` (a tag prints the option's label; conditions read the key), `sample_facts` and field `sample` (an enum sample that isn't an option becomes the first option). No `API_VERSION` bump.
   - `ScopeTest`: label; unknown value prints raw; label and raw value escaped in HTML; integer option keys (`3 => 'Gold'`); `get()` still raw.
   - `SampleValuesTest`: valid sample prints its label; invalid falls back to the first option's key and label; no options stays as is; core `[ value, text ]` samples unchanged.
   - `FireTest`: the same fallback for `sample_facts()`; non-enum facts untouched.
2. ✅ **CP2 Loop limit per subject (Y4)** (8af6cbf) — Risk: 2
   - Code: `Runtime/Dispatcher.php` (call, log reason, constants' comment), `Runtime/RunRepository.php`, `Runtime/DbRunRepository.php`, `Storage/RunStore.php`, `tests/Support/FakeRunRepository.php`.
   - Docs: `docs/workflow-core-design.md` "Loop safety", `docs/workflow-core-decisions.md` C9 (the reason in D3).
   - `DispatcherWorkerTest`: 200 chained runs from 200 roots and 200 subjects don't pause; 100 chained runs on one subject do, also with 100 different roots; `CEILING` tests unchanged; a run with subject `''` counts all the workflow's chained runs.
   - `RunStepStoreTest`: the new SQL.
3. ✅ **CP3 Scaffold and check script (Y2, Y5)** (3067031) — Risk: 1
   - `YayLoyalty_YayMatik.php`: the description and `setup_issue`, in the real extension's order. The fake adapter gets `tier_setup_issue(): string`, returning `''`.
   - `dev/scripts/check-ecosystem.sh`: D5. `activate`, `deactivate` and the restore use the found folder; the scaffold-off list and `check-ecosystem.php` keep the module id. The last lines read `yayloyalty: installed (yayloyalty-pro)` or `yayloyalty: scaffold`.
   - `dev/ecosystem/README.md`: one line on `<slug>-pro`.
   - The samples stay `'silver'`, valid on the scaffold and the same as the real extension's.

## Verify

- After each CP: `pnpm test:php`, `pnpm test:php:lite`, `pnpm lint:php`. `ScaffoldsTest`, `ValueStackTest` and `StubsTest` stay green.
- PHPStan: run from a temporary folder outside the repo on the changed PHP files, on `develop` and on the branch. Pass = no new errors. Nothing added to the repo.
- CP2 on wp-env: `EXPLAIN` of the new query shows key `workflow_id`; `./run.sh check-runs --wp-env` passes.
- `./run.sh check-ecosystem --wp-env`: every cell PASS, all six on scaffolds.
- Y5: the same command with a throwaway `yayloyalty-pro` plugin on wp-env (the scaffold's files under that folder). Expected: all PASS, `yayloyalty: installed (yayloyalty-pro)`, and the plugin back in its earlier state. Then remove it.
- Y1: on wp-env, make and activate a workflow from "Tier reward coupon" with wp-cli, then `./run.sh ecosystem-fire yayloyalty_tier_reached --wp-env`. The newest mail log subject is "Welcome to Silver: a gift inside". The "Fired" line still shows the key `silver`. Delete the workflow after.

## Commits

- One per CP: `fix: plan 041 CPn — …`; review fixes are new commits.
- Author `Jack Tran <107062939+jack9x@users.noreply.github.com>`. No Co-Authored-By, Claude-Session or other AI attribution, in commits or PR text.
- Stage by path; never `.claude/settings*.json`. No push, no PR. PR text goes in `.claude/local/plans/dev/041-pr.md`.

## Out of scope

- **Y6:** `Dispatcher::collect()` drops a second identical event in one request (two equal awards start one run). Needs an event id on `yaymatik_fire`: an Extension API change, later plan.
- **Y7:** a public "is this trigger used by an active workflow" check. Extension API change, later plan.
- Enum labels in tags with a filter (`{{ trigger.tier | default: "x" }}`). Filters work on the raw value for facts and data fields alike; changing that would affect existing workflows.

## Deviations

- CP1 also changes `EmailPreview::values()`: it never gave its Scope the trigger, so Preview and Send test would still print the key. Side effect: a date fact stored as a Unix time (Pro's `trigger.time`) now previews as a date, as in a real run.
- CP3: `check-ecosystem.sh` runs its `wp plugin …` commands with every scaffold off. Activating a build that declares its scaffold's class names was a fatal error on wp-env.

## Review findings not fixed

- Tags with a filter print the key (Out of scope above); the docs line says "without a filter".
- An enum step output (`{{ steps.x.role }}`) still prints its key: same kind of bug as Y1, outside this plan.
- An extension sample written as `[ 'value' => … ]` skips the option check: not a documented form.
- `SampleValues` reads an enum's options twice per tag: previews only.
- A loop that makes a new subject each lap is stopped only at 1000 runs in 60 s (D3's trade-off). A one-workflow loop that loses its parent has depth 0, so `LOOP_LIMIT` doesn't count it, as before.
