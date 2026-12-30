# v11: the rest of v1.1

Core and product work for v1.1, as `docs/ROADMAP-dev.md` § v1.1 lists it (design: `docs/workflow-core-design.md`). One plan per item, `<slug>.md` here; link it below when saved, and mark its row ✅ with its last code commit on the plan's branch before its PR. The area closes when v1.1 ships.

Extensions are not here: they stay in `../ecosystem/` with lane A (`.claude/lanes/a.md`): activation-missing-plugin, yaymagic-live-preview, copy-scaffolds, then each product's real adapter in its own repo.

Scope check (Dec 8, Jack): every v1.1 item in `docs/ROADMAP-dev.md` (V11.1–V11.10 and the whole Backlog line, not only picks), `docs/ROADMAP-v1.0.md` § Out of scope, `docs/extensions-roadmap.md` (D7, D10, D16, D22, D27–D30, D33) and `docs/workflow-core-design.md` §10 is in a plan below. Where the repo and the leader disagree, the leader's latest word wins. The [v1.1 release board](../versions/v1.1/v1.1-release-board.md) (D1, D2, Dec 21) replaces the Dec 7 note that put connectors and segments in v1.2: v1.1 also takes scheduling SC1–SC4 and SC11 (Jack, [scheduling-roadmap.md](../scheduling/scheduling-roadmap.md)) and connectors CN1, CN3, CN4, CN14 and CN5 Slack, with CN2 for Slack's channel list (Mike, [connectors-roadmap.md](../connectors/connectors-roadmap.md); board D3, D4, Dec 22). The other connectors, and segments, ship in the first release they are ready for and never hold one. Their status lives in those roadmaps, not in the table below.

## Rules for every v11 plan

- **1.0 has shipped.** Pro 1.0.0 sites hold live data in the same tables. Every schema change bumps `yaymatik_db_version` and upgrades with dbDelta; workflows, graphs, waiting runs and unsubscribes saved by 1.0 keep working. Each plan proves it with an upgrade test.
- **v1.2 must not rewrite core.** v1.2 ([release board](../versions/v1.2/v1.2-release-board.md)) is Mati (AI), template library TL1–TL2, subscribers SB1 and scheduling SC6; connectors past v1.1's (CN1–CN5, CN14) and segments land in the first release they are ready for, under the same rule. If getting a v11 piece wrong would force v1.2 to rewrite `Executor`, `GraphSchema`, `Validator`, `Scope` or migrate data, the v11 plan gets it right now. Anything v1.2 can add as new classes, tables or MINOR API keys stays out ("no code for later" still holds: each seam below has a v1.1 user).
- **Editions.** The runtime is Free (design §8): For each, Get data, Interval, Call workflow, retries, replay, manual runs, Switch, Set variable, Stop, tags. Pro: A/B split and templates that combine products (D7).
- **WordPress.org.** Lite 1.0.0 is in review. Fixes for it go on `release/1.0` (tag `v1.0.0-wporg-r2`, plan 044), then merge into `develop`. `develop` stays at 1.0.0 until `release-1.1.0`. Lite 1.1 calls no external service.
- **Declarative steps.** Every new step has `description`, typed settings and outputs, and its `handles`: the AI catalog in v1.2 reads them as they are.

## Plans in order

A plan's name becomes a link to `<slug>.md` when its plan is saved.

| # | Plan | Covers | Edition | After | Dev | Status |
|---|---|---|---|---|---|---|
| 0 | [shipped-comments](shipped-comments.md) | Comments in `includes/` stand alone, with no repo-doc paths; docs: ROADMAP-dev v1.1 decisions, v1.2 rewritten | — | — | Jack | ✅ 4aa0caf |
| 1 | [runtime-core](runtime-core.md) | Step handles, graph schema v2, run position with loop frames, step rows per iteration, editor handles. No behaviour change | Free | 0 | Jack | ✅ 7a9f5a1 |
| 2 | [control-steps](control-steps.md) | V11.6 Switch, Set variable, Stop, A/B split (covers Random split) | Free; A/B Pro | 1 | Jack | ✅ 6918613 |
| 3 | [for-each](for-each.md) | V11.1 For each over paged list sources, Wait inside a loop | Free | 2 | Jack | ✅ 971e1c2 |
| 4 | [query-get-data](query-get-data.md) | V11.2 query layer (D10), Get orders / customers / products / coupons, multi-currency totals | Free | 3 | Jack | ✅ c60108d |
| 5 | [interval-trigger](interval-trigger.md) | V11.3 Interval trigger | Free | 4 | Jack | ✅ 40cc2f5 |
| 5b | [loop-actions](loop-actions.md) | Order / customer actions on `loop.item` inside For each | Free | 5 | Jack | ✅ 1a6e13e |
| 6 | [retries-replay](retries-replay.md) | V11.7 retries, replay, Workflow run failed trigger | Free | 2 | Jack | ✅ d5c8f01 |
| 6b | [run-limit](run-limit.md) | Run limit per workflow, `workflows.settings`, DB 11 | Free | 6 | Jack | ✅ 7fc56fe |
| 7 | [call-workflow](call-workflow.md) | V11.4 Call workflow, Called by workflow trigger | Free | 6 | Jack | ✅ 4ae4c75 |
| 8 | [manual-runs](manual-runs.md) | V11.5 Manual trigger, Run now, Test run, dry run | Free | 7 | Jack | ✅ 1cf44ce |
| 9 | [tags](tags.md) | V11.10 customer tags, order tags, Tags page, tag filters in Get data, Template 8 | Free | 4 | Jack | ✅ 5dbeba70 |
| 9b | [consent](consent.md) | Consent per channel, opt-in mode, transactional-only workflows, the privacy follow-ups | Free | 9 | Jack | ✅ 4fbe0b28 |
| 10a | [template-registry](template-registry.md) ([summary](template-registry-summary.md)) | One PHP template registry for core, Pro and extension templates; a workflow keeps its template id; Activate warns when a similar workflow is active | Free / Pro | 2–9 | Jack | ✅ 7a50d9b0 |
| 10b | [claims-and-stops](claims-and-stops.md) ([summary](claims-and-stops-summary.md)) | Run once per order, one milestone claim key, Customer inactive stops on a new order, `customer.accepts_marketing` | Free / Pro | 10a | Jack | ✅ bfe1ae0d |
| 10c | [steps-and-triggers](steps-and-triggers.md) ([summary](steps-and-triggers-summary.md)) | Stock triggers, Stop waiting runs, Find coupon, Order note `note` item, payment link field, insert a step between two linked steps | Free | 10a | Jack | ✅ ebc14e32 |
| 10d | templates | Chain keys for For each, consent guards, core templates may leave a setup field blank; 16 templates, 8 Free and 8 Pro (V11.8 and the v1.1 list) | Free / Pro | 10b, 10c | Jack | — |
| 11 | pro-combo-templates (plan in `../ecosystem/`) | V11.9 YayMatik's part: Pro templates 19–21 (D7) on the scaffolds; asks from product teams | Pro | 10a | Jack | Adapters: YayLoyalty, YayPricing, YayWholesale done here; YayMail, YayMagic, YaySMTP by their own team |
| 12 | release-1.1.0 | Upgrade test from 1.0, checks, build (plan 044), Lite + Pro 1.1.0 | — | all | Jack | — |

## Scope per plan

### 1 runtime-core
- `Step::handles( $config )`: condition → `then` / `otherwise`, action → none. `GraphSchema` checks `sourceHandle` against it, not a fixed list.
- Graph `schemaVersion` 2, once: handles per step and container steps (a node's parent container). A v1 graph upgrades on read; a save writes v2.
- `StepResult` carries the chosen handle.
- Run `position`: `{ queue, frames }`; a 1.0 `{ queue }` still reads. A frame can be saved by a Wait inside a loop body.
- `run_steps` rows keyed by step id and iteration; `Step::key()` stays one per row (D28).
- Catalog sends `handles` and `container` per step; the editor draws handles from it.
- Checkpoints: step handles + schema v2; loop frames + rows per iteration + 1.0 upgrade tests; editor handles.

### 2 control-steps
- Switch: cases from rules, first match wins, a default handle.
- Set variable: typed value with variables, output `steps.<id>.value`.
- Stop: ends the run `completed` with its reason in run detail.
- A/B split (Pro): weighted handles, picked from the run id so a replay takes the same path.

### 3 for-each
- Container with `body` and `done`. Source: a list source, `page( $cursor, $size )` keyset by id. Order items and cart items are one-page sources; Get data (plan 4) and segments (when ready) are query sources.
- The frame holds source, cursor, index; a slice ends at a batch boundary.
- A limit per run (setting); hitting it adds a diagnostic to the run.
- `loop.item`, `loop.index`; after `done`, `steps.<loop>.count`.
- Rules (Condition, Switch) on `loop.item` and `steps.<id>.value` through one field-source seam (follow-up from control-steps, decision 2).
- The frame's item `index` and `run.path` exist since control-steps (A/B split reads them).
- A Wait inside the body is allowed; Deactivate and Apply cancel such a run like any waiting run.
- Run detail grouped per item, paged; container card in the editor.

### 4 query-get-data
- Query layer: `Criteria` rules to SQL for fields that declare `meta_key` or a column (D10); others are refused in filters. Both order stores.
- Get orders, Get customers (accounts), Get products, Get coupons: a query source plus `count`; the panel previews the first rows. Coupon becomes an entity (D33).
- Multi-currency totals: money totals and filters convert each order to the store currency when the order stores a rate (e.g. a multi-currency plugin's order meta), else count as stored. The plan names the rate sources it reads.

### 5 interval-trigger
- Every N minutes / hours / days, at a time, on weekdays, in the store time zone (DST as Wait until).
- Runs without a subject; a tick is skipped while a run of the workflow is queued, running or waiting.
- Health check notes when WP-Cron is off. Template: Daily order digest (Interval → Get orders → Send internal email).

### 5b loop-actions
- Inside a For each body, `order` / `customer` data resolve to `loop.item` when its type matches, and a step's `requires` is met by the loop's item type: Add note, Change status, Add tag act on each item of Get orders / Get customers. Core change (`Scope`, `Validator`, TS `availableData` / `fieldsAt`) that plan 9's tag actions and segments need to act on each loop item. Independent of plan 9 (its tag actions work on the trigger's customer / order); tagging each loop item works once both have landed, in either order. It lands before segments.

### 6 retries-replay
- Per-step retries (0–5) with backoff. Only `fail( $reason, true )` retries (D29); an interrupted step never retries by itself (it may have acted, or the old worker may be alive) but can be replayed. Same row, `attempt` + 1, run waiting until the next try; the step key stays.
- Core actions with effects (Generate coupon, Send email) check their key before acting again.
- Replay a failed run from the failed step on its pinned version; `started_at` stays.
- Workflow run failed trigger: fires after a run's last attempt fails; never for runs of workflows on this trigger.
- Extension API 1.1.0: `fail( $reason, $retry = false )`, docs, stubs, `SurfaceTest`.

### 6b run-limit
- Run limit per workflow: runs per hour / day as a workflow setting (`workflows.settings`, DB 11), beside the rate-limit pause. Over it a start is refused and counted.

### 7 call-workflow
- Called by workflow trigger with typed inputs (the same declaration the webhook-in trigger, CN3 in v1.1, reuses).
- Call workflow action: picks an active called workflow, maps inputs with variables. Async: the caller goes on; no return value in 1.1.
- The child run stores the calling step's key, so a retried or replayed Call starts it once. Depth + 1, max 5, the loop guard as today. A called workflow off or deleted: the step is Skipped; the Validator warns.

### 8 manual-runs
- Manual trigger; Run now; Test run on a picked order or customer.
- Dry run: every step with `is_test()` true (D27), side effects skipped, outputs from samples; test runs kept out of stats.

### 9 tags
- Two tables (DB 13): `tags` (immutable ASCII `tag_key`, display `name`) and `tag_links` for customers (user id, or lowercased email for a guest) and orders (order id); unique per tag and object; queryable for segments (D16).
- Customer: Add customer tag, Remove customer tag, Customer tag added trigger, `customer.tags` in conditions. Order: Add order tag, Remove order tag, `order.tags` in conditions, tags shown and edited on the order edit screen.
- Get orders / Get customers filter by tags (matches any / all / none) through one compiler path that segments reuse.
- Tags page (counts, where used, rename, delete); privacy export and erase of tags; uninstall drops both tables. Template 8 (YaySMTP bounce → tag) joins.

### 9b consent
- Consent per channel: the unsubscribe store gets a channel (`email` today); 1.0 unsubscribes become `email`. An Unsubscribe action (template 8's "stop marketing", plan 9 decision T10).
- Opt-in mode: a setting, off by default; a consent checkbox at classic and block checkout; with it on, marketing email goes only to customers who opted in.
- Transactional-only workflows: a workflow flag whose emails skip the marketing consent check.
- Privacy follow-ups: test runs hold real order and customer data and are exported and erased like live runs; a Manual run's `started_by` (a staff display name) is not found by an erase by email and goes with retention (manual-runs §8). Erase blanks text Set variable values in runs linked to the person, order runs included (found by the order's billing email), and the same text in Call workflow children (`call:` runs, found through `root_run_id`; no schema change), and filter values saved in a Get data descriptor (query-get-data). The privacy index holds ref keys (`order:12`, `user:5`) so export / erase find loop rows and Get data descriptors (follow-up from loop-actions). Follow-ups from control-steps (decisions doc SV) and call-workflow (decisions doc CW).

### 10a template-registry
- One PHP registry for core, Pro and extension templates: core templates are PHP chains built by `TemplateBuilder`, proved equal to the TS templates by golden files; the admin app reads templates from the catalog only.
- A workflow keeps the id of the template it was made from; Activate warns when an active workflow on the same trigger comes from the same template or another version of it (backlog: "warn on Activate when another copy of the same template is active").

### 10b claims-and-stops
- Run once per order (`trigger_claims`); one milestone claim key for a guest who later makes an account; Customer inactive stops when the customer orders during a Wait (`stop_reason`).
- `customer.accepts_marketing`: follows opt-in mode, for the consent guards in 10d (`customer.subscribed` is false for everyone who never ticked the box).

### 10c steps-and-triggers
- Stock triggers (low stock, out of stock, back in stock); Stop waiting runs action; Find coupon (D33); Order note added gets a `note` data item; a payment link field.
- Insert a step between two linked steps in the editor (today "+" only shows under a path with no step; from control-steps).

### 10d templates
- Chain keys for For each in `TemplateBuilder`; the Switch and A/B split keys wait until a template needs them (Jack, Dec 29). Consent guards in the marketing templates; a core template may leave a setup field blank.
- Layout of steps with 3+ paths (follow-up from control-steps): a stored graph whose step has 3+ paths draws the wider card from its saved left edge (nothing re-centres on load), so template graphs with a Switch or A/B split must be laid out centred (`nodeWidth()`, children under their paths).
- 16 templates, 8 Free and 8 Pro (Jack, Dec 29). V11.8: Branched post-purchase, Nth order reward (Pro), Negative review alert, Unusual quantity alert. Failed or pending payment, signed up never bought, product how-to, second-order nudge, lapsed VIP, regular reorder, stuck in processing. Low or out of stock, run failed alert, Slack alert, new order to Zapier or Make, new customer to Mailchimp.
- New arrival and Download not used leave 1.1, with the product published trigger and the download check they need.

### 11 pro-combo-templates (plan file: `../ecosystem/pro-combo-templates.md`)
- YayMail, YayMagic and YaySMTP adapters are built by their own team in their repos; not in this area. The email stack's core side is done (lane A).
- Pro templates 19 (YayLoyalty + YayMagic), 20 (YayWholesale + YayMail), 21 (YaySMTP + YayMail) in YayMatik Pro (D7), built on the step ids of `dev/ecosystem/` scaffolds and checked with the fake adapters (`pnpm test:php`, `./run.sh check-ecosystem`); shown only when every product is active.
- A YayMatik-side ask from a product team becomes its own small plan in `../dev/` (like 041–043).

### 12 release-1.1.0
- Upgrade test: a Pro 1.0.0 site with waiting runs and unsubscribes updates to 1.1.0; runs resume, unsubscribes stay `email`, opt-in stays off.
- `check-all` (`--wp-env`, `--wp-env-min`), `pnpm e2e`, `.pot`, readme, `/wp-review`; build with plan 044's pinned admin-shell; merge `release/1.0` first if the review changed it.
- Version 1.1.0 for Lite and Pro; Extension API 1.1.0 changelog complete.

## Decisions (Dec 8)

- Runtime Free; A/B split and combo templates Pro.
- Wait inside For each: allowed.
- Call workflow: async in 1.1; waiting for a result and a Return step come later with "wait for event" (D14), as new files.
- Consent per channel, opt-in mode and transactional-only workflows come right after tags, as plan 9b.
- Slack message is connector CN5 (D30), in v1.1 by bot token (release board D4, Dec 22). Retries stay in 1.1: Send email and extensions use them now, HTTP request (CN4) in 1.1 too.
- Order tags stay in 1.1, on the tags table.
- Waiting runs on Update (design §10 P3): still cancelled in 1.1.
- Get customers: accounts only; guests come through tags and segments.
- The whole Backlog line is in 1.1, not only picks.
- Pro templates 19–21 are planned in `../ecosystem/` (extensions stay there); listed here so v1.1's scope reads in one place.

## Out of scope for 1.1

D11 search pickers and repeater, D12 promoting the API, D14 event timeline and waiting for events, D18 broadcasts, AI (v1.2), the extensions-roadmap "Deferred" lines. When ready, never holding 1.1: the connectors past CN5 and CN14 (Telegram, Discord and the rest), segments.
