# Building a Yay product's YayMatik extension: guide for an AI agent

Give this file to your coding agent, from your product's repo, with YayMatik checked out in the same WordPress (`wp-content/plugins/YayAutomation`). Paths below are relative to YayMatik's root.

## Goal

Your product (one of YayMail, YayMagic, YaySMTP, YayPricing, YayWholesale, YayLoyalty) ships a YayMatik extension in its own repo. It is "Ready" when YayMatik's checks for its stack pass with the product installed in place of the scaffold.

## How it fits

- YayMatik owns the run: queue, waits, retries, claims, versions, history, privacy. The extension only declares what it adds and does the work in callbacks.
- The extension registers on the hook `yaymatik_register` and starts its triggers with `do_action( 'yaymatik_fire', … )` from the product's own code.
- YayMatik already wrote each product's extension as a scaffold in `dev/ecosystem/<product>/`: real declarations, fake adapter. You copy the declarations and replace the fake adapter.

## Words

- **Module:** the extension's group of steps, data fields and templates. Its id is the product's (`yaywholesale`); every id it declares starts with it.
- **Trigger:** a declared event; the product fires it. **Action:** a step that does work in `handle` (or `build` for an email).
- **Adapter:** the class whose callbacks call the product. **Fake adapter:** the scaffold's stand-in.
- **Stack, cell:** the email stack (YayMail, YayMagic, YaySMTP) or value stack (YayPricing, YayWholesale, YayLoyalty); a cell is one case its tests prove.

## Read, in this order

1. `docs/extensions-roadmap.md`: Scope, "Who builds what", your stack's table and matrix.
2. `dev/ecosystem/README.md`: Loading, Rule for adapters, For a product team (the per-product table).
3. `dev/ecosystem/<product>/<Product>_YayMatik.php`: the declarations you copy.
4. `dev/ecosystem/<product>/<Product>_YayMatik_Fake_Adapter.php`: every callback you replace, with its signature.
5. `docs/extension-api.md`: §1–3 (rules, entry point, versions), §4.3 (`Step`: `order()`, `user()`, `is_test()`, `key()`), §5 (steps), §6 (data fields), §7 (templates), §9 (errors and checks), §10 (deactivated plugin).
6. Email stack only: §5.5 (email) and §5.6 (iframe editor) in `docs/extension-api.md`; for YayMail and YayMagic, `dev/ecosystem/yaymagic/INTEGRATION.md`, `bridge.ts` and `editor.php` (the fake editor page).
7. Tests that define the cells: `tests/Unit/Ecosystem/EmailStackTest.php` or `ValueStackTest.php`; `ScaffoldsTest.php`; `YayMagicEditorTest.php` for an editor.
8. A full example of every part of the API: `dev/example-extension/acme-rewards.php`.

## Do

1. **Set up.** In `wp-config.php`: `YAYMATIK_IS_DEVELOPMENT` true, and `YAYMATIK_DEV_ECOSYSTEM_OFF` set to your folder (guarded define, see `dev/ecosystem/README.md`, Loading). Never edit `load.php` to turn a scaffold off.
2. **Copy the declarations.** `<Product>_YayMatik.php` into your repo, under your namespace and text domain. Keep every id, config key, output key and template id as they are: workflows and templates store them.
3. **Load it** from your plugin on `yaymatik_register`, as the scaffold's `load.php` does. No `class_exists` check is needed.
4. **Write the real adapter**, callback by callback, same signatures as the fake. Read the run's data through `$step` (`order()`, `user()`), never globals or the current request: a run is a background job.
5. **Fire triggers** where the product decides the event, with the payload keys the declaration's `provides` and `facts` name. Throttle repeats before firing.
6. **Product specifics:** the row for your product in `dev/ecosystem/README.md`, For a product team.

## Rules you must not break

- Never extend or call a class outside `YayMatik\Extension`; anything not in `docs/extension-api.md` is internal.
- Never rename a stored id or config key. Add a new key and read the old one instead.
- A side effect (role, points, coupon, any write) skips when `$step->is_test()` is true.
- A grant happens once per `$step->key()`: store the key with the grant in one atomic write (a ledger row with a unique key), and return the same `done()` when the key is already there. The fake's option read-then-update is not safe; don't copy it.
- `skip( reason )` when there is nothing to do; `fail( reason )` on an error. One translated sentence each.
- Design plugins: leave an email with the `X-YayMatik-Mark` header unwrapped; `validate` refuses a `{{ path }}` not in `$variables`; insert tags as atomic tokens in the editor.
- Set `requires_api` to the API version whose features you use (`1.1` for `key()`, variables in `validate`, `preview`).

## Done when

- `wp yaymatik extension check` on your site lists no problem (`docs/extension-api.md` §9.1).
- PHPStan passes with `stubs/yaymatik-extension-api.php` copied into your repo and listed under `scanFiles` (§9.1).
- `./run.sh check-ecosystem --wp-env`, your product installed and active, runs your stack's cells on your plugin and all pass.
- Editor products: in the browser, the step opens your editor, the live preview updates, an unknown tag is listed, Save fills the step, and Activate refuses a design with an unknown tag (`dev/ecosystem/yaymagic/INTEGRATION.md`, Testing).
- Your PR description lists each fake callback and the real code that replaced it.

## Ask a person when

- A declaration seems wrong for your product: changing an id or key needs YayMatik's agreement, since templates use them.
- The API lacks something you need: it's added in YayMatik as a MINOR version (`docs/extension-api.md` §3), not worked around.
