# Plan: Lists from a service (CN2)

## Goal
A step's dropdown fills from the outside service (Slack channels, Telegram chats, Mailchimp audiences), so nobody pastes an id.

## Approach
- **A field option `remote: <list key>`:** the app type (CN1 registry) names a callback that fetches `[{value, label, hint}]` with the step's account.
- **REST** `remote-lists/<app>/<list>?account=<id>`, cached 1 hour per account (decision 7), Refresh bypasses the cache.
- **The step saves value and label (decision 7):** an item gone from the list still shows by its label with a warning.
- **UI:** the existing select with Refresh on the label row and a help line for "not listed", as the Slack and Telegram drafts.

## Checkpoints
1. Remote lists — Risk: 2 — field option, route, cache, Refresh, saved label and missing-item warning; tests for cache and missing item.

## Out of scope
- Search inside a remote list (lists are short for every v1.1 app).

## Decisions
- 7 from [connectors-brainstorm.md](connectors-brainstorm.md).
- `remote` is an option on `Field::select()` (`->remote( 'channels' )`); the app is the step's `account` field's app. Stored as `{ value, label }`, blank is null; a saved item is valid whether or not the service still lists it. — confirmed (auto)
- The app type's `remote_list( $list, $secret, $meta )` returns items or a `WP_Error` whose message the field shows (e.g. Telegram's "the bot has a webhook set"). Errors aren't cached. — confirmed (auto)
- The cache (transient, 1 hour) also ends when the account is saved again, since a new key may reach another workspace. — confirmed (auto)

## Meta
- Target branch: feature/connectors-remote-lists
- Base branch: review/connectors-segments
- Unattended: yes
- Draft: confirmed, branch `explore/connectors-segments-ui` (`#/drafts?screen=slack`, `#/drafts?screen=telegram`, `#/drafts?screen=mailchimp`); read with `git show explore/connectors-segments-ui:apps/admin-page/src/routes/drafts/...`, never merge it
- After: chat-alerts (merged into the base branch first)
