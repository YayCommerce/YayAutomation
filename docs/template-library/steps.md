# Template Library steps

Steps each extension adds. Templates use some; power users and Mati build their own workflows from all of them. A step with no "waits for" can start once v1.1 core ships.

● built · ◐ partly built · ○ not built

## YayMail

In v1.1. Extension PR: Merged ([YayMail #778](https://github.com/YayCommerce/YayMail/pull/778)).

| | Kind | Step | Purpose | Waits for |
|---|---|---|---|---|
| ● | Actions | Send YayMail design | Send an email designed in YayMail, filled with workflow data |  |
| ● | Other | Email editor in the workflow | Pick and edit the YayMail design inside the step |  |

## YayMagic

In v1.1. Extension PR: Merged, in the YayMail repo ([YayMail #777](https://github.com/YayCommerce/YayMail/pull/777)).

| | Kind | Step | Purpose | Waits for |
|---|---|---|---|---|
| ● | Actions | Send designed email | Send a YayMagic email, filled with workflow data |  |
| ● | Other | Editor and live preview | Edit the email with a live preview in the step |  |

## YaySMTP

In v1.1. Extension PR: Stuck: waiting for review since Dec 3 ([YaySMTP #93 Pro](https://github.com/YayCommerce/YaySMTP/pull/93), [#94 Lite](https://github.com/YayCommerce/YaySMTP/pull/94)).

| | Kind | Step | Purpose | Waits for |
|---|---|---|---|---|
| ● | Triggers | Email failed | An email the store sent failed to deliver |  |
| ○ | Triggers | Email bounced | The address bounced; tag or stop emailing it | Tags (v1.1) |
| ○ | Actions | Resend failed email | Send the failed email again |  |
| ● | Conditions and data | Failed email details | Recipient, subject and error of the failed email |  |
| ○ | Conditions and data | Delivery status | Whether an email this run sent was delivered |  |

## YayWholesale

In v1.1; extension exists. Extension PR: Merged Dec 7 ([YayWholesale #74](https://github.com/YayCommerce/YayWholesale/pull/74)).

| | Kind | Step | Purpose | Waits for |
|---|---|---|---|---|
| ● | Triggers | Request submitted | A customer applied for wholesale |  |
| ● | Triggers | Request approved |  |  |
| ● | Triggers | Request rejected |  |  |
| ○ | Triggers | Invoice due or overdue | A wholesale invoice is due or late | Payment terms |
| ● | Actions | Set wholesale role | Give or remove a wholesale role |  |
| ● | Conditions and data | Role and status | The customer's wholesale role and request status |  |
| ● | Conditions and data | Cart below minimum | Cart minimum and the missing amount |  |

## YayLoyalty

In v1.1. Extension PR: Stuck: waiting for review since Dec 3 ([YayLoyalty #263](https://github.com/YayCommerce/YayLoyalty/pull/263)).

| | Kind | Step | Purpose | Waits for |
|---|---|---|---|---|
| ● | Triggers | Points earned |  |  |
| ● | Triggers | Tier reached |  |  |
| ● | Triggers | Points expiring |  |  |
| ○ | Triggers | Referral sent, signed up, rewarded |  |  |
| ○ | Triggers | Earned for an action | Points for a review, photo or share |  |
| ● | Actions | Award points | Add or remove points |  |
| ● | Conditions and data | Points and tier | The customer's balance and tier |  |

## YayPricing

In v1.1. Extension PR: Stuck: waiting for review since Dec 7 ([YayPricing #325](https://github.com/YayCommerce/YayPricing/pull/325)).

| | Kind | Step | Purpose | Waits for |
|---|---|---|---|---|
| ○ | Triggers | Sale started or ending | A scheduled sale starts or is about to end |  |
| ○ | Actions | Add customer to a rule | Give a customer or segment a pricing rule | Segments |
| ● | Conditions and data | Rules applied to an order | Which pricing rules discounted the order |  |
| ● | Conditions and data | Discount total |  |  |

## YayReviews

Can start after v1.1.

| | Kind | Step | Purpose | Waits for |
|---|---|---|---|---|
| ○ | Triggers | Review posted | With rating, photo and verified flags |  |
| ○ | Triggers | Survey answered | An NPS or survey reply |  |
| ○ | Actions | Issue review reward | YayReviews' own reward, tracked in its reports |  |
| ○ | Actions | Reply to review | Post a store reply |  |
| ○ | Actions | Approve review |  |  |
| ○ | Conditions and data | Rating, has photo, verified buyer |  |  |

## YayReturns

Mostly waits for its shipping and exchange features.

| | Kind | Step | Purpose | Waits for |
|---|---|---|---|---|
| ○ | Triggers | Return requested, received, refunded |  |  |
| ○ | Triggers | Shipped, delivered, delayed |  | Shipping (YayReturns' version after 1.1.0) |
| ○ | Triggers | Exchange requested |  | Exchange (YayReturns 1.1.0) |
| ○ | Actions | Mark received, refunded, not eligible |  |  |
| ○ | Actions | Close or reopen return |  |  |
| ○ | Conditions and data | Return status and reason |  |  |

## YayRAQ

Can start after v1.1.

| | Kind | Step | Purpose | Waits for |
|---|---|---|---|---|
| ○ | Triggers | Quote requested, offered, expiring |  |  |
| ○ | Actions | Send offer |  |  |
| ○ | Actions | Close quote |  |  |
| ○ | Conditions and data | Quote status and total |  |  |

## YayBulkOrder

Can start after v1.1.

| | Kind | Step | Purpose | Waits for |
|---|---|---|---|---|
| ○ | Triggers | Bulk or CSV order failed |  |  |
| ○ | Conditions and data | Failed lines | Which lines failed and why |  |

## YayBoost

Can start after v1.1.

| | Kind | Step | Purpose | Waits for |
|---|---|---|---|---|
| ○ | Triggers | Lead captured | From a popup, wheel or form |  |
| ○ | Triggers | Viewed a product | A visitor viewed a product; YayBoost already records it |  |
| ○ | Triggers | Leaving with a full cart |  |  |
| ○ | Other | Count as next-order coupon | Tag for the core "Give a coupon" step, so YayBoost's reports include it |  |
| ○ | Conditions and data | Lead source, wheel prize |  |  |

## Notibar

Can start after v1.1.

| | Kind | Step | Purpose | Waits for |
|---|---|---|---|---|
| ○ | Actions | Show a bar to this customer | A bar or message only this customer sees |  |
| ○ | Conditions and data | Bar shown, clicked |  |  |

## YayPersonalize

Can start after v1.1.

| | Kind | Step | Purpose | Waits for |
|---|---|---|---|---|
| ○ | Actions | Create print file |  |  |
| ○ | Conditions and data | Personalization on the order | Text, image and options the customer entered |  |

## YayExtra

Steps only, can start after v1.1.

| | Kind | Step | Purpose | Waits for |
|---|---|---|---|---|
| ○ | Conditions and data | Options chosen on order items | Extra product options as conditions and merge tags |  |

## YayCheckout

Steps only, can start after v1.1.

| | Kind | Step | Purpose | Waits for |
|---|---|---|---|---|
| ○ | Conditions and data | Extra checkout fields | Custom field values, a birthday field for example |  |

## Connectors

YayMatik Pro.

| | Kind | Step | Purpose | Waits for |
|---|---|---|---|---|
| ○ | Triggers | Webhook in | Start a workflow from any outside service |  |
| ○ | Actions | HTTP request | Call any outside API |  |
| ○ | Actions | Send to Slack |  |  |
| ○ | Actions | Add to Mailchimp list, tag |  |  |
| ○ | Actions | Webhook out |  |  |
| ○ | Actions | Telegram, Discord, Brevo, HubSpot, SMS, WhatsApp |  | v1.2 |
| ○ | Actions | Google Sheets row |  | OAuth |
| ○ | Conditions and data | Remote lists | Pick a list or channel from the connected service |  |
