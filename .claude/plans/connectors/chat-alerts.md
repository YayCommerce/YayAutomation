# Plan: Chat alerts by webhook URL (CN14)

## Goal
A store owner posts a team alert to Slack, Discord or Google Chat by pasting the channel's webhook URL into the step.

## Approach
- **Decision 15:** the URL lives in the step, encrypted by the CN1 secret box; after saving it shows `•••• last 4` with Change.
- **Steps:** Send Discord message, Send Google Chat message, and Send Slack message with "Post with: A webhook URL" (the account option arrives with CN5). One shared panel and sender; each app only shapes the body (Slack `text`, Discord `content`, Google Chat `text`).
- Message with Insert variable; Send test; failures retry as any step.
- The Slack panel shows the message preview beside the field.

## Checkpoints
1. Chat alerts — Risk: 2 — shared sender, three steps, masked URL, preview; tests for body shapes and masking.

## Out of scope
- Bot accounts: CN5 (Slack), CN12 (Discord). Google Chat stays URL-only.

## Decisions
- 15 from [connectors-brainstorm.md](connectors-brainstorm.md).
- Steps `send_slack_message`, `send_discord_message`, `send_google_chat_message` extend `SendChatMessage` (itself a Send HTTP request, so Send test, run detail and retries come with it); picker group YayMatik, category Flow, as HTTP request. No outputs. — confirmed (auto)
- Every `Field::secret()` text field, Zapier's Destination URL included, shows `•••• last 4` with Change once filled when the panel opens; Change gives an empty input, left blank the old value stays. — confirmed (auto, review)
- Slack keeps "Post with" as a select with its one option, A webhook URL (stored `post_with: url`), so CN5 only adds the account option. — confirmed (auto, review)
- Any http(s) URL is accepted, not only the app's host, as Zapier or Make's step does. — confirmed (auto)
- A variable's text can't mention or link: Slack escapes `& < >`, Discord breaks `@everyone`, `@here`, `<@` and `[ ]`, Google Chat breaks `<`. Typed text is sent as written. — confirmed (auto)
- Discord's message is cut at its 2,000-character limit; Slack and Google Chat are sent whole. — confirmed (auto)
- Slack's preview sits in the panel under Message (not beside the panel as in the draft) and shows each variable by name. — confirmed (auto)
- A secret text field keeps `%XX` (Google Chat tokens end in `%3D`): sanitized as one line, not by `sanitize_text_field()`. — confirmed (auto)

## Meta
- Target branch: feature/connectors-chat-alerts
- Base branch: review/connectors-segments
- Unattended: yes
- Draft: confirmed, branch `explore/connectors-segments-ui` (`#/drafts?screen=slack`, `#/drafts?screen=discord-gchat`); read with `git show explore/connectors-segments-ui:apps/admin-page/src/routes/drafts/...`, never merge it
- After: http-request (merged into the base branch first)
