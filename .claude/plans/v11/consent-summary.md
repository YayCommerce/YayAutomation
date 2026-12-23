# Summary: v11/consent

Plan: [consent.md](consent.md). Branch `feature/v11-consent`, base develop b270b83.

| CP | Commit | Delivers |
|---|---|---|
| 1 | 7fda39eb | DB 14: `unsubscribes` gets `channel`, `status`, `source`, `updated_at`; `email` key swapped for `email_channel` (checked before the version is saved); `ConsentStore` (status, upsert), `Consent` blocks, `ConsentUnavailable` → `StepResult::unavailable` (retries at 2, 5, 15 minutes whatever the step's Retries); every reader fails closed |
| 1 fix | ad20b2f0, 523b5432, 5d251dd0, fd2f725e, 3705d850 | Delivery test for a failed query; any failed query fails closed; past its three tries a consent failure uses what is left of Retries; the cart claim keeps its own reason; an export that can't read consent fails |
| 2 | 3cf60d25 | Unsubscribe customer action; template 8 unsubscribes a hard bounce |
| 2 fix | 4eb1e802 | An address longer than the column is never stored; the action skips it |
| 3 | ecb3a6cc | Transactional emails only: workflow setting, Overview switch and dialog, refused on cart triggers (PATCH, save, Activate, Apply), no footer and no List-Unsubscribe |
| 3 fix | 658ca06c, e2664ffc | Issue code known to the build; a cart run, and a run a cart or marketing run called, never sends as transactional |
| 4 | dd1180bf | Opt-in at checkout (block field and classic box), the order meta and read-only order line, Subscribe again on the unsubscribe page |
| 4 fix | 46255f65 | An account opened at checkout, or paying an old order, never lifts an unsubscribe; the classic box keeps its tick |
| 5 | e61c971f | Opt-in mode: only customers who opted in get marketing email (the run's customer; a fixed address isn't held back); cart claim; `customer.subscribed`; Settings switch, dialog and label |
| 6 | ab76e852 | Consent in export, erase (an unsubscribe is kept) and remove-all uninstall |
| 6 fix | 990dd0b7 | A 1.0 unsubscribe exports its own date; the policy says opt-ins are erased per address |
| 7 | d5154885 | Ref keys in the privacy index, strict person keys, erase pages through the index |
| 7 fix | 48710687 | In-progress hold covers billing-matched accounts |
| 8 | 407c6b55 | Erase blanks Set variable text and rule values (`RunScrub`) |
| 8 fix | 8a4a69be | A failed run erase changed can't run again |
| 9 | 13224433 | In a run about several people, erase blanks only the person's loop rows and the run goes on |
| 9 fix | 15bbbe4f, b655c07f | Customer items, inner loops, billing-matched accounts; a waiting covering run keeps its rules and index rows |
| 10 | b351a751 | Call workflow children linked to who the call is for; erase blanks their text inputs |
| 10 fix | 84873a9c | Linked as the run is created, through product loops and chains; a covering called run keeps its inputs |
| 11 | 8617290e, 7084c716 | Docs (design, decisions CN, Extension API, roadmap); `check-upgrade` checks the consent columns, key swap and 1.0 rows |
| review | 030c707e, 4fbe0b28, e2f14ea8 | Jack's review: opt-in for every customer-audience recipient but an address typed in To with no variable; the opt-in dialog says cart workflows stop for shoppers who didn't opt in, whoever they email; CN documents the cart claim and the P4 waiting run linked by a step-value ref only |
| 11 fix | e3234b43, 58ab033c, 599c150f, b89597f5, 205e7a88, ae5debcb, cb65279a | Prettier; the classic checkout's opt-in read is a listed nonce exception; checks name DB 14; a field's help may change; check-carts and check-settings expect the consent item and settings; phpcs on the changed check scripts and tests |

Email consent is kept per address and channel. Customers unsubscribe as in 1.0 and can subscribe again. A store can switch on opt-in mode: a checkout checkbox records consent, and marketing email then goes only to customers who opted in. A workflow can be marked transactional-only (order and account messages): it reaches unsubscribed customers, with no unsubscribe link. A consent read that fails never sends; it retries, then fails replayable. Privacy erase now finds runs by the person's order, cart, review and account keys, blanks Set variable text, rule values and Call workflow text inputs, and in a run about several people touches only that person's rows.

## Verification

Dec 22, one after another, last re-run after cb65279a: `test:php` 2161 (6 skipped), `test:php:lite` 1895 (2 skipped), `pnpm test` 806 (2 skipped), `test:lite` 685 (22 skipped); lint (0 errors, 3 old warnings), `lint:php`, build, `check-lite-zip` and the WordPress.org gates in the free release build clean. `check-edition` 32 PASS, `check-consent --wp-env` 286 PASS, `check-privacy-index --wp-env` 244, `check-tags --wp-env` 169, `check-all --wp-env` 25 of 25 PASS. `check-upgrade` Lite→Lite 122, Pro→Pro 134, Lite→Pro 130 (DB 8 → 14, from the submitted 1.0 zips) and 122 for DB 13 → 14 from a develop b270b83 build.

After the review fixes (e2f14ea8, Dec 23): `test:php` 2160 (6 skipped), `test:php:lite` 1894 (2 skipped), `pnpm test` 806, `test:lite` 685; lint and `lint:php` clean; `check-consent --wp-env` 286 PASS. `check-all --wp-env` 25 of 25 PASS; two earlier runs that day each had one FAIL that passed alone (`check-catalog`, "Could not create a temporary user.", 338 PASS alone; `check-call-workflow`, "all 150 called runs complete", 23 PASS alone).

Browser test: Jack, Dec 23, 27 steps on HPOS and posts.
