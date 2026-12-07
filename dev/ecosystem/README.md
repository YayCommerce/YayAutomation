# Ecosystem scaffolds

Six extensions as YayMatik builds them before any product code exists: YayMail, YayMagic, YaySMTP, YayWholesale, YayLoyalty, YayPricing (catalog in `docs/extensions-roadmap.md`, templates 1–18 but 8). Never shipped: `/dev` is not in the zip.

Each folder is one product:

- `<Product>_YayMatik.php`: the declarations (module, triggers, actions, data, templates) on the public Extension API (`docs/extension-api.md`). Copied to the product as it is.
- `<Product>_YayMatik_Fake_Adapter.php`: every callback the declarations name. Sample values and the cheapest real thing (user meta for a role or points). The product team replaces it with the real adapter.
- `load.php`: hooks the declarations, on the fake adapter, to `yaymatik_register`.

## Loading

With `define( 'YAYMATIK_IS_DEVELOPMENT', true );` in `wp-config.php`, YayMatik loads every `dev/ecosystem/*/load.php` on `plugins_loaded` priority 20, as a plugin loaded after it would (`YayMatik::load_dev_ecosystem()`).

To leave products out, list their folders:

```php
defined( 'YAYMATIK_DEV_ECOSYSTEM_OFF' ) || define( 'YAYMATIK_DEV_ECOSYSTEM_OFF', 'yaymail,yaysmtp' );
```

Guarded: `./run.sh check-ecosystem` sets its own list per cell before `wp-config.php` loads.

A product whose own build carries its extension must be in that list: both declare `<Product>_YayMatik`, and PHP stops at the second.

Templates 5, 6 and 16 start on Pro triggers, so they show only with YayMatik Pro.

## Firing a trigger

```bash
./run.sh ecosystem-fire <trigger> [--wp-env]
```

Fires the trigger through `yaymatik_fire` with a sample payload (its `sample_facts`, the newest customer, id `1` for a scaffold's own data item), runs the runs it starts and lists each step's status. A workflow on that trigger must be active: use one of its templates and activate it. On wp-env each wp-cli call defines `YAYMATIK_IS_DEVELOPMENT` itself; its admin pages don't, so they show no scaffold templates, and the workflow there is made from wp-cli (as check scripts do).

## Email behavior

The fake adapters of YayMail, YayMagic and YaySMTP also act as the products do on every email (`hook_mail()`, from `load.php`), so the email stack can be checked before the products change:

- YayMail wraps WooCommerce's emails in its design, YayMagic wraps every `wp_mail()`, except an email with the `X-YayMatik-Mark` header.
- YaySMTP logs every email it sends (option `yaysmtp_fake_sent_log`) and calls `yaymatik_email_status` with the mark and `delivered`.

`tests/Unit/Ecosystem/EmailStackTest.php` runs each cell of the email stack's matrix on them. `./run.sh check-ecosystem [--wp-env|--wp-env-min]` runs the same cells on a real site, an installed `yaymail`, `yaymagic` or `yaysmtp` plugin in place of its scaffold, and prints which ran on a scaffold. It sends no email: a mail log stands in for the mailer and fires `wp_mail_succeeded`, so an installed YaySMTP that logs from its own mailer (`phpmailer_init`) reports nothing there; its cells need it to report from `wp_mail_succeeded`. A product is found in the plugin folder `<product>` or `<product>-pro` (the active one, else Pro), and the last lines name the one that ran. An installed product that registers no YayMatik module yet (a real YayMail before its extension ships) stays off for the whole check and its scaffold runs in its place: the last lines say `kept off`. Installed products are left active or not as they were.

## Value stack

The fake adapters of YayWholesale and YayLoyalty keep a ledger of their grants by `$step->key()` (options `yaywholesale_fake_grants`, `yayloyalty_fake_grants`): a retried or replayed step returns the first result and grants nothing. `tests/Unit/Ecosystem/ValueStackTest.php` runs each cell of the value stack's matrix on them; `./run.sh check-ecosystem` runs the same cells on a real site, reading the grants through the products' customer fields (`yaywholesale_role`, `yayloyalty_points`), so an installed product's own store counts. Before each cell the check user goes back to a plain customer (the scaffold's role meta deleted, every role Set wholesale role offers removed), and the cell fails if `yaywholesale_role` still reads the role: so each cell proves it set the role itself.

The scaffold's `yaywholesale_missing_amount` is the cart total after discounts in the cart's currency; YayWholesale's own gate uses pre-discount prices without tax in the shop's currency, so the real adapter's amount can differ.

## Extension UI

YayMagic's scaffold also shows how an extension adds its own editor: `yaymagic/README.md`.

## Rule for adapters

An action with a side effect skips it when `$step->is_test()` is true (`set_role`, `award_points`), and grants once per `$step->key()`. The real adapter keeps both checks, and stores the key with the grant in one atomic write (a ledger row with a unique key); the fakes' read-then-update of an option is not safe under a crash or two requests at once.

## For a product team

The scaffolds stay here as the working example. Your extension lives in your product's repo and starts from them.

1. Check out YayMatik next to your product, both in the same WordPress. In `wp-config.php`:

   ```php
   define( 'YAYMATIK_IS_DEVELOPMENT', true );
   defined( 'YAYMATIK_DEV_ECOSYSTEM_OFF' ) || define( 'YAYMATIK_DEV_ECOSYSTEM_OFF', 'yaymagic' ); // your folder
   ```

   Your scaffold is off; the other five stay on, so your extension meets theirs in workflows.
2. Copy `<Product>_YayMatik.php` into your repo, under your namespace and text domain. Keep its ids, keys and template ids: workflows and templates store them.
3. Write the real adapter in place of `<Product>_YayMatik_Fake_Adapter.php`, callback by callback. The fake is the reference: same signatures, the cheapest real thing. Load it the way `load.php` does, from your plugin, on `yaymatik_register`.
4. Keep the rule for adapters above: `is_test()`, and one grant per `key()`.
5. Check it:
   - `wp yaymatik extension check` on your site: every declaration problem (`docs/extension-api.md` §9.1).
   - PHPStan with `stubs/yaymatik-extension-api.php` in your repo's `scanFiles` (§9.1).
   - `./run.sh check-ecosystem --wp-env`, your product installed: its cells run on your plugin in place of the scaffold. wp-env's `.wp-env.json` maps only WooCommerce, YayMatik and `acme-rewards`; map your checkout in a `.wp-env.override.json` at YayMatik's root (git-ignored), then `pnpm wp-env start`:

     ```json
     { "mappings": { "wp-content/plugins/yaywholesale-pro": "../yay-wholesale-b2b" } }
     ```

     wp-env merges `mappings` with `.wp-env.json`'s, so `acme-rewards` stays. Or run it on your local site: `./run.sh check-ecosystem`.

What your real adapter adds, per product (`docs/extensions-roadmap.md`, "Extension adds"):

| Product | Adapter |
|---|---|
| YayMail | A template kind not bound to a WooCommerce email; embedded editor; render by template id and order; skip wrapping a marked email. Editor: `yaymagic/INTEGRATION.md` applies as is |
| YayMagic | Embedded editor (`yaymagic/INTEGRATION.md`, `yaymagic/bridge.ts`); render by template id from `$step`; no globals in shortcodes; skip wrapping a marked email |
| YaySMTP | `do_action( 'yaymatik_email_status', $mark, $status )` when its log changes; report from `wp_mail_succeeded` too |
| YayPricing | Order and order-item fields read from where it stores applied rules |
| YayWholesale | `yaymatik_fire` where it decides a request; customer and cart fields; set-role action with a ledger keyed by `key()` |
| YayLoyalty | Points and tier fields; points earned, tier reached, points expiring triggers; award-points action with a ledger keyed by `key()` |

