# Plan: v11/query-get-data

## Goal
Get orders, Get customers, Get products and Get coupons: Free steps that count rows in SQL and hand them to For each page by page, filtered by the same rules as Condition and Switch.

## Approach

Built on for-each (`ListSource`, `ListSources`, `RefList`, `FieldSource`). 1.0 data is untouched.

### Findings that shape it
- **Step outputs are plain data.** `Scope::from_array` decodes Refs in `trigger` only, so a step can't store a list of Refs. Get data stores a descriptor instead (no Refs, no SQL) and the source rebuilds the query from it.
- **`ListSources::from()` alone is not enough: `ForEachItem` changes a little.** Its `source` is a select over the fixed `ListSources::paths()`, and `item_type()` reads the same table. A Get data list lives at `steps.<id>.<list>`, which no static table can hold. The change stays in `fields()` / `validate()` / `context_error()` / `item_type()`. `Executor`, `Container`, `next()` and `batch_read()` are untouched. This breaks the brief's "no change to ForEachItem" (decision D1).
- **No field declares a column or meta key yet.** D10 is built here: `DataItem` fields get one optional `query` declaration.
- **Core has no product or coupon entity** (for-each CP1 note). `ProductData` and `CouponData` are new, reached only through a list (`standalone()` false).
- **Billing getters differ from SQL in one place:** `RefResolver::account()` fills a blank billing email and first name from the account. A customer field declares `query` only where its SQL equals what `value()` returns (`email` and `first_name` declare that fallback).

### Declaration (D10)
Field key `query` in `DataItem::define()`, one of:
- `[ 'column' => '<name>' ]`: a name from the entity's own table map in code (`QueryEntity`), resolved per store. Never a raw column from config.
- `[ 'meta_key' => '<key>' ]`: a constant in the field's declaration.
- `[ 'meta' => 'user'|'order' ]` (Pro `*.meta` fields): the key comes from the rule, checked by `MetaKeys` (`user_blocked` / `order_blocked`, length ≤ 191) before it is used.
- Optional `'fallback' => [ 'column' => … ]`.

A field with no `query` is refused in a filter with a Validator message (`Messages::get( 'queryField' )`). `DataItem::fields()` drops `query` from every item registered through the Extension API (`ExtensionDataItem`), so only core and Pro declare it, and an extension's fields stay refused. The Extension API stays 1.0.x: no new key, no changelog entry.

### Query layer (`includes/Workflow/Core/Query/`, pure PHP, no `$wpdb` in the compiler)
- `QueryEntity` (order, customer, product, coupon): table map per store, id column, base predicate (orders: type `shop_order`, status in `wc_get_order_statuses()` read at run time, so `checkout-draft`, `trash`, `auto-draft` and `shop_order_refund` never match; `product` and `shop_coupon` not trashed; accounts whose `$wpdb->get_blog_prefix() . 'capabilities'` holds the `customer` role, so a multisite blog reads its own role), preview label.
- `OrderTables`: the HPOS / posts switch, taken out of `CustomerStats::paid_set()` so both use it (no second SQL layer). `CustomerStats` output and tests stay as they are.
- `Compiler`: descriptor → `[ sql, params ]`. Operators map one to one: `equal`, `not_equal`, number comparisons, `contains` / `starts_with` / `ends_with` (`esc_like`), `is_empty`, enum `is` / `is_not` / `is_any_of`, date `before` / `after` / `in_last` / `is_set`, boolean. An operator without a mapping is refused with `ruleComparison`.
  - Values only through `prepare` placeholders; identifiers only through `%i` and the entity map.
  - Rules ≤ 10, list values ≤ 50. One `LEFT JOIN` per distinct meta key (≤ 10).
  - Date rules turn a store-time day into a GMT range, as the Order date field reads it.
  - A group (`match` + `rules`, Pro shape) nests one level as `( … AND/OR … )`.
- Keyset: `WHERE id < cursor ORDER BY id DESC LIMIT n+1`, or `id > cursor … ASC`. The cursor is the last id read. No `OFFSET`. Every page ends in `LIMIT`.
- `max_id` is read once when the step runs and frozen in the descriptor. It bounds new rows only: an order created during a Wait is never in the list.
- Filters are re-evaluated on every page, not frozen. An order whose status (or any filtered field) changes during a Wait can leave or join the list, so the loop's item count can differ from `count`, which is exact as of the step. This is documented in `workflow-core-design.md` (one line, CP6) and tested.
- Relative dates (`in_last`) are turned into absolute GMT bounds when the step runs, not on each page.
- `count`: `SELECT COUNT(*)` over the same `WHERE`, no rows loaded.
- A failed query throws `RuntimeException` (like `CustomerStats::check()`), so an error never reads as "no rows".

### Get data steps
- Four classes (`get_orders`, `get_customers`, `get_products`, `get_coupons`) on one abstract `GetData extends Action`, listed in `WoocommerceModule::actions()`. Free.
- Settings: `match` (all / any), `filters` (`Field::rules`, up to 10), `sort` (newest first / oldest first, by id).
- The rules go through the registered condition step (`Criteria`, or `CriteriaPro` on Pro), as `SwitchCases` does. Their `FieldSource` is new `FieldSource::entity( $type )`, which reads that entity's fields only, so `product` and `coupon` need no standalone item.
- Filter values are fixed values only in 1.1 (decision D2). This keeps the preview identical to the run.
- Outputs: `count` (number); Get orders also `total` (money, store currency, CP4); a list output (`orders`, `customers`, `products`, `coupons`: `list<entity<…>>`).
- `run()` computes `count` (and `total`) and stores the descriptor under the list key.
- The list key maps to an entity, so `item_type()` needs no graph.
- `ListSources::from()`: a path `steps.<id>.<list>` reads the descriptor from the scope, re-validates it through the compiler's whitelist (never trusting stored data as SQL) and returns a `QuerySource implements ListSource`. A cursor from a 1.0 `RefList` is never passed to it.
- `ForEachItem`: `source` also accepts `steps.<id>.<list>` of a Get data step that is above it. The Validator checks that the step exists, is a Get data step, and its list key. `Executor` is unchanged.
- `inactive_plugin()`: WooCommerce off → Skipped, like other WooCommerce steps.
- `handles()`: one path (default).
- The list output holds the descriptor, never rows, so it is hidden everywhere a value is read:
  - not offered by the tag picker (`mergeTag` false) or the rule picker (not conditional);
  - as a template tag it renders empty;
  - the descriptor never shows in an email, a Set variable value or run detail (the run detail output list skips it; the row shows `count`).
- The step and its fields stay declarative, so the AI catalog reads them as they are.

### Entities and fields (what declares `query`)
| Entity | Declared fields | Refused in 1.1 (no `query`) |
|---|---|---|
| order | total, status, payment_method, created_date, paid_date, completed_date, billing_country, shipping_country, customer_note, is_guest | subtotal, item_count, product_ids, category_ids, coupon_codes (item and term joins), customer and items relations |
| customer (accounts with the `customer` role) | email, first_name (with fallback), last_name, phone, billing_country; new `registered` date | order count and total spent (WooCommerce's cached values don't subtract refunds), is_first_order, unsubscribed |
| product (`product` post type; variations out) | name, sku, price, status, stock_status, stock quantity, created date | categories, tags, type (taxonomy joins) |
| coupon (`shop_coupon`) | code, discount type, amount, expiry date, usage count, usage limit, free shipping | none known |

The Pro `customer.meta` and `order.meta` fields (CriteriaPro) are offered only in Pro, with the key from the rule through `MetaKeys`.

### Coupon as an entity (D33)
- `CouponData` (id `coupon`) with a `RefResolver` loader (`\WC_Coupon`). Get coupons gives `loop.item.code`, `amount` and so on.
- `GenerateCoupon` is not touched: same four outputs (`code`, `amount`, `expires_at`, `box`), same `sample_outputs`.
- Find coupon and the coupon-tag source check stay in plan 10.

### Multi-currency totals
Orders hold their total in the order's own currency. Rate sources found in the code of the plugins in `wp-content/plugins` (keys read from their source). Each is used only after CP4 confirms from its code what the rate converts to what. A source whose direction CP4 can't confirm from the plugin's code is dropped, and its orders count as stored.
| Plugin | Order meta | Seen at |
|---|---|---|
| WooCommerce Currency Switcher (WOOCS) | `_woocs_order_rate`, `_woocs_order_base_currency` | `classes/woocs_hpos.php` (set at lines 80–83, read at 67, used in `back_convert()`), `classes/reports.php:81` |
| YayCurrency | `yay_currency_order_rate` | `includes/templates/metaboxes/order-info.php:16–22`. Its fallback (`yay_currency_checkout_original_total`) is not copied: no rate meta means as stored |

- **CURCY is not read in 1.1.** Its rate sits in a serialized array (`wmc_order_info`), which SQL can't read. Its orders count as stored, in the filter and in `total` alike.
- **The filter and `total` always agree:** one SQL expression, built once from the confirmed sources, serves the `order.total` filter and the `total` output. No PHP-side conversion exists.
- Not read: CURCY, WCML (`_custom_conversion_rate` is on products), WooPayments (not installed here, can't be verified) and the rest. Orders with another currency and no known rate count as stored.
- Applies to: the Get orders `total` output and the `order.total` filter. Money fields elsewhere stay as stored (no change to CustomerStats).

### Panel preview
`POST /yaymatik/v1/query/preview` (`Engine/API/QueryRoutes.php`, registered in `RestAPI`):
- Capability `manage_woocommerce` (`can_email`'s check: it reads store orders and customers), not the admin-page one.
- Body: step id and unsaved config. It runs the step's own `sanitize()`, `validate()` and `Compiler`.
- Returns the first 5 rows `{ id, label }` (a constant, not a parameter) and a count capped at 1,000: `SELECT COUNT(*) FROM ( SELECT 1 … LIMIT 1001 ) t`. A result of 1,001 shows as "1,000+". The run's `count` stays an exact `COUNT(*)`.
- Fixed filter values make this the same query as the run.
- No variables, so no scope is needed.

### Editions
- Get data steps are not in `ProCatalog`. The runtime and the four steps are Free.
- A group rule is a data shape the compiler reads; Free's `Criteria::sanitize()` never produces one. A saved group in Free stays "needs Pro" through `ProUsage`, as today.
- The Pro meta field declarations live in `includes/Pro/Workflow/DataItems/*ProData.php`. Free code never imports Pro.
- `check-lite-zip` already lists Pro step ids and templates. This plan adds a PHPUnit lite test that Get customers in Lite offers no `customer.meta`, and `pnpm test:php:lite`.

### DB
- **No schema change.** Queries read WooCommerce's tables; the descriptor sits inside the existing `run_steps.output` and scope JSON. `Schema::DB_VERSION` stays 10.
- Proof: `check-upgrade` asserts `db_version` 10, `dbDelta` makes no diff, and the 1.0 checks still pass. A new workflow is created on the upgraded site.
- New indexes: none. We use WooCommerce's. Unindexed filters (`total_amount`, meta values) are bounded by the keyset `LIMIT` for rows. The `COUNT` can scan; it's a review risk.

### Upgrade test (`check-upgrade`, from `/Users/imac/yaymatik-submitted/`, Lite → Lite, Pro → Pro, Lite → Pro)
Today's checks stay (the 1.0 waiting run resumes after the upgrade). Added: a workflow Order created → Get orders (status and total filters) → For each → body: Condition `loop.index` equal to 2 → Yes: Wait 1 minute → Add order note; No: Add order note → done: staff email with the count.
- The Wait runs for item 2 only (the Condition), and the harness wakes it by moving `wait_until` back, as the existing loop check does. It never waits per item and never advances Action Scheduler time.
- The 120 fixture orders (matching statuses and totals) are created before the workflow is activated. Activating starts no run. One extra order created after it starts exactly one run: the check asserts one run for the workflow.
- A 1.0 build has no Get data, so that run can't be started before the upgrade. It is started on the upgraded site and left waiting in item 2, then the plugin is updated once more from a second zip of the same commit (a real zip-over-zip update, which runs the upgrade path again). The worker then resumes in item 2 and completes (decision D8).
- The loop count is checked against the `COUNT`, and the notes against the ids that match.
- Pro: a group filter and a `customer.meta` filter run; in Lite they are refused.
- 1.0 workflows with Condition rules on order fields that now declare `query` (`order.total`, `order.status`, `order.billing_country`) validate, save as no edit and run to the same paths as before.
- A 1.0 workflow with Generate coupon validates and runs unchanged: same four outputs and values.
- The catalog (`/catalog`) snapshot from the 1.0 build against the new build only gains keys: no key removed, no value changed.

## Checkpoints
1. **Query layer: declarations, compiler, order store, keyset, count** — Risk: 3 — `DataItem` `query` declaration, `OrderTables` out of `CustomerStats`, `QueryEntity` for order, `Compiler`, `QuerySource`, `FieldSource::entity()`, the `queryField` message, order fields with `query`. `CustomerStats` unchanged in output. No step yet.
2. **Customers, products, coupons** — Risk: 3 — entities and their declarations, `ProductData`, `CouponData`, resolver loaders, preview labels, customer `registered` and the account fallback. Same compiler.
3. **Steps and the For each seam** — Risk: 3 — four Get data steps in `WoocommerceModule`, `ListSources::from()` for `steps.<id>.<list>`, the `ForEachItem` source change, Validator and catalog, `run()` outputs. Executor test: Get orders → For each with Wait inside.
4. **Multi-currency totals** — Risk: 3 — read each plugin's code to confirm direction (rate converts order currency to the store's, or the reverse); then one SQL expression for the confirmed plain-meta rates, used by the filter and by `total`, and a fixture with the real key names. A source it can't confirm is dropped.
5. **Preview route and editor** — Risk: 2 — `QueryRoutes`, four TS steps (`defineStep`), the rule picker limited to the entity's queryable fields (`queryable` flag in `yayMatikMeta`, `./run.sh meta-fixture`), For each source select with Get data lists, the preview panel ("1,000+" past the cap), the list output hidden from pickers, run detail shows `count`. `/wcheck` steps for Jack.
6. **Editions, upgrade check, docs** — Risk: 3 — Lite test, `check-upgrade.php` additions above (three paths), `workflow-core-design.md` (with the filter-re-evaluation line) and `-decisions.md`, ROADMAP-dev V11.2. The summary file and the README row ✅ come after Jack's browser test, in a later prompt.

## Test list
**PHPUnit (no WordPress; compiler takes a fake store):**
- Every operator × type gives one predicate with only placeholders. The same rule with different values gives the same SQL text (so no value is in the SQL).
- The identifier whitelist: a field with no `query`, a made-up column, a made-up meta key, a blocked meta key (`wp_capabilities`, `_yaymatik_x`, `session_tokens`) and a 192-character key are refused. The SQL has no `OFFSET`; every page query ends in `LIMIT`; `is_any_of` with 51 values and 11 rules are refused.
- Keyset: ascending and descending, the cursor is an id, and a page of exactly n rows still asks for n+1.
- `max_id` is a frozen upper bound. A relative date becomes an absolute bound once.
- A store-time day becomes the right GMT range (a store at UTC+13, one at UTC−11, around DST).
- Group nesting (Pro shape) one level; a deeper one is refused.
- Descriptor re-validation: a stored descriptor with an extra column or a raw SQL string in a value is refused or inert.
- `ForEachItem` accepts `steps.<id>.orders` only when the Get data step is above it; `item_type()` maps list keys; 1.0 sources (`order.items`) unchanged.
- `QuerySource::page()` through a fake store: pages, the empty list, a row deleted between pages, the cursor after the last id.
- `Executor`: Get orders → For each with Wait in the body resumes in the same item, with the list frozen by `max_id`; an empty list goes to `done`; Stop inside; the item limit.
- Outputs: `count` equals the number of rows the pages give. `GenerateCoupon::outputs()` unchanged (snapshot).
- `CustomerStats` tests unchanged and green.
- Lite: no `customer.meta` for Get customers; a saved group is "needs Pro".
- Pro: group and `customer.meta` compile.
- Multi-currency: each confirmed source with a rate, one without, a rate of 0, an order in the store currency, and a CURCY order (counts as stored). The `order.total` filter and the `total` output give the same figure for the same set.
- Semantics: an order that leaves the filter between pages (status changed during a Wait) is not read and the loop count is below `count`; one that joins is read; an order created after the step is never read (`max_id`).
- Extension API: a data item registered through it with a `query` key has it dropped, and its field is refused in a filter; the Extension API surface test (`SurfaceTest`) is unchanged.
- List output: absent from the tag and rule pickers' catalog; `{{ steps.<id>.orders }}` renders empty in text and HTML; not in an email body, a Set variable value, or the run detail output.
- Base predicate: with `checkout-draft`, `trash`, `auto-draft` orders and a refund in the fixture, none is counted or listed; a status added through `wc_register_order_status` is.
- Customer role: `get_blog_prefix()` is used (a fixture with a non-default prefix).
- Preview count: 1,001 matching rows show "1,000+"; 1,000 show "1,000"; the SQL is a `LIMIT 1001` subquery.

**Vitest:** Get data form parity (`handles`, `outputs`), rule picker shows only queryable fields, For each source select lists Get data above it only, preview panel states (loading, empty, error, count only, "1,000+").

**wp-env scripts (`dev/scripts/check-query.sh` / `.php`, new):**
- The same fixture orders (statuses, totals, countries, dates, refunds) in four stores: posts, posts with sync, HPOS, HPOS with sync. For each filter, the same rows in the same order (compared by fixture index, not id), the same `count`, and the same `total`.
- Rows from `Get orders` equal `wc_get_orders()` with the matching args.
- `EXPLAIN` on each query shows the key used for the paged query (a note, not a hard gate).
- Customers, products and coupons: counts and rows against `get_users`, `wc_get_products` and `get_posts`.
- Runs only under `./run.sh check-all --wp-env` (D7), not in plain `check-all`.

**check-upgrade:** above. **Browser (Jack):** the form, the preview and a run in the editor.

## Risks for `/code-review high`
1. **SQL injection and identifiers:** any path where a column, meta key, operator or sort word reaches the SQL from the descriptor, the rule `key` or a stored output. `$wpdb->prepare` with `%i` and `LIKE` escaping.
2. **Stored descriptor trusted at read time:** the scope is JSON in the DB; `ListSources::from()` must re-validate with the same whitelist. A Ref is never built from a stored value.
3. **The two order stores:** a join that works in one store and not the other; compat sync (HPOS authoritative, `shop_order_placehold` rows in posts); trashed and draft orders; refunds counted as orders.
4. **Time zones and dates:** day boundaries in GMT, `paid_date` and `completed_date` stored as meta Unix times in posts, null dates.
5. **Keyset correctness:** rows added or deleted during a Wait; `max_id` and sort direction; the page that ends the list; ties (none, ids are unique).
6. **Performance:** `COUNT` over unindexed `total_amount` or meta values on a big store; the capabilities `LIKE` for accounts; 10 meta joins. Is there a timeout or just the bound on rows?
7. **Currency conversion:** direction of each rate; a rate of 0 or non-numeric; the filter and `total` sharing one expression; CURCY orders counted as stored.
8. **`ForEachItem` change:** 1.0 workflows with `order.items` and `cart.line_items` validate and run exactly as before; a Get data step below or in another branch is refused.
9. **Editions:** nothing from `includes/Pro/` named in Free code or the Lite zip; Pro `meta` keys read through `MetaKeys` including the collation case (`WP_CAPABILITIES`).
10. **Preview route:** the capped count (`LIMIT 1001` subquery; the cap hides the true number by design); capability, the fixed limit, the unsaved config is sanitized like a saved one, no data in the response beyond the entity's label and id.
11. **Privacy:** Get customers rows reach emails through `loop.item.*` only for accounts, never guests; privacy erase is not touched (see Follow-ups).

12. **Semantics:** filters re-evaluated per page against a `max_id` that bounds new rows only; the loop count may differ from `count`. Is it documented and tested, and does a Stop or limit interact badly?
13. **Extension API:** `query` is stripped for extension items and nothing leaks into the Extension API surface.
14. **List output:** the descriptor can't reach an email, a variable, a tag or run detail.

## Left out of the asked scope (proposed)
- Variables in filter values (`{{ order.customer.email }}`). Reason: breaks the preview and widens the injection surface; v1.2 segments need the same seam, so it is added once there.
- Item-table and taxonomy filters (`product_ids`, `category_ids`, `coupon_codes`, `item_count`, product categories). Reason: joins to `order_items` / `term_relationships` multiply the cost; they come with segments (D16).
- Customer filters on order count and total spent. Reason: the cached values don't subtract refunds; `CustomerStats` is per customer, not a set query.
- Guest customers (decided, README), product variations, refunds as rows, other statuses of orders such as `trash`.
- Find coupon and the coupon-tag source change (plan 10).
- Sorting by anything but id. Reason: keyset on a non-unique column needs a tie-break and indexes WooCommerce doesn't have.
- `total` for products or customers.
- A Get data limit setting. Reason: For each's item limit already bounds the run, and `count` is a COUNT query.
- Any conversion for plugins not named above, CURCY included.

## Out of Scope
- Interval trigger (plan 5), tags and consent (plan 9), the template registry (plan 10), templates using Get data.
- Extension API: plugins can't declare query fields or query sources in 1.1; it stays 1.0.x.
- Segments (v1.2).

## Follow-ups
- Privacy erase doesn't reach filter values stored in Get data descriptors (a filter on an email or name sits in a run's scope as a fixed value). Goes to plan 9 (tags-consent), beside the Set variable erase (decisions doc SV).

## Decisions (Jack)
- **D1** yes: `ForEachItem` changes, its source setting only.
- **D2** yes: filter values are fixed values only.
- **D3** yes: item-table filters left out.
- **D4** yes: "customers" are accounts with the `customer` role.
- **D5** yes, Pro only: `meta` filters take a user-typed key checked by `MetaKeys`.
- **D6** no: serialized CURCY rates are not read; its orders count as stored in the filter and in `total`.
- **D7** yes: `check-query` is a new script, run only under `check-all --wp-env`.
- **D8** yes: the "resumed after upgrade" run is started on the upgraded site and survives a second zip-over-zip update, with the extra upgrade checks above.
- Preview count is capped (`LIMIT 1001`, "1,000+"); the run's `count` is exact.
- Filters are re-evaluated per page; `max_id` bounds new rows only.

## Meta
- Dev: Jack
- Target branch: feature/v11-query-get-data
- Base branch: develop
