# Mati roadmap

Problem: store owners don't know what YayMatik can do for their store, and building a workflow takes knowing the steps. Mati explains, suggests and drafts, and later decides on single items at runtime. Exploration and findings: `README.md` (E1, E2, E8).

Jack owns. Rows are a draft until Jack confirms them. Status: `draft | todo | doing | done`.

| Row | What | Risk | Depends on | Status |
|---|---|---|---|---|
| MT1 | Explain a failed run: read-only, in plain words | 1 | MT6 | draft |
| MT2 | Review a workflow: read-only, what it does and what could go wrong | 1 | MT6 | draft |
| MT3 | Draft from a prompt: always a draft, checked by `Validator`, repaired once (E1) | 2 | MT5, MT6 | draft |
| MT4 | Welcome: 4 workflows picked for the store; browse by goal, help me choose, a short tour | 1 | MT3 | draft |
| MT5 | Knowledge base: every Yay plugin, template, connector and Pro tag, sent whole with prompt caching (E2) | — | — | draft |
| MT6 | Server: Worker → AI Gateway with our own keys, spend and rate limits, failover to a second model | — | — | draft |
| MT7 | Metering: license key and limits | — | MT6 | draft |
| MT8 | Suggestions from store data, from a store profile | 2 | MT6 | draft |
| MT9 | Diagnose a running workflow: tools over runs, health check, test run | 1–2 | MT1 | draft |
| MT10 | Design a system of workflows: outline, draft each, check them together | 2 | MT3 | draft |
| MT11 | Mati judge step at runtime: one question per run, risk signals as rules first, the model only for unclear items, medium confidence goes to staff (E8) | 3 | MT6 | draft |
| MT12 | Combine workflows: Mati finds workflows that could be one (same event, different audiences or small differences) and drafts the combined workflow as a new draft, never editing the originals. A replay of past events through the old workflows and the draft, in dry run, shows the same messages reach the same customers or lists each difference; the owner tests and activates, then turns the old ones off | 2 | MT3, v1.1 dry run (workflow-core 8) | draft |
| MT13 | Upgrade banner asks Mati: on a draft made from a plugin feature, the feature's ideas become prompts that Mati applies to the draft | 2 | MT3, template-library TL3 | draft |
