# Connectors roadmap

Problem: store owners need YayMatik to reach the services they already use (chat, email marketing, CRM, text messages, automation tools), and every connector needs the same base: saved connections, lists from the service, and a way in and out.

Mike owns. Connectors are Pro while built; one goes Free before release. Status: `draft | todo | doing | done`.

Remote lists (CN2) sit next to the named apps: a plain HTTP request has nothing to fill a dropdown from. Slack's channel list is its first use.

Apps connect by a token the user pastes (often from an app manifest we ship), not by a sign-in through our server. Insights and cuts: [connectors-brainstorm.md](connectors-brainstorm.md).

Lanes: **Same**: same shape as a built app, develop, normal dev. **Additive**: a new step base or core piece, a row for Dylan. **Next**: the `next` branch (`versions/next/next-board.md`). The test for adding an app, and the full list with reasons: [connectors-brainstorm.md](connectors-brainstorm.md) "Connector picks".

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
| CN9 | Brevo: add a contact to a list, update attributes ([#110](https://github.com/YayCommerce/YayAutomation/pull/110)) | Same | CN6 | doing |
| CN10 | Text messages by Twilio: cart, shipping, back in stock ([#110](https://github.com/YayCommerce/YayAutomation/pull/110)) | Same | CN1 | doing |
| CN25 | Step picker lists only apps with a connected account, plus "Connect an app" | Same | — | todo |
| CN17 | Tasks: the task step base and Trello (board and list picker, title, description, label, due date) | Additive | CN2 | todo |
| CN24 | Asana: create a task, on the CN17 base | Same | CN17 | todo |
| CN13 | Google Sheets by a service account (paste the key file, share the sheet): add a row, columns read from the header row | Additive | CN1 | todo |
| CN23 | YayMatik for AI assistants: explore MCP or WordPress Abilities to list and run workflows and read runs; a findings note | Next | — | todo |

Waiting, each with what would bring it in (reasons in the brainstorm): Klaviyo, HubSpot and Pipedrive, WhatsApp, MailerLite and other email tools, help desks, shipment tracking (AfterShip), Airtable and Notion, ClickUp and Monday, Microsoft Teams, ad audiences, events from a named app, Trustpilot invites, a sign-in relay server.

Templates waiting: customers to Brevo lists (CN9), text messages for cart, shipping, back in stock (CN10), staff task for a bad review or risky order (CN17, rules first), new order to Google Sheets (CN13).
