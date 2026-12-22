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

## Meta
- Target branch: feature/connectors-http-request
- Base branch: review/connectors-segments
- Unattended: yes
- Draft: confirmed, branch `explore/connectors-segments-ui` (`#/drafts?screen=http`, `#/drafts?screen=run-detail`); read with `git show explore/connectors-segments-ui:apps/admin-page/src/routes/drafts/...`, never merge it
- After: webhook-received (merged into the base branch first)
