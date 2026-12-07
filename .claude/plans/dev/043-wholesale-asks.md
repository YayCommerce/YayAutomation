# Plan 043: Extension API additions from the YayWholesale integration (W1–W8)

Status: done (2026-12-07), not pushed. PR text in `043-pr.md`.

## Goal

A plugin can start a run for a guest known only by email, extension money fields print as prices, the docs match the YayWholesale and YayPricing scaffolds, and `check-ecosystem` proves each cell on a site with real products installed.

## Meta

- Base: `develop` at `5e3eea1` (042 merged, #64; `yaymatik_workflow_deleted` merged, #61). Target branch: `jack/feature/043-wholesale-asks`, created when the build starts.
- Plan 043 is free (no file, no branch).
- This file is local only. PR text goes in `.claude/local/plans/dev/043-pr.md`.
- Waiting on this: YayWholesale's follow-up on `feature/yaymatik-extension` (guest request events).

## Facts checked on 5e3eea1

**API version**
- `API_VERSION` is `1.1.0`; the plugin and `readme.txt` stable tag are `1.0.0`; the repo has no tag. Plan 042 checked both shipped zips (WordPress.org Lite, store Pro): API 1.0.0. Nothing released since. **1.1.0 hasn't shipped**: W1 extends the 1.1.0 changelog line, `requires_api` `'1.1'` covers it.

**W1: guest by email**
- `RefMap` (`includes/Workflow/Extension/Run/RefMap.php`) takes `order_id`, `cart_id`, `review_id`, `user_id` and `<item>_id`. `ExtensionTrigger::args()` drops any other non-fact key with a `payload` diagnostic, so `email` is dropped today.
- `RefResolver` is `includes/Workflow/Core/Data/RefResolver.php` (not `Extension/Run`). The customer loader splits the ref id on `:` (`order:12`, `user:5`). `reviewer()` returns `new EmailCustomer( $email )` for a guest and never looks up an account.
- `EmailCustomer::get_id()` is 0, so `CustomerData::user_id()` is 0, `CustomerViewAdapter::user_id()` 0 and `order_id()` 0 (not a `WC_Order`). `RunAdapter::user()` falls back to `trigger.user_id`, absent here → null. `FieldAdapter::view()` already wraps any customer object: no code change, a test only.
- `TriggerClaimStore::email_key()` = `email:` + sha256 of the lowercased, trimmed email: 70 characters. `runs.subject` and `trigger_claims.subject` are `varchar(100)`. Pro `CustomerMilestone` already uses it as a subject.
- **Privacy:** `RunStore::index_emails()` indexes every JSON string in a run's scope that is a normalized email (`UnsubscribeLink::normalize()`: lowercase, trim, `is_email()`), and the `email:<sha256>` form. `about()` finds runs by the plain email and its `email_key()` in `run_emails`. `anonymize()` replaces a JSON string equal to the email with `[deleted]`. Claims by `email_key()` are erased by `TriggerClaimStore` already.
- So a customer Ref whose **id is the bare email** (`{"__ref":{"type":"customer","id":"jo@example.com"}}`) is indexed, exported and erased with no privacy code change. An id like `email:jo@example.com` would not be (not a whole-string email): `RunStore` would need changes.
- Pro `ActivityData` exports and erases user meta of an account only (activity timestamps). It holds no runs, so an email-only guest has nothing there: nothing to change, nothing to test beyond "no account, no data".
- `RunPresenter::subject()` prints an unknown subject as is: an `email:<sha256>` subject reads `email:3f9a…` in Workflow runs (true today for Pro guest milestone runs).
- `Declaration::facts()` refuses keys ending in `_id` and data item ids; `email` is neither, so a fact named `email` is accepted today.

**W2: money display**
- Extension `type money` → condition type `number`, `value_type` `Type::money()` (`FieldAdapter::type()`). `DataItem::display()` with no `display` prints the bare number; enums and booleans get text.
- Every core and Pro money field declares `display` (order total / subtotal, order item, refund, cart total, Pro spent / order money). No core step output is money. So the default only reaches extension fields, facts and outputs.
- Item currency: `WC_Order` and `WC_Order_Refund` have `get_currency()`; `SavedCart` has `currency()` (and `price()`). A customer item may be a `WC_Order` (order-based customer).
- Merge tags: fields → `DataItem::display()`; facts → `Scope::text()` (calls `display()` for enums only, else raw); outputs → `Executor::output_display()` (enum only). Run detail facts → `RunPresenter::facts()` → `DataItem::display()`.
- Scaffold money fields without `display`: YayWholesale `yaywholesale_minimum`, `yaywholesale_missing_amount` (cart); YayPricing `yaypricing_discount_total` (order). They will now print as prices.

**W3–W5: docs**
- §14 YayWholesale row: "no documented hooks", order field `yaywholesale_role`, "[Certain] no hook documented". §14 YayPricing row promises `order_item.yaypricing_rule`; the scaffold declares only `order.yaypricing_rules` and `order.yaypricing_discount_total`.
- §5.3 example has `'once_per' => 'subject'` on `yaywholesale_approved`; the scaffold has none.
- `docs/extensions-roadmap.md` line 74 (YayPricing row) and 75 (YayWholesale row).

**W6–W8: check-ecosystem**
- `value-cell` resets only `_yaywholesale_fake_role`, then checks `yaywholesale_role` equals `$state['role']`. A real product keeps the role from the last cell.
- `.wp-env.json` maps `mu-plugins` and `acme-rewards`. `.gitignore` ignores only `dev/wp-env-min/.wp-env.override.json`, not the root one.
- `check-ecosystem.sh` treats any installed `<product>` / `<product>-pro` folder as replacing its scaffold. `setup` and `value-setup` then fail with "no module …" when the product has no YayMatik extension, and every cell after fails.

## Decisions (for Jack)

- **D1 Version.** W1 and W2 go into API 1.1.0: the changelog line grows, no bump.
- **D2 Email ref id = the bare email.** The customer Ref is `customer` / `jo@example.com`; the loader returns `new EmailCustomer( $id )` when `is_email( $id )` (a ref id with `:` never passes it). This keeps W1's privacy on the existing index and erase (Facts). After an erase the id is `[deleted]`, the loader returns null, and a waiting run stops as for a deleted order.
- **D3 Source order.** Customer: order → cart → review → user → email. Subject: order → cart → review → user → email → the module's own item. Email ranks before the module's item so `once_per` counts per person.
- **D4 Email ignored when another source is present.** `ExtensionTrigger::args()` drops a valid `email` when an `order_id`, `cart_id`, `review_id` or `user_id` survived, with no diagnostic. So it is never in `matches`' payload, the dedup key, facts or scope in that case. An invalid email is always a `payload` diagnostic (its own callback `email <trigger>`, as `event_id` has, so the throttle doesn't hide it).
- **D5 Validation.** A string; `strtolower( trim() )`; `is_email()`. Else dropped + diagnostic; with `provides: [customer]` and no other id the existing `fire` diagnostic follows and no run starts.
- **D6 Fact `email` refused** in `Declaration::facts()` beside `_id` keys, with the same message pattern.
- **D7 Runs list label for `email:<sha256>`** (Jack): the run's customer email, read from the email customer ref id in its scope, as user runs show the account email; no link. "Guest customer" only when there is none (erased to `[deleted]`, or a Pro guest milestone run with no email ref). `RunStore::list()` leaves out `scope`, so it selects `IF(LEFT(subject, 6) = 'email:', scope, NULL) AS scope`: no extra query, and other rows stay as light as today. `RunPresenter::detail()` already has the scope.
- **D8 Money default.** `DataItem::display()`: no `display`, `value_type` money, numeric value → `wc_price()` in the item's currency (`get_currency()`, else `SavedCart::currency()`, else shop currency), plain text by the same strip as `OrderData::price()`. Non-numeric → as today. Facts (`Scope::text()`, run detail) and outputs (`Executor::output_display()`) use the same helper with the shop currency. Conditions and `Scope::get()` keep the number.
- **D9 W6 reset.** Before each value cell: delete `_yaywholesale_fake_role`, and remove from the check user every role in `yaywholesale_set_role`'s `role` field options, then `set_role( 'customer' )` if they have no role left. Then a precondition: `yaywholesale_role` must not equal `$state['role']`, else the cell fails with "could not reset the role; the cell can't prove it set it". (Alternative: rotate roles per cell. The reset proves more and needs no second role.)
- **D10 W7.** Document a root `.wp-env.override.json` that maps the product into `wp-content/plugins/<product>-pro`, and ignore `/.wp-env.override.json`. No script change: wp-env merges `mappings` from the override. (Alternative: a `--products <path>` flag that writes the override. More code for the same result.)
- **D11 W8.** The shell detects, per installed product, whether it registers a module (one wp-cli eval with that product on and every scaffold off). Without one, the product is kept **off** during the run and its scaffold stands in; the summary says `yaymail: scaffold (yaymail-pro installed, no YayMatik extension; kept off)`. `restore` puts it back as it was. Kept off because a real YayMail or YaySMTP active beside its scaffold would wrap or log emails twice and fail cells for the wrong reason.

## Checkpoints

1. ✅ **CP1 Guest customer by `email` on `yaymatik_fire` (W1)** (7c257c3) — Risk: 3 (privacy)
   - Code: `ExtensionTrigger::args()` (D4, D5), `RefMap::refs()` / `subject()` / `gives()` (D2, D3), `RefResolver::default_loaders()` customer branch (D2), `Declaration::facts()` (D6), `RunPresenter::subject()` and `RunStore::list()` (D7).
   - Tests in `FireTest`:
     - Email only → one run; customer ref is the email; `{{ customer.email }}` the email, first name empty (`default` filter prints the fallback); subject `email:<sha256>`.
     - Uppercase / padded email → stored lowercase, trimmed.
     - `user_id` + email → customer `user:N`, subject `user:N`, email nowhere in args or scope.
     - Invalid email (bad text, array) → no run + `email` diagnostic.
     - `once_per` with two fires for one email (different `event_id`) → one run.
     - `Step::user()` null; `customer_email()` the email.
   - `FieldAdapterTest`: a customer field callback on an `EmailCustomer` gets a `CustomerView` with `email()` set, `user_id()` 0, `order_id()` 0.
   - `DeclarationTest`: fact `email` refused.
   - `RunEmailsTest`: a run whose scope holds the email customer ref is indexed under the email; `anonymize()` turns the ref id into `[deleted]` and removes the link; the loader then returns null.
   - `RunPresenterTest`: `email:<sha256>` with the email ref in scope → that email, no URL; with `[deleted]` or no customer ref → "Guest customer"; list item and detail both.
   - wp-cli proof in `dev/scripts/check-extension.php`: fire acme's customer trigger with only `email`; `wp_privacy_personal_data_exporters` YayMatik exporter returns the run; the eraser removes it (scope `[deleted]`, no `run_emails` row, claim gone). Clean up after.
   - Docs (`docs/extension-api.md`): §5.3 payload keys bullet and Subject bullet (email, source order, hashing, `once_per`), §6.1 `customer` row (email-only: `user_id()` 0, `order_id()` 0, no account lookup), §8 privacy line if it lists the shapes, the `yaymatik_fire` row in §4 if it lists keys, 1.1.0 changelog line.

2. ✅ **CP2 Money fields print as prices (W2)** (cc03166) — Risk: 2
   - Code: `DataItem::display()` + one money helper (D8), `Scope::text()` fact branch, `Executor::output_display()` money branch.
   - Tests:
     - `DataItem` (in the existing data tests, or a new `DataItemTest`): extension money field on a EUR order → `€` formatted; on a `SavedCart` in its currency; on an object with no currency → shop currency; html and plain; declared `display` wins; non-numeric value unchanged.
     - `ScopeTest`: a money fact prints in shop currency; `get()` returns the number.
     - `ExecutorTest`: a money output prints formatted; an output's `display` wins.
     - Condition unchanged: a money field still compares as a number (existing condition test on the field, or one line in `ScopeTest`).
     - Core money fields' text unchanged: one test over order total / subtotal, cart total, refund amount, order item total with fixed objects, asserting today's strings (snapshot taken before the change).
   - Docs: §4.2 / §6.1 `money` (default display: the item's currency, else the shop's), changelog line.

3. ✅ **CP3 `check-ecosystem` on a site with real products (W4, W6, W7, W8)** (afc7abe, lint fix 20f3ce5) — Risk: 1
   - `dev/scripts/check-ecosystem.php` `value-cell`: D9 reset + precondition.
   - `dev/scripts/check-ecosystem.sh`: D11 module detection, "kept off" in `site()` and the summary.
   - `.gitignore`: `/.wp-env.override.json`.
   - `dev/ecosystem/yaywholesale/YayWholesale_YayMatik_Fake_Adapter.php`: one docblock line on `cart_missing_amount()` (cart total after discounts in the cart's currency; YayWholesale's gate uses pre-discount ex-tax prices in the shop currency). No change to ids, values or tests.
   - `dev/ecosystem/README.md`: Value stack (W4 line, W6 reset), the check-ecosystem paragraph (W8 kept off), "For a product team" step 5 (W7 override example).

4. ✅ **CP4 Docs match the scaffolds (W3, W5)** (5b54deb) — Risk: 1
   - `docs/extension-api.md` §14: YayWholesale row (hooks `ywhs_account_registration_submitted|approved|rejected( $request_id )`, no order field, guest requests via `email`); YayPricing row (YP2: no `order_item.yaypricing_rule`; YP3: applied rules are order meta, the three family id lists and `_yaydp_rule_discounts`, written at checkout). §5.3 example without `once_per`.
   - `docs/extensions-roadmap.md` YayPricing and YayWholesale rows.

## Payload contract for `email` (for YayWholesale's follow-up)

- `do_action( 'yaymatik_fire', 'yaywholesale_request_submitted', [ 'email' => $request_email ] )`, trigger `provides: [ 'customer' ]`.
- Used only when no `order_id`, `cart_id`, `review_id` or `user_id` is in the payload; with one, it's ignored silently. Pass `user_id` instead when the request has an account.
- Lowercased and trimmed; must pass `is_email()`, else dropped + diagnostic (no run when the trigger provides `customer`).
- Customer: email set, names / phone / country empty, `user_id()` 0, `order_id()` 0, `Step::user()` null. YayMatik never looks up an account by it.
- Subject `email:<sha256 of the email>`: `once_per: subject` counts once per email.
- `event_id` works beside `email`, as with any payload: `[ 'email' => $request_email, 'event_id' => "ywhs_req_{$id}_submitted" ]`. Two real requests from one email in one request need different ids.
- Not a fact: `email` can't be declared as one. Privacy export / erase by that email find the run.
- API 1.1.0 (`requires_api` `'1.1'`).

## Verify

- After each CP: `pnpm test:php`, `pnpm test:php:lite`, `pnpm lint:php`; `StubsTest`, `SurfaceTest`, `ScaffoldsTest`, `ValueStackTest`, `EmailStackTest` green. No public signature changes, so the stub and surface fixture shouldn't move.
- PHPStan from a temporary folder outside the repo, on `develop` and on the branch. Pass = no new errors.
- `/code-review high` after CP1 and CP2.
- End, wp-env: `./run.sh check-ecosystem --wp-env` all PASS (scaffolds), `./run.sh check-runs --wp-env`, `./run.sh check-extension --wp-env` (with the CP1 privacy proof).
- End, local site with YayWholesale installed as `yaywholesale-pro` and YayMail / YaySMTP installed: `./run.sh check-ecosystem` passes; each value cell shows the reset precondition; YayMail / YaySMTP print "kept off" and their cells pass on the scaffolds.
- Browser steps for Jack: Workflow runs shows the guest's email for an email-only run, and "Guest customer" after a privacy erase of that email; a merge tag of `yaywholesale_missing_amount` in a preview prints a price.

## Commits

- One per CP: `feat: plan 043 CPn — …`. Review fixes are new `fix:` commits.
- Author `Jack Tran <107062939+jack9x@users.noreply.github.com>`. No Co-Authored-By, Claude-Session or other AI attribution, in commits or PR text.
- Stage by path; never `.claude/settings*.json`. No push, no PR. Mark each CP ✅ with its hash here.

## Out of scope

- YayWholesale's own code (firing with `email`, the real gate amount).
- Changing the YayWholesale scaffold's triggers to fire with `email`.
- Looking up an account by email, or merging an email-only run into an account's history.
- A money fact in the trigger's order currency (facts use the shop currency).
- `readme.txt`: extension-facing only; no entry unless Jack wants one.
- `RefundData::price()` duplicates the new money helper; listed as cleanup, not changed.

## Deviations

- CP1: `RunStore::list()` uses `IF(LEFT(subject, 6) = 'email:', scope, NULL)`: phpcs refuses a literal `LIKE 'email:%'`.
- CP1 (review): erase also sets a guest run's subject `email:<sha256>` to `email:[deleted]`, since the email recomputes the hash.
- CP1 (review): an unusable `email` beside a core id is dropped without a diagnostic, like a valid one.
- CP1 (review): the export group of once-per claims reads "Workflows started once per customer" (was "Customer milestones"): extension `once_per` claims by email land there too.
- CP1: `RunAdapterTest` covers `Step::user()` null and `customer_email()`, not `FireTest`.
- CP2 (review): a money field's currency depends on its item, not on the object: `order`, `refund`, `cart` their own, `order_item` its order's, anything else (a customer even when it comes from an order) the shop's. `FieldAdapter` gives each extension money field a `currency` callback; `DataItem::money()` takes a currency code.
- CP2 (review): `Dispatcher`'s two error logs write `[email]` for any email-like arg (the payload `email`, or a fact), since a log isn't erased with the person.
- CP2: the CP2 review also covered CP1's files; its docblock fixes there (`RefMap` class docblock to one line, `RunPresenter::subject()` `@param`) are in the CP2 commit.
- CP2: the core-money snapshot test was run on `develop` too (temporary worktree): it passes there unchanged.
- CP3: W7 checked against `@wordpress/env`'s `merge-configs.js`: `mappings` from the override are merged into `.wp-env.json`'s, so `acme-rewards` stays. Not run with a real override.
- CP3: on Jack's local site YayWholesale's folder is `YayWholesale`, which the check doesn't find (slugs are case-sensitive; it looks for `yaywholesale` / `yaywholesale-pro`). For the local run: a temporary symlink `yaywholesale-pro → YayWholesale`, `YayWholesale` deactivated, then both put back (YayWholesale active, symlink removed).
- CP4: YayPricing's order meta names come from its source: `yaydp_product_pricing_rules`, `yaydp_cart_discount_rules`, `yaydp_checkout_fee_rules`, `_yaydp_rule_discounts`. YayWholesale fires `ywhs_account_registration_submitted` and `…_approved` in its source; `…_rejected` is hooked by its own email there, fired from a path the grep didn't show.
- CP1: the check-extension guest proof turns off the other workflows on Acme's trigger first, so no run of theirs is queued for the guest.

## Review findings not fixed

- CP1: a 1.0 extension with a fact named `email` loses that trigger. Not fixed: no extension shipped on API 1.0 (the namespace was renamed before any did).
- CP2: a money value in a merge tag of an action that writes data (Update order / customer meta) now writes the price text, not the number, as 042's D7 accepted for enum labels.
- CP2: erase counts a run whose only change is the subject (`email:[deleted]`) as not erased. Only after an earlier erase failed between its two writes; catching it costs a query on every erase.
- CP2: `DataItem::money()` is one more copy of the `wc_price()` + plain-text formatter (`OrderData::price()`, `SavedCart::price()`, `RefundData::price()`, `CustomerProData::money_text()`, `Filters::wc_money()`): cleanup outside this plan.
- CP1: with the module's own `<item>_id` beside `email`, the email is the subject (D3). Kept as confirmed; §5.3 now says so.
