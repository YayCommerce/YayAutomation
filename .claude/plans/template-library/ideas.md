# Template Library ideas

Workflow templates by store-owner goal. The [Template Library page](https://claude.ai/artifact/9L2bWSYTCj8u8ypfDEvNzN) shows the same data as a map.

● built · ◐ partly built · ○ not built

Demand, judged among the stores that would use the idea:

- **High:** we add it for sure, as soon as its prerequisites exist.
- **Medium:** we add it for sure: early if small, later or as a new plugin if big. A big one gets a demand re-check.
- **Low:** still considering; we may skip it and plan only the small ones ahead.

## 1. Prevent lost sales

| | Template | Demand | Ships in | Needs |
|---|---|---|---|---|
| ● | Abandoned cart and checkout series | High | v1.1 | Built in core |
| ○ | Browse abandonment | High | With YayBoost | The YayBoost extension adds "viewed a product" (YayBoost already records views) |
| ○ | Failed or pending payment → finish order | High | v1.1, plan 10d | Order status triggers exist |
| ○ | Leaving with a full cart → on-site offer | Medium | With YayBoost | The YayBoost extension adds "exit offer shown" (YayBoost already has the popup) |
| ○ | Text messages for cart, shipping, back in stock (SMS, WhatsApp) | Medium | v1.2 | Existing triggers + a text message connector step; consent per channel |

## 2. Welcome and grow

| | Template | Demand | Ships in | Needs |
|---|---|---|---|---|
| ● | Account created → welcome | High | v1.1 | Built: core template (Free and Pro); YayMagic adds a designed version |
| ◐ | Lead captured → welcome with coupon | High | With YayBoost | Leads are stored; needs a "lead captured" event |
| ○ | Double opt-in and consent | High | v1.2 | Confirmation step on consent |
| ○ | Signed up, never bought → first-order nudge | High | v1.1, plan 10d | Account created + wait + order count |
| ○ | Customers to email marketing lists (Mailchimp; Brevo later) | High | v1.1, plan 10d | Account created, order paid or consent given + a list connector step; tag buyers by product or category |
| ○ | Preference center | Medium | Big feature: Preference center | Customer picks topics and frequency |

## 3. After the purchase

| | Template | Demand | Ships in | Needs |
|---|---|---|---|---|
| ◐ | Thank you, first-time vs repeat | High | v1.1, plan 10d | First-order thank you shipped in 1.0; the first-time vs repeat branch is a v1.1 template |
| ● | Review request | High | v1.1 | Built: core template (Free and Pro) |
| ○ | Negative review alert | Medium | v1.1, plan 10d | Review posted + rating condition + team email |
| ◐ | Review reward coupon | High | With YayReviews | YayReviews already issues reward coupons and fires reward events |
| ◐ | Shipped, delivered, delayed notices | High | Big feature: Shipping, tracking, delivered | Shipping and tracking come in YayReturns' version after 1.1.0; the YayReturns extension adds shipped, delivered and delayed steps |
| ◐ | Return requested, received, refunded | High | With YayReturns | Return actions exist; needs status events |
| ● | Cross-sell and upsell after purchase | High | v1.1 | Built: core Pro templates (first-time, repeat, with coupon, upsell after 30 days) |
| ○ | Review request on delivery | Medium | Big feature: Shipping, tracking, delivered | The "delivered" step from the YayReturns extension |
| ◐ | Exchange instead of refund | Medium | Big feature: Exchanges | Exchange flow (YayReturns 1.1.0) |
| ○ | Return reason → targeted follow-up | Medium | With YayReturns | Reason on the return event |
| ○ | Product how-to per product or category | Medium | v1.1, plan 10d | Order paid + product condition |
| ○ | Download not used → reminder | Low | After v1.1 | Download log check |

## 4. Repeat and loyalty

| | Template | Demand | Ships in | Needs |
|---|---|---|---|---|
| ◐ | Points earned, tier reached, expiring | High | v1.1 | Loyalty events exist; expiring needs one event |
| ○ | Replenishment timed per product | High | v1.2 | A reorder interval per product |
| ○ | Second-order nudge at 30–45 days | High | v1.1, plan 10d | Order count + wait |
| ◐ | Birthday or anniversary coupon | High | With YayLoyalty | A birthday from whichever plugin collects it (YayLoyalty, a YayCheckout field, others) |
| ◐ | Nth order milestone | Medium | v1.1, plan 10d | Trigger shipped in 1.0; the reward template is v1.1 |
| ○ | Referral sent, signed up, rewarded | Medium | With YayLoyalty | Referrals exist; need events |
| ○ | VIP early access to a sale | Medium | Big feature: Segments and broadcasts | Segments (big feature, YayMatik core), plus a YayPricing rule for the segment |
| ○ | Points for actions (review, photo, share) | Low | With YayLoyalty | The YayLoyalty extension adds "earned for an action"; Award points is built |

## 5. Win back

| | Template | Demand | Ships in | Needs |
|---|---|---|---|---|
| ● | Inactive → escalating offer | High | v1.1 | Built: core win-back template (Pro); YayMagic adds a designed version |
| ◐ | "Your N points are waiting" | Medium | v1.1 | Loyalty fields exist |
| ○ | Lapsed VIP → personal note to owner | Medium | v1.1, plan 10d | Inactive + spend condition + team email |
| ○ | Sunset: no opens in 90 days | Medium | Big feature: Email open and click tracking | Email open tracking |
| ○ | Clicked but did not buy | Medium | Big feature: Email open and click tracking | Email click tracking |

## 6. Shopper intent

| | Template | Demand | Ships in | Needs |
|---|---|---|---|---|
| ○ | Back in stock → notify the people waiting | High | Big feature: YayWishlist: wishlist, back in stock, price alerts | A waitlist: a YayBoost "Notify me" button or YayWishlist (open) |
| ○ | Price drop on a wished or viewed item | Medium | Big feature: YayWishlist: wishlist, back in stock, price alerts | Wishlist "price dropped" event (YayWishlist); views later |
| ○ | Wishlist item on sale or low in stock | Medium | Big feature: YayWishlist: wishlist, back in stock, price alerts | A wishlist |
| ○ | "Sale ends tonight" to viewers | Low | With YayBoost | "Viewed a product" from the YayBoost extension, plus a YayPricing sale-ends event |
| ○ | New arrival in a category they bought | Low | After v1.1 | Product published trigger |

## 7. B2B

| | Template | Demand | Ships in | Needs |
|---|---|---|---|---|
| ● | Wholesale request, approval, role | High | v1.1 | Built in the plugin |
| ◐ | Quote requested, offered, expiring, accepted | High | With YayRAQ | Quote data exists; needs events, offer step extracted |
| ○ | Invoice due or overdue reminders | Medium | Big feature: Payment terms | Payment terms (confirmed; when and which plugin open) |
| ○ | Regular reorder reminder | Medium | v1.1, plan 10d | Order paid + wait + role |
| ○ | Customers and deals to CRM (HubSpot) | Medium | v1.2 | New customer → contact; big order or quote → deal |
| ○ | Approval for large orders | Low | Big feature: Admin decision steps | Steps that wait for an admin decision (cut from core; big feature) |
| ○ | Bulk or CSV order failed → alert | Low | With YayBulkOrder | Needs an event |
| ○ | Account manager alert on a big quote | Low | With YayRAQ | Needs a quote event |

## 8. Store operations

| | Template | Demand | Ships in | Needs |
|---|---|---|---|---|
| ● | High-value order alert | High | v1.1 | Built |
| ○ | Low or out of stock → team, auto-hide | High | v1.1, plan 10d | Stock triggers (v1.1 backlog) |
| ● | Daily or weekly sales digest | High | v1.1 | Built on develop: daily order digest (v1.1 Interval trigger) |
| ○ | New order to Google Sheets | High | Big feature: Google sign-in (OAuth) | Google sign-in (OAuth) for connectors; until then, webhook to Zapier or Make |
| ○ | Workflow run failed → alert | High | v1.1, plan 10d | Run failed trigger (v1.1 backlog) |
| ○ | Team alerts to chat (Slack; Telegram, Discord later) | High | v1.1, plan 10d | Existing alert triggers + a chat connector step |
| ○ | Any event to Zapier or Make (webhook out) | High | v1.1, plan 10d | Any trigger + a webhook step |
| ◐ | Email delivery failure | Medium | v1.1 | Built (YaySMTP) |
| ○ | Suspicious order → hold and alert | Medium | Big feature: Risk signals | Risk signals |
| ○ | Order stuck in processing X days | Medium | v1.1, plan 10d | Interval + get orders |
| ○ | Custom order → production with print file | Medium | With YayPersonalize | Needs an event |
| ◐ | Large discount alert | Low | v1.1 | Order fields exist |
| ○ | Unusual quantity alert | Medium | v1.1, plan 10d | Order created + item quantity condition + team email |

## 9. On-site and audience

| | Template | Demand | Ships in | Needs |
|---|---|---|---|---|
| ○ | Segment broadcasts (VIP, at risk, new) | High | Big feature: Segments and broadcasts | Segments and broadcasts (big feature, YayMatik core); open: send ourselves or sync segments to Mailchimp or Klaviyo |
| ◐ | Bar or message to one customer or segment | Medium | With Notibar | Show-bar function exists |
| ○ | Predicted lifetime value, churn, next order | Medium | Big feature: Predicted lifetime value, churn, next order | Prediction from order history |
| ○ | Expiring-coupon countdown on the site | Low | With Notibar | A Notibar bar shown from a workflow, plus coupon expiry |

## 10. New families

| | Template | Demand | Ships in | Needs |
|---|---|---|---|---|
| ○ | Subscriptions: renewal, failed payment, card expiry | High | v1.2 | Connector batch 2 (v1.2) |
| ○ | Surveys and NPS after delivery | Medium | With YayReviews | YayReviews has surveys; needs events |
