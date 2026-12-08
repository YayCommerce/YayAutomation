# Plan: Comments in shipped code stand alone

## Goal
Every comment in `includes/` reads as a finished sentence to someone who has only the plugin zip, or only the PHPStan stubs a product repo gets (`stubs/yaymatik-extension-api.php`). No comment points to a repo doc they don't have.

## Approach
- **Public API docblocks** (`includes/Extension/`: `YayMatik.php`, `Registrar.php`, `Module.php`, `Step.php`, `CustomerView.php`, `CartView.php`): product teams read these in their IDE through the stubs. Each class and method docblock says what it is and what it returns, in complete sentences, with no clipped phrasing. For example `YayMatik.php:8` "The Extension API version, independent of the plugin's (docs/extension-api.md)." becomes "Version of the YayMatik Extension API. It changes only when the API changes, separately from the plugin version." Keep them one line where one line is enough (CLAUDE.md docblock rule).
- **Repo-doc pointers:** drop the `(docs/…md §…)` part of all 19 comments that have one (`grep -rn "docs/[a-zA-Z-]*\.md" includes`), keeping the rest of each comment. Where the comment only made sense with the doc, say the point in a few words instead:
  - `includes/Extension/`: `Module.php:42`, `:52`, `:62`; `Step.php:6`; `YayMatik.php:8`, `:17`;
  - `includes/Workflow/Extension/`: `Health/StepIndex.php:16`; `Register/Declaration.php:18`, `:193`, `:217`; `Register/ExtensionAction.php:14`; `Register/ExtensionTrigger.php:12`; `Register/ExtensionEmailAction.php:21`; `Register/ExtensionDataItem.php:10`; `Register/FieldAdapter.php:18`; `Register/TemplateCheck.php:17`;
  - elsewhere: `Workflow/Core/Runtime/Executor.php:301`, `Workflow/Core/Definition/Catalog.php:76`, `Engine/API/RestAPI.php:173`.
- **Rule:** the "Code comments" line in `.claude/CLAUDE.md` gains "no repo-doc paths in shipped code (`includes/`, `apps/`)", with no net growth: tighten the same line.
- `./run.sh extension-stubs` regenerates the stubs from the new docblocks; `StubsTest` fails until it does.

## Checkpoints
1. ✅ **Comments and rule** (4aa0caf) — Risk: 1 — the grep above finds nothing in `includes/`; every docblock in `includes/Extension/` is a complete sentence with no repo path; stubs regenerated; `pnpm test:php` and `pnpm test:php:lite` pass; `pnpm lint:php` clean on the changed files.

## Out of Scope
- Behaviour, names and signatures: the public API was just renamed (D35 in `docs/extensions-roadmap.md`); `SurfaceTest` must not change.
- Comments in `dev/`, `tests/` and `docs/`: not shipped.
- The admin app (`apps/`): only if the grep finds a repo-doc path there.

## Deviations
- The grep found 20 comments in `includes/` (`Run/RefMap.php` and `YayMatik.php:38` were not listed) and 2 in `apps/` (`types/localize.d.ts`, `useEditorChannel.ts`); all fixed.
- `.claude/CLAUDE.md` not changed: the task said "CLAUDE.md unchanged" and the edit was blocked. The rule line waits for Jack.

## Decisions
- Shipped comments carry no repo-doc paths; public API docblocks stand alone (decided in Review ecosystem foundation, PR #58) — confirmed

## Meta
- Dev: Jack
- Target branch: feature/v11-shipped-comments
- Base branch: develop
