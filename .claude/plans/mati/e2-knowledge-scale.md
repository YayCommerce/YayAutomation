# Plan: E2 Knowledge at scale

## Goal
Find out whether Mati finds the right step, template, plugin and connector, with correct Pro and installed tags and no made-up ids, at near-vision scale (~100 templates, 12 extensions, 10 connectors); and whether a short index plus lookups beats sending everything.

## Approach
- **Where:** `dev/ai-lab`, new command `e2`; reuses `models.ts` and the run helpers.
- **Test knowledge base (`kb.json`), built by a script:**
  - The real catalog: steps, templates, data fields, Pro tags from `ProCatalog`, plugins.
  - Padding to the near vision: 6 plausible future Yay extensions with made-up steps, 10 connectors to real services with made-up steps, ~85 one-line templates, each with edition (Free / Pro) and plugin.
  - Every entry has the same declaration shape: purpose, edition, plugin, example, related words.
- **Test site profile:** some plugins installed, some not ("installed: the site is the truth; not installed: the knowledge base is").
- **Search:** SQLite FTS5 through `node:sqlite` (the D1 engine), porter stemming. Columns: name and purpose count fully, related words count less, so a related-word match still shows but ranks lower. Typo-tolerant matching only if the search test needs it.
- **Three setups:** A everything in the prompt (~100K+ tokens; a model that cannot fit it is a finding); B index (one line per item, ~10–15K tokens) + tools `search`, `get_step`, `get_template`, `get_plugin`; C tools only.
- **~30 discovery questions** with known answers: find a step, find a template, discover a plugin (installed or not), is it Pro, does not exist (honest no), needs two plugins, merchant words with no shared keyword ("revenue trending down").
- **Answer as data:** items (type + id), Pro needed, plugins to install, exists, a short message.
- **Grading, no AI:**
  - Search alone: is the right item in the top 5 for each question (no model; cheap, repeatable, fit for CI).
  - Mati: right items, Pro and install calls, made-up ids, honest "doesn't exist", tool calls, tokens, time, cost per question, per setup.
- **Models:** the 2–3 best E1 models that support tool calls, picked after the E1 results.
- **Findings** go to `.claude/plans/mati/README.md` under E2: which setup, index size, search hit rate, made-up id rate, Pro accuracy, cost per question.

## Checkpoints
1. Knowledge base, questions, search test, three setups, run, findings — Risk: 1 — Test: search test passes on its own; run on the chosen models; write findings.

## Out of Scope
- Drafting from this knowledge base (E1 drafts; E7 designs systems).
- The real server or D1 (E6).
- Cross-sell from order data.
- Any change in `includes/` or `apps/`.
- Vector search: only if the search test shows keyword + related words fall short.

## Decisions
- 1: padding is plausible future Yay extensions with made-up steps, real services for connectors, ~85 one-line templates. Confirmed 2026-12-10.
- 2: three setups: everything, index + lookups, lookups only. Confirmed 2026-12-10.
- 3: SQLite FTS5 via `node:sqlite`, porter stemming. Confirmed 2026-12-10.
- 4: models picked after E1 results; data built now. Confirmed 2026-12-10.
- 5: same branch `explore/ai-lab`; the E1 + E8 PR first. Confirmed 2026-12-10.
- Related words per entry, in a lower-weight search column; a search-only test with no model. From the user, 2026-12-10.

## Meta
- Target branch: explore/ai-lab
- Base branch: develop
