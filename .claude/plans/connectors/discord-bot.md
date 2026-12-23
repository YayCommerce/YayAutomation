# Plan: Discord by bot token (CN12)

## Goal
A store owner who wants more than alerts posts from their Discord bot to any channel picked from a list.

## Approach
- The Slack pattern: an account with a bot token (Check `users/@me`), the Discord step gains "Post with: an account or a webhook URL", Channel from a CN2 list (guild channels the bot sees).
- No own screen draft: it is the Slack panel (screen 8) with Discord's fields.

## Checkpoints
1. Discord bot — Risk: 2 — app type, Post with, channel list; tests for the list.

## Out of scope
- Messages to a person, threads.

## Decisions
- 15 from [connectors-brainstorm.md](connectors-brainstorm.md).
- Post with defaults to "A Discord account", as Slack's; a step saved before stores no `post_with` and opens as account (dev data, not migrated). confirmed (auto)
- Channel list: text and announcement channels of the bot's servers (up to 200), `#name` with the server as hint, by server name, then category and position; a server Discord refuses is left out. No per-channel permission math: the help says private channels need the bot added, and a channel it can't post in fails with a plain message (Missing Access, Missing Permissions). confirmed (auto, review): permission math from roles and overwrites is a lot of code to get right without a real bot; it can be added later.
- A 401 on a post empties the saved token (the "Re-enter the key" state), as Slack, Telegram and Mailchimp; a 401 with code 40001 (a bot never online) keeps it and says so. confirmed (auto, review): Discord's docs ask a bot to connect to the Gateway once before posting; YayMatik has no Gateway client, unchecked with a real new bot.
- Variables stay escaped on the bot path as on the webhook path (no `@everyone`, no masked links); no `allowed_mentions`, so typed mentions still ping. confirmed (auto)
- Calls send a `DiscordBot (url, version)` user agent, as Discord asks of bots. confirmed (auto)
- The Slack form became one `postWithForm(id)` shared by Slack and Discord; `POST_ACCOUNT` / `POST_URL` moved to `SendChatMessage`. confirmed (auto)

## Meta
- Target branch: feature/connectors-discord-bot
- Base branch: review/connectors-segments
- Unattended: yes
- Draft: confirmed, branch `explore/connectors-segments-ui` (`#/drafts?screen=slack`, `#/drafts?screen=discord-gchat`); read with `git show explore/connectors-segments-ui:apps/admin-page/src/routes/drafts/...`, never merge it
- After: mailchimp (merged into the base branch first)
