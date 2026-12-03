# Plan 042: Extension API additions from the YayLoyalty integration (Y6, Y7, Y8)

Status: done (2026-12-03), not pushed. PR text in `042-pr.md`.

## Goal

An extension can start one run per real event, ask whether a trigger is in use before it spends a reminder, and have its enum outputs print their label.

## Meta

- Base: `develop` at `65675b4` (041 is merged, #62). Target branch: `jack/feature/042-extension-api-additions`, created when the build starts.
- This file is local only. PR text goes in `.claude/local/plans/dev/042-pr.md`.
- Waiting on this: YayLoyalty's follow-up to P-13.

## Facts checked on 65675b4

**API version**
- `API_VERSION` is `1.1.0`, the plugin is `1.0.0`, and the repo has no release tag.
- The zip first submitted to WordPress.org (`yaymatik-submit-wp.org.zip`, Nov 26) has API `1.0.0`. `1.1.0` came a day later (ef40da5, Nov 27).
- Jack checked both shipped zips (WordPress.org Lite 1.0.0, store Pro 1.0.0): both have `Api::VERSION` 1.0.0 and no `YayMatik\Extension`. API 1.1.0 hasn't gone out.

**Y6**
- `Dispatcher::collect()` is the only dedup by payload. `matches`, claims, subject and scope all read `$args`, so an id kept out of `$args` can't reach them.
- A fact named `event_id` is already refused: `Declaration::facts()` refuses every key ending in `_id`. Only a test is missing.
- `event_id` can't be a data item's payload key either: an extension's item ids start with `<module>_`, and core has no `event` item.
- An event fired before `init` is handled again with its whole payload, so the id must be taken out after that point.

**Y7**
- `WorkflowStore::active_trigger_ids()` reads one autoloaded option. The option holds trigger ids only, no graphs.
- `ProUsage::of()` needs the workflow's graph, so leaving out workflows that need Pro would take a query per call.
- The brief doesn't list `tests/fixtures/extension-api-surface.json`. `SurfaceTest` fails on any new public method until that file is updated.

**Y8**
- Merge tags go through `Executor::output_display()`, in real runs and in `EmailPreview`. One change covers both.
- A step's `result` line is **not** filled in PHP. `catalogResult()` in `apps/admin-page/src/routes/workflows/pages/overview/runResults.ts` fills it in the browser and prints the raw key. Y8 needs a TS change too.
- The catalog already sends an output's `options` to the browser (`Catalog::outputs()`), so nothing new is sent and the meta fixture doesn't change.
- **Conditions can't read step outputs today** (`ValidatorTest::test_condition_rules_stay_on_data_fields`). "A condition compares the key" can't be tested as written. The test is that `Scope::get()` still returns the key, which is the value a condition would read.
- The sheet shows outputs only through the `result` line and the email delivery status. `RunPresenter::step()` sends the stored output, which stays raw.
- The §5.4 example in the docs and `tests/Support/yaywholesale-reference.php` declare `role` as an enum without `options`, so they would still print the key. The scaffold in `dev/ecosystem/yaywholesale/` has `options`.

**Core actions with enum outputs**

| Step | Output | Merge tag now | After |
|---|---|---|---|
| Change order status | `from`, `to` | `completed` | `Completed` |
| Add order note | `type` | `customer` | the note type's label |
| Condition | `result` | `yes` / `no` | `Yes` / `No` |

- Their run-detail lines are already right: the card summary for the two actions, Yes / No for a condition.
- No built-in template or scaffold uses these tags.
- Change customer role and Resend WooCommerce email declare strings, so they don't change.

**Another open branch**
- `origin/feat/extension-workflow-deleted-hook` also adds to API 1.1.0. It edits the same changelog line and the surface fixture. Whichever merges second keeps both additions.

## Decisions

- **D1 Version.** Y6, Y7 and Y8 go into API 1.1.0: the changelog line grows, `API_VERSION` doesn't change, and `requires_api` `'1.1'` covers them.
- **D2 `event_id` rules.** A string or an int, 1–64 characters. `5` and `'5'` are the same id. Anything else (array, float, bool, empty, too long) is ignored with a `payload` diagnostic, and the event is handled as if it had no id.
- **D3 `event_id` only separates identical payloads.** It joins the dedup key beside the args, so the same id with another payload is still another event. It is not a dedupe across requests: that stays the plugin's job (Q5). With `once_per: subject`, two ids on one subject still give one run.
- **D4 Where it lives.** `ExtensionTrigger::event_id( array $payload ): string` validates it and records the diagnostic, next to the other payload checks. `Fire::handle()` calls it, unsets the key, then calls `args()`. `Dispatcher::collect()` gets a third parameter, `string $event_id = ''`.
- **D5 A workflow that needs Pro while Pro is off counts as active.** Leaving it out needs a query per call (see Facts). The docs say so: `true` means "worth firing", not "a run will start". `matches` and `once_per` can refuse the event too.
- **D6 A read error returns `true`,** as `Fire::handle()` treats it. An unneeded claim is better than a reminder never sent.
- **D7 Enum labels apply to core outputs too.** The fix is in the shared path, and enum data fields already print their label everywhere. Cost: a saved tag such as `{{ steps.x.to }}` in an order meta value now writes `Completed`, not `completed`.
- **D8 Reuse `DataItem::display()`** for the label and the escaping. An output's own `display` still wins. An enum without `options` prints as today.

## Checkpoints

1. ✅ **CP1 `event_id` on `yaymatik_fire` (Y6)** (72af384) — Risk: 2
   - Code: `Dispatcher.php`, `ExtensionTrigger.php`, `Fire.php` (D2–D4).
   - Tests in `FireTest`, both fires before one `flush()`:
     - Same payload, different ids → two runs. Same id → one. No id → one.
     - `5` and `'5'` → one run.
     - Array, empty and 65-character ids → one run and a diagnostic.
     - The id is in neither the stored scope nor the payload `matches` gets. The subject is unchanged.
     - `once_per` with two ids → one run.
     - Fired before `init` → the id still counts.
   - Test in `RegistrarTest`: a fact named `event_id` is refused.
   - Run detail can only show declared facts, so the scope test and the refused fact cover it.
   - Docs: §5.3 payload keys, the `yaymatik_fire` row in §4, the 1.1.0 changelog line.

2. ✅ **CP2 `YayMatik::is_trigger_active()` (Y7)** (a8a756e, lint fix b50e19a) — Risk: 1
   - Code: `includes/Extension/YayMatik.php` (D5, D6).
   - Generated: `./run.sh extension-stubs` for the stub. Update `extension-api-surface.json` with the JSON `SurfaceTest` prints.
   - New `tests/Unit/Extension/YayMatikTest.php`: id in the list → true; not in it → false; list rewritten without it → false; query error (`FakeWpdb`) → true.
   - `dev/scripts/check-catalog.php`: the method beside the existing active-trigger checks, so a real activate and deactivate is covered.
   - Docs: the `YayMatik` row in §4 (the brief says §1; the public methods table is in §4), one line in §5.3 on when to use it and what `true` means, the changelog line.

3. ✅ **CP3 Enum outputs print their label (Y8)** (21d2d84) — Risk: 2
   - PHP: `Executor::output_display()` (D7, D8).
   - TS: `catalogResult()` in `runResults.ts` finds the output in the catalog and uses the existing `optionLabel()`, for enum outputs only.
   - `tests/Support/yaywholesale-reference.php`: add `options` to `role`, as in the docs example.
   - PHPUnit:
     - `{{ steps.x.role }}` prints the label; an unknown value prints raw.
     - A label with `<` and `&` is escaped in HTML and left as is in plain text.
     - `options` works as an array and as a callable. An output's own `display` still wins.
     - `Scope::get()` returns the key.
     - The core outputs in the table above print the text it lists.
   - Vitest in `runResults.test.ts`: `{{ output.role }}` prints the label; an unknown value prints raw; a non-enum output is unchanged.
   - Docs: the `outputs` and `result` rows in §5.4, `options` in the example, the changelog line.
   - `readme.txt`: a 1.1.0 changelog entry on enum step outputs in merge tags (Jack, at approval).

`dev/ecosystem/README.md` doesn't change: no scaffold does.

## Verify

- After each CP: `pnpm test:php`, `pnpm test:php:lite`, `pnpm lint:php`. `StubsTest`, `SurfaceTest`, `ScaffoldsTest` and `ValueStackTest` stay green.
- CP3 also: `pnpm build`, `pnpm lint`, `pnpm test`, `pnpm test:lite`.
- PHPStan from a temporary folder outside the repo, on `develop` and on the branch. Pass = no new errors.
- On wp-env, at the end: `./run.sh check-ecosystem --wp-env` all PASS, `./run.sh check-runs --wp-env`, `./run.sh check-catalog --wp-env`.
- Y6 on wp-env: one wp-cli call fires the same payload twice with two ids → two runs; with one id → one run. Clean up after.
- Browser step for Jack: run detail of a Set wholesale role step reads "Role is now" and the role's name.

## Commits

- One per CP: `feat: plan 042 CPn — …`. Review fixes are new `fix:` commits.
- Author `Jack Tran <107062939+jack9x@users.noreply.github.com>`. No Co-Authored-By, Claude-Session or other AI attribution, in commits or PR text.
- Stage by path; never `.claude/settings*.json`. No push, no PR.

## Out of scope

- Changes in YayLoyalty itself (passing `event_id`, calling `is_trigger_active()`).
- A tag with a filter (`{{ steps.x.role | default: "x" }}`) still prints the key, as facts and data fields do.
- Conditions on step outputs.
- `list` outputs with `'of' => 'enum'`.
- Replacing a preview's `sample_outputs` value that isn't an option: it prints raw.
- Deduping events across requests.

## Deviations

- CP1: `args()` skips `event_id` itself, so `Fire` doesn't unset it. An unusable id has its own diagnostic callback (`event_id <trigger>`), so the throttle never hides it behind a dropped key. An id sent as null is unusable too.
- CP1: the refused-fact test is in `DeclarationTest`, beside the other fact-key test, not in `RegistrarTest`.
- CP2: the docs also tell plugins to guard the call with `is_callable()` outside `yaymatik_register`.
- CP3: an enum output that holds a list prints comma-separated keys, as before.

## Review findings not fixed

- CP1: `event_id` 0 (a failed insert) is accepted. Such events count once, as they do without an id.
- CP3: labels also reach links and custom field values (D7). The readme entry says so.
- CP3: `options` may be an array or a callable, and `Executor`, `Catalog` and `Field` each handle that themselves. A shared helper is a refactor outside this plan.
- CP3: an enum tag calls the plugin's `options` each time it prints, as enum data fields and facts do.
