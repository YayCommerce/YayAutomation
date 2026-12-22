# Plan: Mailchimp (CN6)

## Goal
A store owner adds or updates customers in a Mailchimp audience and tags them, without pasting ids.

## Approach
- **Account:** an API key; the data center comes from the key's suffix. Check calls `/ping`; label is the account name.
- **Add or update contact:** Account, Audience (CN2 list), Email (default the customer's), First name and Last name (default from the customer), Tags (added, existing stay), Ask new contacts to confirm (off, double opt-in). Uses `PUT /lists/{id}/members/{hash}`.
- **Add tags:** the same panel with Account, Audience, Email, Tags.
- **Consent:** customers in `UnsubscribeStore` are skipped with a run note; opt-in mode joins with tags-consent (11b).

## Checkpoints
1. Mailchimp — Risk: 2 — app type, both steps, audience list, consent skip; tests for the subscriber hash and the skip.

## Out of scope
- Custom merge fields beyond FNAME and LNAME, until users ask.
- Syncing segments to Mailchimp.

## Decisions
- 11 from [segments-brainstorm.md](../segments/segments-brainstorm.md).

## Meta
- Target branch: feature/connectors-mailchimp
- Base branch: review/connectors-segments
- Unattended: yes
- Draft: confirmed, branch `explore/connectors-segments-ui` (`#/drafts?screen=mailchimp`); read with `git show explore/connectors-segments-ui:apps/admin-page/src/routes/drafts/...`, never merge it
- After: telegram (merged into the base branch first)
