# Summary: v11/query-get-data

Plan: [query-get-data.md](query-get-data.md). Branch `feature/v11-query-get-data`.

| CP | Commit | Delivers |
|---|---|---|
| 1 | b452790 | Query layer: `query` field declarations, compiler, order store (HPOS and posts, sync on or off), keyset by id, count |
| 2 | 6966879 | Customers (accounts), products and coupons as queryable entities |
| 3 | cd01027 | Four Get data steps, For each over their lists (source setting only) |
| 4 | 8ae650f | Order totals in the store currency from WOOCS and YayCurrency rates |
| 5 | d4eab35 | Preview route and the Get data editor, run detail shows `count` |
| 6 | b71d55d | Editions, upgrade check with a loop resumed after two updates, docs |
| Review | 256eb3a, 347d5e4, d0255b7 | `/code-review high`: Get orders gives its `total`, no list from a finished loop, preview waits for its settled config, shorter docblock; phpcs on the scripts |
| Fix | 8be4be0 | Product price, SKU and stock read the lookup table, one row per product |
| Browser | b54fff7, c60108d | Jack's browser test (see below) |

Get orders, Get customers, Get products and Get coupons (Free) filter in SQL with the rules of Condition and Switch. Each gives `count` (orders also `total`) and a list a For each walks page by page. 1.0 workflows and runs look and run as they did. No schema change; `db_version` stays 10.

## Decisions as built

- **D1:** `ForEachItem` changes in its source setting only (`fields()`, `validate()`, `context_error()`, `item_type()`). `Executor`, `Container`, `next()` and `batch_read()` are untouched. `ListSources::from()` rebuilds a `QuerySource` for `steps.<id>.<list>`.
- **D2:** filter values are fixed values only, so the preview and the run read the same thing. The step stores a descriptor `{match, rules, sort, max_id, as_of}`, never rows.
- **D3:** no item-table or taxonomy filters (`product_ids`, categories, `item_count`).
- **D4:** "customers" are accounts with the `customer` role.
- **D5:** `customer.meta` filters are Pro only; the key is typed by the user and checked by `MetaKeys`. The Lite zip holds no Pro code (`check-lite-zip`).
- **D6:** CURCY's serialized rate is not read; its orders count as stored.
- **D7:** `check-query` is a new script (`dev/scripts/check-query.sh`), run only under `./run.sh check-all --wp-env`.
- **D8:** the "resumed after upgrade" run starts on the upgraded site, waits in item 2 only (a Condition on `loop.index` before the Wait), and survives a second zip-over-zip update. Fixture orders are created before the workflow is activated, so one extra order starts exactly one run.
- Preview count is capped (`LIMIT 1001`, "1,000+"); the run's `count` is exact. Filters re-evaluate on every page and `max_id` is frozen when the step runs, so a later order is not in the list.
- A filter may name only fields that declare `query`; others get the `queryField` Validator message. Extension fields never declare it.

## Multi-currency totals

One SQL expression (`OrderEntity::total()`) serves the `order.total` filter and the `total` output.

Kept, both divided (`store amount = total / rate`):
- **WOOCS** (`_woocs_order_rate`, with `_woocs_order_base_currency`). `classes/woocs.php:4628` `back_convert()` returns `(1 / rate) * amount`; `classes/reports.php:104` applies it to `_order_total` with the order's rate; `classes/woocs_hpos.php:98` does the same to `get_total()`. An order converts to the base currency saved on the order, not necessarily the store's.
- **YayCurrency** (`yay_currency_order_rate`). `includes/templates/metaboxes/order-info.php` (the fallback rate) is `order_total / yay_currency_checkout_original_total`, order currency over store currency, so the store amount is `total / rate`. The fallback itself is not copied: no rate meta means as stored.

A missing, 0 or non-numeric rate leaves the total as stored.

Dropped, orders count as stored:
- **CURCY**: its rate sits in a serialized array (`wmc_order_info`).
- **WCML**: `_custom_conversion_rate` belongs to products.
- **WooPayments**: not installed here, direction not verifiable.

## Product lookup table

Price, SKU, stock status and stock quantity read `wc_product_meta_lookup` (one row per product). A `_price` meta join matches every variation.
- **Price is `min_price`**, equal to `get_price('edit')` for simple, variable and grouped products:
  - `includes/data-stores/class-wc-product-data-store-cpt.php:495`: `get_price('edit')` is `$post_meta_values['_price'][0]`.
  - `:2617`: `'min_price' => reset( $price_meta )`, the same first `_price` row.
  - `class-wc-product-variable-data-store-cpt.php:960`: `sync_price` stores children's prices ascending, so the first is the lowest.
  - `class-wc-product-grouped-data-store-cpt.php:97`: stores `min( $child_prices )`.
- The lookup stores 0 for a product with no price, while `value()` says none. The price column returns NULL unless the product has a non-empty `_price` row; a real 0 price counts as 0.
- `check-query` has a fixture: variable product at 5 and 50, simple at 20, a product with no price, a grouped one; filters are compared with `value()`.

## Verification (HEAD 8be4be0 before the browser fixes; the two fixes are front-end only)

| Check | Result |
|---|---|
| `pnpm test:php` / `test:php:lite` | 1548 / 1272 pass |
| `pnpm test` (vitest) | 680 pass, 2 skipped |
| lint, phpcs, build | clean |
| `check-query`, four order stores | 478 pass: posts 160, posts-sync 106, hpos 106, hpos-sync 106 |
| `check-lite-zip.sh` | no Pro code |
| `check-upgrade`, submitted 1.0.0 zips to this branch | Lite → Lite 82, Pro → Pro 87, Lite → Pro 87, all pass |
| `check-all --wp-env` | 14 of 17; the rest are in Follow-ups |
| Browser (Jack) | Get data forms and pickers, preview incl. "1,000+", tag and rule pickers, For each sources and Validator, Get orders → For each with Wait resumed (a run started before an order doesn't list it), HPOS and posts give the same previews and runs, product lookup-table filters on a variable product, coupons and customers, Generate coupon from 1.0 unchanged and found by Get coupons: pass |

## Found in browser test

- Run detail had no result line for Get data steps, so the row repeated the filter summary. Fixed in `pages/overview/runResults.ts` (b54fff7): "Found 4 orders · total $90.00", "Found N customers / products / coupons", "Found no …" for 0.
- Get products and Get coupons: the schema and the card summary looked fields up only in trigger data items, so a rule on Product price read "Not set is greater than 10" and the preview was hidden. Fixed in c60108d: `schemaFor(item)` checks a step's filters against its own entity's queryable fields, and the card labels from the same source. Condition and Switch still refuse fields the trigger doesn't give.

## Follow-ups

- Privacy erase doesn't reach filter values saved in a Get data descriptor (a filter on an email or name sits in a run's scope as a fixed value). Goes to plan 9 (tags-consent), beside the Set variable erase.
- A coupon with no `discount_type` meta is skipped by the "Fixed cart" filter.
- Products written outside WooCommerce's data store, or a stale lookup table, read blank in product filters.
- WOOCS orders convert to the base currency saved on the order (`docs/workflow-core-design.md`).
- `check-storage` ("list newest first, without scope") and `check-settings` ("every setting, camelCase, plus unsubscribeDefault") fail on develop 8250f30 too: pre-existing.
- `check-login` N1/N2 fail once under `check-all --wp-env` and pass alone: flaky.
- A check script that crashes leaves its fixture orders (total 500) in wp-env; switching order storage then syncs them in as Processing. `check-query` and `check-upgrade` should clean up in a `finally` or trap.
