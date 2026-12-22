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

## Meta
- Target branch: feature/connectors-discord-bot
- Base branch: review/connectors-segments
- Unattended: yes
- Draft: confirmed, branch `explore/connectors-segments-ui` (`#/drafts?screen=slack`, `#/drafts?screen=discord-gchat`); read with `git show explore/connectors-segments-ui:apps/admin-page/src/routes/drafts/...`, never merge it
- After: mailchimp (merged into the base branch first)
