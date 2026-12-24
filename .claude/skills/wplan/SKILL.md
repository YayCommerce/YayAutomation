---
description: Plan work before building it — research, settle decisions, write the plan (and a screen draft for UI), confirm once. One task or a whole batch. Writes no production code.
---

# /wplan

Plan only: no production code. Read `.claude/docs/context-dev-convention.md`. If `.claude/local/wplan.md` exists, it is this dev's own way of working: apply it on top.

How much to plan at once is the dev's choice: one task, a few rows, or a whole version.

1. **Research first.** Read the code, `.claude/docs/` and the plans the work touches. Ask only what research can't answer.
2. **Decide.** Put open decisions in one `/wdecide` list, each with a recommendation.
3. **Screen draft** (UI work, when the dev wants one): a throwaway route built from the app's own components, on an `explore/…` branch that is never merged. The plan names it.
4. **Write each plan** to `.claude/plans/<area>/<slug>.md` (areas: `.claude/plans/README.md`; a private plan: `.claude/local/plans/`):

```markdown
# Plan: <title>

## Goal
## Approach
## Checkpoints
1. <name> — Risk: 1|2|3 — <what it delivers, how to test it>
## Out of Scope
## Decisions
## Meta
- Target branch: feature/<area>-<slug>
- Base branch: develop
```

One checkpoint unless the work is large and risky. Risk: **1** code or UI only · **2** feature logic · **3** data, security, hard to reverse.

5. **Confirm once** for every plan of this session, then commit them: `plan <area>/<slug>`. Then start `/wdev`, or stop so other sessions build them: the dev's call.
