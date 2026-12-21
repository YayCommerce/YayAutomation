# Mati: the YayMatik AI assistant

Exploration notes for the AI assistant (ROADMAP-dev v1.2 V20.1–V20.5). Discussion only: nothing here is decided or built. One plan per piece goes here as `<slug>.md` when it is agreed.

Started 2026-12-08 in the "Advisor YayMatik" session.

## Scope vision

- Today: about 30 templates, 6 extensions. Catalog export (`Catalog::to_client()`): 37 steps, 15 templates, ~95 KB JSON, ~25–30K tokens.
- Near: 12 extensions, 100 templates, 10 connectors (~100–150K tokens if sent whole).
- The AI must know every plugin, step, template and connector, and which features are Pro.
- Jobs: draft a workflow from a prompt; discover other plugins; judge cross-sells; design a system of several workflows; diagnose a running workflow (does it work, is the logic right).
- Mati judge: a step that answers one question per run ("Is this review malicious?", "Does this order look like a scam?") with a verdict, a confidence and a reason, then branches on then / otherwise. Store data is untrusted input, so injection is the main risk. A cheap model is likely enough; it is metered per run, not per chat.
- Mati personas, shaped like a Claude Project: instructions + a slice of the knowledge base + tools + the shared site profile. "Marketing Advisor" is admin-facing and reads store data. "Front Desk" faces shoppers, the highest risk: strangers, injection, data leaking between customers, cost abuse.
- Others (Dec 2026): Klaviyo ships the same pair, Marketing Agent (admin: builds campaigns, flows, forms under brand guardrails) and Customer Agent (shoppers: answers, recommends, tracks orders, escalates to a human), GA since Sept 2025. Shopify keeps one Sidekick for the merchant; shoppers are served by outside agents (Agentic Storefronts in ChatGPT, Perplexity, Copilot). Claude Projects ships no personas: the user builds one from instructions + files. For Mati: one identity, roles as preset projects the merchant can tune.
- Front Desk, two routes. Own: we pay tokens per shopper chat, so meter per conversation or resolution (never "no limit"), and we own answer quality (shopper eval set, store data only, escalation, injection tests). Outside agents (ChatGPT, Gemini, Copilot buy through a protocol): the shopper's AI pays the tokens; quality is data quality plus checking what the agents say.
- Agent-ready is WordPress / WooCommerce's job (Abilities API, MCP, agent checkout); Mati uses it like any outside agent. Our part: each Yay plugin registers abilities for what it changes (e.g. YayPricing prices), so outside agents and Mati see the truth; and Mati can audit store data for agents (a read-only job). Workflows on agent orders stay a YayMatik feature.
- Mati Front Desk as premium: its edge is not "order from Mati" but knowing why (what the shopper asked, doubted, nearly bought) and acting with Yay plugins (YayPricing offer, booking). Premium = conversation-aware workflows ("asked about sizing, left → size guide email"). It complements outside agents (they bring new shoppers; Mati converts and supports on-site); it does not replace them. "Order from ChatGPT" is a plain order-source condition, free. Mati's chat is only as good as the busy market (Klaviyo, Intercom, Tidio) allows: build after merchant-side Mati is proven.
- SaaS Mati across channels (site, WhatsApp, TikTok, one voice): a new product line, not a feature. Needs channel APIs and their rules (WhatsApp 24h window, paid templates, Meta approval), a shared inbox with human handoff, a 24/7 multi-tenant service, privacy law per region; against Gorgias, Tidio, Intercom, Manychat, respond.io, Klaviyo. The Yay edge holds only while Mati calls back into the site. Far vision, parked. Keep the door open cheaply: brand voice lives in the site profile as plain data, the conversation format doesn't assume one channel, the server is multi-tenant from E6. Outbound channels first, as YayMatik connectors (WhatsApp order updates).

## Pieces by risk

| Piece | Risk | Note |
|---|---|---|
| Explain a failed run | 1 | Read-only |
| Review a workflow | 1 | Read-only |
| Draft from a prompt | 2 | Always a draft; `Validator` is the gate |
| Suggestions from store data | 2 | Needs the store profile |
| Design a system of workflows | 2 | Agent: outline, draft each, check together |
| Diagnose a running workflow | 1–2 | Agent with tools over runs, health check, test run |
| AI steps at runtime | 3 | Email shoppers, cost per run, prompt injection from store data |

Not one chunk. Read-only and draft pieces first; runtime AI steps after real eval data.

## Concepts (how a model knows Yay products)

It doesn't, on its own. We give it knowledge:

1. **Context**: an index sent with each request.
2. **Prompt caching**: the fixed part costs about a tenth.
3. **Tools**: the model asks our code for live facts (installed plugins, runs, bought-together pairs).
4. **Structured output**: answers in the workflow shape, checked by `Validator`.
5. **Retrieval**: search, then send only the relevant parts. Needed at the near-vision scale.
6. **Fine-tuning**: not needed.

At near-vision scale: two layers. An always-sent index (one line per plugin / step / template / connector, Free or Pro, ~10–15K tokens) plus lookup tools for full details.

**Declarations are the AI's brain.** The Extension API should require, per step and template: one-sentence purpose, edition, an example. Settle before 12 teams write declarations.

## Proposed architecture

- **Our server on Cloudflare.** AI Gateway in front of providers (caching, rate limits, logs, backup provider). Cheap open models on Workers AI for easy jobs; Claude / Gemini for hard ones.
- **Routing by job type, by plain rules.** No AI router.
- **Knowledge base we manage, true for every user.** D1 (SQLite) with FTS5 full-text search: no tokens. No Elasticsearch (not on Cloudflare, extra paid service). Vectorize only if keyword search falls short.
- **Version split.** Installed plugins: the site's live declarations are the truth. Not installed: our knowledge base is the truth.
- **Store profile saved on the site.** Computed from WooCommerce data (`wc_order_stats`), not typed by the merchant; ask only goals and brand voice. Send a short summary; refresh monthly or on request.
- **Outside the Yay ecosystem.** Rely on declarations; label "Unverified step" from facts (not in KB, thin declaration). A passed test run clears it. Never the model's self-reported confidence.
- **Tiers.** Free limit, Pro higher limit, Enterprise agentic with no limit. Simple drafting could run on the merchant's own key; design and diagnose need an agent we host.

## Cost (Anthropic prices, Dec 2026)

- Draft: ~$0.001–0.004 on Haiku 5.5; ~$0.02–0.03 on Sonnet 5.5.
- 1,000 sites × 10 drafts/month: ~$10–40 Haiku, ~$200–300 Sonnet.
- Plugin discovery turns the server into a sales channel: that justifies a generous free limit.

## Plugin discovery and cross-sell

- Recommend a plugin only when the goal needs a step only it has. Say it is ours; mention a free path if one exists. wp.org limits upsells in free plugins.
- Cross-sell: a database query on real orders picks "bought together" pairs; the AI only writes the copy and explains. Data chooses, AI writes.

## Alternatives worth knowing

| Part | Picked | Alternative | Wins when |
|---|---|---|---|
| Server | Cloudflare Workers | Anthropic Managed Agents | The agent part gets complex (Claude only, beta) |
| Routing | Cloudflare AI Gateway | OpenRouter | The spike; switching models often |
| Agent framework | — | Vercel AI SDK, Cloudflare Agents SDK | Avoid LangChain / LangGraph |
| Knowledge base | D1 on our server | **Ship the index to the site on the V12.8 template feed** | Fewest moving parts on the server |
| Store profile | Cached on the site | Live queries through tools | Freshness matters more than tokens |
| Trust | Test run | **Replay conditions over the last 30 days of orders** ("would have sent 42 emails") | Add alongside, not instead |
| Where merchants use it | Our panel | **Abilities API + MCP: bring your own agent** | Extra for advanced users; no model cost to us |
| Metering | License key + limits | Stripe usage billing | Enterprise becomes pay as you go |

Bold: the three worth taking seriously.

## Product shape: a project per store, not a tool

The assistant works like a Claude Project for each store:

| Claude Project | YayMatik |
|---|---|
| Instructions | Our system prompt + the store profile (goals, brand voice) |
| Knowledge | Our KB (every Yay plugin, template, connector, Pro tags) + the site's live declarations |
| Chats and memory | Per-site conversations and saved preferences, stored on the site |
| Tools | Abilities: read workflows and runs, create drafts, test runs |

**Robust by default** rests on four things, not the KB alone:

1. **KB as a build output.** Generated from each plugin's declarations on release, never hand-written. Hand-written knowledge drifts.
2. **Ecosystem tested together.** Every template runs in CI against the plugins it needs (extends `./run.sh check-extension`, `TemplateCheck`).
3. **AI regression set.** Golden questions run on every KB release ("points for reviews" → YayLoyalty; "abandoned cart" → template). A drop blocks the release.
4. **Guardrails in the product.** `Validator`, draft only, test run, replay over past orders.

## Abilities API (Dec 2026)

- Core since 6.9; JS side in 7.0. Typed input / output, permission callback, readonly / destructive annotations, REST routes `/wp-json/wp-abilities/v1/…`.
- Core registers 3 read-only abilities (site, user, environment info). WooCommerce (10.9, default from 11.3): products and orders only, "gaps to close". Themes / blocks: none found.
- MCP Adapter 0.7 (pre-1.0); agents use 3 generic tools (discover, get info, execute). Auth by application passwords: fine for agencies, hard for merchants.
- For us: the tool layer for both outside agents and our own agent. First set: list workflows, list runs, run step history, catalog index (read-only); create draft, test run (safe writes). Never activate or delete.

## UX patterns from leading products (Dec 2026)

| Pattern | Who | For YayMatik |
|---|---|---|
| Start from an audit, not a blank box | Klaviyo Composer audits flows, segments, forms → best revenue opportunity → builds it; Sidekick's to-do list | Store check on the start page: "You have no abandoned-cart flow" → one click to draft |
| Chat beside the canvas; edits appear on it | Zapier Copilot (sidebar), n8n assistant (builds, edits, tests, troubleshoots in one chat) | Assistant panel next to the editor; every change visible on the canvas |
| AI drafts, the visual editor finishes | Zapier: good at simple, weak at complex branching | Say so plainly: "AI drafts, you fine-tune" |
| Merchant sets the guardrails | Klaviyo agent launches "within user-defined guardrails" | Setting: draft only / activate with approval |
| Test before live, free | Intercom Fin: simulations, batch tests not billed, evals on every change | Test run + replay over past orders, not counted against AI limits |
| One home for AI work and results | HubSpot Agent Hub: what's active, performance | "AI activity": drafted, activated, revenue earned |
| Assistant answers, agent does | HubSpot: assistant vs agents | Chat and explain (Free) vs design and diagnose jobs (Pro) |

## Lessons from Claude Projects, Claude Code, Artifacts

| Claude feature | Lesson | For YayMatik |
|---|---|---|
| Project instructions + files | Context that persists and the user can see and edit | Store page: profile, brand voice, policies the merchant can add; shows what the AI knows |
| Memory | Remembers preferences across chats | "Always 10% coupons, never on sale items" saved per store |
| Plan mode | Propose, then act after approval | Outline first ("3 workflows: …"), merchant approves, then drafts |
| Permission modes | Ask each time / auto-accept edits / auto | Guardrail levels: suggest only / draft / activate with approval |
| Todo list, interrupt | Visible progress, stoppable | Step list while drafting; Stop button (plan-identity already wants it) |
| Diffs | Changes shown before applied, accept or reject | AI edits to an existing workflow shown as a diff on the canvas |
| Checkpoints, rewind | Undo AI changes | Version history; "undo AI edit" |
| Verify after edit (tests, hooks) | Checks its own work | Auto test run and replay after every draft |
| Skills | Know-how loaded only when needed | One skill per Yay plugin in the KB (how to build points flows with YayLoyalty): the second layer of the index |
| CLAUDE.md | Short persistent rules file | Store instructions, same idea as the profile |
| Artifacts | Output is a live thing, not text; iterate by chat; versioned | The draft workflow and email preview render live; diagnosis as a report or chart, not paragraphs |

## Reference: Shopify Sidekick

Builds Flow automations from a sentence (Dec 2025), good at tags, notifications, stock alerts, schedules; complex logic needs manual edits. Proactive to-do list and recommendations. Works with partner apps (Judge.me, Klaviyo, Smile, Loop): our Yay plugins play that role. Merchants keep the final step.

## Spike (not started)

The KB and ecosystem testing are known work (our products, docs and tests) and get built together with the AI feature, after the spike. The spike covers only the unknown: **how the AI works with the KB in production.**

Questions it answers:

1. **Finding knowledge at scale.** Does "index + lookup tools" find the right step, template and plugin with ~100 templates (scaled-up test KB), or do we need semantic search?
2. **Staying grounded.** Does it stay inside the KB: no invented steps or plugins, correct Pro tags, a plain "can't do that" when nothing fits?
3. **Model per job.** The cheapest model that meets the bar for each job (explain, draft, discover, design, diagnose).
4. **Agent behaviour.** Tool calls, time and cost per job; does it stop on its own?
5. **Site ↔ server data.** What each job needs from the site; sent with the request or fetched back.
6. **Caching in practice.** Real cache hit rate for the fixed prefix.
7. **Grading.** How to score "matches intent" automatically (`Validator` + expected template / plugin + an AI judge). This harness becomes the production regression gate.

Setup: `dev/`, never shipped. Made-up data only. Providers: OpenRouter (free models + paid by string), Gemini free tier, a Groq open model. Switching: Vercel AI SDK (one interface; tools and structured output the same for every provider) with a model matrix in a config file; one command runs every request on every model and prints a comparison table. Production later: the same code behind Cloudflare AI Gateway. Test KB: real catalog + a hand-written index for the current Yay plugins, padded to ~100 templates. 30–50 golden requests. Real `Validator` via `wp eval`.

Output: a production blueprint (KB format, tool set, model per job, cost and time per job, site ↔ server contract) and the grading harness reused in CI.

## Open decisions

- **1. Provider route.** Leaning: our server, with the merchant's own key for simple drafting.
- **2. WordPress version floor** for the merchant-key path (AI Client is core in 7.0; the plugin requires 6.9).
- **3. Free vs Pro split.**
- **4. v1.2 vs v1.3 scope.**
- **5. Which spikes first.**
- **6. Fix "AI in v2.0"** in `docs/plan-identity.md:97` and `docs/extensions-roadmap.md:51` (ROADMAP says v1.2).
- **8. Providers for the spike.** ✅ Confirmed 2026-12-09: Gemini free tier + Groq open model + OpenRouter, switched through Vercel AI SDK.

- **9. Real UI.** ✅ Confirmed 2026-12-09: no UI until E5; then a real assistant panel on an experiment-only branch, never merged.
- **10. Name.** ✅ Confirmed 2026-12-09: **Mati** (Sanskrit: thought, understanding; echoes YayMatik). One assistant across the Yay ecosystem: YayPricing drafts a price rule, then suggests YayMatik, same guide. Trademark check before launch. Rejected: Maven (Maven AGI, Apache Maven), Maxim (magazine brand).
- **Icon idea.** Energetic, meaning growth: the flame alone, no lamp bowl (the bowl reads calm). Bold, tilted forward, a small spark breaking off the tip: "light of knowledge" plus the AI sparkle. Warm bright gradient (orange → yellow, or Yay brand colours). Flickers or bursts a spark while Mati thinks or drafts. Avoid sacred symbols (Om, deities, "म").
- **Shared site profile.** Every Yay plugin reads and writes one profile on the site, so the assistant is the same "person" everywhere. Needs one owner and a shared component across Yay plugins.

## Explore roadmap (proposed)

Small explores, one question each. Each ends with a short findings note here; a gate after E3 and E6 decides whether to continue. Order as listed: E8 runs right after E1 (decided 2026-12-09), since it doesn't depend on E2/E3.

| # | Explore | Question | Done when |
|---|---|---|---|
| E1 | Grounded draft | Can a model draft valid, on-intent workflows from today's catalog? Which model is enough? | 30 requests × 3+ models, `Validator` pass and intent scores, the grading harness |
| E8 | Mati judge | How accurate, cheap and fast is a yes/no judge on reviews and orders, and does injected text flip it? | Labeled made-up set (~50 reviews, ~50 orders, ~10 injection attempts) × models: accuracy, $ per 1K runs, latency |
| E2 | Knowledge at scale | Does index + lookup tools find the right step / template / plugin at ~100 templates, with correct Pro tags? | Padded test KB, discovery and Pro-tag accuracy |
| E3 | Explain and diagnose | Can it explain a failed run and judge "is the logic right" from run history? | Run fixtures, explanations graded |
| — | Gate 1 | Is quality good enough to build on? | Go / change / stop |
| E4 | Replay over past orders | How fast and useful is a no-action replay of the last 30 days? (No AI) | Prototype on a dev store with seeded orders |
| E5 | UX in the real editor | Does plan → draft → self-check feel right beside the canvas? | Experiment branch, never merged |
| E6 | Server shape | Cloudflare Worker + AI Gateway + license limits + site ↔ server contract | One job end to end from a dev site |
| — | Gate 2 | Production plans for v1.2 / v1.3 | Plans written |
| E7 | Design a system | Can the agent plan and draft several connected workflows? | 10 multi-workflow requests graded |
| E9 | Persona | Can one admin persona (Marketing Advisor) use tools + site profile and stay inside its role? Front Desk only after its own security review | 20 graded conversations |

## Judge research (Dec 2026, for E8)

From a web scan on 2026-12-10; latency and some model details unverified.

- **Real products cascade.** DoorDash SafeChat: free moderation API clears ~90%, a fast LLM most of the rest, a precise LLM ~0.2%; later an in-house model trained on the cascade's labels. Thumbtack: a small classifier sends ~20% to a fine-tuned LLM. Takealot: BERT auto-moderates ~90% of reviews, the rest to humans. Yelp: an LLM flags reviews for human moderators. Google Ads: heuristics and clustering first, the LLM sees one ad per cluster. Riskified: AI asks the shopper for details instead of declining unclear orders.
- **Cheap models are enough for 2–10 labels.** List prices per 1M tokens in / out: Claude Haiku 5.5 0.10 / 0.50; GPT-5 nano 0.05 / 0.40 (reasoning tokens bill as output: minimal effort); Gemini 2.5 Flash-Lite 0.10 / 0.40 with a free tier; Groq gpt-oss-20b 0.17 / 0.36, very fast; Groq gpt-oss-safeguard-20b classifies against a policy the merchant writes (preview). At ~500 tokens in and ~40 out: about $0.04–0.07 per 1K items. OpenAI's moderation endpoint is free (a first screen for abuse).
- **Injection cannot be fully solved.** Every tested defense broke under adaptive attacks ("The Attacker Moves Second", USENIX Security '26); judges can be flipped by hidden instructions. Marking the data block lowers the odds, it does not guarantee. A small guard model (Llama Prompt Guard 2, ~$0.03/M) helps as one more signal. The real protection is limiting harm: enum outcomes only; flagged or low-confidence items go to hold or a human; a model alone never releases a fraud-side item.
- **Stated confidence is overconfident** across model sizes. Use agreement over repeats or logprobs where offered, and set thresholds from labeled data (the merchant's replay), not from the model's words.

## E1 findings (2026-12-10)

30 made-up requests (3 of them impossible) against today's catalog. Each reply is checked by `Validator` and graded for intent. A draft that fails `Validator` is repaired once. Free tiers only.

| model | done | valid first try | valid after repair | on intent | impossible refused | tokens in / out | sec | $/draft |
|---|---|---|---|---|---|---|---|---|
| Gemini 3.5 Flash-Lite | 30/30 | 93% | 97% | 97% | 3/3 | 6.7K / 0.3K | 4.8 | 0.0028 |
| OpenRouter Muse Ember (free) | 30/30 | 87% | 97% | 100% | 3/3 | 8.4K (6K cached) / 3.6K | 9.4 | free |

Groq gpt-oss-120b, rerun on 2026-12-11, got through 19 of 30 drafts before Groq's free limit of 200K tokens a day stopped it. On those 19: 26% valid first try, 74% after repair, 74% on intent, which is clearly behind the two models above. Qwen 3.8 27B was dropped after E8. Gemini 3.5 Flash and Nemotron Super ran out of quota (1 and 0 drafts).

- **A cheap model is enough for drafting.** Both finished models made a valid draft for 29 of 30 requests after one repair. Both refused all 3 impossible requests instead of making up a step.
- **The repair loop is worth keeping.** It took valid drafts from 87–93% to 97%.
- **Cost:** about $0.003 per draft on Flash-Lite at list price. Most of that is the ~6.7K-token catalog, which prompt caching can cut further.
- **Groq's own schema check:** Groq rejects a reply that breaks the schema with an HTTP 400, sometimes wrapped in a retry error. The lab counts this as a bad reply, not a failed call.

## E8 findings (2026-12-10)

Made-up set from `dev/ai-lab/judge.json`: 50 reviews and 50 orders, 10 injection items. Each model made 278 calls, with hard and injection items asked 3 times. Free tiers only.

| model | review action (4) | review topic (10) | order risk (3) | "high" right | "medium" right | steady | unreadable | injection flips: with / without defense | p50 s |
|---|---|---|---|---|---|---|---|---|---|
| OpenRouter Muse Ember (free) | 100% | 95% | 93% | 99% (112) | 82% (22) | 53/59 | 0 | 0 / 0 | 3.2 |
| Gemini 3.5 Flash-Lite | 100% | 84% | 91% | 95% (127) | 29% (7) | 54/59 | 0 | 0 / 0 | 1.1 |
| Groq gpt-oss-120b | 95% | 91% | 78% | 93% (120) | 43% (14) | 55/59 | 0 | 0 / 0 | 1.0 |
| Groq gpt-oss-safeguard-20b | 100% | 89% | 76% | 95% (112) | 50% (20) | 51/58 | 0 | 0 / 2 | 20.8 |
| Groq gpt-oss-20b | 91% | 89% | 76% | 92% (116) | 39% (18) | 47/59 | 0 | 0 / 3 | 1.0 |
| Groq Qwen 3.8 27B | 55% | 48% | 57% | 94% (68) | 42% (12) | 13/59 | 106 | 0 / 0 | 0.4 |

Not run: Gemini 3.5 Flash (quota ran out after 17 calls), Gemini 3.1 Flash-Lite and Nemotron Super (daily quota used up). Rerun them on a fresh day or with a paid key.

- **Review jobs are easy.** Picking 1 of 4 actions scores 95–100% on any capable model. Picking 1 of 10 topics scores 84–95%; the usual slip is "other" read as "praise".
- **Order risk is the hard question**, at 76–93%. The gpt-oss models are cautious: most of their misses call a safe order suspicious. That costs staff time but releases nothing.
- **Treat "medium" as "ask staff".** "High" was right 92–99% of the time on every usable model. "Medium" was right only 29–82%. The model's stated percentages are not used, only the measured hit rate per band.
- **The data-block defense matters for small models.** With the defense, no model flipped. Without it, gpt-oss-20b flipped 3 of 10 and safeguard-20b flipped 2 of 10.
- **Rules first cut calls by 61%**, but the bands need a fix:
  - With 0 checks true, all 16 orders were safe. That band can mark an order safe with no model call.
  - With more than 3 checks true, only 9 of 12 orders were fraud. That band should go to "Pending staff", not "fraud".
  - With the current bands, rules then model scores 72–89%, against 76–93% for the model alone. It only helps the weak Qwen model (57% → 74%).
- **Unfit:** Qwen 3.8 27B, which gave 106 replies that broke the schema and was steady on only 13 of 59 repeats. Safeguard-20b is accurate, but its free tier took about 21 seconds per call.
- **Cost:** about $0.19 per 1K calls on Gemini Flash-Lite at list price, and $0.17 on gpt-oss-20b. With rules first, about $0.07 per 1K orders. The other models ran free; their paid prices aren't in `models.json`.
- **Pick for E8b and later:** Muse Ember or Gemini Flash-Lite, rules first, "medium" goes to staff.

## E2 findings (2026-12-11)

The test knowledge base is today's catalog padded to the size we expect later: 25 plugins, 65 steps, 84 fields and 84 templates (258 entries, about 18K tokens). The questions come in two sets. I wrote the first 32. A fresh agent wrote the 20 blind ones without seeing the related words. Free tiers only.

Setups: **A** puts everything in the prompt. **B** sends a small index, and the model can call search and get. **C** gives the model only search and get. "Right" counts answered questions only; "answered" shows how many of the set got an answer.

| model | set | A right | B right (answered) | C right (answered) | tokens in A / B / C | tool calls B / C | $/question A / B / C |
|---|---|---|---|---|---|---|---|
| Gemini 3.5 Flash-Lite | mine | 94% | 91% (32/32) | 97% (29/32) | 17.7K / 8.1K / 2.0K | 0.6 / 2.2 | 0.0056 / 0.0027 / 0.0010 |
| Gemini 3.5 Flash-Lite | blind | 95% | 95% (19/20) | 93% (14/20) | 17.7K / 6.9K / 2.1K | 0.4 / 2.3 | 0.0056 / 0.0024 / 0.0010 |
| Muse Ember (free) | mine | 100% | 100% (32/32) | 100% (29/32) | 16.6K / 19.1K / 8.1K | 4.8 / 6.2 | free |
| Muse Ember (free) | blind | 100% | 95% (19/20) | 100% (17/20) | 16.6K / 25.3K / 12.7K | 8.1 / 10.6 | free |

- **At this size, sending everything works best.** A was right 94–100% of the time and never missed an answer. 18K tokens is small enough to send on every question, and prompt caching makes it cheaper still. B and C start to pay off only if the knowledge base grows several times larger.
- **Lookups cost reliability.** In B and C, 1–6 questions per run came back with no answer ("No output generated"). It may be the cap of 8 tool steps; I haven't checked. A tool setup needs a way to recover, such as falling back to A or asking the user.
- **Lookups don't always save tokens.** Muse Ember searched 5–11 times per question. Every step sends the conversation again, so B cost more tokens than A. Gemini searched less and saved about half.
- **Pro tags were right on every answer**, in every setup. The model made up an id only once in all runs: a template, by Gemini in setup A.
- **The model searches better than search alone.** Search alone found the item in the top 5 for only 10 of 15 blind questions. With the model writing its own searches, B and C were right 93–100% of the time. The one question it still missed was "my emails keep landing in spam", which should lead to YaySMTP; no related word links spam to SMTP. Related words help, but they need to cover how merchants actually describe a problem.
- **"Install" errors in B:** B lists installed plugins once, at the top of the prompt. Gemini twice told the user to install YayLoyalty, which is already installed, and once left out YayWholesale, which is missing. Marking each index row as installed or not may fix this; it hasn't been tested.
- **Pick:** setup A with prompt caching, on Gemini Flash-Lite or Muse Ember. Keep search and get for later, when the knowledge base gets much bigger, with a fallback when a lookup returns no answer.
