# Connectors roadmap

Problem: store owners need YayMatik to reach the services they already use (chat, email marketing, CRM, text messages, automation tools), and every connector needs the same base: saved connections, lists from the service, and a way in and out.

Mike owns. Connectors are Pro while built; one goes Free before release. Status: `draft | todo | doing | done`.

Remote lists (CN2) sit next to the named apps: a plain HTTP request has nothing to fill a dropdown from. Slack's channel list is its first use.

Apps connect by a token the user pastes (often from an app manifest we ship), not by a sign-in through our server. Insights and cuts: [connectors-brainstorm.md](connectors-brainstorm.md).

Lanes (from the brainstorm's connector list): **Same**: develop, normal dev. **Additive**: a row for Dylan. **Next**: the `next` branch, see `versions/next/next-board.md`. A row is a draft until Mike confirms it.

| Row | What | Lane | Depends on | Status |
|---|---|---|---|---|
| CN1 | Connections: keys, tokens, URLs, saved once and picked in a step | — | — | done |
| CN3 | Webhook in: start a workflow from any outside service | — | CN1 | done |
| CN4 | HTTP request: call any outside API | — | CN1 | done |
| CN2 | Remote lists: a step's dropdown filled from the service (lists, channels, tags) | — | CN1 | done |
| CN14 | Chat alerts by webhook URL: Slack, Discord, Google Chat | — | CN4 | done |
| CN5 | Slack: send a message; connect by webhook URL or by a bot token from our app manifest (channel picker, direct messages) | — | CN1, CN2, CN14 | done |
| CN6 | Mailchimp: add to a list, tag | — | CN1, CN2 | done |
| CN7 | Webhook out: send any event to Zapier or Make | — | CN1 | done |
| CN11 | Telegram: bot token | — | CN1 | done |
| CN12 | Discord: bot token, for more than alerts | — | CN1, CN14 | done |
| CN9 | Brevo: lists and tags | Same | CN6 | draft |
| CN15 | More email marketing: Klaviyo, Kit, MailerLite, one row each when picked | Same | CN6 | draft |
| CN10 | Text messages by Twilio: cart, shipping, back in stock | Same | CN1 | draft |
| CN16 | Microsoft Teams by a Workflows webhook URL | Same | CN14 | draft |
| CN17 | Tasks: the task step base and Trello (board and list picker, title, description, label, due date); Asana, ClickUp, Linear, Jira, Monday follow as Same | Additive | CN2 | draft |
| CN18 | Help desk: the ticket step base and a first app (Gorgias or Zendesk); the rest follow as Same | Additive | CN1 | draft |
| CN19 | Remote fields: a step's fields read from the service (properties, columns) | Additive | CN2 | draft |
| CN8 | HubSpot: find or create a contact, then a deal | Additive | CN19 | draft |
| CN20 | Rows: Airtable and Notion database | Additive | CN19 | draft |
| CN21 | WhatsApp Cloud API: approved templates with variables, the 24-hour window | Additive | CN10 | draft |
| CN22 | Events from an app: named triggers over incoming webhooks (Mailchimp unsubscribe, Klaviyo event) | Additive | CN3 | draft |
| CN13 | Sign-in relay server, then Google Sheets; decided once for every sign-in app (Gmail, Xero, QuickBooks, Salesforce) | Next | CN19 | draft |
| CN23 | YayMatik for AI assistants: MCP or WordPress Abilities to list and run workflows and read runs | Next | — | draft |

Templates waiting: team alerts to chat (CN14, CN5, then CN11, CN12), customers to email marketing lists (CN6, then CN9), any event to Zapier or Make (CN7), customers and deals to CRM (CN8), text messages for cart, shipping, back in stock (CN10), new order to Google Sheets (CN13), staff task for a bad review or risky order (CN17).
