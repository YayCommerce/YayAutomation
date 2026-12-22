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
