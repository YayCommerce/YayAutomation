# Plan: Hand the scaffolds to the product teams

## Goal
Each product team builds its real extension in its own repo from the scaffold files, which stay in YayMatik as the reference.

## Approach
Words as in `docs/extensions-roadmap.md` (D9, D21, D22, D27, D28, D36). Runs after activation-missing-plugin and yaymagic-live-preview.

- **Scaffolds stay** in `dev/ecosystem/` as they are: the working example, and `check-ecosystem`'s fallback when a product isn't installed. No PRs into the product repos.
- **`dev/ecosystem/README.md` › For a product team:** check out both repos; in `wp-config.php` set `YAYMATIK_IS_DEVELOPMENT` and `YAYMATIK_DEV_ECOSYSTEM_OFF` with your product; copy `<Product>_YayMatik.php` under your namespace and text domain; write the real adapter in place of the fake one (the fake is the reference); keep the `is_test()` and `key()` rules; run `wp yaymatik extension check` with the PHPStan stubs and `./run.sh check-ecosystem --wp-env` with the product installed. A checklist per product from the roadmap's "Extension adds" column.
- **Editor starter pack (D36)** in `dev/ecosystem/yaymagic/`: `INTEGRATION.md` (adapter callbacks, embed page, tags as atomic tokens, live preview, saving, testing) and `bridge.ts` (a React hook for postMessage v1 with core's checks, `preview` included). YayMail's README points to it.
- `docs/extensions-roadmap.md`: D13 and D25 amended.

## Checkpoints
1. README section, starter pack, roadmap amendments — Risk: 1 — `bridge.ts` typechecks; the README's steps work on wp-env with a scaffold turned off by the constant.

## Out of Scope
- The real adapters and their releases: each product team.
- Cross-repo CI.

## Decisions
Confirmed: D9, D21, D22, D27, D28, D36.
- P3.1 Scaffolds stay in YayMatik; each team copies the files and builds its adapter. No companion PRs. Amends D13 (YayMatik copied them in) and D25 (scaffolds lived only until copy-scaffolds) — confirmed
- P3.2 A product dev turns its scaffold off with `YAYMATIK_DEV_ECOSYSTEM_OFF` in `wp-config.php`, not by editing `load.php` (a tracked file) — confirmed
- P3.3 The starter pack lives only in `yaymagic/`; YayMail's scaffold has no editor page and points to it — confirmed

## Meta
- Target branch: review/a-1
- Base branch: develop
