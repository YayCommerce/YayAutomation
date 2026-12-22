# Plan: Telegram by bot token (CN11)

## Goal
A store owner sends messages from their own Telegram bot to a chat or group, picking the chat from a list.

## Approach
- **Account:** a bot token from @BotFather; Check calls `getMe`, the label is the bot's @name.
- **Chat (decision 10, revised):** a CN2 dropdown of chats the bot has seen, kept as found; Refresh reads `getUpdates` for new ones. Help: "Not listed? Send any message to your bot, or add it to a group and say hi, then Refresh." If the bot has a webhook set, Refresh says so.
- Message with Insert variable; Send test.

## Checkpoints
1. Telegram — Risk: 2 — app type, chat list from updates, step, test; tests for the webhook-set message.

## Out of scope
- Receiving Telegram messages as a trigger.

## Decisions
- 10 (revised Dec 22) from [connectors-brainstorm.md](connectors-brainstorm.md).

## Meta
- Target branch: feature/connectors-telegram
- Base branch: review/connectors-segments
- Unattended: yes
- Draft: confirmed, branch `explore/connectors-segments-ui` (`#/drafts?screen=telegram`); read with `git show explore/connectors-segments-ui:apps/admin-page/src/routes/drafts/...`, never merge it
- After: slack (merged into the base branch first)
