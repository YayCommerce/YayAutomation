# Scheduling roadmap

Problem: many templates need "N days before a date", "N after if nothing happened", yearly and computed dates, but each plugin only knows its own facts. YayMatik owns time; extensions own facts: an extension fires events and lists due dates, core does all timing (meeting 2026-12-18, `../template-library/meeting-2026-12-18.md`).

Jack builds; Mike writes the requirements. Status: `draft | todo | doing | done`.

| Row | What | Depends on | Status |
|---|---|---|---|
| SC1 | Due-date lists from extensions: "what is due between A and B", one indexed range query per list | — | todo |
| SC2 | N before a date; N after a date if nothing happened | SC1 | todo |
| SC3 | Yearly and computed dates (birthday, anniversary, expiry) | SC2 | todo |
| SC4 | Daily sweep for day-based triggers, batches of 200, catch up at most 24 hours, activating never fires for the past, claims deleted a day after their due date | SC1 | todo |
| SC5+ | One row per brainstormed template that needs more (Mike adds them) | SC1–SC4 | draft |
| SC6 | Replenishment: a reorder interval per product; remind before the customer runs out | SC2 | draft |
