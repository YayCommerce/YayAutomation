# Plan: E1 Grounded draft

## Goal
Find out whether a free-tier model can turn a merchant request into a valid, on-intent workflow from today's catalog, and which model is enough.

## Approach
- **Where:** `dev/ai-lab/`, a TypeScript script package with its own `package.json`, added to the pnpm workspace. `dev/` never ships.
- **Knowledge:** the real catalog from `Catalog::to_client()` through `wp eval` (with the `dev/ecosystem` scaffolds loaded, so Yay plugin steps are in), plus the core templates exported from TS (P3). One fixed system prompt, so providers can cache it.
- **Output:** `{ name, graph }`. JSON Schema allows only existing step ids; each step's config stays open, `Validator` checks it.
- **Providers:** Vercel AI SDK with a model list in `dev/ai-lab/models.json`: Gemini free tier, a Groq open model, OpenRouter free models, and one paid reference (P2) run only when its key is set. Keys in `dev/.env.local`. A flag switches strict schema / plain JSON mode; which works where is a finding.
- **Repair:** `Validator` errors go back to the model once. Record pass on the first try and after one repair.
- **30 made-up requests** in `requests.json`, each with expectations: ~10 match a template, ~12 combine steps, ~5 need a Yay plugin, ~3 impossible (expect a plain "can't").
- **Grading (no AI judge in E1):** valid = `GraphSchema::prepare()` + `Validator::errors()` empty. On intent = expected trigger, required steps present, impossible requests refused. Also tokens, time, list-price cost.
- **One command** runs every request on every model: comparison table + each draft saved as JSON; about 10 drafts read by hand.
- **Findings** go to `.claude/plans/mati/README.md` under E1: model per job, schema vs JSON, repair gain, failure patterns, cost and time.

## Checkpoints
1. Harness, run, findings — Risk: 1 — `dev/ai-lab` script, 30 requests, catalog export, Validator via wp-cli, comparison table. Test: run on every model whose key is set; write findings.

## Out of Scope
- UI (E5), server (E6), knowledge at scale (E2), explain runs (E3).
- AI judge for intent (later, if the fixed checks miss too much).
- Real store data: free tiers get made-up requests only.
- Any change in `includes/` or `apps/`.

## Decisions
- P1: branch `explore/ai-e1` (renamed `explore/ai-lab` 2026-12-10, shared with E8); merge `dev/ai-lab` into develop, it becomes the AI regression gate. Confirmed 2026-12-09.
- P2: one paid reference model (Claude Haiku 5.5 via OpenRouter, ~$0.50 per full run), runs only if its key is set. Confirmed 2026-12-09.
- P3: core templates exported only if their files import no UI code; otherwise skipped and noted. Confirmed 2026-12-09.

## Meta
- Target branch: explore/ai-lab
- Base branch: develop
