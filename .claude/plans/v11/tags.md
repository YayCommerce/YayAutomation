# Plan: Tags

## Goal
Customers and orders carry tags. Four actions add and remove them, a trigger starts a workflow when a customer gets one, `customer.tags` and `order.tags` work in conditions and in Get orders / Get customers filters, and admins manage tags on a Tags page and on the order edit screen. Free. DB 13. Branch `feature/v11-tags` from develop 7463468 (PR #79 merged). Plan 9b (consent) follows; v1.2 segments reuse the tag filter.

## Research (develop 7463468)
Your list holds. Corrections and additions:

- **Schema.** `Schema::DB_VERSION` `'12'` (`Schema.php:14`); the install table check lists names by hand (`:75`); `Uninstaller::TABLES` (`:12`); `check-plugin-lifecycle.php:124,131` expect 8 tables (→ 10); `check-upgrade.php:874,1694` expect `'12'`. Also `tests/Unit/Core/Storage/SchemaTest.php:60` expects `'12'`, and `tests/Unit/UninstallerTest.php` lists the tables.
- **`Operators::lowered()` (`Operators.php:191`) and `compare()` (`:130,152`) use `strtolower`**, as you say. It stops mattering for tags: rule values and `customer.tags` values are keys (ASCII, lowercase), never names. No change to `Operators`.
- **`Compiler::rule()` (`:241`) sends `matches_any`, `matches_all`, `matches_none` and `is_any_of` to `in()` (`:482`).** No list field declares `query` today, so nothing is wrong yet; a tag field would be. CP2 makes the list branch refuse `matches_all` / `matches_none` for a plain column (`ruleComparison`) and handles tags before it.
- **`customer` objects.** `CustomerData::user_id()` (`:58`) is 0 for a guest, `WC_Order` uses `get_customer_id()`. `paid_ids()` (`:165`) reads by account and by lowercased billing email. `RefResolver::account()` fills an empty billing email from the account's email in memory (`RefResolver.php:108`). `EmailCustomer` (bare email, id 0) is what a payload `email` and a guest reviewer give.
- **`CustomerEntity` is accounts only** (`CustomerEntity.php:11`). A guest's tags are visible in conditions, not in Get customers (decision "Get customers: accounts only").
- **`update_customer_meta` is Pro** (`includes/Pro/Workflow/Actions/UpdateCustomerMeta.php`). Tags are Free, so it is only the model for the `changed` output and `precheck()`.
- **Search.** `SearchRoutes` allows `products|categories|coupons` (`:36`, permission `can_manage` = `manage_options`, `RestAPI.php:287`); `DataItem` documents `search` as `product`, `category` or `coupon`; TS `SearchType` (`searchSelect.query.ts:7`) mirrors it; `SearchSelect` is a multi-chip picker, not creatable.
- **`Field::text()->suggest()` is a text input with suggestions** (`Field.php:260`): it stores what is typed, so it cannot store a key beside a name. The tag steps need a small custom TS form (the dev convention allows one for what `fields()` can't draw).
- **Extension templates may only use public core steps (§12 of `extension-api.md`).** The tag steps and trigger join that table; template 8 needs them there.
- **Facts are stored by `refs()`** (`RunFailed.php:120`, `OrderStatusChanged.php`): the run keeps a snapshot; `matches()` reads `context()`.
- **`Dispatcher`**: `in_chain` (`:716`) refuses a workflow inside its own chain; `LOOP_LIMIT` 100 per subject (`:22`, `:199`); `Validator::warnings` (`:325`) shows `may_refire` for an action whose `emits()` names the workflow's trigger.
- **Privacy** (`PersonalData.php`): export page 1 holds carts, unsubscribe and claims; erase removes carts and claims after the runs, on the last page. `PersonSubjects::for_email()` already finds the account ids behind an email (billing email meta and account email).
- **`Schema::maybe_install()` returns while another request holds the install lock** (`:48-58`), so a request can run with `yaymatik_db_version` still `'12'` and no tag tables.
- **Pro order field order list** `OrderProData::ORDER` (`:16`) and the customer one name every field; `tags` joins both lists.
- **`dev/ecosystem/yaysmtp`**: one trigger, `yaysmtp_email_failed`, providing `yaysmtp_email` only; no bounce, no customer.

## Approach

### T1 Schema (DB 13): two tables, plus `name_key`
- `tags`: `id`, `tag_key` varchar(100) UNIQUE, `name_key` varchar(100) UNIQUE, `name` varchar(100), `created_at`.
- `tag_links`: `tag_id` bigint, `object_type` varchar(10) (`customer` | `order`), `object_id` bigint NOT NULL DEFAULT 0, `email` varchar(190) NOT NULL DEFAULT '', `created_at`; `PRIMARY KEY (tag_id, object_type, object_id, email)` (the unique key; the two-space rule of dbDelta, as `run_emails`), `KEY object (object_type, object_id)`, `KEY email (object_type, email)`. No nullable key column: an account link is `object_id = user id, email = ''`; a guest link `object_id = 0, email = <lowercased>`; an order link `object_id = order id, email = ''`.
- **Against your recommendation: one more column, `name_key`.** Your two-table split fixes rename, but a typed name has to find its tag, and `tag_key` never changes. Without `name_key`, a new tag named like a renamed one would resolve to the renamed tag (the old key) or collide with it. `name_key` is what the current name makes (same function as `tag_key`), unique, updated on rename. It is ASCII, so no MySQL collation decides whether two names are the same tag.
- Both tables are checked in `install()` (names list) before `update_option`; `Uninstaller::TABLES` gets both; they are per site (`$wpdb->prefix`), user meta is network-wide, so a multisite user has separate tags per site.
- Reads join `tags`, so a link whose tag row is gone never shows.
- **Plain email, not a hash** (your item 3 doesn't say; the claim keys do hash). Segments (v1.2) must send to a tagged guest, so the address must be readable. Same 190-char rule as `unsubscribes`; a longer address is refused ("won't act"), never cut. Same collation caveat as `unsubscribes` and `carts`: an accent-folding collation could treat two internationalised addresses as one; accepted, as there.

### T2 `tag_key` and names
- `TagKey::from( $name )`: sanitize (`sanitize_text_field`, spaces collapsed, ≤ 100 characters else refused with a message, never cut); NFC if `Normalizer` exists; `mb_strtolower`; `remove_accents`; strip combining marks; non-alphanumerics → `-`; trim `-`; slug cut at 60.
- **A short hash (8 hex of sha256 of the `mb_strtolower` form) is added when the key is lossy**: characters left outside ASCII, an empty slug, or a cut slug. "日本 VIP" → `vip-<hash>`, "🔥" → `tag-<hash>`, "Đại lý" → `dai-ly` (all ASCII after `remove_accents`, so no hash), "ĐẠI LÝ" and "đại lý" → `dai-ly`. Pure ASCII names stay readable (`email-bounced`).
- **Two names with one key are one tag** ("VIP", "vip", " Vip "; also "Đại lý" and "Dai ly": accent-only differences count as the same name, as a Vietnamese store typing without accents expects). Add by name finds the existing tag; the first spelling stays the display name. Rename to a name whose `name_key` another tag holds is refused ("A tag with this name exists"); a case change of its own name is allowed.
- **A new tag named like a renamed one**: A (`vip`) renamed "Gold" has `name_key` `gold`. A new "VIP" has `name_key` `vip` (free) but `tag_key` `vip` is A's: it gets `vip-2` (`-3`, …). Workflows pointing at `vip` still mean A.
- **A deleted tag still used by a workflow**: the graph keeps the key and name. Add recreates it with that key and name (templates need this on a fresh site); Remove has nothing to remove (`changed` false); conditions on it never match; Get data filters on it find nothing. Tags page "where used" is read before delete and the confirm lists the workflows. The tag picker shows a saved key whose tag is gone as the key with "(deleted)".
- `tag_key` is made once and never changes; graphs, rules, templates and extension templates store it.

### T3 Customer identity
- **Write**: `user_id > 0` → the account (`object_id`); else the lowercased, trimmed billing email (`email`). Neither (no account, no usable email) → "won't act".
- **Read** (`customer.tags` value, trigger match, Remove): account links ∪ links on the object's billing email ∪ (for an account) links on its account email. A guest reads email links only: never an account's tags (D7 of the decisions doc: anyone can type someone else's email). **Remove clears the same set**, so a read after Remove is false.
- Cases, each with a test:
  - *Guest who later registers*: the email links stay; the new account reads them through its account email; the guest's old links are never moved (no migration, no rewrite of rows).
  - *Account holder checking out as guest* (order `customer_id` 0, billing email = account email): the order's customer is a guest, so it writes and reads email links only; it does not see the account's tags (D7). The account later reads the email links.
  - *A bounce that knows only the address*: payload `email` → `EmailCustomer` → email link; an account with that email reads it from then on.
  - *Changed account email*: account links stay with the account; email links of the old address stay with the old address (erase by that address removes them).
  - *Account whose order types another billing email*: reads and Remove include that address's links too (the same shape as `paid_ids()`); the cost is that a typed address borrows that address's tags. Writes always go to the account. Accepted and documented.
  - *Deleted user*: `delete_user` removes the account links. Email links stay (erase by email removes them). On multisite the hook runs for the site it fired on; other sites keep unreadable rows (the read joins nothing for a missing user; a retention sweep is out of scope).
  - *Deleted order*: `woocommerce_delete_order` removes its links (verified on posts and HPOS in `check-tags`); trashing keeps them.
- No in-request cache: a Condition after Add tag in one run must see the new tag; two indexed queries per read.

### T4 Actions
`add_customer_tag`, `remove_customer_tag` (category customer, `requires` customer), `add_order_tag`, `remove_order_tag` (category order, `requires` order). Folder `includes/Workflow/Actions/`, listed in `WoocommerceModule`.
- Config `tag` (the key, required, `^[a-z0-9][a-z0-9-]{0,99}$`) and `name` (display, ≤ 100). **No merge tags**: a `{{ … }}` name would make unlimited tags; the form takes a pick or a typed name, and a typed name becomes a tag through `POST /tags` (find or create) when picked, so the saved key is the server's. `validate()` checks the pattern.
- `run()`: Add creates a missing tag (key and name from config), then inserts the link; Remove deletes the link. Output `changed` (boolean): true only if a row was inserted or deleted. Outputs hold no values (runs keep refs only).
- `precheck()` "won't act": customer actions with no account and no usable email → Skipped "This customer has no account or email."; order actions with no order → Skipped; an address over 190 characters → Skipped. Tag tables not ready (T11) → Failed with retry. `has_effects()` stays true, so a test run calls `test()` → `precheck()` → sample outputs: no tag created, no link written (asserted with a write-counting `FakeWpdb`).
- In a For each body they act on the loop item (loop-actions); no code for it.
- `add_customer_tag` and `add_order_tag` do not `emit` order triggers; `add_customer_tag::emits()` = `[ 'customer_tag_added' ]`, so `Validator::warnings` shows `may_refire` on a workflow whose trigger is Customer tag added.

### T5 Trigger `customer_tag_added`
- Settings: `tag` (key) and `name`; empty = any tag. Fact `tag` = the tag's name at event time (stored by `refs()`, so a rename never changes an old run). `matches()` compares keys from the context; a test run has no tag, so it leaves the tag out (as `from` in Order status changed).
- **One writer.** `TagStore::add_customer()` is the only place that inserts a customer link. It runs `INSERT IGNORE` and fires the internal action `yaymatik_customer_tag_added` only if `rows_affected` is 1: an existing link, a concurrent request that lost the insert, or a re-add never fires. A workflow action, a future caller, and the check script all go through it. (An internal hook with one listener, like `yaymatik_trigger_provides`; not Extension API.)
- Args: `user_id` or `email`, `tag` (key), `name`. `subject()`: `user:<id>` or `TriggerClaimStore::email_key( $email )`; no plain email in a subject. `context()`: `RefResolver::account()` or `EmailCustomer`; null when the account is gone. `refs()`: `user:<id>` ref, or the bare email for a guest (the run index and erase match a whole value, as `RefMap`).
- `claims_per_workflow()` false and no `claim()`: every real insert is an event. `test_pick()` = `customer` (a test run starts on a picked account with no tag; the form says so); no order variant.
- **Loops.** The event fires inside a run, so the Dispatcher knows the parent: `in_chain` stops a workflow restarting itself; two workflows that add and remove each other's tags stop at the chain check, and a flood from separate roots stops at `LOOP_LIMIT` (100 per `user:<id>`) like any other trigger. Tests: add / remove loop of two workflows (one adds B when A is added, the other removes and re-adds A when B is added) ends with no more than one run each; 101 starts on one subject trip `LOOP_LIMIT`; the warning shows.
- No order tag trigger in 1.1.

### T6 Fields
- `customer.tags` in `CustomerData`, `order.tags` in `OrderData` (Free): `TYPE_LIST`, `value` = keys, `display` = names (merge tags print names), `search` = `tag`, no `options`, no `query` for customer (declaration `[ 'tags' => 'customer' ]`, see T7) and `[ 'tags' => 'order' ]` for orders. `sample` value `[ 'vip' ]` with text "VIP". Added to the Pro field order lists.
- `SearchRoutes` gets `tags` (term search on `name`, 20 per page, `include[]` by key for saved chips); TS `SearchType` gains `tag`; the `DataItem` doc line lists it. PHP `search` value and TS type are checked by the catalog parity test and `meta-fixture`.
- Custom TS form for the four actions and the trigger setting (`TagSelect`: single pick, "Create “<typed>”" row, saved key labelled by `include[]`). It sits in `steps/core/fields/` beside `SearchSelect` and reuses its query hooks.

### T7 Get orders / Get customers filter by tags
- A field declares `query => [ 'tags' => 'order' | 'customer' ]`. `Compiler::rule()` handles it before `column()`: `matches_any` → one `EXISTS`; `matches_all` → an `EXISTS` per key, ANDed; `matches_none` → `NOT (any)`, so rows with no tag match. Always `EXISTS` / `NOT EXISTS` (no join), so no `DISTINCT` is added by tags. Keys are placeholders; each rule is capped at `MAX_LIST` (50) for any / none and 10 for all.
- **Whitelisted per Entity**: `Entity::tags()` returns how a row identifies itself (`type`, id expression, email expressions) or null. Orders (posts and HPOS): `type order`, `b.<id column>`. Customers: `type customer`, `b.ID`, and the two email expressions `LOWER(b.user_email)` and the billing-email meta (`LOWER(TRIM(…))`), so the SQL equals the PHP read of T3 (three `EXISTS` per key, OR'd). Products and coupons return null → `queryField`. The existing list branch refuses `matches_all` / `matches_none` on a plain column.
- Per-key subquery: `SELECT 1 FROM tag_links l JOIN tags t ON t.id = l.tag_id WHERE t.tag_key IN (…) AND l.object_type = 'order' AND l.object_id = b.id` — uses the primary key and `object`. EXPLAIN in `check-tags --bench`: 20,000 customers and 50,000 links; ids query, count query and preview count all use indexes (`ref`, no scan of `tag_links`).
- The Get data editor's rule picker gets the tag field through the catalog (`search` = `tag`, labels by `include[]`); preview and run read the same SQL (QG decision).

### T8 Admin
- **Tags page** (`#/tags`, a third header link "Tags"): search, 20 per page, columns Name, Customers, Orders, Used in; Rename (dialog; 409 shows "A tag with this name exists"), Delete (confirm dialog names the workflows that use it and the number of links; deleting removes the tag row, then its links). REST under `yaymatik/v1/tags`: `GET /tags`, `POST /tags` (find or create by name), `PATCH /tags/<key>`, `DELETE /tags/<key>`; all `can_manage`. Counts come from one grouped query on the page's ids; "customers" counts links (an account and an email link of one person count twice).
- **Used in**: `TagUsage` reads the latest graph of every workflow (live and draft), decodes it, and collects keys from the four actions' and the trigger's `config.tag` and from rule values on `customer.tags` / `order.tags` at any depth (conditions, Switch, Get data filters). Cached per request.
- **Order edit screen box "Tags"** on `wc_get_page_screen_id( 'shop-order' )` (posts and HPOS): a `selectWoo` multi-select (WooCommerce's own script) pre-filled with the order's tags, search through an `admin-ajax` action `yaymatik_search_tags`, new names sent as `new:<name>`. Saved on `woocommerce_process_shop_order_meta` (fires for both stores): `wp_verify_nonce` on the box's own nonce **and** `current_user_can( 'edit_shop_order', $order_id )`; the AJAX action checks its nonce and `edit_shop_orders`. Neither calls a `can_manage` route, so a shop manager can tag. A shop manager may create a tag by name (it is only a label; names are sanitized and length-checked).
- **Not on the user profile in 1.1** (left out on purpose): a second editing surface needs its own nonce and capability path, and Get customers with a tag filter (its preview lists the accounts) already answers "who has this tag". Add it if Jack wants it.
- The order box and Tags page use `TagStore`; order tag writes fire no trigger.

### T9 Privacy
- **Export** (page 1, `yaymatik-tags` group): the person's customer tags (account links of every account found by `PersonSubjects`' lookup, and email links) and the tags on their orders (orders found by billing email; capped at 200 per request, "and N more" line).
- **Erase** (last page, after runs and carts, in the same place as carts): deletes customer links for the person's accounts and the email; `items_removed` set. **Order tags are kept**: they sit on the order WooCommerce keeps for accounting, hold no personal data (a store-chosen label), and the order's own WooCommerce anonymiser governs the order. The erase message says so. If the tables are not ready, erase reports `items_retained` with the usual log message.
- Policy text gets one sentence (tags stored for a customer, removed on erase).
- Uninstall drops both tables (`Uninstaller::TABLES`); `check-plugin-lifecycle` expects 10 tables.

### T10 Template 8 and "stop marketing"
- `dev/ecosystem/yaysmtp`: new trigger `yaysmtp_email_bounced` (provides `customer`; fact `type` enum `hard` | `soft`), the template "Email bounced → tag the customer" (`trigger` → Condition `trigger.type is hard` → `add_customer_tag` with `tag` `email-bounced`, `name` "Email bounced"), the fake adapter fires it with payload `email`. `docs/extensions-roadmap.md` template 8 line updated; the YaySMTP team list below goes to `.claude/plans/ecosystem/` notes.
- **What YaySMTP must send**: `do_action( 'yaymatik_fire', 'yaysmtp_email_bounced', [ 'email' => <recipient, one address>, 'type' => 'hard'|'soft', 'event_id' => 'yaysmtp_bounce_<log id>' ] )` per bounced recipient, once per log row; hard bounces only for `hard`; no names or other personal data; only when the provider reports a bounce (not a send failure, that is `yaysmtp_email_failed`); API 1.1 (`email` payload key).
- **"Stop marketing": (a) now, (b) in 9b.** Plan 9 ships the tag only: other workflows exclude it with a Condition `customer.tags matches none of Email bounced`; template 8's "Before you start" line says so. Core must not honour a tag on its own (magic). Plan 9b adds an Unsubscribe action (consent channel `email`) and template 8 gains that step, so the tag stays a label and the unsubscribe is the consent record. Recorded in the decisions doc.

### T11 What a 1.0 site sees
- After this PR alone: DB 8 → 13 (1.0.0 zips) or 12 → 13; two new empty tables; no graph, run, claim or unsubscribe row changes. The catalog gains four actions, a trigger and two fields; saved 1.0 workflows and pinned versions validate as before.
- **Reads during another request's install** (`maybe_install` returned on its lock; `yaymatik_db_version` still old): `TagStore::ready()` compares the option with the constant (autoloaded, no query). Not ready: the actions Fail with retry, the trigger never fires (nothing writes), `customer.tags` / `order.tags` **throw** (the step fails; an empty list would make `matches_none` send marketing to a tagged customer), Get data with a tag rule fails, the Tags page and order box show "Tags are being set up; reload in a minute", export reports the group empty and erase retains. Tests: not-ready paths with a fake option; the Executor turns the throw into a failed step (verified in CP2).

## Checkpoints
0. ✅ **README split** (51c78f0) — Risk 1 — row 9 → 9 tags / 9b consent, scope sections.
1. **Schema, `TagKey`, `TagStore`** — Risk 3 — DB 13, tables, install check, uninstall; `TagKey`; `TagStore` (find / create / rename / delete by key and name, add / remove / read for customers and orders, grouped counts, `ready()`, delete hooks for users and orders). PHPUnit: `TagKey` (Vietnamese incl. NFD, Japanese, emoji, case, accents-only, long names, hash stable across case) · create / rename / collision cases from T2 · identity union and every case in T3 · insert-once and the fire-once hook · not-ready · `SchemaTest` (13, both tables, install keeps the old version when one is missing) · `UninstallerTest`. `check-upgrade` / lifecycle expectations updated (`'13'`, 10 tables).
2. **Fields, search, compiler path** — Risk 2 — `customer.tags`, `order.tags`, `search` `tag`, `SearchRoutes` `tags`, `Entity::tags()`, compiler EXISTS path, list-branch fix, TS `SearchType`, `meta-fixture` (both fixtures). PHPUnit: compiler SQL per operator and Entity (posts, HPOS, customers), caps, products refused, `matches_all` on a plain list column refused, keys never inline; `SearchRoutes` pages and `include[]`; the Executor fails a step on a not-ready read. vitest: parity and `SearchSelect` with `tag`.
3. **Actions** — Risk 2 — four actions, `WoocommerceModule`, custom TS form (`TagSelect`) and registry lines, `validate()`, `precheck()`, `emits()`. PHPUnit per action: add, add twice (`changed` false), remove, remove missing, creates a missing tag, deleted tag recreated, no account / email / order, 191-char email, test run (no tag, no link, sample outputs), For each over customers and orders (loop item), Validator `requires` and `may_refire`, not-ready fails with retry. vitest: form checks, pick vs create, saved key label.
4. **Trigger `customer_tag_added`** — Risk 3 — trigger, internal action, subject, refs, test pick, TS step. PHPUnit: fires only on a real insert (twice, concurrent loser, remove then add), account and guest subjects (no plain email), any / one tag, test run, `LOOP_LIMIT` and in_chain with two workflows, `may_refire`. A real run chain on the Dispatcher fake.
5. **REST, Tags page** — Risk 2 — `TagRoutes`, `TagUsage`, header link, page, rename and delete dialogs, "where used". PHPUnit: routes' permission (`can_manage`), 409 on a taken name, delete removes links, usage across live and draft, nested rules. vitest: page, dialogs, 409 message.
6. **Order edit box** — Risk 3 — meta box, `selectWoo` script (`assets/js/order-tags.js`), AJAX search, save on `woocommerce_process_shop_order_meta`, order delete hook. PHPUnit: nonce missing / bad, no `edit_shop_order`, new names, removal, no `can_manage`. Browser on both stores in CP9.
7. **Privacy** — Risk 3 — export group, erase on the last page, policy text. PHPUnit: export (account + email + orders), erase (account, email, both, order tags kept, not-ready retained), pages. `check-privacy-index` unchanged.
8. **Template 8, docs, fixtures** — Risk 1 — yaysmtp scaffold (trigger, fake adapter, template), `extension-api.md` §12 and changelog 1.1.0, `docs/workflow-core-design.md` and decisions "TG. Tags", roadmap lines, `./run.sh extension-core` (md and `extension-api-core.json`), `meta-fixture`, `SurfaceTest` unchanged, `check-ecosystem`.
9. **Checks, upgrade, summary** — Risk 2 — `dev/scripts/check-tags.{sh,php}` (`--wp-env`, in `check-all`'s wp-env-only list): posts and HPOS; Add / Remove for account, guest, bounce email, order; trigger from the action; Get customers and Get orders filters (any / all / none) equal to the PHP read; delete user and order; erase and export; order box save with a shop-manager user (no `manage_options`) and without the cap; test run writes nothing; cleans up in a `finally` / trap; `--bench`: 20,000 users and 50,000 links bulk-inserted, EXPLAIN of the three queries, removed after. `check-upgrade` from `/Users/imac/yaymatik-submitted/` on three paths (Lite→Lite, Pro→Pro, Lite→Pro: DB 8 → 13) and 12 → 13 from a build of develop 7463468: both tables exist, waiting runs, failed runs, graphs, claims and unsubscribes unchanged. Then `test:php`, `test:php:lite`, `pnpm test`, `test:lite`, lint, `lint:php`, build, `check-lite-zip`, `check-edition`, `check-all --wp-env`; `tags-summary.md`; PR text `.claude/local/plans/dev/tags-pr.md`; README row 9 ✅ with the last code hash.

## Jack's browser steps (wp-env or `https://wp.test/wp-admin/`; Pro or Lite)
Labels marked * are fixed by this plan; /wdev replaces them with the built text before handing over.
1. Open `https://wp.test/wp-admin/admin.php?page=yaymatik`. In the header click **Tags***. Expect an empty list and "No tags yet."
2. Click **Workflows**, **Create workflow**, start from scratch; trigger **Order paid**; add the action **Add customer tag***. In the tag field type `VIP`, click **Create “VIP”***. Expect a chip `VIP`.
3. Add **Add order tag***, type `Rush order`, create it. Save and **Activate**.
4. In **WooCommerce → Orders** create an order for a guest with billing email `tagguest@example.com`, mark it Processing then Completed (Order paid starts). Open the workflow's runs: both tag steps Completed; `changed` is yes.
5. Open the order. In the **Tags*** box expect `Rush order`. Add `Fragile` (type, Enter), click **Update**. Reload: `Rush order` and `Fragile` stay. Remove `Fragile`, update, reload: gone.
6. Header **Tags***: three rows (`VIP` 1 customer, `Rush order` 1 order, `Fragile` 0). Used in: the workflow name on `VIP` and `Rush order`. Search `rush`: one row.
7. **Rename** `VIP` to `Gold`. Open the workflow: the step reads Gold (same key); run the order again (Run history → a new order): the guest still has the tag, no duplicate tag appears on the Tags page.
8. Create a new workflow, trigger **Customer tag added***, tag `Gold`; action **Send internal email** to yourself. Activate. In workflow 1 run a new order for `tagguest@example.com`: no mail (the tag already exists). Create an order for `tagguest2@example.com`: one mail, run subject is an `email:` hash, not the address.
9. Add **Add customer tag** to the second workflow too: expect the "may start itself again" warning on that step.
10. Workflow 3: trigger **Manual**, **Get customers***, filter **Customer tags***, **matches none of** `Gold`; the preview lists accounts without the tag. Change to **matches any of** `Gold`: accounts with it (guests never appear: accounts only).
11. **Test run** on workflow 1 on an order: steps show held back; Tags page counts unchanged.
12. Delete tag `Fragile`: dialog says it is used by no workflow. Delete `Gold`: dialog lists workflows 1 and 2; confirm; run an order again: Gold is recreated by Add.
13. As a user with the Shop manager role (no Settings menu), open an order, add a tag in the box, update: it saves. Open `https://wp.test/wp-json/yaymatik/v1/tags` as that user: 403.
14. **Tools → Erase Personal Data**, request for `tagguest@example.com`, run it: tags of that guest gone; `Rush order` on the order stays (message says so). **Export** first on another address: a "Tags" group.
15. Posts and HPOS: repeat steps 4–5 after **WooCommerce → Settings → Advanced → Features** switches order storage.

## Risks for code review
`INSERT IGNORE` rows_affected as the only trigger source (and a fallback writer someone adds later); `NOT EXISTS` with `matches_none` for guests vs accounts (SQL equals PHP read); the OR of three EXISTS per key on `wp_users` at scale; throw on not-ready reaching every step that reads `customer.tags`; nonce + capability on the order box and AJAX (a shop manager path, no `can_manage`); order delete hook on both stores; the rename / `name_key` / suffix logic under two concurrent creates; `remove_accents` and NFC/NFD on sites without `intl`; erase ordering (runs and carts first, tags on the last page) and idempotence on a re-run; `TagUsage` decoding every live and draft graph; `selectWoo` creating tags on a typo; the borrowed-email read for an account order.

## Out of Scope
Order tag trigger; tagging from the user profile, the orders list or in bulk; tag colours, descriptions, hierarchy; network-wide tags; a public hook or API to tag from another plugin (an extension fires a workflow whose action tags); merge tags in tag names; tag-based marketing exclusion inside core (9b's consent); an Unsubscribe action (9b); import / export of tags; a sweep of links left by deleted users on other multisite blogs; guests in Get customers (accounts only, v1.2 segments); counts by customer rather than by link.

## Decisions
- Two tables plus `name_key`; plain lowercased email in links; one tag namespace for customers and orders.
- `tag_key` made once, ASCII, hashed when lossy; graphs and rules store keys; Add recreates a deleted tag from its stored key and name.
- Accent-only name differences are one tag; a new tag named like a renamed one gets a suffixed key.
- Write to the account else the email; read and Remove use the union; a guest never reads an account's tags.
- Not-ready reads fail the step, never read as "no tags".
- EXISTS filters, whitelisted per Entity; the plain-list `matches_all` / `matches_none` refusal.
- Order box and Tags page do not share routes (shop managers); no profile surface in 1.1.
- Erase keeps order tags; Template 8 tags in 9, the Unsubscribe step arrives in 9b.

## Deviations
None yet. Differences from your recommendations: `name_key` (T1); plain email kept (T1); profile left out with the reason (T8); the Unsubscribe action goes to 9b (T10).

## Meta
- Target branch: feature/v11-tags
- Base branch: develop
