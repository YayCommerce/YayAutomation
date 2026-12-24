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
- Hidden flag is a `workflows.hidden` column; `WorkflowStore::find()` skips hidden unless asked (runtime and Run failed ask) — confirmed (auto)
- One failed address must not stop the broadcast: a per-step `data.onError: continue` in GraphSchema and Executor, no retries — confirmed (auto, review): core runtime change
- Preview text is a new Send email field (`preheader`), so every workflow email gets it — confirmed (auto, review): visible outside broadcasts
- The broadcast row keeps segment and email; the hidden graph is rebuilt on each save, named "Broadcast: <subject>" — confirmed (auto)
- A broadcast reaches the whole segment: its For each carries `data.allItems`, which lifts the per-run item limit (Settings, 500 by default) for live runs — confirmed (auto, review): core runtime change, no cap on a large segment
- A scheduled broadcast that can't start goes back to draft and logs why; a busy lock retries a minute later — confirmed (auto)
- Schedule time is the store's time zone — confirmed (auto)
- Unsubscribed = recipients who unsubscribed after it sent, from any email (labelled "Since it sent"); already-unsubscribed are skipped and counted apart — confirmed (auto)
- Delete is refused while sending — confirmed (auto, review): no way to stop a run midway yet
- The report reads the run; once run history retention removes it, counts show — — confirmed (auto, review): no stored totals
- Bounced deliveries count as failed — confirmed (auto)
- "Send again to a segment" copies it as a new draft — confirmed (auto)
- Broadcast routes need the same rights as segments (`can_test`) — confirmed (auto)

## Meta
- Target branch: feature/segments-broadcasts
- Base branch: review/connectors-segments
- Unattended: yes
- Draft: confirmed, branch `explore/connectors-segments-ui` (`#/drafts?screen=broadcasts`, `#/drafts?screen=composer`, `#/drafts?screen=report`); read with `git show explore/connectors-segments-ui:apps/admin-page/src/routes/drafts/...`, never merge it
- After: customers-and-segments (merged into the base branch first)
