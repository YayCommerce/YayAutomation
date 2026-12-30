# Next branch board

Goal: put work that v1.1 won't ship on staging early, so other teams can give UX feedback, without touching what v1.1 ships. It holds work we don't yet know how to add (today: YayMatik for AI assistants) and a first Mati starting point for Jack's v1.2.

Mike owns the board. Jack owns Mati from v1.2: the Mati parts here are a starting point, and the MT rows stay drafts until Jack confirms them.

## Where work goes
- **Same as an existing connector** (a pasted token, a step shape we have): normal dev into develop.
- **Different but additive**: rows in `connectors/connectors-roadmap.md` (lane Additive), for Dylan, into develop.
- **Completely different, or Mati**: the `next` branch, as listed below.

## Branch
- `next` is cut from develop (done Dec 24). Each part is its own PR into `next`.
- After every merge into develop, develop is merged into `next`. Conflicts are fixed on `next`.
- Nothing from `next` goes into develop before v1.1 ships. After that, each part gets its own PR into develop, or is dropped by not merging it.
- A part hooks in only by adding a step, app, route or menu item. A change to core goes to develop as its own small PR (decision 69).
- Staging: `./run.sh deploy` deploys the branch you have checked out. Staging runs `next` (decision 67).

## Parts

### 1. AI provider for dev (Mati base): [plan](../../mati/dev-provider.md)
- A developer picks a provider, model and key; Mati's PHP calls it through one OpenAI-compatible client. Gemini, Groq and OpenRouter all accept that format, the same providers `dev/ai-lab` uses.
- Setup: wp-config constants (decision 71). The code lives only on `next`, so staging works without dev mode and no develop build has it. The setup doc is a section in `dev/ai-lab/README.md`.
- Keys never go in the repo. On staging, Mike adds the key.
- Free tiers may train on prompts. Staging holds fake data only, so this is fine there; never point a real store at a free tier.
- Out: the real v1.2 route (our server or the owner's own key), the server (MT6), metering (MT7). Those are Jack's decisions.

### 2. First Mati screens (decision 72): [plan](../../mati/first-screens.md)
- Every Mati button goes where it will live (table in the plan); the others open a "Coming with Mati" card that says what it will do.
- **Explain this failure** (MT1): a button on a failed run. It sends the run's steps, the error and the workflow, and shows a plain-words reason and what to try. Read-only.
- **Draft from a prompt** (MT3): the owner describes a workflow; Mati returns a draft that `Validator` checks, repaired once if needed (the E1 approach), and opens it in the editor as a draft. Never active.
- Mati knows the catalog the way E1 sent it: the whole catalog in the system prompt.
- Feedback comes from talking with the other team, not from votes in the app: is the button where you look, is the answer useful, does the draft look like what you asked for, what did you expect instead.
- Out: the welcome screen (MT4), suggestions from store data (MT8), the judge step (MT11), Front Desk.

### 3. Provider on staging (decision 73)
- Free tiers only (Gemini Flash free, a Groq model). A paid model only with Mike's go.

### 4. YayMatik for AI assistants (CN23): [plan](../../connectors/ai-assistants-explore.md)
- Explore only: expose "list workflows, run one, read runs" through WordPress Abilities or MCP, so Claude or another assistant can use YayMatik. The deliverable is a findings note, not a feature.

## Order
1, then 3, then 2 (the screens need the provider). 4 any time.

## Status (Dec 30)
- `next` is up to date with develop (#116, #117).
- dev-provider merged (#122). first-screens: every Mati button placed; Explain and Describe work. Next: provider on staging (73).
- Brevo and Twilio SMS (#110) are on staging with seeded demo data (#111), waiting for Mike's real-account test. Decision 79 (marketing-text consent) is open in `connectors/brevo-twilio.md`.

## Decisions
- 66 One long-lived `next` branch, with the lanes above. — confirmed
- 67 Staging runs `next`, with a final check on a develop deploy before the v1.1 release. — confirmed
- 69 A part hooks in only by adding; core changes go to develop as their own PR. — confirmed
- 70 Decide the sign-in relay server before any sign-in app. — open, no app needs it now (75)
- 71 Dev AI provider through wp-config constants; the code lives only on `next`. — confirmed
- 72 All Mati entry points placed; Explain this failure and Draft from a prompt work first. — confirmed
- 73 Free tiers only on staging (Gemini Flash first); paid with Mike's go. — confirmed
- 75 Google Sheets by a service account, lane Additive, out of `next`. — confirmed
