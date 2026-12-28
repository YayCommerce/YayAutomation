# Plan: First Mati screens (`next`)

## Goal
Two screens on staging that the other team can try: Mati explains a failed run, and Mati drafts a workflow from a sentence. They collect UX feedback before Jack's v1.2 work.

## Approach
- **Explain this failure (MT1).** A button in the run detail sheet (`RunDetailSheet.tsx`) on a failed or partly failed run. The server sends:
  - the workflow's steps;
  - the run's step results, with the error and the request detail (masked);
  - the step catalog entries of those steps.

  The model replies with `{ reason, fix[], confidence }`. The sheet shows the reason in plain words, up to three things to try, and a "Was this right?" yes or no, saved as feedback.
- **Draft from a prompt (MT3).** A "Describe it" option next to "New workflow". The owner types a sentence. The server sends the catalog in the E1 shape (the whole catalog, with a cached system prompt), checks the reply with `GraphSchema::prepare()` and `Validator::errors()`, and sends the errors back for one repair. A valid draft is saved as a draft workflow and opens in the editor. An invalid one shows what Mati couldn't do. A request the catalog can't meet gets an answer saying so, never an invented step.
- **REST:** `POST /mati/explain` (run id) and `POST /mati/draft` (text), both for store managers only, both through the provider client from [dev-provider](dev-provider.md).
- **Marked:** both screens carry a "Preview" badge and a short line saying the answers come from an AI model.
- **Feedback:** each answer's thumbs up or down and an optional note go to a `yaymatik_mati_feedback` option (the last 200). A WP-CLI command prints them for Jack.
- **Tests:** PHPUnit for the prompt build, masking, validate-and-repair and the refusal path, with fake model replies. Vitest for both screens.

## Checkpoints
1. Explain this failure — Risk: 2 — route, sheet button, feedback.
2. Draft from a prompt — Risk: 2 — route, validate and repair, the editor opens the draft.

## Out of scope
- The welcome screen (MT4), store-data suggestions (MT8), chat history, the judge step (MT11), Free vs Pro.

## Decisions
- 72 The first screens are Explain this failure and Draft from a prompt. — open (recommended)
- Feedback kept in an option, not a table: it is throwaway on `next`. — confirmed (auto)

## Meta
- Target branch: feature/mati-first-screens
- Base branch: next
- After: dev-provider
