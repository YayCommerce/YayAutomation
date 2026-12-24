# Plan: Brevo and Twilio SMS (CN9, CN10)

## Goal
A store owner adds customers to a Brevo list, and texts customers through their own Twilio number, the same way Mailchimp and Telegram work today.

## Approach
- **Brevo account:** an API key (`api-key` header). Check calls `GET /v3/account`; the company name becomes the label.
- **Add or update Brevo contact:** Connection, List (remote `lists`, paged 50 at a time up to 1,000), Email (default the customer's), First name and Last name (attributes FIRSTNAME, LASTNAME). `POST /v3/contacts` with `updateEnabled`, so an existing contact is updated and keeps their status. It works like `MailchimpAction`: customers who unsubscribed from the store skip the step, a 401 marks the key refused, 429 and 5xx retry.
- **Twilio account:** Account SID as a plain field, Auth Token as the secret. Check calls `GET /2010-04-01/Accounts/<sid>.json`; the friendly name becomes the label.
- **Send SMS (Twilio):** Connection, From (remote `numbers`: the account's phone numbers), To (default `{{ customer.phone }}`), Message. A number without `+` becomes E.164 from the billing country's calling code. The body is form-encoded `To`, `From`, `Body`. Built on `SendChatMessage`, so it gets retries and run detail, with its own retry note ("a retry may send the text twice").
- **Twilio refusals:**
  - 401 or code 20003: the key is refused.
  - 21610 (the person replied STOP): skip, with a note.
  - 21211 (an invalid number) and 21408 (the country isn't enabled for texts): fail, in plain words.
- **Send test** texts a number the owner types, never the sample customer.
- **Registration:** `Boot` app types, `YayMatikProModule` actions, the locked Lite entries in `ProCatalog`, `pro/steps.ts`. Fixtures regenerate from wp-env.

## Checkpoints
1. Brevo and Twilio SMS — Risk: 2 — both apps and steps; PHPUnit for the requests, phone formatting, refusals and skips; vitest for the forms; wp-env checks with fake replies from a `pre_http_request` mu-plugin.

## Out of scope
- Brevo double opt-in (needs a Brevo template id and a redirect page), other Brevo attributes, Brevo SMS.
- WhatsApp, other SMS apps, a checkout consent box for texts.

## Decisions
- Brevo has no contact tags, so its single step adds to a list and sets names. — confirmed (auto)
- Twilio texts honour Twilio's own STOP list (21610 is a skip); the store's email unsubscribe doesn't apply to texts. — confirmed (auto)
- Marketing texts need the customer's consent by law (US TCPA, EU). The step's help says so; a checkout consent box is a later row. — open, see 79

## Meta
- Target branch: feature/connectors-brevo-twilio
- Base branch: develop
