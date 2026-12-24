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

# Connector list (Dec 24)

Which apps to add next, and which lane each takes. Rows live in [connectors-roadmap.md](connectors-roadmap.md).

## What others show
- **Shopify Flow** ships its own connectors for Slack, Google Sheets, Asana and Trello (tasks), and app partners add their own steps (Klaviyo and others). Its examples are store events that become a task, a row or a message for staff.
- **n8n**, top apps paired with WooCommerce: Google Sheets, HTTP request, Gmail, OpenAI, Slack, Telegram, Airtable, Notion. Sheets is first by a wide margin.
- **Claude connectors**: Asana, Linear, Notion, Atlassian (Jira), HubSpot, Intercom. Tasks and CRM lead. The other direction matters too: Claude reaches a store through MCP, so YayMatik could be what an assistant calls.

## Insights
- Apps come in families. Each family shares one step shape, as the chat apps share `SendChatMessage`. Building the family base is the hard part; every app after it follows the same pattern.
- The new families need one core piece, **remote fields**: the step's fields are read from the service (HubSpot properties, Airtable columns, Notion database properties, Sheets headers). It works like remote lists, but for fields.
- Most apps take a pasted token. Only Google, Microsoft 365, Xero, QuickBooks, Salesforce, Zoho and the ad platforms need a sign-in through our server.
- Google Sheets has a route without the relay: a service account. The owner pastes the key file and shares the sheet with the account's email. It takes more clicks, but it works today.

## Lanes
- **Same as Slack, Discord or Mailchimp**: a pasted token and a step shape we already have. Normal dev into develop.
- **Different but additive**: a new family base or core piece, with nothing existing changed. Roadmap rows for Dylan.
- **Completely different**: we don't yet know how to add it (sign-in relay, YayMatik as an MCP server). Goes to the `next` branch: [versions/next/next-board.md](../versions/next/next-board.md).

## Candidates

| Family | Apps | Sign-in | Lane |
|---|---|---|---|
| Email marketing | Brevo, Klaviyo, Kit, MailerLite, ActiveCampaign, Omnisend | API key | Same (Mailchimp shape) |
| Text messages | Twilio SMS, then Vonage, Plivo | API key | Same (chat send shape) |
| Chat | Microsoft Teams by a Workflows webhook URL | URL | Same (chat alerts) |
| Tasks | Trello first, then Asana, ClickUp, Linear, Jira, Monday | Pasted token | Additive: the task base. Then Same |
| Help desk | Gorgias, Zendesk, Freshdesk, Help Scout: open a ticket | API key | Additive: the ticket base. Then Same |
| CRM | HubSpot (private app token), Pipedrive | Token | Additive: remote fields, find or create |
| Rows | Airtable, Notion database | Token | Additive: remote fields |
| WhatsApp | WhatsApp Cloud API | Token | Additive: approved templates, 24-hour window |
| Events from an app | Mailchimp unsubscribe, Klaviyo event → a trigger | URL we give | Additive: named-app triggers over incoming webhooks |
| Sign-in apps | Google Sheets, Gmail, Xero, QuickBooks, Salesforce, Zoho, Meta and Google ad audiences | OAuth relay | Completely different → `next` |
| AI assistants call YayMatik | MCP server or WordPress Abilities: list workflows, run one, read runs | Site key | Completely different → `next` |

## Worked example: a Trello card for staff
- **1-star review → card.** Trigger: Review posted, with a condition that the rating is 2 or lower. Step: Create Trello card. The board and list come from a picker (remote lists, as Slack channels do). The title and description take merge tags (product, rating, review text, a link to the review), plus a label and a due date ("in 2 days"). Everything here exists except the Trello step.
- **High-risk order → card.** WooCommerce has no risk score of its own, so first we decide where the signal comes from:
  - Rules, which work today: first order, billing and shipping countries differ, a high total, several failed payments.
  - A risk score from the payment gateway, read from order meta (Stripe Radar, for example) once that plugin's meta is known.
  - Later, the Mati judge step (MT11) for unclear orders.
- Trello connects with an API key plus a token the owner makes on Trello's site, with no sign-in through our server. It is the first task app because Shopify Flow pairs it with stores, and its board and list map well to a review queue.
