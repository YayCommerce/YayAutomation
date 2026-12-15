# Plan 045 — Pin php-scoper below 0.19 for the prerelease

## Problem

`./run.sh release` aborts at the prerelease. admin-shell's `yaycommerce-prerelease` runs `composer update humbug/php-scoper thecodingmachine/safe --with-all-dependencies` unpinned. php-scoper moves 0.18.20 → 0.19.0, whose output has no `src/License`, so the script stops. `develop` fails the same way.

## Fix

- `composer.json`: `"conflict": { "humbug/php-scoper": ">=0.19" }`.
- `dev/scripts/release.sh`: a comment at the prerelease call says why the conflict exists.
- On `release/1.0` the commit also applied plan 044 part A (admin-shell `2.14.0`, tracked lock, `config.platform.php` `8.2`, the composer-file restore wrapper); `develop` already had those from plan 044.

## Verification

- `./run.sh release` and `./run.sh release pro` build; "Prerelease used" shows php-scoper 0.18.20.
- `release/1.0`: `diff -rq` of the unzipped zips against the submitted zips shows no change in `vendor-prefixed/`, `assets/dist` or PHP. `composer.json` differs by the pin, the conflict and `config.platform`; the `.pot` date, the autoload hash names and the root reference in `installed.php` differ as allowed.
- `check-lite-zip.sh` passes on the Lite zip.
