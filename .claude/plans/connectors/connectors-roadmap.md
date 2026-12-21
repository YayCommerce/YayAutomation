# Connectors roadmap

Problem: store owners need YayMatik to reach the services they already use (chat, email marketing, CRM, text messages, automation tools), and every connector needs the same base: saved connections, lists from the service, and a way in and out.

Mike owns. Connectors are Pro while built; one goes Free before release. Status: `todo | doing | done`.

| Row | What | Depends on | Status |
|---|---|---|---|
| CN1 | Connections: keys, tokens, URLs, saved once and picked in a step | — | todo |
| CN2 | Remote lists: a step's dropdown filled from the service (lists, channels, tags) | CN1 | todo |
| CN3 | Webhook in: start a workflow from any outside service | CN1 | todo |
| CN4 | HTTP request: call any outside API | CN1 | todo |
| CN5 | Slack: send a message | CN1, CN2 | todo |
| CN6 | Mailchimp: add to a list, tag | CN1, CN2 | todo |
| CN7 | Webhook out: send any event to Zapier or Make | CN1 | todo |
| CN8 | HubSpot: contacts and deals | CN1, CN2 | todo |
| CN9 | Brevo: lists | CN1, CN2 | todo |
| CN10 | SMS and WhatsApp | CN1 | todo |
| CN11 | Telegram | CN1 | todo |
| CN12 | Discord | CN1 | todo |
| CN13 | Google sign-in (OAuth), then Google Sheets actions | CN1 | todo |

Templates waiting: team alerts to chat (CN5, then CN11, CN12), customers to email marketing lists (CN6, then CN9), any event to Zapier or Make (CN7), customers and deals to CRM (CN8), text messages for cart, shipping, back in stock (CN10), new order to Google Sheets (CN13).
