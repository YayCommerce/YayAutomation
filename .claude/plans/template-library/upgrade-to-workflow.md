# Plan: Upgrade to a workflow (TL3)

## Goal
A store owner can hand one of a plugin's own automations (YayLoyalty's "points expiring" email) to a YayMatik workflow for more control, and the customer never gets the message twice or not at all.

## Approach
The owner hands over; core detects overlaps and falls back to the plugin.

- **A plugin describes each feature** it lets a workflow take over: `$m->feature( 'points_expiring', [ 'label', 'triggers', 'settings_url' ] )`. Templates name it with `replaces => 'points_expiring'`.
- **Overlap:** a workflow overlaps a feature when its trigger is one of the feature's triggers and its graph has an email-capable step sending to the run's customer. Sends to staff don't count.
- **On Activate only** (drafts replace nothing), an overlapping workflow gets a prompt: "YayLoyalty also sends this email. Hand it over to this workflow / Keep both". A second workflow overlapping a feature already handed over shows both side by side with the differing steps marked, and offers Turn off the other one / Keep both / a link to A/B split.
- **Hand it over** stores `replaces: [keys]` in the workflow's `settings` JSON (no schema change, no DB version bump). Deleting the workflow removes it.
- **`YayMatik::is_replaced( $key )`** is true only while a workflow that holds the key is active, isn't paused by its run limit or the health check, has its Pro steps available, and still overlaps the feature. Anything else, an error included, is false, so the plugin sends. Cached per request, like `active_trigger_ids()`.
- **Both sides show the state:** the workflow says "Replaces YayLoyalty: points expiring"; `YayMatik::handover( $key )` gives the plugin what to show ("Sent by YayMatik: workflow A1 [edit]", or that YayLoyalty is sending again). Turning a workflow off falls back silently, with that notice.
- **Plugin side (guideline):** schedule as usual; check `is_replaced()` right before sending; without YayMatik (`class_exists`), send. The example extension does all of it, so contract tests prove both sides in CI.
- Extension API 1.1.0 (not released): new `feature()`, template `replaces`, `is_replaced()`, `handover()`; changelog and surface snapshot updated.

## Checkpoints
1. Core and API — Risk: 3 — `feature()` declaration and template `replaces`; overlap match; `settings.replaces`; `is_replaced()` and `handover()` with every "able to run" rule; activate endpoint returns the overlap so the editor can ask; unit tests for each case (handed over, draft, off, deleted, paused, Pro missing, edited away, two workflows, error → false); surface snapshot.
2. Prompt, guideline, example — Risk: 2 — activate prompt and the side-by-side for a second workflow; "Replaces …" on the workflow; `docs/extension-api.md` §7 guideline; `dev/example-extension/` declares a feature, a template that replaces it, checks before sending and shows the state; contract test end to end.

## Out of scope
- Prefilling a draft from the plugin's own settings (later, per plugin).
- Combining workflows: Mati MT12 (v1.2).
- Letting started runs finish when a workflow is turned off: workflow-core WC2.
- YayLoyalty's own code: Dylan, after checkpoint 2.
- The template registry (workflow core v1.1 row 10) can read `replaces` later.

## Decisions
- 40a: owner handover, overlap detection, fallback to the plugin (not a copied key, not inference).
- 41: combining duplicates is Mati MT12 in v1.2; v1.1 shows the comparison and the choice.
- 42a: a `feature()` declaration plus template `replaces`.
- 43: "able to run" = active, not paused by run limit or health check, Pro steps available, still overlaps.
- 44a: the handover lives in the workflow's `settings` JSON.
- 45: overlap = feature trigger + an email-capable step to the run's customer.
- 46: turning a workflow off falls back silently, with a notice on both sides.
- 47: the prompt shows on Activate only.
- 48: a plugin without YayMatik just sends.
- 49: Extension API 1.1.0.
- 50: "let started runs finish" is a separate workflow-core row.
- 37 (kept): the plugin checks right before sending, not before scheduling.

## Meta
- Target branch: feature/template-library-upgrade-to-workflow
- Base branch: develop
