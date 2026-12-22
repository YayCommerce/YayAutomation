# Plan: Action "Send to Zapier or Make" (CN7)

## Goal
A store owner sends any event to Zapier or Make by pasting one URL.

## Approach
- A preset of CN4: POST, all trigger data as JSON, only a Destination URL field (stored with the step, encrypted by the CN1 secret box). Help names "Webhooks by Zapier · Catch Hook" and Make's "Custom webhook".
- Send test shows "Sent"; run detail as CN4.

## Checkpoints
1. Zapier or Make — Risk: 1 — the preset step and its test.

## Out of scope
- Reading Zapier or Make data back.

## Decisions
- 12, 15 from [connectors-brainstorm.md](connectors-brainstorm.md).

## Meta
- Target branch: feature/connectors-zapier-make
- Base branch: review/connectors-segments
- Unattended: yes
- Draft: confirmed, branch `explore/connectors-segments-ui` (`#/drafts?screen=zapier`); read with `git show explore/connectors-segments-ui:apps/admin-page/src/routes/drafts/...`, never merge it
- After: http-request (merged into the base branch first)
