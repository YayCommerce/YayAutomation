# Plan: Accounts and the Integrations page (CN1)

## Goal
A store owner saves a key or token for an outside app once, sees every app YayMatik connects to on one page, and picks the saved account in a step; the secret never appears in the editor, exports or run history.

## Approach
- **Words (decision 12):** App, Account, API key, Destination URL, Incoming webhook. Never "webhook" alone, in UI or code names.
- **Storage (decision 1):** an own table `yaymatik_accounts` (id, app, label, secret, meta JSON, created, updated) through `Core/Storage/Schema.php`. `secret` is encrypted with sodium (`sodium_crypto_secretbox`), key derived from the site's auth salts. A value that won't decrypt (site moved, salts changed) marks the account "Re-enter the key"; steps using it fail with that message. No override constant until a user hits it.
- **A secret box in `includes/Utils/`** (encrypt, decrypt, last 4 for display) is the only place that touches keys; the chat steps' webhook URLs (CN14) use it too.
- **App types are core only (decision 8):** a small registry of app types (id, label, icon, what the account holds: API key, bot token, webhook URL), each with a `check()` call used by Add account. CN1 registers only "Other APIs" (named API key: header name, value). Later rows add Slack, Telegram, Mailchimp.
- **A step field type `account`** (app id): a select of that app's accounts plus "+ Add account", which opens the app in Integrations. Stores the account id only. Run detail and exports show the label, never the secret.
- **REST** under `includes/Engine/API`: list, create, update, delete, check; responses never carry a secret, only its last 4. Admin-only, nonce as the other routes.
- **Integrations page (decision 13, 14):** header item "Integrations" between Segments and Settings, tabs Apps and Incoming webhooks. Apps: kind filters beside a card grid with search (Template Library's card and filter styles), cards sorted needs-attention, in use, rest, off. WordPress plugins come from `ModuleRegistry` (logo, active); Yay plugins not installed use the wordpress.org icons in the YayCommerce admin shell's recommended plugins data (decision 20). A Pro plugin without a license, and the line above the grid, link to `admin.php?page=yaycommerce-licenses` (decision 19). App detail: accounts list, Add account, Check, Delete; Steps and Templates sections stay out until the library fills. Incoming webhooks tab: a read-only table, filled by CN3.
- **Lite and Pro:** the page and plugin cards are Lite; outside services and Other APIs are Pro (a Pro badge in Lite). Lite calls no outside service.

## Checkpoints
1. Accounts core — Risk: 3 — table, secret box, app type registry with Other APIs, REST, `account` field type; unit tests: round trip, wrong salts give "Re-enter the key", REST never returns a secret, delete of an account in use is refused with the workflows named.
2. Integrations page — Risk: 2 — header item, Apps tab with filters, search, cards, logos, license links; app detail with accounts; empty Incoming webhooks tab; Pro badges in Lite.

## Out of scope
- Sign-in through our server (OAuth): CN13.
- Lists from a service in a dropdown: CN2.
- Steps and Templates sections on app detail: when the Template Library is fuller.

## Decisions
- 1, 12, 13, 14 from [connectors-brainstorm.md](connectors-brainstorm.md).
- 19 (auto): the All Access line ships only once the Builder confirms the YayCommerce licenses page takes an All Access key; otherwise drop the line, keep per-plugin Enter license.
- 20 (auto): Yay plugin logos come from the admin shell's recommended plugins data; plugins not listed there use their module logo.
- 22 (auto): an account in use can't be deleted; the dialog names the workflows.
- 19 resolved: the YayCommerce licenses page takes no All Access key (the admin shell refuses a bundle's parent license), so the line is dropped. — confirmed (auto)
- 24: per-plugin "Needs a license" isn't built: the license registry lives in whichever admin-shell copy wins the version election, so YayMatik's copy can't read other plugins' license state reliably. No license links on the page yet. — confirmed (auto, review)
- 25: plugin cards are the plugins YayMatik knows (registered, or seen before and off now, linking to Plugins to activate); no "Not installed / Install" cards, as no list says which uninstalled Yay plugins ship steps. — confirmed (auto, review)
- 26: Lite shows Other APIs locked with a Pro badge, as planned, though the step picker's Pro teaser is hidden for the WordPress.org review. — confirmed (auto, review)
- 27: an account field's key is always `account` (one per step), so a step whose plugin or license is off still counts as using its account. Delete also counts versions that unfinished runs are pinned to. — confirmed (auto)
- 28: Save runs the app's check and refuses when it fails; Other APIs checks only the header name (no address to call before a step sends). — confirmed (auto)
- 29: App detail columns: Name, key (•••• last 4), Used by, Added. "Last used" waits until a step reads keys (CN4). — confirmed (auto)
- 30: Integrations sits before Settings in the header; Segments isn't built yet. — confirmed (auto)
- 43: "Other APIs" is renamed **Custom API** everywhere (card, filter "Custom APIs", dialog, picker, Lite catalog). — confirmed
- 44: user-facing word **connection** replaces "account" everywhere (step field label "Connection", "Add connection", empty states, Used by, delete messages, "Choose a connection first"). Internal code names (`account`, `AccountStore`, REST paths) stay unchanged. — confirmed
- 45: the user-facing text pass covers all new screens. — confirmed

## Meta
- Target branch: feature/connectors-accounts
- Base branch: review/connectors-segments
- Unattended: yes
- Draft: confirmed, branch `explore/connectors-segments-ui` (`#/drafts?screen=integrations`, `#/drafts?screen=app-detail`, `#/drafts?screen=incoming`, `#/drafts?screen=picker`); read with `git show explore/connectors-segments-ui:apps/admin-page/src/routes/drafts/...`, never merge it
