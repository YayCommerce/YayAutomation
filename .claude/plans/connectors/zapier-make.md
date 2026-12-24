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
- Step `send_to_zapier_make` extends Send HTTP request with the rest fixed; picker group YayMatik, category Flow, as HTTP request. No outputs. — confirmed (auto)
- Destination URL is a `Field::text()->secret()`: sealed in the version row only (`sealed:` + SecretBox), plain in the editor for admins; after a site move it reads empty and the step asks for it again. — confirmed (auto, review)
- Run history shows the host and masks the rest of the address (`hooks.zapier.com/•••• a1b2`). — confirmed (auto)
- Retries: the editor's usual selector, default No retries (the draft's note said 3). — confirmed (auto)
- Send test says "Zapier answered 200…" or "Make answered 200…" by the URL's host, else "The server answered 200." — confirmed (auto)
- "Where to find it" links go to Zapier's and Make's webhook help pages. — confirmed (auto, review)

## Meta
- Target branch: feature/connectors-zapier-make
- Base branch: review/connectors-segments
- Unattended: yes
- Draft: confirmed, branch `explore/connectors-segments-ui` (`#/drafts?screen=zapier`); read with `git show explore/connectors-segments-ui:apps/admin-page/src/routes/drafts/...`, never merge it
- After: http-request (merged into the base branch first)
