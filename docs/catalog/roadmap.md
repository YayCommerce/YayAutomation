# Catalog roadmap

Two tracks. Core and connectors ship in YayMatik releases. Each plugin's extension and templates ship when that plugin is ready. Big features ship when ready and never hold a release. [Catalog page](https://claude.ai/artifact/9L2bWSYTCj8u8ypfDEvNzN) · [Big features](https://claude.ai/artifact/9L2bWSYTCj8u8ypfDEvNzN#big-features).

## Extension pipeline

| Extension | Steps agreed | PR open | Merged | Released |
|---|---|---|---|---|
| YayMail | ● | ● Dec 2 | ● Dec 3 | ○ |
| YayMagic | ● | ● Dec 2 | ● Dec 2 | ○ |
| YayWholesale | ● | ● Dec 7 | ● Dec 7 | ○ |
| YayLoyalty | ● | ● Dec 3, stuck | ○ | ○ |
| YaySMTP | ● | ● Dec 3, stuck | ○ | ○ |
| YayPricing | ● | ● Dec 7, stuck | ○ | ○ |

Next, in order: 1. YayBoost (add extension; open for the catalog owner: who browse abandonment reaches, as a guest's views stay in a browser cookie), 2. YayReviews (add extension), 3. YayRAQ (add extension), 4. YayReturns (add feature: returns and exchanges in YayReturns 1.1.0 first, order shipping and delivery in YayReturns' version after 1.1.0; delegated per feature). Later, each still needs planning: Notibar, YayBulkOrder, YayPersonalize, YayExtra, YayCheckout. New plugins, still in early brainstorm: YayWishlist. YayGiftCards: skipped.

## YayMatik v1.1 (in progress)

- **Jack:** Core: retries and replay, call workflow, manual runs, tags and consent, template registry, Pro combo templates; 16 templates already built or planned in v1.1
- **Mike:** Step descriptions: example, effect (reads, changes, sends), template goal
- **Connectors:** Connections (keys, tokens, URLs), remote lists, webhook in, HTTP request; connectors batch 1: Slack, Mailchimp, webhook out (Pro; one goes Free before release)

New templates that need only v1.1:

- Failed or pending payment → finish order
- Signed up, never bought → first-order nudge
- Product how-to per product or category
- Download not used → reminder
- Second-order nudge at 30–45 days
- Lapsed VIP → personal note to owner
- New arrival in a category they bought
- Regular reorder reminder
- Order stuck in processing X days
- Team alerts to chat (Slack; Telegram, Discord later)
- Customers to email marketing lists (Mailchimp; Brevo later)
- Any event to Zapier or Make (webhook out)

## YayMatik v1.2 (next)

- **Jack:** "Install X to use this", template library by goal, double opt-in, replenishment
- **Connectors:** Connectors batch 2: HubSpot, Brevo, SMS and WhatsApp, Telegram, Discord, subscriptions

Templates that need v1.2:

- Double opt-in and consent
- Replenishment timed per product
- Subscriptions: renewal, failed payment, card expiry
- Customers and deals to CRM (HubSpot)
- Text messages for cart, shipping, back in stock (SMS, WhatsApp)

## Big features

YayMatik does not rebuild a plugin's feature. Where a feature lives, YayMatik adds its triggers, data and actions; workflows then add flexible rules and conditions on top. Only features no plugin owns are built in YayMatik core. Each ships when ready and never holds a release.

### Built in Yay plugins

YayMatik adds the steps in that plugin's extension; its templates ship with the extension.

| Feature | Lives in | State | YayMatik adds | Workflows add | Templates |
|---|---|---|---|---|---|
| **Product views** — YayBoost already records the products each visitor views, for its recommendations. | YayBoost | Built | Trigger: viewed a product. Data: products viewed. | Who to remind and when: viewed twice, nothing in the cart after a day, sale on a viewed item. | Browse abandonment, "Sale ends tonight" to viewers |
| **Points for actions** — YayLoyalty already earns points for signup, reviews, birthdays and referrals. | YayLoyalty | Built | Trigger: earned for an action. Action: award points (built). | Points for actions YayLoyalty does not cover, such as a photo review or a share, through Award points. | Points for actions (review, photo, share) |
| **Exit offer on site** — YayBoost already has an exit-intent popup with a coupon. | YayBoost | Built | Trigger: exit offer shown or coupon claimed. Data: the coupon. | Email the offer if the coupon is not used; only for carts over an amount. | Leaving with a full cart → on-site offer |

### In Yay plugins: being built or suggested

YayReturns plans its two: exchanges in YayReturns 1.1.0, shipping one version later. Payment terms is confirmed; when and in which plugin are open.

| Feature | Lives in | State | YayMatik adds | Workflows add | Templates waiting |
|---|---|---|---|---|---|
| **Shipping, tracking, delivered** — Planned in YayReturns' version after 1.1.0. | YayReturns | Being built | Triggers: shipped, delivered, delayed. Data: carrier and tracking. | Notice and timing per carrier or region; review request a few days after delivery. | Shipped, delivered, delayed notices, Review request on delivery |
| **Exchanges** — Planned in YayReturns 1.1.0. | YayReturns | Being built | Trigger: exchange requested. Data: exchange items. | Offer an exchange before a refund for chosen reasons or products. | Exchange instead of refund |
| **Payment terms** — Pay later with invoices, for wholesale buyers. Confirmed; when and in which plugin are open. | Plugin to decide | Not built | Triggers: invoice due, overdue. Data: terms and balance. | Reminder cadence per account; hold orders when overdue. | Invoice due or overdue reminders |

### YayMatik core

No plugin owns these, so YayMatik builds them. Jack owns core, these included.

| Feature | Lives in | State | YayMatik adds | Workflows add | Templates waiting |
|---|---|---|---|---|---|
| **Segments and broadcasts** — Built on core tags and the v1.1 data queries | YayMatik core | Not built | Data: segment membership. Action: send a broadcast. |  | VIP early access to a sale, Segment broadcasts (VIP, at risk, new) |
| **Predicted lifetime value, churn, next order** — Read from order history; segments use them | YayMatik core | Not built | Data: predicted lifetime value, churn risk, next order date. |  | Predicted lifetime value, churn, next order |
| **Email open and click tracking** — YayMatik sends these emails, so it tracks them | YayMatik core | Not built | Triggers: opened, clicked. Data: last open and click. |  | Sunset: no opens in 90 days, Clicked but did not buy |
| **Preference center** — Extends core consent per channel (v1.1) | YayMatik core | Not built | Data: topics and frequency per channel. Condition: customer allows this topic. |  | Preference center |
| **Admin decision steps** — A new kind of workflow step | YayMatik core | Not built | Step: wait for an admin to approve or reject. |  | Approval for large orders |
| **Risk signals** — Core order triggers and conditions; the signals are the hard part | YayMatik core | Not built | Data: risk signals. Condition: order risk above a level. |  | Suspicious order → hold and alert |
| **Google sign-in (OAuth)** — Connector work in YayMatik Pro; builds on the connection setup | YayMatik core | Not built | Connections that sign in with Google, then Google Sheets actions. |  | New order to Google Sheets |

### Suggested: new Yay plugins (names and scope not yet agreed)

| Feature | Lives in | State | YayMatik adds | Workflows add | Templates waiting |
|---|---|---|---|---|---|
| **YayWishlist: wishlist, back in stock, price alerts** — Wishlist and "Notify me" buttons, guest lists, sharing, built-in back-in-stock and price-drop emails, most-wished and waitlist demand reports. Back in stock may start smaller: a "Notify me" button and waitlist in YayBoost (open). Events: added to wishlist, joined waitlist, back in stock, price dropped, on sale, low stock. | YayWishlist | Suggested | Triggers from the events listed; the plugin owns the feature. |  | Back in stock → notify the people waiting, Price drop on a wished or viewed item, Wishlist item on sale or low in stock |

## Extensions and templates

The catalog owner (planned: Dylan, decided at the Dec 18 meeting) owns every extension and template: builds the small ones, delegates and reviews the big ones, tests how extensions work together.

| Plugin | State | Extension PR | Templates |
|---|---|---|---|
| YayMail | In v1.1 | Merged: [YayMail #778](https://github.com/YayCommerce/YayMail/pull/778) | None; steps only |
| YayMagic | In v1.1 | Merged, in the YayMail repo: [YayMail #777](https://github.com/YayCommerce/YayMail/pull/777) | Account created → welcome, Inactive → escalating offer |
| YaySMTP | In v1.1 | Stuck: waiting for review since Dec 3: [YaySMTP #93 Pro](https://github.com/YayCommerce/YaySMTP/pull/93), [#94 Lite](https://github.com/YayCommerce/YaySMTP/pull/94) | Email delivery failure |
| YayWholesale | In v1.1; extension exists | Merged Dec 7: [YayWholesale #74](https://github.com/YayCommerce/YayWholesale/pull/74) | Wholesale request, approval, role |
| YayLoyalty | In v1.1 | Stuck: waiting for review since Dec 3: [YayLoyalty #263](https://github.com/YayCommerce/YayLoyalty/pull/263) | Points earned, tier reached, expiring, Birthday or anniversary coupon, Referral sent, signed up, rewarded, "Your N points are waiting", Points for actions (review, photo, share) |
| YayPricing | In v1.1 | Stuck: waiting for review since Dec 7: [YayPricing #325](https://github.com/YayCommerce/YayPricing/pull/325) | Large discount alert |
| YayReviews | Can start after v1.1 |  | Review reward coupon, Surveys and NPS after delivery |
| YayReturns | Mostly waits for its shipping and exchange features |  | Return requested, received, refunded, Return reason → targeted follow-up |
| YayRAQ | Can start after v1.1 |  | Quote requested, offered, expiring, accepted, Account manager alert on a big quote |
| YayBulkOrder | Can start after v1.1 |  | Bulk or CSV order failed → alert |
| YayBoost | Can start after v1.1 |  | Lead captured → welcome with coupon, Browse abandonment, Leaving with a full cart → on-site offer, "Sale ends tonight" to viewers |
| Notibar | Can start after v1.1 |  | Bar or message to one customer or segment, Expiring-coupon countdown on the site |
| YayPersonalize | Can start after v1.1 |  | Custom order → production with print file |
| YayExtra | Steps only, can start after v1.1 |  | None; steps only |
| YayCheckout | Steps only, can start after v1.1 |  | None; steps only |

## Team queues

| | Now | Until v1.1 ships | v1.2 | After |
|---|---|---|---|---|
| **Mike** (Ideas, catalog, plans ahead) | ● Catalog brainstorm<br>● Talk with the team<br>● Review the catalog with each plugin's team: do the steps and templates match the plugin?<br>◐ Guideline: Upgrade to a workflow (link to a prefilled draft, no duplicate runs). Done when the catalog owner can start from it | ○ Step descriptions: generated once the catalog is confirmed |  | ○ Agree suggested plugin features and new plugins |
| **Jack** (Core features, core scheduling and Mati; Mati planned, decided at the Dec 18 meeting) | ◐ v1.1 core: retries and replay, call workflow, manual runs, tags and consent, template registry | ○ Review step descriptions and connection shape | ○ v1.2 core: install hints, library by goal, double opt-in, replenishment | ○ Core big features: Segments first, then tracking, preference center, decision steps, risk, predictions, Google sign-in <br>○ Mati UX |
| **Catalog owner** (Planned: Dylan, decided at the Dec 18 meeting. Owns extensions and templates: builds the small ones, delegates and reviews the big ones, tests how extensions work together) | ○ Get the stuck extension PRs reviewed and merged: YayLoyalty, YayPricing, YaySMTP (YayWholesale is merged) | ○ First extension, YayBoost, once the Upgrade to a workflow guideline is ready | ○ Test and improve how extensions work together | ○ Other extensions, each when its plugin is ready |
| **Connectors** (Delegated per piece, decided at the Dec 18 meeting) | ○ Connections, remote lists, webhook in, HTTP request | ○ Connector batch 1: Slack, Mailchimp, webhook out | ○ Connector batch 2: HubSpot, Brevo, SMS and WhatsApp, Telegram, Discord | ○ New Yay plugins, when agreed |

● done · ◐ in progress · ○ not started
