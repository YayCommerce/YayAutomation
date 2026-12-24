# Plan: Segment speed on big stores

## Goal
Segment count and editor preview within 1 s and broadcast audience within 5 s at 50,000 orders on HPOS, with the same members as today.

## Approach
Keep working the customer list out on each read (`includes/Workflow/Core/Query/CustomerEntity.php`); change only how the SQL is shaped:
- Guests less account emails: one GROUP BY over guest orders and account emails together (an account email holds order 0; a group with order 0 isn't a guest). It replaces a join to a derived UNION that MySQL and MariaDB can't index.
- Order stats: total the paid orders by account and by email before joining them to the list (account's + its email's − both), not per customer through the list. Emails join on their first 191 characters, as a derived table gets no key on a 320-character utf8mb4 column.
- One customer (`only()`): its orders are read first as their own small list.
- Measure with `./run.sh bench-segments --wp-env 50000`.
- Posts storage past `Segments::POSTS_LIMIT` (20,000 orders, counted once a day): `Segments::off()` gives the note, and every segment read refuses with it.

## Checkpoints
1. ✅ Faster customer list and stats — Risk: 2 — the rewrite, unit tests on the new SQL, the benchmark on both stores, check-all `--wp-env`.
2. ✅ Slow posts-storage stores — Risk: 2 — past 20,000 orders kept as posts, segments are off: the Segments page shows why, preview and broadcast audience refuse with the note, and a workflow rule on a segment fails its run with it. UX for "works, but not in real time" waits for a design go.

## Out of Scope
- "Bought a product" rules: still read through the per-customer list.

## Decisions
- 56: rewrite the query: confirmed.
- 57: b: posts-storage stores above a measured order count get segments off, with a note to switch to HPOS (WooCommerce › Settings › Advanced › Features); small posts stores keep segments: confirmed. Note: a feature that still works but is too slow for real time (count, preview) can get another UX instead of being off, such as a "Count now" button in a dialog; it holds only where one count finishes within the host's request time.
- 58: segment speed blocks v1.1 for HPOS stores at 50,000 orders: confirmed.
- 59: no more speed work for stores past 50,000 orders until real demand shows: confirmed.
- 60: a: segments off on posts storage past 20,000 orders: confirmed.

## Results
Dec 24, wp-env (MariaDB 12.3), 50,000 orders (median; before → after). Members match before on every segment; paid order count and total spent match `CustomerStats` for 200 sampled customers on both stores.

| Read | HPOS | posts | Target |
|---|---|---|---|
| Segment count | 17.8 s → 0.5 s | 114 s → 1.4 s | 1 s |
| Editor preview | 35.6 s → 0.85 s (1.04 s for a segment inside a segment) | 230 s → 3.6 s | 1 s |
| Broadcast audience | 17.8 s → 0.5 s | 114 s → 1.4 s | 5 s |
| One customer's segments (7), account / guest | 18 ms / 1.7 s → 61 / 37 ms | 1.6 / 6.0 s → 1.4 / 2.9 s | — |

- HPOS meets every target but one preview, by 40 ms. Posts storage still misses count and preview: meta values have no index.
- The guests-less-accounts step alone: 8.8 s → 0.11 s.
- Emails join on their first 191 characters, not a hash, so they compare by the collation as before; a hash was about 20% faster.

Across sizes (Dec 24, after the rewrite):

| Read | HPOS 10k / 20k / 200k | posts 10k / 20k / 200k |
|---|---|---|
| Segment count | 0.16 / 0.21 / 3.6 s | 0.39 / 1.2 / 18 s |
| Editor preview | 0.23 / 0.39 / 5.3–6.6 s | 1.2 / 2.5 / 50 s |
| Broadcast audience | 0.1 / 0.2 / 3.2–4.0 s | 0.3 / 1.0 / 21 s |

## Meta
- Target branch: feature/segments-posts-limit
- Base branch: develop
