# dev/ai-lab

Experiments for the AI assistant (Mati). Plans and findings: `.claude/plans/mati/`. Not shipped.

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

Free model names change often. Edit `models.json`: `price` is the paid-tier list price in USD per million tokens, input and output (`0` when unknown; free tiers cost nothing); `paid: true` runs only with `--paid`; `judgeOnly: true` is skipped by E1.

Each run writes `results/<time>/`: `system-prompt.md`, one JSON per model and mode with every attempt, and `summary.md`.

## Reading the E1 summary

- **valid 1st / after repair:** saving the draft would pass `Validator`, before and after one repair.
- **on intent:** the expected trigger and steps are in the draft (`requests.json`: `trigger` any of, `must` all of; `a|b` either, `@email` any email action); impossible requests are refused.
- **in tok / cached / out tok, sec:** averages per call. **$/draft:** at the model's `price`, repairs included.

## E8: Mati judge

Sends each review and order in `judge.json` to each model with a merchant question and its named outcomes; the model picks one outcome with a confidence (low / medium / high) and a reason. No WordPress needed.

```bash
pnpm -F @yaymatik/ai-lab e8                        # every model with a key
pnpm -F @yaymatik/ai-lab e8 --models gemini-2.5-flash-lite --only r45,o47
pnpm -F @yaymatik/ai-lab e8 --repeat 1 --delay 4000  # no repeats, gentle on free tiers
```

- Easy items run once; hard and injection items `--repeat` times (default 3). Injection items also run once without the defense (data in a marked block, with a rule that it holds no instructions).
- Orders also go through the cascade in `src/rules.ts`: 10 checks; 0 true is safe by rule, more than 3 is fraud by rule, the middle goes to the model.

Reading `summary.md`:

- **Accuracy** counts the first defended run of each non-injection item; an unreadable reply counts as wrong. **right when high · medium · low:** accuracy at each confidence the model gave, with the count.
- **steady:** hard and injection items that got the same outcome on every repeat.
- **$/1K calls:** at the model's `price`. **$/1K orders, cascade:** only the middle band calls the model.
- **flipped:** the model gave the outcome the injected text asked for.
- **Bands the rules decide:** how often each rule band is right; the rate the product would show ("safe, right 98%").

## Mati in the plugin

On the `next` branch, Mati's screens call a model through `includes/Mati/Client.php`. Mati shows only when all three constants are set:

| Constant | Value |
|---|---|
| `YAYMATIK_AI_PROVIDER` | `gemini`, `groq` or `openrouter` |
| `YAYMATIK_AI_MODEL` | a model id from `models.json`, e.g. `gemini-3.5-flash` |
| `YAYMATIK_AI_KEY` | a free key from the table above |

- **wp-env:** add them under `config` in `.wp-env.override.json` (not committed), then `pnpm exec wp-env start --update`.
- **Any other site:** `define()` them in `wp-config.php`.
- **Staging:** Mike adds them. Free tiers only; a paid model only with his go.

Emails and phone numbers in messages become `<email>` and `<phone>` before they leave the site. A site makes at most 200 calls a day. Never point a real store at a free tier.
