# Scheduling roadmap

Problem: many templates need "N days before a date", "N after if nothing happened", yearly and computed dates, but each plugin only knows its own facts. YayMatik owns time; extensions own facts: an extension fires events and lists due dates, core does all timing (meeting 2026-12-18, `../template-library/meeting-2026-12-18.md`).

Jack builds; Mike writes the requirements. Status: `draft | todo | doing | done`.

| Row | What | Depends on | Status |
|---|---|---|---|
| SC1 | Due-date lists from extensions: "what is due between A and B", one indexed range query per list. Plan: [due-dates](due-dates.md), PR a summary: [due-dates-summary](due-dates-summary.md) | — | done |
| SC2 | N before a date; N after a date if nothing happened. Plan: [due-dates](due-dates.md), PR a summary: [due-dates-summary](due-dates-summary.md) | SC1 | done |
| SC3 | Yearly and computed dates (birthday, anniversary, expiry). Plan: [due-dates](due-dates.md), [due-dates-yearly](due-dates-yearly.md); summary: [due-dates-yearly-summary](due-dates-yearly-summary.md); computed dates dropped (see the plan's Departures) | SC2 | done |
| SC4 | Daily sweep for day-based triggers, batches of 200, catch up at most 24 hours, activating never fires for the past, claims deleted a day after their due date. Plan: [due-dates](due-dates.md), PR a summary: [due-dates-summary](due-dates-summary.md) | SC1 | done |
| SC5 | Stop when the goal happens: a waiting run ends once the customer does what the workflow asks for | — | draft |
| SC6 | Replenishment: a reorder interval per product; remind before the customer runs out | SC2 | draft |
| SC7 | Wait for an event, at most a set time: two branches, it happened or time ran out | — | draft |
| SC8 | Wait until a date found in the run's data, with an offset | — | draft |
| SC9 | No activity in N days, for any event, not only orders | SC4 | draft |
| SC10 | Send window: messages wait for allowed hours, days and store days off | — | draft |
| SC11 | A due date that moves or goes away moves or cancels what is waiting on it. Plans: [due-dates](due-dates.md) (checks, PR a), [due-dates-moves](due-dates-moves.md) (moves, PR b), PR b summary: [due-dates-moves-summary](due-dates-moves-summary.md) | SC1, SC2 | done |

## Requirements: SC5 and later

Mike writes these from the templates the Template Library needs; Jack decides how. Today core has Wait (a set duration), Wait until (next chosen time on chosen days, Pro), the Interval trigger, Customer inactive (orders only) and cancellation for carts and workflow changes.

### SC5 Stop when the goal happens

- **Need:** a series ("remind, then remind again with a coupon") must stop the moment the customer does what it asks. Today only a cart's order stops a waiting run, so other series keep sending after the customer has acted.
- **Templates:** second-order nudge, inactive → escalating offer, lapsed VIP, quote offered → accepted, review request, "Your N points are waiting", download not used.
- **Must:** the owner picks the goal per workflow from events about the same customer or order (ordered, quote accepted, review posted, points used). A run that reaches its goal ends as completed with the goal as its reason, and run detail and the overview show it. No step runs after the goal event, including a step already due in the same minute. Replay and test runs follow the same rule.
- **Must (reporting):** a reached goal counts as a conversion the overview reports ("12 customers came back").

### SC6 Replenishment

- **Need:** remind a customer to reorder before a product runs out.
- **Templates:** replenishment timed per product, regular reorder reminder.
- **Must:** a reorder interval per product or category, set once by the owner. The reminder date counts from the last order with that product, times the quantity bought. A newer order of the same product moves the reminder.
- **Open:** where the owner sets the interval (product edit screen, or a list in the workflow).

### SC7 Wait for an event, at most a set time

- **Need:** "Wait until they order, at most 7 days", then do one thing if they did and another if they didn't. Today a workflow can only wait a fixed time and then check, so it acts late or checks the wrong thing.
- **Templates:** quote offered → follow up if not accepted, download not used → reminder, review request → reminder if no review, surveys after delivery.
- **Must:** the event must be about the run's customer or order. The run continues the moment the event happens, not at the next check. The timed-out branch and the happened branch both show in the editor and in run detail. The longest wait matches Wait's (a year).

### SC8 Wait until a date from the run's data

- **Need:** many dates live in order, customer or product data, not in an extension's due list: a delivery date, a booking date, a warranty end, a custom field.
- **Templates:** delivery date reminders, warranty ending, custom date fields from YayCheckout or YayExtra.
- **Must:** the owner picks a date from the run's data and an offset ("1 day before"). A date already past either continues now or skips the step, chosen per step. If the date changes while the run waits, the run follows the new date. Dates are read in the store's time zone.

### SC9 No activity in N days, for any event

- **Need:** Customer inactive only knows orders. Lapsing also means no opens, no logins, no points used.
- **Templates:** sunset after 90 days without opens (with SB3), lapsed loyalty member, dormant account.
- **Must:** one run per customer per lapse, not one a day while they stay quiet; a new lapse after new activity starts again. Found by the daily sweep in batches, like Customer inactive. Only events YayMatik keeps long enough to cover N days count; the trigger says which.

### SC10 Send window

- **Need:** marketing messages should arrive at a sensible hour, and text messages have legal quiet hours.
- **Templates:** every marketing email and text; "Sale ends tonight" to viewers.
- **Must:** a store default of allowed hours, days and days off (holidays), with an override per workflow. A message outside the window waits for the next allowed time. A "before a date" message never moves past its date: it goes earlier in the window or is skipped, and run detail says which. Order and account emails ignore the window.
- **Open:** the customer's own time zone (WooCommerce doesn't store one) is out until there is a source for it.

### SC11 Due dates that move or go away

- **Need:** a coupon gets extended, a quote is accepted, a sale is cancelled. Anything waiting on the old date must follow, or the customer gets a wrong "expires tomorrow".
- **Templates:** every "before a date" template: coupon, points and quote expiring, sale ending, invoice due, subscription renewal.
- **Must:** when an extension reports a new date, waiting runs move to it; when it reports the item gone, they end with that reason. An extension that can't report changes is checked again right before the message goes out. Covered by an upgrade-safe test per extension.

A cap on marketing messages per customer per week is subscribers SB4.
