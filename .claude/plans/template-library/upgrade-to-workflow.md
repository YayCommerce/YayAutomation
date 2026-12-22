# Plan: Upgrade to a workflow (TL3)

## Goal
A store owner can hand one of a plugin's own automations (YayLoyalty's "points expiring" email) to a YayMatik workflow for more control, and the customer never gets the message twice or not at all.

## Approach
The owner hands over; core detects overlaps and falls back to the plugin.

- **A plugin describes each feature** it lets a workflow take over: `$m->feature( 'acme_points_expiring', [ 'label', 'triggers', 'settings_url', 'draft', 'ideas', 'docs_url' ] )`.
- **Upgrade:** the plugin links to `YayMatik::upgrade_url( $feature )`. Core calls the feature's `draft` callback (a template chain built from the plugin's current settings), creates the workflow and opens it in the editor.
- **Banner on that draft:** "Take advantage of YayMatik power?" with the feature's `ideas` (2–3 lines) and Learn more → `docs_url`. In v1.2 the ideas become Mati prompts (Mati MT13).
- **Overlap:** a workflow overlaps a feature when its trigger is one of the feature's triggers and its graph has an email-capable step sending to the run's customer. Sends to staff don't count.
- **On Activate only** (drafts replace nothing), an overlapping workflow gets a prompt: "YayLoyalty also sends this email. Hand it over to this workflow / Keep both". When the email is behind a condition, the prompt says only matching customers get it. A second workflow overlapping a feature already handed over shows both side by side with the differing steps marked, and offers Turn off the other one / Keep both / a link to A/B split.
- **Hand it over** stores `replaces: [keys]` in the workflow's `settings` JSON (no schema change, no DB version bump). Deleting the workflow removes it.
- **`YayMatik::is_replaced( $key )`** is true only while a workflow that holds the key is active, has its Pro steps available, and still overlaps the feature. A run limit doesn't count: it is the owner's own cap. Anything else, an error included, is false, so the plugin sends.
- **Performance:** the answer is computed when workflows change, not when plugins send. The rebuild that writes the active trigger list (`WorkflowStore::refresh_active_triggers()`, under its lock) also writes an autoloaded map `feature key → [workflow ids, needs Pro]` with a hash of the declared features. `is_replaced()` is an array lookup plus a Pro check, with no query; a missing map or a different hash rebuilds once; a map that can't be built answers false.
- **Both sides show the state:** the workflow says "Replaces YayLoyalty: points expiring"; `YayMatik::handover( $key )` gives the plugin what to show ("Sent by YayMatik: workflow A1 [edit]", or that YayLoyalty is sending again). Turning a workflow off falls back silently, with that notice.
- **Plugin side (guideline):** schedule as usual; check `is_replaced()` right before sending; without YayMatik (`class_exists`), send. The example extension does all of it, so contract tests prove both sides in CI.
- Extension API 1.1.0 (not released): new `feature()`, template `replaces`, `is_replaced()`, `handover()`; changelog and surface snapshot updated.

## Checkpoints
1. Core and API — Risk: 3 — `feature()` declaration and template `replaces`; overlap match; `settings.replaces`; the precomputed handover map in the active-trigger rebuild; `is_replaced()` and `handover()`; activate endpoint returns the overlap so the editor can ask; unit tests for each case (handed over, draft, off, deleted, Pro missing, edited away, two workflows, stale hash, map can't be built → false); surface snapshot.
2. Upgrade, prompt, guideline, example — Risk: 2 — `draft`, `ideas`, `docs_url` keys and `YayMatik::upgrade_url()`; creating the draft from a feature; the banner; activate prompt, with the other workflows that send it and a Turn off; "Replaces …" on the workflow; `docs/extension-api.md` §7 guideline; `dev/example-extension/` declares a feature, a template that replaces it, checks before sending and shows the state; contract test end to end.

## Out of scope
- Mati prompts from the banner: Mati MT13 (v1.2).
- Combining workflows: Mati MT12 (v1.2).
- Letting started runs finish when a workflow is turned off: workflow-core WC2.
- YayLoyalty's own code: Dylan, after checkpoint 2.
- The template registry (workflow core v1.1 row 10) can read `replaces` later.

## Decisions
- 40a: owner handover, overlap detection, fallback to the plugin (not a copied key, not inference).
- 41: combining duplicates is Mati MT12 in v1.2; v1.1 shows the comparison and the choice.
- 42a: a `feature()` declaration plus template `replaces`.
- 43 (revised by 52): "able to run" = active, Pro steps available, still overlaps; the run limit doesn't count.
- 44a: the handover lives in the workflow's `settings` JSON.
- 45: overlap = feature trigger + an email-capable step to the run's customer.
- 46: turning a workflow off falls back silently, with a notice on both sides.
- 47: the prompt shows on Activate only.
- 48: a plugin without YayMatik just sends.
- 49: Extension API 1.1.0.
- 50: "let started runs finish" is a separate workflow-core row.
- 37 (kept): the plugin checks right before sending, not before scheduling.
- 51: the handover map is precomputed on workflow change, in the active-trigger rebuild.
- 53: the map keeps a hash of the declared features; a different hash rebuilds it.

- 54: no template `replaces` key: overlap detection finds a workflow from any template.
- 55a: an email behind a condition can be handed over; the prompt says only matching customers get it.
- 56: a plugin's template or draft that takes over a feature emails every customer; guideline text, no core check.
- 58a: the draft copies the plugin's settings through the feature's `draft` callback (reverses the earlier "no prefill").
- 59: v1.1 banner shows the feature's `ideas` and Learn more → `docs_url`; Mati prompts come with MT13.
- 60 (auto): in the Activate dialog, "Send it from this workflow only" starts checked; the owner unchecks to keep both.
- 61 (auto): a second workflow sending the same feature is named in the dialog ("Also sent by … Customers may get both") and on the Overview; no side-by-side step diff and no Turn off button in v1.1 (Mati MT12 combines workflows).
- 62 (auto): an email counts as reaching everyone when every path from the trigger reaches it (a condition needs it on each branch); otherwise the dialog says only matching customers get it.

## Meta
- Target branch: feature/template-library-upgrade-to-workflow
- Base branch: develop
