# Plan: One customer list and segments (SG1)

## Goal
A store owner groups customers and guests (VIP, lapsed, first-time) from a template or a few rules, and uses the group in any workflow.

## Approach
- **One customer list (decisions 4, 17):** Get customers covers accounts and guests through a new customer-by-email query over orders (`Core/Query/CustomerEntity.php`), guests keyed by lowercased billing email. Get customers drops any source choice: only rules. Get customers is not in 1.0, so nothing saved changes.
- **New rules, wherever rules are written** (Get customers, segments, Condition): **Has an account** (yes or no) and **Is in segment** (Pro).
- **Account-only actions** (Change customer role, Update customer meta): the editor warns inside a For each over customers ("Guests have no account: add the rule 'Has an account is yes'"); at run time a guest is skipped with "Skipped: guest".
- **A segment is saved rules** in an own table (id, name, rules JSON, template id). Membership is never stored: the count and members are worked out when asked (page open, editor preview, run start).
- **Segments page (Pro, decision 6):** header item "Segments", tabs Segments and Broadcasts (Broadcasts filled by SG2). Table: name, rules in words, customers and guests, used by. Empty state: Start from a template, Build your own.
- **Templates (decisions 8, 16):** text-only cards (Template Library card style) showing default values; Use opens the editor filled in. Plugins add segment templates through the Extension API (1.1.0, unreleased), shown only while active; YayLoyalty tier and YayWholesale role are the first.
- **Editor:** name, Match all or any, a flat rule list in the Condition's rule box, data grouped Customer, Orders, Yay plugins (Tags hidden until tags-consent); a preview of the count and first 10 using the existing Get data preview.

## Checkpoints
1. Customer list and rules — Risk: 3 — customer-by-email query, Get customers on it, Has an account and Is in segment rules in Get customers and Condition, account-only warning and skip; tests: guest and account with one email merge, lowercasing, skip of a guest.
2. Segments page — Risk: 2 — table, page, templates gallery and Extension API key, editor with live preview; contract test for a plugin template.

## Out of scope
- Tag rules and the opt-in filter: whoever lands second of this and tags-consent (11b); see [tags-consent-handoff.md](tags-consent-handoff.md).
- Query editor, nested groups, predictions (SG3).

## Decisions
- 4, 6, 8, 11 from [segments-brainstorm.md](segments-brainstorm.md); 16, 17 from the same file.

## Meta
- Target branch: feature/segments-customers-and-segments
- Base branch: review/connectors-segments
- Unattended: yes
- Draft: confirmed, branch `explore/connectors-segments-ui` (`#/drafts?screen=list`, `#/drafts?screen=templates`, `#/drafts?screen=editor`, `#/drafts?screen=workflow`); read with `git show explore/connectors-segments-ui:apps/admin-page/src/routes/drafts/...`, never merge it
