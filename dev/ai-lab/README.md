# dev/ai-lab

Experiments for the AI assistant (Mati). Plans and findings: `.claude/plans/ai/`. Not shipped.

## E1: draft a workflow from a request

Sends each request in `requests.json` to each model in `models.json` with the site's real catalog as the system prompt, checks every draft with the real `Validator` through wp-cli, and sends the issues back once for a repair.

```bash
pnpm -F @yaymatik/ai-lab e1                       # every model with a key, schema mode
pnpm -F @yaymatik/ai-lab e1 --mode both           # schema and plain JSON
pnpm -F @yaymatik/ai-lab e1 --models gemini-flash --only t01,c02
pnpm -F @yaymatik/ai-lab e1 --paid                # also the paid reference models
pnpm -F @yaymatik/ai-lab e1 --delay 4000          # ms between calls, for strict free-tier limits
```

Needs `wp` working on the local site, with the `dev/ecosystem` scaffolds loaded (dev mode), so the Yay plugins' steps are in the catalog.

Keys go in `dev/.env.local` (personal, not committed); a model whose key is missing is skipped:

| Provider | Key | Free key |
|---|---|---|
| Google Gemini | `GOOGLE_GENERATIVE_AI_API_KEY` | aistudio.google.com |
| Groq | `GROQ_API_KEY` | console.groq.com |
| OpenRouter | `OPENROUTER_API_KEY` | openrouter.ai (`:free` models) |

Free tiers may use prompts to train their models: requests here are made up, never store data.

Free model names change often. Edit `models.json` (`price` is USD per million tokens, input and output; `paid: true` runs only with `--paid`).

Each run writes `results/<time>/`: `system-prompt.md`, one JSON per model and mode with every attempt, and `summary.md`.

## Reading the summary

- **valid 1st / after repair:** saving the draft would pass `Validator`, before and after one repair.
- **on intent:** the expected trigger and steps are in the draft (`requests.json`: `trigger` any of, `must` all of; `a|b` either, `@email` any email action); impossible requests are refused.
- **in tok / cached / out tok, sec:** averages per call. **$/draft:** at the model's `price`, repairs included.
