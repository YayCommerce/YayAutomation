# Ops: Release

Use `/wdist`.

- Zip: `./run.sh release` (`dev/scripts/release.sh`) → `release/yaymatik-automation-for-woocommerce.zip` (free: the folder is the WordPress.org slug, `WPORG_SLUG` in `dev/scripts/lib/wporg.sh`, which is also the text domain of both editions; the main file stays `yaymatik.php`; `.distignore` leaves out `includes/Pro/`; `release.sh` removes admin-shell's `src/License`, then `dev/scripts/lib/free-admin-shell.php` strips the rest of its license code (Licenses page, views, assets, registry and bridges, Go Pro and Support links, the Licenses redirect, its comments), joins the shell election and the AJAX guard as `0.0.1` so any full copy from another Yay plugin wins and draws the Licenses page, and replaces the Recommended Plugins installer (nonce, then capability; installs only a slug from its own list from WordPress.org, answers only its own page via `shell=wporg`); exact-text patches fail the build when admin-shell changes under them. `rename-text-domain.php` then gives admin-shell's strings the slug's domain. Both editions get the ABSPATH guard in every admin-shell file.) `composer.json` ships beside `vendor/`. `languages/yaymatik-automation-for-woocommerce.pot` is made from the built files into the zip (`wp i18n make-pot`, so wp-cli is needed); `pnpm makepot` updates the committed copy. The free build bundles the JS with `YAYMATIK_EDITION=lite`, then `dev/scripts/lib/check-lite-zip.sh` fails it if the zip holds `includes/Pro`, a Pro step or template id, or `yaymatik-pro` (the checkout gets the Pro bundle back afterwards), and `dev/scripts/check-wporg.sh` if it breaks a WordPress.org rule (text domain, words, edition limits, nonces, license and installer code, external services, readable SQL; its lists are in `dev/wporg/`). `./run.sh release pro` → `release/yaymatik-pro.zip`: folder and main file `yaymatik-pro` (Plugin Name "YayMatik Pro", an `Update URI`), `includes/Pro/` and the Pro bundle. Pro's item id is 69307 (`YayMatikProLicenseAdapter`): sites get updates from yaycommerce.com through admin-shell's EDD updater. `release.sh` refuses a store build if the adapter's old stand-in id markers come back; `--rc` builds skip that check. On exit, however it ends, `release.sh` restores the checkout: the Pro bundle, and a normal `composer dump-autoload` (the prerelease leaves the classmap authoritative and `vendor/` without dev packages; `./run.sh setup` brings those back). The free zip check also fails when the classmap names `RegisterDev`, which the zip leaves out. Exclusions: `.distignore`. It runs `./vendor/bin/yaycommerce-prerelease` first and ships only `vendor/autoload.php` + `vendor/composer/` + `vendor-prefixed/`. The prerelease (in-place mode) upgrades `humbug/php-scoper` and `thecodingmachine/safe` past their pins and rewrites `composer.json` and `composer.lock`: `release.sh` prints the versions it used, then puts the committed files back and runs `composer install --no-dev` before packaging, so the zip's `composer.json` is the committed one. admin-shell holds at its exact pin.
- WordPress.org review: `/wp-review` checks the free zip against `.claude/docs/context-wporg-release-checklist.md` (IDs S, G, B, Q, R, T, U).
- Versions: `Version:` and `YAYMATIK_VERSION` in `yaymatik.php` and `Stable tag:` in `readme.txt` are equal. `release.sh` fails before building when these rules break:
  - Compatibility headers are major.minor only: `Requires at least`, `Tested up to` (readme.txt and yaymatik.php where present), `WC requires at least`, `WC tested up to` — e.g. `11.3`, never `11.3.0`.
  - The plugin's own version stays x.y.z: `Version`, `YAYMATIK_VERSION`, `Stable tag` (e.g. `1.0.0`); the Pro rc stamp is `x.y.z-rcN`.

## Upgrade admin-shell

`yaycommerce/admin-shell` is pinned to one version in `composer.json`, with `composer.lock` committed, so a release never picks up a new admin-shell. To upgrade, on its own branch:

1. Set the new exact version in `composer.json` `require`, then `composer update yaycommerce/admin-shell`.
2. `./run.sh release`. `free-admin-shell.php`'s exact-text patches fail the build where admin-shell changed under them: fix them in `dev/scripts/lib/free-admin-shell.php` and rerun.
3. The same build runs `check-lite-zip.sh` and `check-wporg.sh`. Rule 5 fails until `readme.txt`'s admin-shell line names the new version: update it and rerun until both pass.
4. `./run.sh release pro`, then commit `composer.json`, `composer.lock`, the patches and the readme together.

## Release gate

On the release commit, clean working tree, in this order; stop at the first failure:

1. `pnpm lint`, `pnpm lint:php`, `pnpm test`, `pnpm test:lite`, `pnpm test:php`, `pnpm test:php:lite`, `pnpm build`.
2. `./run.sh check-all --wp-env` (PHPUnit in both editions, `check-edition`) and `./run.sh check-all --wp-env-min` (PHP 7.4: it maps a `vendor/` without dev packages, built in `dev/wp-env-min/build`, over the plugin's; `dev/scripts/lib/wp-env-min-vendor.sh`); `./run.sh probe-mysql --staging` (MySQL 8).
3. `pnpm e2e` (wp-env only; CI doesn't run it).
4. `./run.sh check-wporg release/yaymatik-automation-for-woocommerce.zip --urls`, then `/wp-review` on the free zip (`/wp-release` for an upload).
5. By hand: each of the 18 workflows once on staging (8 in the free edition), one email in a real inbox from a dev site, the free zip uploaded and smoke-tested on a clean site.

## Staging

`https://staging-yay.ninjateam.org`, shared by the Yay plugins. Runs Pro: each plugin's latest release, plus the rc about to ship.

- Access: your own SSH key, one per device; send devops the `.pub` only. Host `yay-staging` in `~/.ssh/config` (HostName, User, IdentityFile from devops), wp-cli on your device (`brew install wp-cli`), then `STAGING_SSH` and `STAGING_URL` in `dev/.env.local`. Check: `wp --ssh=<STAGING_SSH> option get home`.
- Deploy: commit, then `./run.sh deploy`. Fallback: `./run.sh release pro --rc` and upload in wp-admin.
- Mail never leaves: the must-use `dev/wp/mu-plugins/yay-mail-log.php` stores it under Tools › Mail log, and deploy refuses without it. A new site gets it first, then WooCommerce, deploy, `./run.sh seed --staging`.
- No system cron, on purpose: workflows run on page visits, as on a client site without one. Load a page to push a waiting run.
- Testers: fake data only (`.test` emails); deactivate your workflows when done, since active ones fire on everyone's orders; check the site after each deploy.
- Recovery: `./run.sh reset-data --staging --yes`, then the seed.
- Web PHP is 8.5, wp-cli PHP 8.1.
