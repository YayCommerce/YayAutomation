# Segments brainstorm (Dec 22)

Conclusions from the UX look at Klaviyo, Shopify segments, FluentCRM. Rows live in [segments-roadmap.md](segments-roadmap.md).

Rule: template first, a simple form second, no code.

## Segments (SG1)
- Segment templates are the main entry, each with a value or two to adjust: VIP (spent > $500), Lapsed (no order in 90 days), First-time buyers, Bought product X, Never reviewed, Loyalty tier, Wholesale customers.
- Builder: one flat list of conditions with "match all / any". No nested groups.
- Live count plus the first 10 customers.
- Membership worked out when a workflow or broadcast uses the segment. No live tracking.
- Cut: query editor with autosuggest. Later: describe a segment with AI (Mati fills a template), "joins or leaves segment" trigger.

## Broadcasts (SG2)
- Pick a segment, see the count, write in the email designer, send a test, send now or at a set time. Report: sent, failed, unsubscribed.
- Built as a small workflow: run-once trigger, For each over the segment, email step.
- Must have: batched sending through the queue, unsubscribe link, only customers who agreed to marketing. Delivery leans on YaySMTP.
- Cut: A/B tests, smart send time, open and click charts.
- Still open: send ourselves, or sync the segment to Mailchimp or Klaviyo.

## Decisions (Dec 22)
- 4 Members are accounts and guests: a new customer-by-email query over orders, guests keyed by lowercased email (the key tags-consent uses). — confirmed
- 5 A broadcast is a hidden one-time workflow (Get customers in the segment, For each, Send email); its report reads the run. — confirmed
- 6 Segments and broadcasts are Pro. — confirmed
- 8 Yay plugins add segment templates through the Extension API; only core adds connection types. — confirmed (auto)
- 11 Build segments and broadcasts now, on order rules and today's unsubscribe. Tag rules and the opt-in filter go to whoever lands second, Mike or Jack (tags-consent). Agree the guest key and tag field name with Jack before tags-consent is planned. Broadcasts don't release before opt-in mode. — confirmed
- Screen draft: branch `explore/connectors-segments-ui`, `#/drafts` (never merged).
- 16 Segment template cards are text only, like workflow templates; Use opens the editor filled in, and data pickers load only there. — confirmed
- 17 One customer list: Get customers covers accounts and guests, with rules only, no source choice. New rules "Has an account" and "Is in segment" wherever rules are written. Account-only actions warn in the editor and skip guests at run time. — confirmed
- 21 A broadcast is a workflow with a fixed shape and its own form; no "Open as workflow" in v1.1. — confirmed (auto)
- Build plans: [customers-and-segments](customers-and-segments.md), [broadcasts](broadcasts.md); Jack: [tags-consent-handoff](tags-consent-handoff.md).

