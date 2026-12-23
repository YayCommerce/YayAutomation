# Plan: Action "Send HTTP request" (CN4)

## Goal
A workflow can call any outside API, signed in with a saved API key, and later steps use what came back.

## Approach
- **Simple mode only:** Method, URL (Insert variable), Sign in with (an Other APIs account, CN1), Body: all trigger data as JSON (default), custom JSON, or none. More options: header rows and the existing Retries selector.
- **Send** with `wp_remote_request`, 15 s timeout; non-2xx fails the step so the runtime's retries apply.
- **Send test (decision 3):** one real request with sample data; shows status, time, body and the fields learned from the response (shared learning code from CN3) as outputs (`status`, `body.<field>`), through `outputs($config)`.
- **Run detail:** "POST host/path → 200 in 340 ms"; Request and Response fold open; header values of the signed-in key and any `Authorization` are masked; bodies cut at 10 KB.

## Checkpoints
1. HTTP request — Risk: 2 — step, Send test, learned outputs, run detail with masking and the cap; tests for masking and the body cap.

## Out of scope
- cURL import, pagination, form data, custom retry settings (cut in the brainstorm).

## Decisions
- 3 from [connectors-brainstorm.md](connectors-brainstorm.md).
- Output keys are one segment, `body_<field>` (not `body.<field>`): Validator, Scope and the TS checks read a step output path as exactly `steps.<id>.<key>`. — confirmed (auto, review)
- Picker group: YayMatik, category Flow, as Webhook received; no HTTP group yet. — confirmed (auto)
- Retries: 5xx, 429 and no answer retry; any other non-2xx fails at once (the draft's note). — confirmed (auto)
- GET sends no body (the Body select hides). — confirmed (auto)
- The URL's scheme and host are typed, never a variable; a variable further in is URL-encoded. Custom JSON variables are JSON-escaped. — confirmed (auto, review)
- "All trigger data": each data item the trigger supplies with its plain fields (`order.total`), then the trigger's facts nested by their dots. — confirmed (auto, review)
- Masked in run history: the account's header and any `Authorization`; other typed headers show as typed. — confirmed (auto)
- Retries stay where the editor draws them for every step (under the form), not inside More options. — confirmed (auto)

## Meta
- Target branch: feature/connectors-http-request
- Base branch: review/connectors-segments
- Unattended: yes
- Draft: confirmed, branch `explore/connectors-segments-ui` (`#/drafts?screen=http`, `#/drafts?screen=run-detail`); read with `git show explore/connectors-segments-ui:apps/admin-page/src/routes/drafts/...`, never merge it
- After: webhook-received (merged into the base branch first)
