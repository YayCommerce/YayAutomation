# Plan: Segments on a big store

## Goal
Know how fast segment reads are on a store with about 50,000 orders, and which ones need work.

## Approach
- Membership is never stored: the customer list (`includes/Workflow/Core/Query/CustomerEntity.php`) is worked out on each read, for the Segments page count, the editor preview, a broadcast's audience, Get customers and "Is in segment".
- `dev/scripts/bench-segments.sh --wp-env [orders]`: seeds accounts, guests, orders and refunds straight into both order stores (posts and HPOS, same ids), times each read for every segment template plus two heavier segments, prints EXPLAIN full scans, and removes its rows. The posts run reads the posts tables through a one-process `pre_option` hook; the site's setting never changes.

## Checkpoints
1. ✅ Benchmark and report — Risk: 1 — the script, a 50,000-order run on both stores, results below.
2. Fixes for reads over target — own plan; indexes are Risk 3.

## Out of Scope
- Staging (check scripts never run there), a real store's database copy.

## Decisions
- 50: both order stores: confirmed.
- 51: targets: Segments page count and editor preview ≤ 1 s, broadcast audience ≤ 5 s: confirmed.

## Results
Dec 23, wp-env (MariaDB 12.3), 50,000 orders, 8,000 accounts, 12,000 guest emails, 1,225 refunds. Every read is over target on both stores.

| Read (median) | HPOS | posts | Target |
|---|---|---|---|
| Segment count | ~17.8 s | ~114 s | 1 s |
| Editor preview (ids + count) | ~35.6 s | ~230 s | 1 s |
| Broadcast audience | ~17.8 s | ~114 s | 5 s |
| One customer's segments (7), account / guest | 18 ms / 1.7 s | 1.6 s / 6.0 s | — |

- A segment with no order rules (Points collectors) still takes 8.8 s on HPOS: the customer list itself, before any stats.
- Where: `people()`'s guest half joins every guest order to the account emails as a derived table; MariaDB has no index on it and runs a block nested loop (28,000 guest orders × 8,001 emails, with a collation conversion on each). `account_emails()` alone is 74 ms; `people()` 8.8 s; `stats()` adds little. The list is built twice per count (members and stats), hence ~18 s.
- `NOT IN (account emails)` instead of the join: 281 s, worse; the subquery isn't materialized through the collation conversion.
- Posts storage adds meta joins on `_billing_email` and `_customer_user` (no index on `meta_value`), hence 6×.
- Membership counts match between the two stores.

## Meta
- Target branch: feature/segments-benchmark
- Base branch: develop
