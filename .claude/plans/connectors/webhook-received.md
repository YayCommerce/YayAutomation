# Plan: Trigger "Webhook received" (CN3)

## Goal
Any outside service can start a workflow by calling a URL, and later steps use the fields it sent without anyone typing a field list.

## Approach
- **One URL per workflow (decision 2):** the trigger creates a token on add; `POST /wp-json/yaymatik/v1/hooks/<token>`. A secret (header `X-YayMatik-Secret` or `?secret=`) is checked with `hash_equals`; Regenerate replaces it.
- **Answer fast:** 202 at once; the payload (JSON or form body, capped at 64 KB) is stored with the run and the run starts on the queue (`ActionSchedulerQueue`). 401 on a bad secret, 404 on an unknown or inactive token, 413 over the cap.
- **Limits (decision 9):** 60 calls a minute per URL (429 after), counted in a transient; a repeat call with the same `id` field within a day is ignored with 200.
- **Learned fields (decisions 2, 3):** "Listen for a test call" stores the next call as the sample; nested keys flatten with dots (`customer.email`) to the trigger's `facts()`, through `configured($config)`, so Insert variable lists them. Listen again replaces them. The learning code is shared with CN4's response (put it in `Core/Data` once, used by both).
- **Incoming webhooks tab** (from CN1) lists each URL: workflow, last call, status.

## Checkpoints
1. Webhook received — Risk: 3 — route, token and secret, 202 and queue, limits, repeat calls; learned fields and the panel's three states; Incoming webhooks table; tests: secret, 429, repeat id, inactive workflow, flattening.

## Out of scope
- Signed payloads per provider (Stripe, Shopify signatures): later, by app.
- Replying with data to the caller.

## Decisions
- 2, 3, 9 from [connectors-brainstorm.md](connectors-brainstorm.md).
- 23 (auto): payload cap 64 KB, repeat-id window one day.
- Group: the trigger sits in the YayMatik module (category Flow), not a new "HTTP" group as in the picker draft. A new module shows as an app card and needs its own parity plumbing; the first plan with a second HTTP step adds the group. confirmed (auto, review)
- Storage: one `hooks` table (DB 16), a row per workflow, made when the trigger's panel first opens. confirmed (auto)
- Listening lasts 15 min; a listening hook takes a call even while the workflow is off (learns, no run). confirmed (auto)
- Learning: a list by its first item, at most 50 fields, depth 5, only keys a merge tag can name; `__ref` keys dropped. confirmed (auto)
- Rate limit (60 a minute, signed calls only) and repeat ids use transients. confirmed (auto)
- Make a new secret asks first; admins see the full secret; the feature needs a licence. confirmed (auto)
- A run's subject is `hook:<id field>`, shown as "Incoming webhook call". confirmed (auto)

## Meta
- Target branch: feature/connectors-webhook-received
- Base branch: review/connectors-segments
- Unattended: yes
- Draft: confirmed, branch `explore/connectors-segments-ui` (`#/drafts?screen=webhook-in`, `#/drafts?screen=incoming`); read with `git show explore/connectors-segments-ui:apps/admin-page/src/routes/drafts/...`, never merge it
- After: accounts (merged into the base branch first)
