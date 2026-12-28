---
description: Build an agreed plan checkpoint by checkpoint, reviewing each by its risk, then open one PR. Runs attended or unattended.
---

# /wdev

Build a saved plan. Read `.claude/docs/context-dev-convention.md`. If `.claude/local/wdev.md` exists, it is this dev's own way of working: apply it on top.

1. **Plan.** Read `.claude/plans/<area>/<slug>.md` (named, or the one matching the task). None: `/wplan` first.
2. **Branch.** Never commit to `develop` or `main`. Use the plan's Meta, else `feature/…`, `fix/…`, `refactor/…`.
3. **Each checkpoint:** build it; `pnpm build`; look at UI changes in the browser yourself; delete any symbol you added that has no caller; review by risk: 1 `/code-review low`, 2 `medium`, 3 `high`. Fix findings or note why not, then go on without asking.
4. **Stop only** when a check fails and the fix isn't clear, a step can't be undone, or a high-stake decision is open. Low stake: take the recommendation and write it to the plan's `## Decisions` as `confirmed (auto)`. Unattended (Meta `Unattended: yes`, or started by another session): never wait in the window; commit, push, and report the open in `/wdecide` form.
5. **Done.** One PR to the plan's base branch; a plan that also changes other plugins gets one PR per repo on the same branch name, this one last and listing them. Check CI and fix failures. Report the PR, what was checked, and what wasn't.
