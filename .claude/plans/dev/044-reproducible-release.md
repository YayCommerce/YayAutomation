# Plan 044 — Reproducible release builds

## Goal

`./run.sh release` builds the same zip from the same commit, any day.

Today it can't. `composer.lock` is gitignored (`.gitignore:15`), and `dev/scripts/release.sh` calls `./vendor/bin/yaycommerce-prerelease` in its in-place (legacy) mode. That mode runs `composer update yaycommerce/admin-shell` (latest) and `composer require --dev humbug/php-scoper thecodingmachine/safe` (latest, no constraint), which also rewrites the shipped `composer.json`. A rebuild of 330f473 on 2026-12-08 pulled admin-shell 2.15.0 and `safe ^3.5`. The submitted zips have 2.14.0 and `^3.4`, and the build failed check-wporg rule 5 (readme names admin-shell 2.14.0).

Reference: tag `v1.0.0-wporg-r2` (330f473), submitted zips in `/Users/imac/yaymatik-submitted/`, worktree `~/yaymatik-release-1.0` on `release/1.0`.

## Approach

Two parts, on two branches.

**A. `release/1.0` (only when a WordPress.org fix is needed).** Pin admin-shell `2.14.0` and `thecodingmachine/safe ^3.4` so a plain `./run.sh release` (and `release pro`) rebuilds the submitted zips. Then apply the wp.org fix on top.

**B. `develop`.** Track `composer.lock`. Run `yaycommerce-prerelease --stage <dir>` in `release.sh`, so the release scopes the admin-shell already installed and never runs `composer update` or `composer require`. Pin `humbug/php-scoper` and `thecodingmachine/safe` in `require-dev`. Upgrading admin-shell becomes an explicit step: `composer update yaycommerce/admin-shell`, rerun the `free-admin-shell.php` patches, run `check-lite-zip.sh` and check-wporg, then update the version in the readme.

## Checkpoints

### Part A — release/1.0

- **A1 — Pin and rebuild.** Pin admin-shell 2.14.0 and safe ^3.4 (exact mechanism: commit a lock, or a constraint plus a prerelease that doesn't upgrade, whichever is the smaller change). `./run.sh setup && ./run.sh release && ./run.sh release pro` in the worktree.
- **A2 — Prove it.** Unzip the built zips and the submitted zips into separate empty folders, then run `diff -rq` for Lite and for Pro. The diff includes the built JS/CSS (`assets/dist`) and `vendor-prefixed/`. Allowed differences: .pot creation date and `#:` lines, timestamps and file order, composer autoload hash names. Anything else stops the plan. `./run.sh check-wporg` on the rebuilt Lite zip passes.
- **A3 — The wp.org fix**, on top of A1, as its own plan.

### Part B — develop

- ✅ **B1 — Track the lock.** (1e710c5, fix 9e99cb3) Remove `composer.lock` from `.gitignore` and commit the lock. Pin `humbug/php-scoper` and `thecodingmachine/safe` in `require-dev`.
- ⏳ **B2 — Staged prerelease.** Open, not done in this PR: `release.sh` keeps the in-place prerelease call. B2 is the real fix for the php-scoper and safe versions. `release.sh` calls `yaycommerce-prerelease --stage`, then builds and dumps the autoloader inside the staging folder. The checkout's `composer.json` and `vendor/` are unchanged after a release (`git status` clean).
- ✅ **B3 — Explicit upgrade step.** (e436a1c) A dev script (or documented command) that upgrades admin-shell, reruns the free-admin-shell patches, `check-lite-zip.sh` and check-wporg, and updates the readme's admin-shell version. Docs: `.claude/docs/ops-release.md`.
- ✅ **B4 — Prove it.** Same day only, see Results. Two release builds of the same commit, a day apart or with a cleared composer cache, give byte-identical zips apart from the allowed differences in A2.

## Out of Scope

- Upgrading admin-shell to 2.15.0 (a separate step after B3, through the new upgrade path).
- Changes to the admin-shell package or its `yaycommerce-prerelease` script.
- Other Yay plugins' release scripts.
- Pushing `release/1.0` or the tag (Jack pushes by hand).

## Open question (Jack)

Do other Yay plugins rely on the in-place mode of `yaycommerce-prerelease`, i.e. is changing `release.sh`'s prerelease call ours to decide? `release.sh` is this repo's own script, but its shape follows the shared admin-shell contract. Ask the admin-shell owner before B2.

## Results

Part B without B2 (branch `chore/044-reproducible-release`):

- Pins: admin-shell `2.14.0`, `humbug/php-scoper` `0.18.20`, `thecodingmachine/safe` `3.4.0`, `composer.lock` committed.
- The prerelease used (printed by `release.sh`, every build): admin-shell v2.14.0, php-scoper 0.18.20, safe v3.5.0. Its `composer require` without a constraint still moves safe to the latest; only B2 stops that.
- B4: two builds of 9e99cb3 in a row (Lite + Pro, composer cache cleared before each). `diff -rq` of the unzipped zips: only `languages/yaymatik-automation-for-woocommerce.pot` differs, and only in `POT-Creation-Date`. `vendor-prefixed/` identical in both editions, and identical to two earlier builds of 1e710c5. Both zips' `composer.json` is byte-identical to `git show HEAD:composer.json`. `git status` clean after each build. Builds of different commits also differ in `vendor/composer/installed.php`, which records the root package's commit.
- Same day only. The prerelease's `composer require … --with-all-dependencies` also moves php-scoper's dependencies (`nikic/php-parser`, `jetbrains/phpstorm-stubs`, `symfony/*`) to the latest on the day, so `vendor-prefixed/` can still change between days on the same commit. B2 fixes this.

## Deviations

- B1: the in-place prerelease rewrites `composer.json` and `composer.lock` (safe `^3.5`), which defeats the pins without B2. Jack chose a wrapper: `release.sh` backs both files up, prints the versions the prerelease resolved, restores them and runs `composer install --no-dev` before packaging; the EXIT trap restores them on failure. The prerelease call itself is unchanged.
- Review: the first lock, resolved on PHP 8.3, held `fidry/filesystem` 1.3.0 (`php ^8.3`), so `./run.sh setup` would fail on PHP 8.2. `config.platform.php` is `8.2` (php-scoper 0.18.20's own minimum) and the lock was re-resolved (9e99cb3). The EXIT trap also reruns `composer install` after restoring the files, so a failed prerelease doesn't leave `vendor/` on the versions it moved to.
- Commit subjects use `plan dev/044 B1` instead of `plan 044 CPn`: this plan names its checkpoints B1–B4.
- `.gitignore`: the `!/dev/tools/*/composer.lock` negation and its comment went with the `composer.lock` line.
