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
- Steps are "Add or update Mailchimp contact" and "Add Mailchimp tags" (ids `add_mailchimp_contact`, `add_mailchimp_tags`), category customer: the picker groups by module, so the app name sits in the label. — confirmed (auto)
- Tags are stored as a list (`Field::inputs`, cleaned by the step: trimmed, 100 characters, no repeats in any case, at most 50) and drawn as chips by a step-owned widget (`StepForm`'s `own`), not a new field word. Typed only, no variables. — confirmed (auto)
- The account's name from Check is "<account name> (<data center>)", as the draft shows ("main (us21)"). — confirmed (auto)
- The contact is `PUT …/members/<md5 of lowercased email>` with `status_if_new` (subscribed, or pending to confirm), so an existing contact keeps their status; blank FNAME/LNAME aren't sent. Tags go by a second call to `…/tags` (active), so existing tags stay. — confirmed (auto)
- Customers in `UnsubscribeStore` skip both steps (tagging can start a Mailchimp journey). A blank email skips; an email that isn't one fails. — confirmed (auto)
- Mailchimp's "Member In Compliance State" and "Forgotten Email Not Subscribed" (unsubscribed, bounced or forgotten there) skip the step with a note instead of failing the run. — confirmed (auto, review): a consent outcome, not an error; failing would mark many runs failed for normal list hygiene.
- A 401 empties the account's key ("Re-enter the key"); 429 and 5xx retry. Add tags' 404 says the email isn't in the audience. — confirmed (auto)
- The draft's consent note reads for today: "Customers who unsubscribed from your store’s emails skip this step"; it changes with opt-in mode (tags-consent). — confirmed (auto)
- No locked Mailchimp app in Lite (as Slack, Telegram); the two steps are listed locked in `ProCatalog`. — confirmed (auto)

## Meta
- Target branch: feature/connectors-mailchimp
- Base branch: review/connectors-segments
- Unattended: yes
- Draft: confirmed, branch `explore/connectors-segments-ui` (`#/drafts?screen=mailchimp`); read with `git show explore/connectors-segments-ui:apps/admin-page/src/routes/drafts/...`, never merge it
- After: telegram (merged into the base branch first)
