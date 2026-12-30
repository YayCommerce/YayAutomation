# Plan: AI provider for dev (Mati base, `next`)

## Goal
A developer, or staging, points YayMatik at a model with three settings, and Mati's PHP has one way to ask it.

## Approach
- **Settings:** wp-config constants `YAYMATIK_AI_PROVIDER` (`gemini`, `groq` or `openrouter`), `YAYMATIK_AI_MODEL` and `YAYMATIK_AI_KEY`. Mati shows only when the key is set. There is no settings screen and nothing saved in the database. The code lives only on `next`, so a v1.1 zip never has it.
- **Client:** one class that sends an OpenAI-compatible chat request (all three providers accept it, at their own base URL) with a system prompt, messages and a JSON schema for the reply. It returns the parsed reply or a plain-words error, plus tokens in and out.
- **Limits:** a 60-second timeout, no retries. A per-site cap of 200 calls a day, kept in a transient, so a loop or a leaked staging key can't run up a bill.
- **Data:** before anything leaves the site, emails and phone numbers in run data become `<email>` and `<phone>`. Prompts never carry keys or store secrets.
- **Setup doc:** a "Mati in the plugin" section in `dev/ai-lab/README.md`: which free keys to get, the three constants, the local wp-env config and the staging wp-config.
- **Tests:** PHPUnit for the request shape per provider, the masking, the daily cap and errors, with fake replies through `pre_http_request`. No real calls.

## Checkpoints
1. Provider client and setup doc — Risk: 2 — the client, masking, cap and tests; the doc.

## Out of scope
- The real v1.2 route (our server or the store owner's key), the server (MT6), metering (MT7), streaming, a settings screen.

## Decisions
- 71 Settings by wp-config constants. — confirmed
- 73 Free tiers only on staging (Gemini Flash first); a paid model with Mike's go. — confirmed
- Masking emails and phones before sending. — confirmed (auto): free tiers may train on prompts, and a developer's local copy may hold real data.

## Meta
- Target branch: feature/mati-dev-provider
- Base branch: next
