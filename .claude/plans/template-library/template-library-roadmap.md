# Template Library roadmap

What YayMatik and each plugin offer: the extension pipeline, big features, and every extension with its templates. Which release takes what, and who owns it: [v1.1](../versions/v1.1/v1.1-release-board.md), [v1.2](../versions/v1.2/v1.2-release-board.md).

Two tracks. Core and connectors ship in YayMatik releases. Each plugin's extension and templates ship when that plugin is ready. Big features ship when ready and never hold a release. [Template Library page](https://claude.ai/artifact/9L2bWSYTCj8u8ypfDEvNzN) · [Big features](https://claude.ai/artifact/9L2bWSYTCj8u8ypfDEvNzN#big-features).

## Extension pipeline

| Extension | Steps agreed | PR open | Merged | Released |
|---|---|---|---|---|
| YayMail | ● | ● Dec 2 | ● Dec 3 | ○ |
| YayMagic | ● | ● Dec 2 | ● Dec 2 | ○ |
| YayWholesale | ● | ● Dec 7 | ● Dec 7 | ○ |
| YayLoyalty | ● | ● Dec 3, stuck | ○ | ○ |
| YaySMTP | ● | ● Dec 3, stuck | ○ | ○ |
| YayPricing | ● | ● Dec 7, stuck | ○ | ○ |

Next, in order: 1. YayBoost (add extension; open for Dylan: who browse abandonment reaches, as a guest's views stay in a browser cookie), 2. YayReviews (add extension), 3. YayRAQ (add extension), 4. YayReturns (add feature: returns and exchanges in YayReturns 1.1.0 first, order shipping and delivery in YayReturns' version after 1.1.0; delegated per feature). Later, each still needs planning: Notibar, YayBulkOrder, YayPersonalize, YayExtra, YayCheckout. New plugins, still in early brainstorm: YayWishlist. YayGiftCards: skipped.

## In the app

Dylan owns. Status: `todo | doing | done`.

| Row | What | Depends on | Status |
|---|---|---|---|
| TL1 | "Install X to use this": a template that needs a missing plugin says so and links the install | workflow-core 10 (template registry) | todo |
| TL2 | Browse by goal: the library grouped by store-owner goal | workflow-core 10 | todo |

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

No plugin owns these, so YayMatik builds them.

| Feature | Lives in | State | YayMatik adds | Workflows add | Templates waiting |
|---|---|---|---|---|---|
| **Segments and broadcasts** — Built on core tags and the v1.1 data queries; [segments roadmap](../segments/segments-roadmap.md) | YayMatik core | Planned, ships when ready | Data: segment membership. Action: send a broadcast. |  | VIP early access to a sale |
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

Dylan maintains the Template Library and every extension: builds the small ones, delegates and reviews the big ones, tests how extensions work together.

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
