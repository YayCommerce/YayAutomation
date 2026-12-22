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
