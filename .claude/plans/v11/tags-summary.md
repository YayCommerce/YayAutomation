# Summary: v11/tags

Plan: [tags.md](tags.md). Branch `feature/v11-tags`.

| CP | Commit | Delivers |
|---|---|---|
| 1 | 249f4f36 | DB 13: `tags` (`tag_key`, `name_key`, `name`) and `tag_links`; `Schema::tags_ready()`; `TagKey`; `TagStore` (find / create / recreate with suffixes, rename, delete in one transaction, customer and order links, the one writer and its hook); delete hooks for users and orders; `Storage/Transaction`; `check-tags` |
| 1 fix | 9b47591d | Review: hash of a lossy key without accents or punctuation, key check in `ensure()`, rename 409 only for a taken name, link only while its tag exists, network user removal, docblocks |
| 2 | b6b3e3dc | `customer.tags`, `order.tags`; `/search/tags`; `Entity::tags()` and the compiler's `EXISTS` tag rules with the collation conversion; plain list columns refuse all / none |
| 3 | e0f1560f | Add / Remove customer tag, Add / Remove order tag (`TagAction`), `POST /tags`, the tag picker (`TagSelect`, "Create “…”") |
| 4 | 1a7f2fa5 | Customer tag added trigger (once per inserted link, no plain email in a subject), `may_refire` from Add customer tag |
| 4 fix | e742ed52 | Review: "Any tag" on the trigger card, one event per insert in one request, trigger name length, check-tags cleans only its own runs |
| 5 | 73123a66 | Tags page (search, counts, used in, rename, delete), `GET` / `PATCH` / `DELETE /tags`, `TagUsage` |
| 6 | 62b8e9c7 | The order screen's Tags box (selectWoo, admin-ajax search, diff save, WooCommerce's order capability), the real form save in check-tags |
| 7 | 4cd3a9bc | Tags in personal data export (page 1) and erase (last page), policy text |
| 6–7 fix | 17eef669 | Review: tag errors never stop an order save or a privacy request; the box's script only with the box; tagged orders in one grouped query; order numbers |
| 8 | c21af642 | Template 8 (YaySMTP Customer email bounced → tag, API 1.1 only), docs (design, decisions TG, Extension API §12 and changelog, roadmaps) |
| fix | 3c507670 | The order box reads the form only in `save()`, after its nonce (WordPress.org code gate) |
| 9 | 80125294 | `check-upgrade` checks the tag tables after the update |
| 9 fix | 9050efcd | `check-run-limit` reads DB 13 |
| review fix | 46909387 | Tag keys keep symbols: names fold case, spacing and accents only ("A+", "A" and "A-" are three tags) |
| test fix | 9cbe9113 | The TagsPage test waits for the list, not a fixed 10 ms |
| browser fix | 5dbeba70 | The tag field shows the chosen tag as a chip with × ("Remove tag"); Backspace clears it; the list marks it with a check |

Customers and orders carry tags. Four actions add and remove them, Customer tag added starts a workflow when a customer gets one, and `customer.tags` / `order.tags` work in conditions and in Get orders / Get customers filters. Admins manage tags on the Tags page; anyone who can edit an order tags it in the order screen's Tags box. An account reads its own links and its account email's; a guest reads its billing email's; never an order's billing email for an account.

## Verification

After 5dbeba70 (Dec 22, one after another): `test:php` 2028, `test:php:lite` 1762, `pnpm test` 795, `test:lite` 674; lint (0 errors), lint:php, build, `check-lite-zip` clean. `check-edition` 32 PASS, `check-tags --wp-env` 169 PASS, `check-all --wp-env` 24/24. `check-upgrade` Lite→Lite 117, Pro→Pro 129, Lite→Pro 125 (DB 8 → 13) and 117 for DB 12 → 13 from a develop 7463468 build. Earlier, after 9050efcd: `check-tags --wp-env --bench` 179 PASS (EXPLAIN: no full scan of `tag_links` or `tags` on 20,000 accounts and 50,000 links).

Browser test: Jack, Dec 22, steps 1–36 on HPOS and posts, TagSelect retest 7/7.
