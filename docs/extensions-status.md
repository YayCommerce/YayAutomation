# Extensions status

All six v1.1 extensions exist in product code: 16 of the 21 catalog templates are built, plus 7 outside the catalog. Of the 5 left, one is worth building (#8) and four are proposed to drop.

**Snapshot:** 2026-12-30, read from the plugin builds installed on staging. A product's repo may be ahead of its build. "Built" means the build registers it; it does not mean *Ready* (cells pass with the real adapter, in a product release).

**Newer than staging:** `yaymagic_order_milestone` (#6), added 2026-12-30 in YayMagic's repo (`yaymagic-email-builder`). It is counted below but is not in the staging build.

The plan and decisions are in [extensions-roadmap.md](extensions-roadmap.md), the contract in [extension-api.md](extension-api.md).

## Overview

| Product | Plugin folder | Build | Triggers | Actions | Templates | Fields on core data | Own data item | Email hand-over | Improve with YayMatik |
|---|---|---|---|---|---|---|---|---|---|
| YayMail | `yaymail-pro` | 4.4.9-rc.2 | 0 | 1 | 3 | 0 | – | – | – |
| YayMagic | `yaymagic-pro` | 1.0.1-rc.2 | 0 | 1 | 2 | 0 | – | – | – |
| YaySMTP | `yaysmtp-pro` | 2.7.9-rc.1 | 1 | 1 | 2 | 0 | Yes | – | – |
| YayWholesale | `yay-wholesale-b2b-pro` | 1.2.7 | 3 | 1 | 4 | 4 | – | 3 emails | – |
| YayLoyalty | `yayloyalty-pro` | 1.1.1-rc1 | 6 | 1 | 8 | 2 | – | 4 emails | Referral, Tiers |
| YayPricing | `dynamic-pricing-discounts` | 3.6.4-rc.1 | 2 | 1 | 4 | 2 | Yes | – | Rule pages |
| **Total** | | | **12** | **6** | **23** | **8** | **2** | **7** | |

- **Email hand-over:** a workflow can take over one of the product's own emails (`feature`, [extension-api.md](extension-api.md) §7.1). The product shows the YayMatik banner in its Settings › Emails.
- **Improve with YayMatik:** a button on the product's own screens.

## Not built yet

Catalog templates in neither the product code nor this repo's `includes/`. The last two columns are a proposal: the catalog is a team decision (D22), so dropping a template needs the team's agreement.

| # | Product | Template | Proposal | Why |
|---|---|---|---|---|
| 8 | YaySMTP | Customer email bounced → tag the customer | Build, if YaySMTP receives bounces | Stops marketing emails to dead addresses. The scaffold has it (`dev/ecosystem/yaysmtp/`) |
| 5 | YayMagic | Customer inactive → win-back | Drop | YayMatik Pro has two win-back templates (`includes/Pro/Workflow/Templates/WinBack/`); only the email design differs |
| 19 | Pro: YayLoyalty + YayMagic | Tier reached → designed promo | Drop | `yayloyalty_tier_coupon` does it; only the email step differs |
| 20 | Pro: YayWholesale + YayMail | Approved → set role, designed welcome | Drop | `yaywholesale_approved_welcome` sends the welcome and already shows the customer's role |
| 21 | Pro: YaySMTP + YayMail | Order email failed → resend, then alert | Drop | `yaysmtp_failed_resend` resends any failed email, then alerts the store team |

Open points:

- **#8:** does YaySMTP learn about bounces from the mail provider? Its YayMatik code on staging has nothing for them. Without that data the trigger never fires.
- **#19–21:** dropping all three leaves v1.1 with no template that combines two Yay products (D7). To keep one as a showcase, keep #19.

## By product

Code paths are inside the product's plugin folder. `#` is the catalog number; "extra" is outside the catalog.

### YayMail

Code: `src/Integrations/YayMatik/`

| Kind | Ids |
|---|---|
| Action | `yaymail_send_email` |
| Templates | `yaymail_order_paid_thank_you` (#1), `yaymail_review_request` (#2), `yaymail_abandoned_cart` (#3) |

### YayMagic

Code: `core/Integrations/YayMatik/`

| Kind | Ids |
|---|---|
| Action | `yaymagic_send_email` |
| Templates | `yaymagic_welcome` (#4), `yaymagic_order_milestone` (#6) |

- `yaymagic_order_milestone` needs YayMatik Pro (the customer order count trigger). It starts at the 5th paid order; the merchant can change the number.

### YaySMTP

Code: `includes/YayMatik/`

| Kind | Ids |
|---|---|
| Trigger | `yaysmtp_email_failed` |
| Action | `yaysmtp_resend_failed` |
| Templates | `yaysmtp_failed_alert` (#7), `yaysmtp_failed_resend` (extra) |
| Data item | `yaysmtp_email`: `to`, `subject`, `error`, `mailer`, `source`, `failed_since`, `log_url` |

### YayWholesale

Code: `includes/Engine/Compatibles/YayMatik/`

| Kind | Ids |
|---|---|
| Triggers | `yaywholesale_request_submitted`, `yaywholesale_approved`, `yaywholesale_rejected` |
| Action | `yaywholesale_set_role` |
| Templates | `yaywholesale_request_alert` (#9), `yaywholesale_approved_welcome` (#10), `yaywholesale_rejected_reply` (#11), `yaywholesale_cart_minimum` (#12) |
| Customer fields | `yaywholesale_role`, `yaywholesale_status` |
| Cart fields | `yaywholesale_minimum`, `yaywholesale_missing_amount` |
| Email hand-over | `yaywholesale_pending_email`, `yaywholesale_approved_email`, `yaywholesale_rejected_email` |

### YayLoyalty

Code: `includes/Integrations/YayMatik/`

| Kind | Ids |
|---|---|
| Triggers | `yayloyalty_points_earned`, `yayloyalty_tier_reached`, `yayloyalty_points_expiring`, `yayloyalty_birthday_points`, `yayloyalty_referred_friend_signed_up`, `yayloyalty_referral_points_rewarded` |
| Action | `yayloyalty_award_points` |
| Templates | `yayloyalty_points_balance` (#13), `yayloyalty_tier_coupon` (#14), `yayloyalty_points_expiring` (#15), `yayloyalty_points_waiting` (#16) |
| Templates (extra) | `yayloyalty_points_for_action`, `yayloyalty_birthday_coupon`, `yayloyalty_referral_friend_joined`, `yayloyalty_referral_reward` |
| Customer fields | `yayloyalty_points`, `yayloyalty_tier` |
| Email hand-over | `yayloyalty_points_earned_email`, `yayloyalty_points_expiring_email`, `yayloyalty_birthday_points_email`, `yayloyalty_referral_reward_email` |

- Tiers, birthdays and referrals need YayLoyalty Pro.
- `yayloyalty_points_waiting` needs YayMatik Pro (the customer inactive trigger).
- Uses the `yaymatik_email_hold` and `yaymatik_email_sent` hooks.

### YayPricing

Code: `includes/integrations/yaycommerce/yaymatik/`

| Kind | Ids |
|---|---|
| Triggers | `yaypricing_rule_starts`, `yaypricing_rule_ends` |
| Action | `yaypricing_get_rule` |
| Templates | `yaypricing_large_discount_alert` (#17), `yaypricing_rule_cross_sell` (#18), `yaypricing_sale_starting_reminder` (extra), `yaypricing_sale_ending_reminder` (extra) |
| Order fields | `yaypricing_rules`, `yaypricing_discount_total` |
| Data item | `yaypricing_rule` |

- The `products` output of `yaypricing_get_rule` uses the `display` and `block` keys.

## Check it yourself

1. On a site with the products active, run `wp yaymatik extension check`. It lists each extension module and any problem in its declarations ([extension-api.md](extension-api.md) §9.1).
2. Open the Template Library and filter by plugin. A template shows only when every product it needs is active, and Pro templates need YayMatik Pro.
3. To see what a build registers, search its code path above for `->trigger(`, `->action(`, `->template(`, `->data_fields(`, `->data_item(` and `->feature(`.
4. To test the stacks, run `./run.sh check-ecosystem`. Its last lines say whether each product or its scaffold ran ([dev/ecosystem/README.md](../dev/ecosystem/README.md)).

When a product's build changes, update its table, the overview and the snapshot date.
