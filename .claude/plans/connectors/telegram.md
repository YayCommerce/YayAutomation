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
- Chats the bot has seen are kept in an option per bot id (`yaymatik_telegram_chats_<bot id>`), not a table or the account's meta (saving the account replaces its meta); re-entering a token for the same bot keeps them. — confirmed (auto)
- A bot with a webhook set: `getUpdates` answers 409 and the Chat field shows "This bot has a webhook set…" under it; no separate `getWebhookInfo` call. — confirmed (auto)
- Refresh reads `getUpdates` without an offset or `allowed_updates`, so it never marks updates read or changes what another app polling the same bot receives; it sees at most the 100 oldest unread updates of the last 24 h. — confirmed (auto, review): safest for a shared bot; a busy bot may need a quiet moment before a new chat shows.
- Messages go as plain text (no parse mode), cut at Telegram's 4,096 characters. A 401 or 404 (malformed token) empties the token so the account shows "Re-enter the key". — confirmed (auto)

## Meta
- Target branch: feature/connectors-telegram
- Base branch: review/connectors-segments
- Unattended: yes
- Draft: confirmed, branch `explore/connectors-segments-ui` (`#/drafts?screen=telegram`); read with `git show explore/connectors-segments-ui:apps/admin-page/src/routes/drafts/...`, never merge it
- After: slack (merged into the base branch first)
