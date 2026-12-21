# Subscribers roadmap

Problem: a store sends marketing email to people who agreed to it, at the pace they want, and stops when they stop reading. Builds on consent per channel (workflow core, v1.1 row 9).

No owner yet. Rows are a draft. Status: `draft | todo | doing | done`.

| Row | What | Depends on | Status |
|---|---|---|---|
| SB1 | Double opt-in: a confirmation step before consent counts | workflow-core v1.1 row 9 (consent) | draft |
| SB2 | Preference center: topics and frequency per channel; condition "customer allows this topic" | SB1 | draft |
| SB3 | Open and click tracking for the emails YayMatik sends: triggers opened, clicked; data last open and click | — | draft |
| SB4 | A cap on marketing messages per customer per week, across workflows | — | draft |

Templates waiting: double opt-in and consent (SB1), preference center (SB2), sunset after 90 days without opens and clicked but did not buy (SB3).
