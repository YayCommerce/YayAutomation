# Plan: Broadcasts (SG2)

## Goal
A store owner emails a segment once, now or at a set time, and sees who got it and who failed.

## Approach
- **A hidden one-time workflow (decision 5):** Get customers in the segment, For each, Send email. A `hidden` flag keeps it out of the Workflows list, counts, limits, export and Upgrade to a workflow; deleting the broadcast deletes it and its runs.
- **Broadcasts tab** on the Segments page: subject, segment, status badge (Draft, Scheduled, Sending with progress, Sent), date, sent, failed, unsubscribed.
- **New broadcast:** one page, four sections: Audience (segment, "3,980 of 5,000 will get it" after unsubscribes), Email (subject, preview text, the existing email designer), Send a test (subject starts [Test], first customer's data), When (now, or date and time). The deliverability alert links YaySMTP.
- **Time field:** move Wait until's time control (native input, hidden indicator, kit clock button; `pro/routes/workflows/steps/actions/wait-until/Form.tsx`) into `components/ui` and use it in both.
- **Locked once sending starts:** the form turns read-only so the report matches what went out.
- **Report:** read from the hidden workflow's run: segment, sent, failed, unsubscribed, a progress bar, a failed table (email, reason, when), in the workflow overview layout.
- **Release gate (11b):** broadcasts don't release before opt-in mode lands in tags-consent; the opt-in filter then joins Audience.

## Checkpoints
1. Broadcasts — Risk: 3 — hidden flag and every place that must skip it, list, composer, test send, schedule, lock, report, shared time input; tests: hidden workflow absent from list, count and export; delete cascades; lock after start.

## Out of scope
- Open and click tracking, A/B subject, smart send time.
- Open as workflow (decision 21).

## Decisions
- 5, 6, 11 from [segments-brainstorm.md](segments-brainstorm.md).
- 21 (auto): no "Open as workflow" in v1.1.

## Meta
- Target branch: feature/segments-broadcasts
- Base branch: review/connectors-segments
- Unattended: yes
- Draft: confirmed, branch `explore/connectors-segments-ui` (`#/drafts?screen=broadcasts`, `#/drafts?screen=composer`, `#/drafts?screen=report`); read with `git show explore/connectors-segments-ui:apps/admin-page/src/routes/drafts/...`, never merge it
- After: customers-and-segments (merged into the base branch first)
