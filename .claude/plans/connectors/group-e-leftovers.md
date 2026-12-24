# Plan: Group E leftovers

## Goal
Close the small decisions left from the connectors review (Group E).

## Approach
- 35: a key a service refuses stays saved: `Accounts::refused()` marks the account "Key needs updating" (status `refused`, one option per account), and the next run tries the key again. `Accounts::accepted()` clears the mark on any reply that proves the key works, a passing Test connection, a new key or a deleted account. Slack, Telegram, Discord and Mailchimp.
- 39: chat steps say under Retries that a retry may post the message twice (`Step::retry_note()`, catalog `retryNote`).
- 41: test fixtures regenerated from wp-env: no roles from the dev site's other plugins.

## Checkpoints
1. ✅ Refused keys kept, retry note, fixtures — Risk: 2

## Out of Scope
- 38: chat steps grouped by app in the step picker: needs a design go.

## Decisions
- 35: b: keep the key, mark it, try again next run: confirmed.
- 38: own small plan, after a design go: confirmed.
- 39: retries stay off by default; a note on Retries for chat steps: confirmed.
- 40: Mailchimp refusals stay skipped, not failed: confirmed.
- 41: a cleanup fix: confirmed.

## Meta
- Target branch: fix/group-e-leftovers
- Base branch: develop
