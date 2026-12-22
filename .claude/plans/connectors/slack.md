# Plan: Slack by bot token (CN5)

## Goal
A store owner connects their Slack workspace without any sign-in server, then posts to any channel or person, optionally in a thread per order.

## Approach
- **Connect (decision D4):** Add account shows our Slack app manifest (copy, or "Create app" link to api.slack.com with it), then a field for the bot token (`xoxb-`). Check calls `auth.test`; the account label is the workspace name.
- **Post with:** an account or a webhook URL (CN14). With an account: Send to channel or person, Channel or Person from CN2 lists (`conversations.list`, `users.list`), Message, Reply in a thread.
- **Threads (decision 18):** off by default; on, the first message for an order is remembered (order id, channel, `ts`) in a small table and later messages reply under it.
- **Private channels:** help line "Invite the app there with /invite @YayMatik, then Refresh".
- Slack errors (`not_in_channel`, `invalid_auth`) become plain messages in run detail; `invalid_auth` marks the account "Re-enter the key".

## Checkpoints
1. Slack — Risk: 2 — app type and manifest, account check, Post with, channel and person lists, threads table, error messages; tests for thread reuse and error mapping.

## Out of scope
- Sign-in by OAuth: CN13.
- Reading Slack messages or slash commands.

## Decisions
- D4 from the v1.1 board; 7, 15 from [connectors-brainstorm.md](connectors-brainstorm.md).
- 18 (auto): Reply in a thread stays in v1.1, off by default.
- Post with: one select lists the Slack accounts, "A webhook URL" and "+ Add account" (as the draft); it stores `post_with` (`account` default, or `url`) and `account`. confirmed (auto)
- A field's `show_if` naming a hidden field hides it too (Channel under Send to under Post with), in PHP and TS. confirmed (auto)
- Account name: left blank, Save and Check take the workspace name from `auth.test`. confirmed (auto)
- `invalid_auth` (and `not_authed`, `token_revoked`, `token_expired`, `account_inactive`) on a post empties the saved token, which is the existing "Re-enter the key" state. confirmed (auto, review): reuses every place that state already shows; the token is dead anyway, and re-entering it restores the account.
- Threads table `slack_threads` keyed by account, target (channel or person id) and order; replies go to the channel Slack answered with (a DM's `D…`). Rows aren't cleaned up. confirmed (auto)

## Meta
- Target branch: feature/connectors-slack
- Base branch: review/connectors-segments
- Unattended: yes
- Draft: confirmed, branch `explore/connectors-segments-ui` (`#/drafts?screen=slack`, `#/drafts?screen=integrations`); read with `git show explore/connectors-segments-ui:apps/admin-page/src/routes/drafts/...`, never merge it
- After: remote-lists (merged into the base branch first)
