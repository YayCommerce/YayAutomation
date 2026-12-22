# Connectors brainstorm (Dec 22)

Conclusions from the UX look at n8n, Make, Shopify Flow. Rows live in [connectors-roadmap.md](connectors-roadmap.md).

## Positioning
- Connectors carry store data in or out: order → Slack, outside event → points or coupon. One end is Woo or a Yay plugin.
- Not a pipe between two outside services. n8n wins there; we don't polish or sell for it.
- Test for a new row: does it carry store data in or out? If not, it goes last.

## Keep, simplified
- Connections (CN1): API key header, bearer token, basic auth. Values hidden after save. No OAuth.
- HTTP request (CN4): method, URL, connection, JSON body with merge tags or "send all trigger data", Test shows the response. Later steps read status and top-level fields.
- Webhook in (CN3): copy URL and secret, "Waiting for a test call…" learns the fields, "Listen again" replaces them. Rate limit per URL.
- Chat alerts by webhook URL (CN14): one saved URL per channel, message with merge tags. Built on the HTTP request.

## Cut
- cURL import, pagination, form data, retry settings (one fixed retry policy).
- Make's "Redetermine data structure", custom replies, payload validation.
- Picking response fields by clicking the test response: later.

## Slack
- One "Send Slack message" step. Its connection is a webhook URL (alerts) or a bot token (channel picker, direct messages, threads, @mentions).
- Bot token by app manifest: we ship the manifest, the user creates the app in their workspace, installs it, pastes the token. About 5 clicks.
- Why not one public YayMatik app with "Sign in with Slack": it needs a sign-in relay server holding the app secret, and one suspended app or one relay incident hits every site. Data storage is the same either way: the token lives only in the store's database.
- Sign-in relay: decided once for every connector that has no token paste, first Google (CN13).
- Check before planning: Slack opens "create app" with our manifest filled in.

## Decisions (Dec 22)
- 1 Saved keys and tokens: own table, encrypted with sodium keyed from the site's salts. After a site move a connection shows "Re-enter the key" and its workflows fail with that message. A `YAYMATIK_SECRET_KEY` override only if users hit site moves. — confirmed
- 2 Webhook received: one URL per workflow (`/wp-json/yaymatik/v1/hooks/<token>`), answers 202 at once, the run starts in the background, the payload is stored with the run. Learned fields are the trigger's facts. — confirmed
- 3 HTTP response: "Send test" learns status and top-level fields, the same code as the webhook's learned fields. — confirmed
- 7 Slack channel list cached 1 hour with Refresh; the step saves id and name, a deleted channel shows by name with a warning. — confirmed (auto)
- 9 Webhook: 60 calls a minute per URL (429 after), a repeat call with the same id field is ignored. — confirmed (auto)
- 10 Telegram chat is a dropdown of chats the bot has seen (like Slack channels); Refresh reads the bot's recent messages for new ones. Works only while the bot has no other webhook, and Refresh says so. — confirmed (auto), revised Dec 22 after the draft review
- Screen draft: branch `explore/connectors-segments-ui`, `#/drafts` (never merged).
- 12 Words: App (a service or plugin YayMatik has steps for), Account (how we sign in to an app), API key (sign-in for "Other APIs", used by HTTP request), Destination URL (an address a step posts to), Incoming webhook (our URL others call). Never "webhook" alone. — confirmed (auto)
- 13 A header item "Integrations" with tabs Apps and Incoming webhooks; Settings keeps only how the site behaves. — confirmed
- 14 Apps lists WordPress plugins next to outside services, one model with the step picker's groups. — confirmed (auto)
- 15 Chat webhook URLs (Slack, Discord, Google Chat) live in the step, stored encrypted; Slack's step offers "Post with": an account or a webhook URL. — confirmed (auto)
- 18 Slack "Reply in a thread" stays in v1.1, off by default (a small table remembers each order's first message). — confirmed (auto)
- 19 The All Access line on Integrations ships only if the YayCommerce licenses page takes an All Access key. — confirmed (auto)
- 20 Yay plugin logos come from the YayCommerce admin shell's recommended plugins data; others use their module logo. — confirmed (auto)
- Build plans: [accounts](accounts.md), [webhook-received](webhook-received.md), [http-request](http-request.md), [zapier-make](zapier-make.md), [chat-alerts](chat-alerts.md), [remote-lists](remote-lists.md), [slack](slack.md), [telegram](telegram.md), [mailchimp](mailchimp.md), [discord-bot](discord-bot.md).
