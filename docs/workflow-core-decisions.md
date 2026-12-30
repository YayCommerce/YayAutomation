# Workflow Core — decision notes

**Confirmed:** 2026-10-07 · **Design:** [workflow-core-design.md](workflow-core-design.md) · **Roadmap:** [ROADMAP-dev.md](ROADMAP-dev.md)

Why each decision was made, what else was considered, and what it costs. Read this before arguing to change one. The design doc says *what* we build; this doc says *why*.

Each note: **Decision** · **Why** · **Rejected** · **Cost** · **For devs** (what changes in your daily work).

## Contents

| ID | Decision | Confidence |
|---|---|---|
| [C1](#c1-workflow-core-moves-out-of-engine) | Workflow Core moves out of `Engine/` | High |
| [C2](#c2-blocks--steps) | Blocks → Steps | High |
| [C3](#c3-store-runs-and-step-results) | Store runs and step results | High |
| [C4](#c4-keep-action-scheduler) | Keep Action Scheduler | High |
| [C5](#c5-run-in-slices) | Run in slices | High |
| [C6](#c6-scope-stores-refs-not-objects) | Scope stores refs, not objects | High |
| [C7](#c7-step-outputs-scopes-typed-data) | Step outputs, scopes, typed data | High |
| [C8](#c8-runs-pin-a-version) | Runs pin a version | High |
| [C9](#c9-stored-causation-for-loop-safety) | Stored causation for loop safety | High |
| [C10](#c10-custom-tables-replace-the-cpt) | Custom tables replace the CPT | High |
| [C11](#c11-scheduled-and-query-triggers-with-claims) | Scheduled and query triggers with claims | High |
| [P7](#p7-tree--container-steps-no-merge) | Tree + container steps, no merge | Owner |
| [L2](#l2-step-settings-defined-in-php) | Step settings defined in PHP | Owner |
| [L3](#l3-own-template-module-no-liquid) | Own template module, no Liquid | Owner |
| [L4](#l4-foundation-before-m1) | Foundation before M1 | Owner |
| [L5](#l5-step-icons-and-plugin-logos) | Step icons by name, plugin logos as SVG | Owner |
| [P1](#p1-runtime-free-free-vs-pro-by-folder) | Runtime free; Free vs Pro by folder | Owner |
| [P2](#p2-yay-plugins-own-their-steps) | Yay plugins own their steps | Owner |
| [P3–P6](#p3p6-smaller-decisions) | Cancel on Update, API last, AI later, Health check | Owner |
| [M7](#m7-cart-tracking) | Cart tracking | Owner |
| [M8](#m8-abandoned-carts) | Abandoned carts | Owner |
| [M3–M5](#m3m5-lifecycle-workflows) | Lifecycle workflows | Owner |
| [M6](#m6-win-back) | Win-back | Owner |
| [CT](#ct-custom-workflow-catalog) | Custom workflow catalog | Owner |
| [PI](#pi-privacy-lookup-index) | Privacy lookup index | Owner |
| [SV](#sv-set-variable-values-in-run-history) | Set variable values in run history | Owner |
| [CS](#cs-control-steps) | Control steps | Owner |
| [LA](#la-loop-actions) | Loop actions | Owner |
| [IT](#it-interval-trigger) | Interval trigger | Owner |
| [EX](#ex-extension-api-v1) | Extension API v1 | Owner |
| [DD](#dd-due-dates) | Due-date triggers | Owner |
| [VS](#vs-v11-scope) | v1.1 scope | Owner |
| [ST](#st-steps-and-triggers) | Stock triggers, Find coupon, Stop waiting runs, inserting a step | Owner |

"High" = recommended and accepted as-is. "Owner" = debated and decided by the product owner.

---

## C1. Workflow Core moves out of `Engine/`

**Decision.** `includes/Engine/` keeps only WP/WC glue (BEPages, API, Register). Workflow code moves to `includes/Workflow/`.

**Why.**
- In this repo "Engine" means "hooks into WP and WC". Runtime code mixed into it makes both harder to find.
- REST controllers should call the workflow code, not contain it. Then the same logic serves the editor, WP-CLI, imports and the AI.
- "Runtime Engine" as a name would add a third meaning to "engine".

**Rejected.** Keep `Engine/Workflows/` and add folders next to it: cheaper, but the confusion grows with every new folder.

**Cost.** One mechanical PR (F0, ~1 day) and `composer dump-autoload`.

**For devs.** New workflow code goes in `includes/Workflow/`. `Engine/` is only for admin pages, REST routes and script loading.

## C2. Blocks → Steps

**Decision.** Rename "Blocks" to "Steps" in PHP and TS.

**Why.**
- "Block" clashes with Gutenberg blocks, which every WP dev knows.
- The UI already says "step", as most automation tools do.

**Cost.** Part of F0. Done once, while no branch is open, to avoid conflicts.

**For devs.** `Step`, `Trigger`, `Action`, `Condition` classes; TS folder `routes/workflows/steps/`.

## C3. Store runs and step results

**Decision.** New tables `runs` and `run_steps`. Every run and every step result is stored.

**Why.** Almost everything on the roadmap needs it:
- Wait (a run must survive for days)
- Run history and run detail (M2)
- Cancel on Deactivate (v1.0 release rule 4)
- Retries and replay (v1.1)
- AI "explain this failure" (v1.2)

Today errors only go to the WooCommerce log, which merchants never open.

**Rejected.** Logging only: can't pause, resume or show history.

**Cost.** Table growth → retention setting and cleanup (M7.4), Health check warning (§9).

**For devs.** A step's `run()` returns a `StepResult` (ok with outputs / skipped with a reason / failed). That result is what the run detail shows.

## C4. Keep Action Scheduler

**Decision.** Action Scheduler stays as the clock and the worker. Our `runs` table is the source of truth for state.

**Why.**
- Bundled with WooCommerce and already used. Battle-tested, with its own admin screen for debugging.
- A custom queue would rebuild what it already does: retries, locking, the WP-Cron fallback.

**Rejected.** Our own queue table + cron: more code, same WP-Cron limits.

**Cost.**
- On low-traffic sites WP-Cron runs late, so Waits finish late → Health check proposes a real server cron.
- The AS table grows → we clean up our own group.

**For devs.** Don't read AS tables to know a run's state; read `runs`. AS only says "wake up and run slice N".

## C5. Run in slices

**Decision.** One AS job keeps running steps until the run ends, hits a Wait, uses ~20 s, or ends a loop batch. Then it saves its position and queues the next slice. A row lock stops two workers from taking the same run.

**Why.**
- One job per whole run (today) can't pause for a Wait, and a big loop would time out.
- One job per step would flood AS with thousands of jobs and make each run slow.

**Cost.** The executor must save and restore its position (cursor), and every step must be safe to resume after.

**For devs.** Don't keep state in PHP variables across steps. Put it in step outputs or `vars`, which are saved.

## C6. Scope stores refs, not objects

**Decision.** A run stores entities as refs like `{type: 'order', id: 12}` and loads them when a step needs them. Facts only true at trigger time (status from/to, cart contents) are copied in.

**Why.**
- A `WC_Order` object can't be saved between slices.
- After a 7-day Wait we want *current* data ("has the customer reviewed yet?"), not a week-old copy.
- Rows stay small.

**Rejected.**
- Live objects (today): can't survive a Wait.
- Full snapshots: stale data, large rows, and more personal data stored.

**Cost.** The order may be deleted before the run reaches the step. Rule: the step is skipped and run history says why.

**For devs.** Read data through the scope (`$scope->get( 'order.total' )`), never by caching objects in the step.

## C7. Step outputs, scopes, typed data

**Decision.** Each step declares outputs. Variables are paths in scopes: `trigger`, `steps.<id>`, `loop`, `vars`, `site`, … Types add boolean, money, list, entity and relations (`order.customer`, `order.items`).

**Why.**
- M1 needs it right away: Generate coupon → coupon code in the next email.
- Yes/no conditions (first order, unsubscribed) need booleans.
- For each needs lists.
- The Validator can work out exactly which variables each step may use. That powers "Insert variable shows only what this step can use" (v1.0) and template checks.

**Cost.** The largest part of F1: a data layer rewrite.

**For devs.** A new step declares its outputs in `outputs()`. You never hand-write which variables the editor offers.

## C8. Runs pin a version

**Decision.** A run keeps the version it started with. A version's logic never changes; its layout may.

**Why.** Today a queued job reads whatever graph is live when it runs. With Waits, a 3-email series could start on version 1 and finish on version 3 with different steps. Pinning makes every run follow one known graph, and run detail can show it.

**Cost.** Versions are only ever added, and their logic is never edited, except the draft row's, which is edited in place. Moving a card rewrites a row's layout and nothing else.

**For devs.** Never load "the live graph" inside the executor. Load `runs.version_id`.

## C9. Stored causation for loop safety

**Decision.** Each run stores `parent_run_id`, `root_run_id`, `depth`. Max depth, plus rate limits that pause a runaway workflow: one on its runs started by other runs on the same subject, a higher one on all its runs.

**Why.** Today's guard is an in-memory list passed in job args. It works for one request, but not across Waits, Call workflow or scheduled triggers, which can loop over hours.

**Why per subject, not per chain.** The chain check and max depth already stop a loop inside one chain. A loop through several workflows can lose its parent on the way (an event raised later by another plugin's job): each lap has a new root but the same subject. Counting per workflow paused a normal fan-out, one run each for hundreds of customers; a runaway over many subjects still hits the limit on all runs.

**For devs.** Anything that starts a run from inside a run (Call workflow, an action that fires a trigger) passes the parent run.

**Since 1.1.** The all-runs limit counts runs started by events only; runs started by other runs have their own caps and are refused, not paused (LA).

## C10. Custom tables replace the CPT

**Decision.** `workflows` and `workflow_versions` tables replace the `yaymatik_wf` post type and its meta.

**Why.**
- Every store event runs a `meta_query` to find active workflows. That's slow, and it runs on checkout.
- Graph JSON in post meta needs slashing tricks.
- Several meta writes per save can half-fail.

**Rejected.** Keep the CPT and cache the trigger lookup: fixes speed, keeps the rest.

**Cost.** It **must ship before v1.0**: after release it would touch merchants' data. Nothing has shipped, so dev data is reset, no migration (F2). We lose WP's export tool → JSON import/export later.

**For devs.** Workflows are read through `WorkflowStore`, never `get_posts()`.

## C11. Scheduled and query triggers with claims

**Decision.** A schedule fans out to one run per matching subject, in batches. Table `trigger_claims` records "this workflow already ran for this subject"; it has no end date unless its trigger gives one, and a run that doesn't start gives its claim back.

**Why.**
- Inactive customer (M6) and abandoned cart (M8) aren't events. Something has to look for them on a schedule.
- Without claims, the daily check would email the same customer every day.
- It generalises today's trick in `OrderCreated::claim()` (an order meta flag).

**For devs.** A query trigger opts in with `Trigger::claims_per_workflow( $config )` and keeps its usual `subject()`. A daily job of its own finds the subjects in batches and fires the trigger's event; the Dispatcher takes the claim.
- **Claims can depend on the trigger's settings.** `claims_per_workflow()` gets the workflow's trigger config, so a setting can turn claiming on (Order status changed, [CT](#ct-custom-workflow-catalog) D4).
- **Claims can expire.** `claim_days()` gives the days a claim lasts, 0 for never; the expiry is written only once DB 21 is installed.
- **Other keys of the same subject.** `claim_aliases()` names them; the Dispatcher starts nothing when the workflow holds one ([CT](#ct-custom-workflow-catalog) D5). It ignores a cooldown, so it is for triggers without one.
- **The run names its claim.** The Dispatcher writes the key it claimed into that workflow's run (`claim_key` in the trigger scope), and the Worker releases exactly that key when the run never starts. The Dispatcher's cached graph and the run's pinned version can differ after an Update, so the setting can't say what was claimed. A run with no `claim_key` releases its trigger's claim as before.

**Note (M7).** Abandoned carts come from the `carts` table, not from pending orders: WooCommerce cancels unpaid orders after the hold-stock minutes.

**Note (M8).** Claims are built in M6. Abandoned carts need none: see [M8](#m8-abandoned-carts).

**Note (M6).** The claim is per workflow and order, not per customer with a time limit: see [M6](#m6-win-back).

**Note (CT).** The claim column holds a key, not always the run's subject: the milestones claim per person while their runs stay about the order. See [CT](#ct-custom-workflow-catalog), D5.

---

## P7. Tree + container steps, no merge

**Decision.** Each step has one parent. Conditions and Switch branch. For each is a container with `body` and `done`. **Branches never merge.**

**What merge would add.** Steps shared by two branches written once instead of copied: less duplication, a smaller canvas, and one step id for stats.

**Why not.**
- None of the 18 v1.0 templates need it. Popular automation tools don't merge branches either.
- The real cost is variables, not drawing. After a merge, a coupon made in only one branch may not exist, so the Validator, "Insert variable" and the AI would all need "maybe exists" logic.
- Call workflow (v1.1) covers shared steps: put them in their own workflow.

**Cost.** Some step duplication for complex workflows.

**For devs.** The Validator enforces one parent per step. Don't build merge support.

## L2. Step settings defined in PHP

**Decision.**
- PHP declares each step's settings (`fields()`). The editor builds its valibot checks from them. **Validation always runs in Automation.**
- A small generic form draws simple steps.
- Core steps with complex forms import their own React form directly.
- Plugin steps with custom forms wait for the public API, P4.

**Why.**
- Today each step's rules are written twice: PHP `validate()` and TS `schema.ts`, kept in sync by hand. A mismatch means the editor says OK but Activate fails, or the reverse.
- One source fixes that and also:
  - Translations live in one place.
  - Options like order statuses come straight from PHP.
  - Templates can be checked in CI.
  - The AI reads the same rules (v1.2).
- With the generic form, a simple Yay plugin step needs PHP only: no JS bundle, no build pipeline.

**Options considered for the schema source.**

| Option | Verdict |
|---|---|
| A. Plugin passes its own valibot schema with its panel | Rejected: the plugin's PHP must mirror it by hand, so the same drift moves into every plugin |
| **B. Built from the PHP fields** | **Chosen** |
| C. Ask the server on every change | Rejected: a network call on every keystroke |

**Keep it small.**
- About 8 widgets plus `show_if`. A form that needs more gets a custom panel, not a new widget.
- Otherwise the field list slowly turns into a second UI framework in PHP.

**Cost.**
- Porting the 7 existing steps (in F1).
- Generic forms are less flexible.
- Settings rules only in PHP `validate()` show after a save, not while typing.

**For devs.**
- Simple step: one PHP class.
- Complex core step: PHP class + a React form passed to `defineStep()`, same props `{ config, onChange }` (`StepFormProps`).
- Never write valibot rules for a step by hand.

## L3. Own template module, no Liquid

**Decision.** Our own `{{ path | filter: arg }}` syntax, no template library ever. It grows in tiers only when needed.

**Why change at all.** Today's `{{ item.field }}` has two parts only. It can't reach `{{ steps.coupon.code }}` or `{{ order.customer.first_name }}`, and it can't format: no fallback for a missing name, no date or money format.

**Options considered.**

| Option | Verdict |
|---|---|
| Paths only | Rejected: every format needs its own special variable |
| **Small syntax: paths + ~6 filters** | **Chosen** |
| Full Liquid (PHP library) | Rejected by the owner: no dependency. Also heavy, a security risk with merchant-written templates, and it puts logic in text instead of the workflow |

**How the extra needs are met without template logic.**
- **Lists** (cart items, products): server-rendered email blocks, already planned for v1.0.
- **Conditional text:** a "Show if" setting on a block, using the same rules builder as the Condition step. One way to write logic, everywhere.
- **If still not enough:** `{% if path %}` with a truthy check only. Added only if users ask.

**Cost.** We own the parser (~200 lines PHP, ~80 lines TS parse-only).

**For devs.**
- Render only in PHP. TS parses for errors and autocomplete.
- Preview and Send test call the server.
- New filters go in the filter registry as `Filters::add( $name, $apply )`. A filter never fails: input it can't use comes back unchanged.

## L4. Foundation before M1

**Decision.** Jack does everything, in this order: F0 (move + rename, 1 day) → F1 (foundation, ~3 weeks) → M1 → M2 → F2 (workflows table) → the rest of v1.0.

**Why.**
- M1 needs step outputs, templates and the new step contract. M2 needs stored runs and the executor.
- Built on the v0.1 runner, both would be built twice.
- Only the folder move and the workflows table aren't needed by M1/M2:
  - The move goes first: cheapest when no branch is open.
  - The table goes after M2, but before release.

**Options considered.**

| Option | Verdict |
|---|---|
| **F0 + F1 before M1** | **Chosen** |
| Foundation between M1 and M2 | Rejected: M1's coupon-in-email built on the old runner, then rebuilt |
| Second dev on the foundation in parallel | Not available |

**Cost.** M1 starts ~3 weeks later. M1 and M2 then go faster.

**For devs.** Until F1 is done, don't start M1 work that touches steps or emails. M1 UI pieces that don't touch the engine (Template Library filters, preview "Other versions") can fill gaps.

## L5. Step icons and plugin logos

**Decided 2026-10-08.** Source: [plan-identity.md](plan-identity.md).

**Decision.** Two kinds of icon, two formats:
- **Step icon** = what a step does (mail, coupon, clock). The step's `icon()` returns a name from a fixed list in core (lucide, about 40 icons).
- **Plugin logo** = who provides it (WooCommerce, YayMail). Each module gives the URL of one one-colour SVG file its plugin ships; the admin app draws it as a CSS mask in the tile's text colour.

**Why.**
- Since L2, a step can be PHP only, so the editor can't know its icon unless the catalog sends it.
- A name keeps every step icon in one style, lets the editor tint it by kind and theme, and carries no markup, so nothing to sanitize.
- Lucide has no brand logos, and a plugin needs its own mark in the library and picker. One SVG per plugin is enough.

**Rejected.**
- **SVG for every step:** mixed styles, colors that break in dark mode, and markup to sanitize for each step.
- **Lucide names for plugins too:** no brand logos.
- **Any lucide name, loaded on demand:** pulls the whole icon set into the admin bundle.

**Cost.**
- Core owns the step icon list; a plugin that needs a new icon asks core to add it.
- Each Yay plugin needs a small logo that works in light and dark.

**For devs.**
- New step: `icon()` returns a name from the list. Never return SVG or a URL.
- New plugin: ship one one-colour SVG (viewBox 0 0 24 24) and return its URL from the module's `logo()`. Its colours never show.
- Logos are files, not markup in PHP: a Yay plugin defines its module in its own repo, and there is no SVG to sanitize. Cost: the mask loads in CORS mode, so a CDN without CORS headers shows a solid tile.

## P1. Runtime free; Free vs Pro by folder

**Decision.** The runtime is 100% free. Steps and data items belong to modules, one per plugin. Free vs Pro is the folder: Pro modules live in `includes/Pro/`, extend the free ones, and the free zip leaves the folder out. `Pro\Boot` swaps them in, only while the YayMatik Pro license allows features. An unfinished step is simply not registered.

**Why.**
- A free runtime keeps Lite useful and makes Yay plugins' steps work for everyone.
- Merchants pay for features, not for the ability to run them.
- The folder is the tier: Pro code is absent from the free zip, so there is nothing to switch on in it. No tier flags or switches to keep in sync.
- Not registering an unfinished step keeps it out of a release without deleting it.

**Rejected.** A manifest with a tier and an on/off switch per module (F1): Pro code still shipped in the free zip, and the switches duplicated what registering already says.

**For devs.** Every new step is listed in its module. A Pro step goes in `includes/Pro/` and its Pro module, and its name in `ProCatalog`. Never check "is Pro" inside a step. Another plugin registers on `yaymatik_register` (the Extension API); `yaymatik_modules` is YayMatik Pro's own, internal filter.

## P2. Yay plugins own their steps

**Decision.**
- Each Yay plugin ships its own steps, templates and data types.
- YayMatik Pro owns templates that combine several plugins.
- A static feature directory in core lists everything and where to install it.

**Why.**
- The team that knows YayMail builds the YayMail steps, and they ship with YayMail's releases.
- The feature directory lets the editor say "Install YayMail to use this", and gives the AI the same knowledge.

**For devs.** Yay plugins use the internal registry until the public API is frozen (P4). Breaking changes must be agreed with those teams.

## P3–P6. Smaller decisions

| ID | Decision | Why |
|---|---|---|
| P3 | Deactivate / Update always cancel waiting runs in v1.0 | Safe and simple; v1.0 release rule 4. "Finish on the old version" can come later, as runs already pin versions (C8) |
| P4 | Public extension API comes last, after Pro connectors and Yay integrations are stable | A public API is a promise. Freezing it before our own plugins have used it would lock in mistakes |
| P5 | AI provider not chosen yet | It depends on price, privacy and WP's own AI work in 2027. v1.0 only keeps a provider interface open |
| P6 | Settings → Health check | WP-Cron, big stores and email delivery are the top reasons "it doesn't work". Detecting them and proposing a fix saves support time |

## M7. Cart tracking

**Decision.** Carts of logged-in customers and guests are stored in their own `carts` table, one row per WooCommerce session.

**Why.**
- Carts, not pending orders: WooCommerce cancels unpaid orders after the hold-stock minutes, and most abandoned carts never become an order.
- No own tracking cookie: WooCommerce's session already identifies the browser.
- Capture any email with the same response: no account enumeration, and guest checkouts of registered customers still count.
- The restore GET writes nothing: mail scanners open links.
- Erase anonymizes runs and keeps the unsubscribe record: run history stays countable, and the address keeps getting no emails.
- Erase also cancels waiting runs about the person's orders and carts (by `subject`): a run stores refs, not the email, and would still send.

**Cost.**
- A guest is unknown once their WooCommerce session ends (2 days).
- A spoofed `X-Forwarded-For` skips the per-IP capture limit and can drain the site-wide one for 15 minutes.
- An active row keeps the `order_id` of an unpaid order after its cart changes, so paying that order later closes the newer cart too. A missed reminder is better than reminding a buyer.
- A restored cart moves to the browser that first changes it; the browser it came from starts a new row without its email, unless it opens the link again.
- Restore is one click: a page on another site can make a browser open a valid link; the saved items go into that browser's cart, and an empty guest checkout gets the cart's email. A confirm page before the merge would stop this; not added in v1.0.
- Saved lines keep no cart item data, so products with add-on options come back without them.
- A queued or running run about the person is left as is; the admin erases again a few minutes later, and the carts stay until then.

## M8. Abandoned carts

**Decision.** A 5-minute job marks carts abandoned. Each abandon fires `yaymatik_cart_abandoned` with its kind, cart or checkout, decided at that abandon. The cart is locked only when an active workflow starts its series: `series_at`, `abandoned_at` and `abandon_trigger` are set in one UPDATE that requires `series_at IS NULL`. No `trigger_claims` table.

**Why.**
- One cart has one row, and only a new cycle (after an order) clears `series_at`, so a per-row column already answers "did this cart start a series yet". The single UPDATE is the lock, so Cart and Checkout workflows can never both start for one cart.
- Plan 033: until then the first abandon locked the cart, even when no workflow took it. A shopper idle 15 minutes while browsing, then leaving at checkout, never got the Checkout reminder. Now an abandon nobody takes uses nothing up.
- The hook changed with it: it fires on every abandon, also of a cart already in a series (not once per cycle), and gains `$kind`. It is experimental like the other hooks, so it can change before Extension API v1.
- A cart already in a series that is abandoned again records a Skipped run, "This cart already got a reminder series.", in the workflows of that abandon's kind. Testers and store owners repeating a test with the same cart see why nothing was sent, instead of nothing at all. `claim()` refuses it before `start_series()`, so a cart still gets at most one series.
- A shopper who returns turns the row active and keeps `series_at`, so leaving again can't start a second series.
- The sweep only looks 24 h past the abandon time, so turning tracking on doesn't email old carts.
- A series goes on when the shopper returns: coming back without ordering is not a reason to stop reminding. Only an order, a gone cart or an unsubscribe stops it.
- Cart emails show the prices the shopper saw, with the product's live name, image and link: the reminder must match the cart, and a price the shop raised since would read as a bait. The cart page may show a newer price after restoring.
- One series per email in 7 days, read from `series_at`, set when an active workflow takes the cart: two carts of one shopper, in one browser and another, would otherwise send two series.

**Cost.**
- A cart abandoned before its workflow was activated starts it only if the shopper returns and leaves again.
- A cart idle over 24 h past the abandon time is skipped for good, also when the job itself was that late (a store with no visits and no server cron).
- A cart a workflow took but couldn't start (rate limit, no live version) still blocks that email for 7 days.
- Emptying a cart deletes its row and its claim, so a new cart can start a new series; one series per email limits this.
- Events fire at shutdown of the sweep: a crash between marking and that shutdown loses that cart's series.
- The job adds 288 Action Scheduler rows a day, even with tracking off; Action Scheduler's own retention removes them.
- A shopper who keeps coming back to a cart in a series adds one Skipped run per abandon, and each counts toward the 1000-runs-per-minute ceiling; a sweep is at most 200 carts.

## M3–M5. Lifecycle workflows

**Decision.** The high-value alert starts on a status change, to Processing or Completed. A review email reads what's left to review when its step runs, with two comment queries. Customer account created refuses accounts saved through `WC_Customer`. An account's empty billing details are filled in memory. The account trigger provides `customer` only.

**Why.**
- **Status change over Order created.** An order is created before it's paid, so Order created would alert on bank transfers that never arrive. Moving to Processing means the money is there or the order is ready to fulfil. To also has Completed because WooCommerce's `payment_complete()` sends an order that doesn't need processing (virtual and downloadable) straight there. From is Pending, On hold or Failed, so processing → completed, the usual end of an order, and completed → processing, a correction, don't alert.
- **Reviews read when the step runs.** The 7-day wait is the point: a customer who reviewed meanwhile, or a store that closed reviews, must count. Nothing is stored at trigger time.
- **Two comment queries.** `WP_Comment_Query` ANDs `author_email` and `user_id`, and a customer may review under either. One query by product and filtering in PHP would load every review of a popular product. An empty `post__in` or `author_email` is ignored and `user_id` 0 matches every guest, so either could mark everything reviewed: `ReviewProducts::reviewed_ids()` skips those.
- **The data store guard.** `WC_Customer_Data_Store::create()` calls `wc_create_new_customer()`, so every saved `new WC_Customer` looks like a sign-up: REST and importers would email their whole list. Only that path fires `woocommerce_new_customer`, right after, so `claim()` refuses those ids per id: a request that holds both a shopper and a saved customer starts the shopper's run only.
- **Billing fill in memory.** `customer.*` reads billing details, empty until a first checkout. Saving them would write to the customer's address book from a read, and could fill checkout with values they never typed. The fill is at most two setters per load.
- **`site` isn't provided.** It's always available without a ref. Listing it would make Preview take `site.name` from a sample, which is empty, so it reads live: the URLs are public and the newest products are what the run sends.

**Cost.**
- High-value: processing → on-hold → processing or completed alerts again; "Run once per order" is in the v1.1 backlog. A late payment on a cancelled order doesn't alert: it moves from Cancelled.
- An erase keeps the WordPress account, so the run label still shows its email until the user is deleted.
- Reviews: WordPress's "Users must be registered and logged in to comment" sends guests to a login. WooCommerce's "verified owners only" hides the form for buyers of a guest order. The `#reviews` anchor is checked on classic templates only.
- `wc.reviewsEnabled` stays stale until the page reloads: it changes in WooCommerce's settings.
- Welcome: bot sign-ups get welcome emails. Admin-created and imported users don't start it, including REST and code that saves a new `WC_Customer`. An importer that calls `wc_create_new_customer()` directly looks like a shopper and does start it. A sign-up that doesn't go through WooCommerce (`wp-login.php` registration, a plugin calling `wp_insert_user()`) doesn't start it.
- A customer deleted during a wait: later emails are skipped and the run ends Completed. After the WP user is deleted, its runs stay until run retention, and the eraser finds them only by the email in their step output.
- The second welcome email with no visible products sends its text and shop button without a grid. "New" means the store's newest, however old.
- `customer.full_name` on an account with no billing details is the first name only, and `last_name` stays empty: the fill covers email and first name only.

## M6. Win-back

**Decision.** A daily job finds each person's last real order that is N to N+7 days old and starts the workflow once for that order. A claim in `trigger_claims` records it, per workflow and subject `order:<id>`, with no end date. A run that doesn't start gives its claim back.

**Decision (v1.1).** **Stop when the customer orders again** (`stop_on_order`, on for a new trigger): a run ends Cancelled, "The customer placed order #N.", when the person has a real order newer than the run's order. It is checked at the first stop check after the run resumes (a Wait, a hold, a retry pause, a recovery or a replay), never on a fresh run.

**Why.**
- **A latest-order lookup, not a date filter.** Two lookups, by billing email and by account, read the person's newest order, and the candidate stays only if both return it. A "no newer order" filter costs the same, but fires twice for two orders in the same second; with `date ID` the higher id is the last.
- **The last real order, one set for both sides.** Real means every status except pending, failed, cancelled and checkout draft, for the candidates and for the lookups alike. A customer with a newer on-hold, refunded or paid order must not get "we miss you" and a coupon. With two sets, a newest pending or refunded order could block win-back for good, as WooCommerce may never cancel a pending order. A status another plugin adds counts as real.
- **Pending doesn't count as ordering.** Nothing was bought, and the order may sit there for ever.
- **A window, not an exact day.** An order stays findable for 7 days, so a late job or a failed start gets another try. It's also why activating on a store never emails its whole history.
- **Per workflow and last order, not per customer per period.** The subject is the order, so a later order that also goes quiet starts a new period by itself, with no time limit to tune. Two workflows each start once.
- **Release when no run starts.** The claim has no end date, so a rate-limit pause, a turned-off workflow or a failed write would otherwise lose that customer for good. The next day's sweep retries inside the window.
- **Anonymized orders are skipped.** WooCommerce's eraser and its "retain completed orders" setting replace the billing email with a placeholder, so a store that anonymizes after 3 months has those orders in the 90-day window.
- **The sweep flushes per batch.** A long Action Scheduler process has one shutdown for many batches, which would start all their runs together.
- **The stop is off for saved workflows.** A missing `stop_on_order` reads as off, so workflows saved before 1.1 and the runs pinned to them go on as before. Each run follows its pinned version: switching it on applies to runs started after.
- **One definition of ordering, shared with the sweep.** `LastOrder::newer()` uses the sweep's lookups: the latest real order by billing email and by account, newer by date and then by id. An anonymized order doesn't count: its billing email is no longer the person.

**Cost.**
- A last order older than N+7 days at activation never starts it.
- Cron late over 7 days loses those customers.
- An order placed between the sweep and the run still gets the email.
- About 2 lookups per candidate, unindexed on posts stores, repeated daily while an order is in the window; the Dispatcher adds its per-event reads. 200 per 2 minutes is at most 144,000 candidates a day.
- A crash between the claim and the run loses that order's start, and so does turning the workflow off in the instant between the Worker's check and the Executor's. Other runs that couldn't start are retried.
- Activating a second win-back version emails every customer still in the window again: claims are per workflow.
- A person is an account plus a billing email: orders under another email as a guest count as someone else.
- An on-hold order that is never paid counts as the last order: the customer gets win-back N days after it.
- A pending order doesn't count as ordering: a customer who left a payment unfinished still gets win-back.
- Claims of live workflows are never deleted: one small row per customer per last order.
- Changing days on a live workflow doesn't restart orders it already claimed.
- The stop is checked once per wake: an order placed between the check and the next step still gets it.
- The stop is off for workflows saved before 1.1, and a run already waiting keeps the setting it started with.
- The check also runs after a slice that only yielded (a batch read, the time or memory budget): a run with no Wait whose customer orders between two slices ends Cancelled.

## CT. Custom workflow catalog

**Decision.** Six triggers, about 25 condition fields, one level of condition groups and five new actions, so shop owners can build workflows the templates don't cover.

**Why.**
- **D1 Scope.** This list only. HTTP and webhooks, Slack, tags, a stock trigger, product actions, a refund action, Change workflow status and YayMatik triggers stay out: each needs its own design, and connectors belong to v1.2.
- **D3 One customer stat, paid statuses only.** Total spent and paid order count use `wc_get_is_paid_statuses()`; a person is a user id plus a billing email, guests by billing email. Total spent subtracts refunds, as a refund is money the store gave back. The query runs only when a rule reads it, because it can scan an unindexed column on posts stores.
- **The existing `customer.paid_order_count` stays.** It already meant the same person and the same statuses, so a second `order_count` field would be two names for one fact. Its key, and so the templates, don't change; `CustomerStats` now computes it.
- **D4 Order paid fires once, on a real unpaid → paid change.** The claim sits in order meta, like Order created, so a status that goes back and forth doesn't start it twice.
- **D4 Order status changed (v1.1).** It starts on every matching change unless **Run once per order** (`once_per_order`) is on: a claim `order:<id>` per workflow, for a year (`claim_days()`). Orders that started the workflow before the setting was on can start it once more. Turned off, the claims stay; turned on again, orders claimed in the first period stay claimed until their claims expire.
- **D5 Milestones cross a threshold.** Customer order count reaches and Customer total spend reaches fire on Order paid only when this order crosses the number. The run's subject stays the order, and the claim is per person (`user:<id>`, or a hash of the guest's email), so one person gets one start per workflow. The hash keeps a plain email out of the claims table and fits its column.
- **D5 Both ways (v1.1).** Before claiming, the Dispatcher looks at the person's other key (`claim_aliases()`): for a guest order, the accounts of the orders billed to its email, in any status; for an account order, its billing email's key. One claimed means no start. The look-up runs once per event, after a match, and a failed read starts nothing for that workflow. Any status, so refunds or cancellations that take an account back below the number don't hide it.
- **D7 Review posted.** Approved product reviews only, top level only, claimed per review. A guest's customer is their email alone, never an account found by email: anyone can type someone else's email into a review form.
- **D8 Change customer role is guarded at run time.** Write actions run as user 0, so the checks can't lean on the current user. It never assigns or touches a role with a protected capability, and never removes a person's last role. Protected means anything beyond a customer's `read`: staff and site capabilities, and also posting, uploading, moderating, product and coupon editing, reports, import and export. Triggers fire on public events (an order, a review), so any buyer could be given the role. A filter opens it for stores that want it. Everything is checked again at run time, in order: no account, a protected user (super admin, staff role, or a protected capability by role or given directly), the role gone or made protected since the save, the last role. Replace adds the new role before dropping the others, so the account never has none. Run history keeps role names only, which are labels, not customer data.
- **D10 Groups, one level.** `match` + `rules` stay, and a rule may be `{ match, rules }`. Old configs and templates stay valid, and one level covers "A and (B or C)" without a tree editor. It's also how a rule says "not in the last 30 days, or never": no date matches neither relative comparison, so a group adds `is_not_set`.
- **D11 Customer custom field.** An action and a `customer.meta` condition together: one writes what the other reads. The key input suggests keys other workflows use, so spelling stays the same.
- **Write actions keep runs free of values.** Update order custom field outputs the key and whether the value changed, never the value: a rendered value could hold a name or an email, and runs keep refs only. Old → new goes in a private order note, which lives and goes with the order.
- **A customer field write asks the database, not only the key's spelling.** `update_user_meta()` finds its row with the column's collation, which ignores case and, on many sites, accents. A key that reads harmless in PHP could then update `wp_capabilities` and make the customer an admin. So before writing, the step reads which stored keys the database matches to it, and refuses if any is protected; a failed read refuses too. Update customer custom field writes no note: there is no order to hold one, and runs keep no values.
- **Resend WooCommerce email offers an allowlist.** Only customer emails whose `trigger()` takes just the order id: others take a fulfillment, a template, a note or a user, and calling them with an order id fails or sends the wrong email. A plugin adds its own through `yaymatik_resendable_emails`; one with another signature fails that step, not the run's process. An id this WooCommerce doesn't have (the review request is behind a feature) isn't offered. WooCommerce's `trigger()` reports nothing, so the step checks that the email is on and the order has a billing email first. Run history keeps the email's id, never the address. The refunded email is left out, as a resend would always use the full-refund text.
- **D15 Wait until.** It lives in the YayMatik module, which owns flow logic. Its time is any minute, `HH:MM`, typed in a time input: a 96-item list was too long, 15-minute steps confused merchants, and WP-Cron's delay is the same for any minute. A config from the earlier hour select isn't migrated: nothing has shipped, so it reads as a setup issue.
- **D16 Stop waiting runs: dropped from v1.0.** It moves to the v1.1 backlog. `PersonSubjects` stays: the personal data tools read it.

**Cost.**
- Order paid can't see the time before it was listening: an order paid before its workflow was active, then unpaid and paid again, starts it once. An order saved already paid in its first save (imports, `wc_create_order()` with a paid status) never starts it.
- Milestones: two paid orders of one person in one request read the same totals, so a threshold between them can be missed (bulk edits). Two orders of one person in two requests at once, one under each key, can both start.
- An account order looks only at its own billing email's key: if the account's earlier orders were billed to the guest's email and this one to another, the guest's claim isn't seen and the person can start twice.
- The guest side reads `accounts()` on each matching guest event: on posts stores it scans the unindexed `_billing_email`, as the totals do.
- Customer totals sum currencies as stored, and scan the unindexed `_billing_email` on posts stores, only when a rule or a milestone reads them.
- `refund.is_full` reads amounts only: a filter that changes WooCommerce's own partial-or-full decision isn't followed.
- The active-trigger list: if a writer waits more than 5 seconds for its lock, a trigger can be left out until the next change or the daily recompute. A process that started before an activation (a long Action Scheduler batch) misses that trigger's events until it ends.
- A review's guest customer has only an email.
- Resend WooCommerce email can't resend the refunded email.
- Wait until's time in a DST gap runs at the shifted time.
- Update customer custom field writes one text value, never a list. A key that differs from a stored one only in case reads as changed on every run.

## PI. Privacy lookup index

**Decision.** A `run_emails` table holds each email and guest claim key a run mentions, written by `RunStore` and `RunStepStore` at every write of a run's scope or error or a step's input, output or error. Privacy export and erase look up a person's runs there, and by `runs.subject` with `KEY subject (subject, status)`. They no longer scan every run and step.

**Why.**
- The old lookup was a LIKE / REGEXP over every run and every step's JSON, on every export or erase page. At 200k runs it took about 5.5 s per page; the index takes about 4 ms (plan 033 bench).
- Plain normalized emails, not an HMAC. A hash needs a secret, and a lost or changed secret would make erase quietly find nothing. The rows hold what the runs already hold, and erase removes them with the run's data.
- The extractor matches what erase replaces (`replace_json()`, `replace_text()`): a whole JSON string, and in text the same boundaries. So the index never finds less than erase would scrub. `check-privacy-index` compares it with the old scan.
- Index rows are written with INSERT IGNORE in one statement per write, for run ids the caller passes. The statement joins `runs`, so a run that isn't there gets no row. A step write looks up its run id first, and only when its values hold an email.
- An indexing failure is logged and the run goes on: a privacy lookup is less important than the customer's email going out. `check-privacy-index` catches a gap.

**Rejected.**
- Keep the scan and add LIMITs: still a full read of the steps table per page.
- MySQL full-text or JSON indexes: neither matches the erase boundaries, and both differ between MySQL and MariaDB.

**Cost.**
- About 3 ms more per run with 5 steps whose values all hold an email (bench: 8.9 vs 5.6 ms).
- Values are cut to 190 characters, so two addresses that share their first 190 characters find each other's runs. Erase still only replaces the exact address, and keeps the index link of an address that long.
- An overwritten value leaves its row until an erase finds the run and removes it.
- No backfill: before v1.0, dev data is reset (`./run.sh reset-data`) after deploy.

## SV. Set variable values in run history

**Decision.** A Set variable value is a snapshot for every type: the step renders it once per pass and stores the result in its `run_steps` row and the run's scope. Text is cut to 1,000 characters (`SetVariable::TEXT_MAX`). Run history cleanup deletes it with the run (`run_retention_days`, default 90, 7–730; waiting runs stay until they finish). The privacy policy text says run records may hold details a workflow step saved, such as a name.

**Why.**
- A stored template, filled in when read, would keep customer data out of runs, but it reads the data of the moment, not of the step: after a Wait it changes, and after For each `loop.item` no longer exists. A type that is a snapshot for numbers and live for text would mean two things under one name.
- Until now runs held refs and whole email addresses, which the privacy index (PI) finds and erase replaces. Text such as "Contact jane@example.com" or a name is new: the index sees only whole-string emails, and an order run isn't linked to its customer's email at all.

**Rejected.**
- Template stored, rendered on read (above).
- Indexing emails inside text values now: covers addresses, not names, and not order runs.

**Cost.** Erase blanks text values in the runs it handles (CN, P3); a failed run it changed can't run again.

## CS. Control steps

**Decision.**
- `Step::outputs()` takes the step's settings, like `handles( $config )`, on every step; no second method. Set variable's label and type come from its settings; For each and Get data need the same.
- Switch and A/B split are kind `condition`; Set variable and Stop are actions under Flow.
- A case or path id is made once by the editor and stored; `default` is fixed. Never from position or label, so reorder and rename keep edges.
- Deleting a case or path that has steps under it asks, then leaves the steps unlinked (`unlinked` blocks Activate), as deleting a step with two paths in use does.
- Stop ends the run `completed`, its reason in `runs.error`; no schema change. It ends the whole run, inside a loop too.
- A/B split picks by `md5( run id : step id : item position )`, the position being the enclosing loop frames' indexes, not the run's iteration counter.
- Set variable types are text, number and money. Number and money read one merge tag raw.

**Why.**
- `runs.error` is already the run's note in run detail and the runs list, and no reader treats it as a failure; statuses decide.
- The iteration counter grows with every pass of a run, so a replay that rebuilds the frames would count differently; the item position doesn't change.
- A money merge tag renders through `wc_price()` in the store's separators and currency; parsing that back fails on stores with `,` decimals.
- Deleting the steps under a case would lose work on a misclick; unlinked steps stay visible until the user deletes them.

**Rejected.**
- A second method `outputs_for( $config )` beside `outputs()`: two names for one thing.
- Run-wide mutable variables: one value per step and pass is enough, and later steps read `steps.<id>.value`.
- Rules on step outputs in this plan: plan for-each adds them for `loop.item` and `steps.<id>.value` together.
- Ids from position or label: a reorder or rename would move or drop edges.

**Cost.** Another plugin's template can't use Switch or A/B split yet: `TemplateBuilder` chains only Yes / No paths and refuses a step with others until template-registry.

## FE. For each

**Decision.**
- Items are grouped by a `run_steps.path` column (DB 10), the item position of the loops the row is in; 1.0 rows keep NULL. DB 10 also drops `KEY run_id`, which `KEY step` covers.
- A list source pages by size; its cursor is the last item read (position and ref key), the position only when that item is gone. A frame holds one page.
- The item limit counts every body pass of a run, nested too; default 500, 10–5,000. At the limit the loop completes with a note and the run goes on through `done`.
- After the loop a step reads `steps.<loop>.count` and the body steps' outputs of the last pass. `loop.item` is the innermost loop's only.
- Cart items are a `cart_item` entity read live from the saved cart, by WooCommerce's cart item key, in cart order; a gone line skips the step.
- Rules on `loop.item.*`, `loop.index` and `steps.<id>.<key>` go through one field source; with a fixed value they are Free.
- The body box in the editor is drawn from its steps' absolute positions; React Flow never gets `parentId`. Dragging a For each moves its body in one edit.
- A finished loop stores its one exit handle (`done`), at its last item, at the limit and on an empty list alike; a container with several exits stores none.

**Why.**
- Iteration numbers grow with every pass of the run, so they can't name an item; a column makes run detail one indexed query a page.
- A position alone skips or repeats items when a line is removed or added during a Wait; the ref key finds the last item read again.
- A per-run count bounds the whole run, nested loops included, where a per-loop limit multiplies.
- Clearing the body's outputs at each pass start keeps a step skipped in one item from showing the last item's value.

**Rejected.**
- Deriving the item from `iteration`: nested loops and Waits break the arithmetic.
- Keyset paging on position: see the cursor above.
- Failing the run at the limit: the steps after the loop still have work to do on the items read.
- Giving React Flow `parentId`: it makes positions relative and fights the tree layout's re-placement.

**Cost.** Another plugin's list field isn't a For each source: only core fields marked `for_each` are.

## QG. Get data

**Decision.**
- A Get data step stores a descriptor, not rows; For each reads it through `ListSources::from()` and the compiler re-validates it on each read. `ForEachItem` accepts `steps.<id>.<list>` only for lists in `FieldSource::lists()`; `Executor` is unchanged.
- Filters use the same rules as Condition and Switch, on fields that declare `query` (column or meta key, D10 of the extensions roadmap). Others are refused; extension fields never declare it.
- Filter values are fixed values only, so the preview equals the run.
- The cursor keysets by id. `max_id` bounds new rows; filters are re-evaluated per page.
- The preview count is capped at 1,001; the run's `count` stays exact.
- Coupon is an entity (`CouponData`), reached only through a list. Generate coupon is untouched.
- Store-currency totals use the WOOCS and YayCurrency order rates, both divided; CURCY is not read, and one SQL expression serves the filter and `total`.
- No schema change: `db_version` stays 10.

**Why.**
- A step's output is plain data and can't hold Refs; a descriptor is small and the list can be millions of rows.
- Re-validating on read means a tampered run row can't inject SQL.
- Per-page filters mean no row snapshot to store or clean up; the cost is a count that can drift.

**Rejected.**
- Storing ids: size, and a stale list after a long Wait.
- Offset paging: skips and repeats rows when the set changes.
- Reading CURCY: its order meta direction could not be confirmed from its code.

**Cost.** Order count, total spent, taxonomy and item-based fields are not filterable in 1.1. Erase blanks free-text filter values in a descriptor (CN, P3), except in a waiting run about several people, which still reads them.

## LA. Loop actions

**Decision.**
- Inside a For each body, `order` and `customer` resolve to the nearest enclosing loop item that provides them, else to the trigger; `trigger.<id>.*` stays the way to the trigger's. No per-step "Act on" setting.
- What an item provides is derived from the data items: an order gives `order` and `customer`, a customer gives `customer`; products, coupons, order items and cart lines give nothing.
- Nested loops are allowed; the nearest provider wins, so a loop over `order.items` inside a loop over orders still reads the outer order.
- Runs started by other runs no longer count toward `Dispatcher::CEILING`. In 1.0 a workflow was turned off at 1,000 runs in 60 s whoever started them; in 1.1 that limit counts runs started by events, and runs started by other runs are refused over `CHAINED_CEILING` (5,000 per workflow) or `TREE_LIMIT` (10,000 per root run), never paused.
- A refused start is counted in memory and noted once per workflow on the root run (its status stays); counts are read once per flush.
- Each body row's input holds the item's ref key; the run detail labels it when read. No column, no schema change: `db_version` stays 10.
- The extension `Step::order()`, `user()` and `customer_email()` follow the loop item; a guest order gives no `user()`, not the trigger's user.

**Why.**
- A loop over orders that notes or changes the trigger's order N times is never what the author means; the item is the order the step is for.
- A shadowing rule needs no new setting, reads the same in the editor, the Validator and an AI that reads steps declaratively, and keeps 1.0 graphs (which have no loop) and loops over items that provide nothing as they were.
- A loop that changes 1,200 orders starts 1,200 runs of the workflow that listens to status changes. That workflow is the victim, not the cause: turning it off would stop unrelated work.
- The ref in the row's input survives every status the row ends in; a column or the output would not (an interrupted row is rewritten).

**Rejected.**
- "Act on: trigger / loop item" per step: a setting to explain on every order step, and nothing the Validator can derive.
- Innermost loop only: a loop over `order.items` inside a loop over orders would silently act on the trigger's order.
- Raising `CEILING`: a runaway still has to stop, and a number big enough for a loop of 5,000 is too big for events.

**Cost.** Two loops of the largest size started in one minute make a listener miss runs past the cap (noted on the root run). Privacy export and erase find loop rows by their item's ref key (CN, P1); in a run about several people erase blanks only the person's rows (P4).

## IT. Interval trigger

**Decision.**
- One pending Action Scheduler action per active Interval workflow, rescheduled by the tick itself and repaired by `reconcile()`; no recurring action, so a change of settings moves one row.
- Minimum 15 minutes, and only the listed counts, so ticks land on the clock (:00, :15, :30, :45) and a workflow can't make hundreds of runs a day by accident.
- Minutes and hours are a grid on the local day, not an offset from the activation; the days unit anchors on the activation day only for "every N days".
- The run subject is `interval:<tick>`; idempotency is a lookup of that subject under a per-workflow `GET_LOCK`, with no `trigger_claims` row per tick.
- A tick that finds the workflow's previous run still queued, running or waiting makes no run: it counts a skip in an option.
- Missed ticks (cron off, a site that was down) are one catch-up run for the latest tick.
- Get data reads from the tick (`Trigger::as_of()`), not from the clock.
- No order or customer is provided; order actions need a trigger that gives one.
- No schema change.

**Why.**
- A single pending action is easy to count and repair, and the next tick always comes from the grid, so a late run never drifts the schedule.
- A fixed grid means "every 6 hours" is the same four times on every site and every day; an offset from the activation moves it with a restart.
- A run row per skip would put 96 rows a day into the largest table for a workflow that is simply busy; a counter says the same.
- A claims row per tick would grow a table the daily cleanup does not trim; the subject lookup uses the existing `subject` index.
- Reading from the tick makes "in the last 24 hours" at 8:00 exactly the 24 hours before 8:00, even if the run starts late or resumes after a Wait.

**Rejected.**
- Action Scheduler's recurring action: it can't change its time of day or skip a weekday, and keeps running after a settings change.
- Minutes below 15, or free counts: cron granularity and run volume.
- A `(workflow_id, status)` index for the busy check: a schema change on the largest table for one query per tick; `EXPLAIN` on 20,000 runs uses `KEY status` already.
- Replaying every missed tick: a store back from an outage would send a day of digests at once.
- Order actions on `loop.item` under For each: a core change to scope and validation, planned as its own plan (5b) before the v1.2 segments.

**Cost.**
- A server with WP-Cron off and no real cron runs ticks late; the Health check says so.
- A run longer than the interval makes the next tick skip, by design.
- Under For each over Get orders, the body can email but not change orders, until plan 5b.

**For devs.** A trigger that picks its own workflow starts it with `Dispatcher::start()`; `Trigger::as_of()` is how a trigger sets the time relative date filters count back from.

## SQ. SQL readable where it runs

**Decision.** Every query is a literal at its `$wpdb->prepare()` call; an `IN (…)` list is written inline as `implode( ',', array_fill( … ) )`. No SQL in variables, helpers or arguments, and no ignore for the prepared-SQL checks. The one exception is the query layer: `WpdbRunner` runs the SQL the compiler builds from allow-listed columns and a fixed operator map.

**Why.** WordPress.org's review flagged `Schema::in()` and `{$filter}`: its scanner can't see that they only add placeholders. Gate 8 of `check-wporg.sh` checks this on the zip.

## EX. Extension API v1

**Decision.** Other plugins add steps, data, templates and an iframe editor through `yaymatik_register` and a declarative registrar: args arrays and callables, wrapped by core in internal adapters. Contract: [extension-api.md](extension-api.md). Confirmed 2026-11-13.

**The missing-plugin rule (Q2).** A workflow that uses a step from an inactive plugin can be opened, edited and saved, but not activated or updated; if it is already active it keeps running and skips that step with a reason.

| ID | Decision | Why |
|---|---|---|
| Q1 | A step index option (`yaymatik_extension_steps`) remembers each extension step's plugin, label and outputs | When a plugin is off its code doesn't run, so core can't ask it for a name. No graph shape change |
| Q2 | Missing plugin: open / edit / save yes, Activate / Update blocked (`missing_plugin`), an active workflow keeps running and skips the step | Turning on a workflow we already know will skip its main step (often the email) misleads the store owner. Stopping it on deactivation would cancel customers' waiting runs over a plugin update that takes a minute |
| Q3 | Design edits in a plugin's iframe editor apply to live workflows at once; the panel says so | The design lives in the plugin, outside YayMatik versions. Copying it into each version would need every plugin to version its designs |
| Q4 | Emails need not be about an order; YayMail (order) and YayMagic (no order) are both golden consumers | Customer-only triggers (account created, inactive, milestones) are half the catalog |
| Q4a | Preview of a customer-only trigger uses the newest real customer account, core Send email too | Made-up data hides blocks that read a real account |
| Q4b | Core renders YayMatik merge tags in extension email subject / HTML | One variable syntax for the store owner; the plugin renders only its own blocks |
| Q5 | No core dedupe; plugins throttle in `listen`. Trigger `facts` kept, narrow | Dedupe needed a schema change (`trigger_claims` expiry). Facts carry event-time values without a plugin table, limited so erase still reaches every person |
| Q6 | The plugin places `unsubscribe_url()`; core inserts its footer before `</body>` when it's missing | A full-document design knows where its footer goes; core still guarantees the link |
| Q7 | No kses on extension email HTML; kses on values core inserts into other emails | A whole document needs `<head>` / `<style>`, and it comes from the plugin's own PHP. Values shown in someone else's email are not trusted |
| Q8 | `yaymatik_workflow_deleted` after a workflow's delete; no hook on a step's delete; `YayMatik::references()` lists values still in use | A workflow's delete takes its versions and its waiting runs can't go on, so nothing points at its designs anymore; old versions may still point at a deleted step's design. Was "no delete hook" until designs piled up in YayMail's Email Templates |
| Q9 | Every id starts with the module id + `_` | A step always names the plugin it needs, and core can never collide with it later |
| Q10 | Public facades, no `class_alias` | Internal classes can change without breaking anyone |
| Q11 | No Abilities bridge; open picker categories; Health check › Extensions | Smaller frozen surface; the site owner sees what broke |
| Q12 | No auto-disable; diagnostics only | Turning off a plugin's steps on errors would stop customers' runs silently |
| N8 | `CustomerView` / `CartView` for data-field callbacks on `customer` / `cart` | The object behind `customer` differs per trigger and `SavedCart` is internal: not safe to expose |

**Rejected.**
- Extensions subclass `Step` / `Module` / `DataItem`: every core refactor would fatal a plugin.
- Keep stopping a workflow whose plugin is gone (Failed "Unknown step type."): a plugin update would fail customers' runs.
- Cross-origin editors, JS panels, extension condition steps in v1: a bigger surface to freeze.

**Cost.**
- An adapter layer to maintain, and less freedom than subclasses.
- Error isolation at about eight call sites plus a diagnostics option.
- Snapshot tests that must be updated on purpose when the public surface or the core steps change.

**For devs.** Anything not in extension-api.md is internal. A change to a core step id, config key, output key, operator or data field key fails the core-steps snapshot: it's a MAJOR change of the API.

## RR. Retries and replay

**Decision.** Confirmed 2026-12-15. Plan: `.claude/plans/v11/retries-replay.md`.

- **Only `fail( …, true )` retries.** "Interrupted" never retries by itself: the step may have acted, or the old worker may be alive. A replay by hand can run it.
- **A retry wait is a normal wait** (run `waiting`, `wait_until`) plus a marker `position.retry = { row }`. Deactivate, Apply and a cart's order cancel it with no new code. The marker means "this step has not started its next try": it is dropped from the saved position before the step runs, so a crash in the try reads as "Interrupted".
- **Backoff 1 min, 5 min, 15 min, 1 h, 3 h; 0–5 tries.** The first wait is short enough to test by hand; the cap keeps a run from waiting a day. No jitter: the queue spreads jobs already.
- **The count is beside `config`** (`data.retries`), absent = 0, so 1.0 graphs behave the same and show no draft.
- **Second try, not first.** Keys and marks are looked up only on a reopened row, so a first try costs nothing. Mail marks go on the row, not in a ledger table: the row is what run detail and the privacy tools already read.
- **Replay reopens, never resets.** Finished rows stay; only the failed row (and its containers) reopen. One conditional UPDATE decides who wins a double click.
- **The failed trigger is chained.** The loop guards (`in_chain`, `MAX_DEPTH`) already stop an alert that fails; `context()` also stops runs of any workflow on the trigger. The `error` fact is redacted at event time because a run's scope is kept long after the failed run is erased.
- **Rejected:** retrying "Interrupted" (a second mail); a ledger table for effects (a second place to erase); one event per run id (a replay that fails again would be silent).

## RL. Run limit

**Decision.** Confirmed 2026-12-16. Plan: `.claude/plans/v11/run-limit.md`.

- **Refuse, not delay.** Over the limit a start creates no run. The workflow stays on, and the overview counts the refusals.
- **Sliding windows:** the last 60 minutes and the last 24 hours, not clock hours or store days; a burst at 09:59 and one at 10:01 are two bursts under a clock hour, one under a sliding hour.
- **Only counted when a limit is set, and only up to the limit** (`COUNT(*)` over a `LIMIT` subquery on the `workflow_id` index): a limit of 100 reads at most 100 rows, never the day's.
- **The check is last, before `create_run()`**, so a start that would not have happened is never counted as refused.
- **Fail open:** a count that fails is logged and the run starts; a limit must not stop a store because of a database error.
- **The refusal counter is one option under a named lock.** A plain `get_option` + `update_option` loses counts when requests overlap; one SQL statement is atomic only for a bare integer, and `since`, `count` and `last` would need three rows or JSON functions old MySQL lacks. Written once per workflow per flush.
- **`workflows.settings` is JSON text, merged by key** (`runLimit` today), so a later setting adds a key without a column or a migration. Saved at once like a rename: no draft, no version, no cancelled runs, Interval's pending action stays.
- **The limit is soft.** Two requests at the same moment may both read the count before either creates its run; a lock per start would cost every start.

**Why.**
- Delaying needs a queued state, a cap on the backlog, a rule for data that ages while a run waits, and a choice between counting at creation and at start: new core. Refusing needs none and matches the existing pause.
- A limit is a safety valve (a runaway trigger, a flood of orders), not a quota to the last run.

**Rejected.**
- Delaying runs; a row per refusal (a flood would write the rows the limit exists to avoid); a limit in the graph (it would make a draft and a version for a setting that applies at once); clock-hour windows.

**Cost.** A refused order or cart usually never starts that workflow again (Order paid, Order created and the cart triggers mark their subject first; a refused cart also holds that shopper's email back for the 7-day series rule). The dialog says so.

## CW. Call workflow

**Decision.** Confirmed. Plan: `.claude/plans/v11/call-workflow.md`.

- **Child subject `call:<caller step key>`**, unique per call. The step key is `<row>.<unix start>`, so a replayed or recovered Call finds its child with one lookup and never starts a second; no column, no table, no DB change.
- **The lookup runs only when the step is reopened, and before every other check.** A first run never pays for it; a replay reports the old child even if the target is off now.
- **One public `Dispatcher::call()`**, always queued. An inline child would run inside the caller's slice, spend its time budget and clear `Worker::current()`; with no queue the step is skipped with the reason. `start_run()` keeps its callers and gains a trailing by-ref `$refusal`.
- **Configured trigger, not config threaded through readers.** `Trigger::configured( $config )` returns a clone for Called by workflow; the alternative, `facts_for( $config )` passed to about ten readers, would change signatures that extensions override.
- **Scalar inputs only** (text, number, yes/no, email). Refs (order, customer) need `provides()` by config, refs in the child's scope and an erase path for a `call:` subject (`PersonSubjects` finds runs by `order:` and `user:`): a privacy change in core, larger than the feature, and additive later through `configured()`.
- **Same split as Set variable.** A sole merge tag without filters is read raw; a value of the wrong type is Failed; a required input empty at run time is Skipped; text over 1,000 characters is cut, as there, so one rule covers the same value in both steps and a long note never skips a whole call.
- **Keys are made from the label and never refused**: accents dropped, other characters `_`, a suffix when taken or reserved (`email` → `email_1`), the same function in PHP and TS over one shared list of cases. They are stored and never renamed, so a later step's `{{ trigger.<key> }}` keeps working.
- **No wait and no return value in 1.1.** Waiting for the child, a Return step and results are the "wait for event" work; a Call is not retryable, because a second try would start a second child.
- **`recent_counts()` groups every `call:` subject into one bucket in SQL**, so 5,000 calls return one row, not 5,000.

**Why.**
- The unique subject is the whole idempotency story: nothing to store, nothing to clean up, and the per-subject loop limit, which exists to stop a workflow that comes back to one order, can't mistake a For each of calls for a loop.
- The depth limit, `in_chain` and the chained and tree caps still bound a chain of calls, so a Call cannot run away.

**Rejected.**
- A `call_id` column or a lookup table (a schema change for what the step key already is); running the child inline when there is no queue; refusing text over the limit (it would skip a call over a long note); order and customer inputs in 1.1; a Call that waits.

**Cost.** Each call reads the target workflow with its graph, the live version and the chain; 150 calls cost about 0.6 s and 11 queries each on the check site. Erase finds a child by its caller's person keys, indexed on the child as it is created, and blanks its text inputs (CN, P5); a child of a run about no one (an Interval run outside a loop) is found only by the emails it holds.

## MR. Manual runs

**Decision.** Confirmed. Plan: `.claude/plans/v11/manual-runs.md`.

- **Two modes, not three.** Run now is a live run of a Manual workflow that is on; Test run runs the latest saved version once on a picked order or customer (or on nothing), reading real data and doing nothing real. A sample-entity dry run would need `Scope` rewritten; real picked data is better evidence.
- **One column, `runs.mode`** (DB 12), read by every reader of live state: stats, the run limit, the loop guard, Interval's unfinished check, the health check. Export, erase and retention read every run.
- **The gate is in the Executor**, not in each action: an `Action` with `has_effects()` true goes through `test()` in a test. A new action is safe by default; one that says `false` must really be read-only (a table test lists the flag per action). `precheck()` keeps a test from reading Completed where a live run would skip or fail.
- **The mark lives on the step row** as `test-run`. The hyphen is outside the keys an extension may declare, so no output is lost when the mark is dropped on read-back.
- **Inline, whole and capped.** A test runs in the request through `Worker::run`, never yields, and stops all loops of the run at 20 body passes in total. Run now is queued: a live run can mail many people and must not sit in an admin request.
- **No claims.** Neither start calls a claim function; an Order paid test never writes the order's claim meta.
- **A dead test ends where it is read.** A test run queued or running past 5 minutes ends Failed when its detail or the runs list reads it. A recovery job would go on in the background on a draft that may have changed; a cron sweep would add a job for something only those two screens show.
- **Call workflow in a test asks the Dispatcher's checks** (`call_check()`, no writes), so a test of a caller shows an off target or a bad input as a live call would.
- **Picker: an id field with a lookup line, pre-filled with the newest real order** (not a refund, a checkout draft or the trash), on both order stores. A "latest N" list hides the order you mean; a search picker is D11.
- **Manual subject `manual:<user id>`**, labelled "Started manually by …"; `user:` would read as a customer to privacy. `started_by` holds the staff member's display name, so an erase by email does not find it; it goes with retention.

**Why.**
- The test must prove the workflow without touching the store: every effect is held back where it would happen, and the rows say so.
- A test is often of a workflow that is off or never turned on, so it reads no on-check, limit or claim, and Replay (which reruns an edited draft on a workflow that is off) is not offered.

**Rejected.**
- A per-action `if ( is_test )` (each new action could forget it); a separate test-runs table (two places for run detail, export and erase); a queued test (the admin waits on a job they can't see); Run now for non-Manual triggers (a live run needs a real event).

**Cost.** A test of a For each over 150 orders runs 20 passes in about 0.1 s and under 200 queries on the check site.

## TG. Tags

**Decision.** Confirmed. Plan: `.claude/plans/v11/tags.md`.

- **Two tables plus `name_key`.** A tag's key is made once and never changes, so workflows keep their tag through a rename; `name_key` lets a typed name find its tag. The keys are ASCII, so no database collation decides whether two names are one tag.
- **Names fold case, spacing and accents, never symbols.** "VIP" / " vip ", "Email bounced" / "email_bounced" and "Đại lý" / "Dai ly" are one tag; "C++" / "C", "A+" / "A" / "A-" and "50%" / "50" are not, as stores use such names for different groups. A name with a symbol or a letter outside ASCII keeps a readable key plus a hash of the name with the symbols in it.
- **Plain lowercased email in guest links**, not a hash: segments (v1.2) must send to a tagged guest. Over 190 characters is refused, never cut.
- **Identity.** Write to the account, else the billing email. An account reads its own links and its account email's; a guest reads its billing email's. Never an order's billing email for an account (anyone can type a tagged guest's address at checkout), never an account's tags for a guest. Lost: a bounce on a non-account billing address doesn't show on the account; an unverified registration reads that address's guest tags.
- **Not ready is a failure, not "no tags":** "has none of" would send marketing to a tagged customer. Ready means DB ≥ 13, so a later bump keeps tags working.
- **Get data filters are `EXISTS`, whitelisted per entity**; the account side is converted to the links' collation, so their index is used.
- **Delete is one transaction**: a link left behind could attach to a new tag that reuses the id.
- **Order box and Tags page don't share routes**: shop managers tag orders with WooCommerce's order capability; the Tags page needs `manage_options`. The box saves a diff, so a tag a workflow added meanwhile stays.
- **Privacy** covers the account whose email it is and the address's links; erase keeps order tags (store labels on an order WooCommerce keeps).
- **Template 8 tags in 1.1** (API 1.1 only); the Unsubscribe step comes with consent (9b).

**Why.**
- Segments and "stop marketing" need a label on a person that workflows, filters and admins share; one table serves customers and orders.

**Rejected.**
- A tag stored by name (a rename would break workflows); symbols folded into the key ("A+" would find "A"); user meta (no guests, no order tags, no indexed filter); a hash of the email (a guest couldn't be sent to); a profile editing surface in 1.1 (its own nonce and capability path).

## CN. Consent

**Decision.** Confirmed (Dec 22). Plan: `.claude/plans/v11/consent.md`.

- **C1 One table, consent per channel (DB 14).** `unsubscribes` gains `channel`, `status`, `source` and `updated_at`, with `UNIQUE email_channel` in place of `email`. The defaults make 1.0 rows read `email` / `unsubscribed` with no UPDATE. The install checks the columns and the key swap before saving the version, since a leftover `email` key would make a second channel's insert a silent duplicate. `ConsentStore` writes upserts, and `Consent` sits on top.
- **C2 Fail closed, then retry.** A failed or not-ready read throws `ConsentUnavailable`, never "no record". A step that meets it ends `unavailable` and retries at 2, 5 and 15 minutes whatever its Retries, then is Failed and replayable. A cart claim refuses with a reason, a stop reads nothing, and the page shows an error.
- **C3 Opt-in mode.** One setting adds the checkout checkbox and enforces it. It applies to every customer-audience recipient except an address typed in `To` with no variable (a partner, a supplier); anything rendered from data, `{{ trigger.email }}` in a run with no customer included, must have opted in. A typed address equal to the customer's is still typed. Unsubscribe applies to every customer-audience recipient. A tick writes `subscribed`. An account lifts its own unsubscribe; a guest or a billing address never lifts one. Opting in later is a later order or "Subscribe again" on the signed page. The classic checkout saves the block field's meta key, and the order screen shows it read-only.
- **C4 Cart claim.** With the mode on the claim refuses a shopper who never opted in. No series, no coupon; a guest cart with no earlier order is skipped. The claim refuses before any step runs, so a cart workflow stops for that shopper whoever it emails, staff included; the opt-in dialog says so.
- **C5 Transactional-only workflows.** `settings.transactional` applies at once. The email skips the consent check, the footer and List-Unsubscribe. It is refused on cart triggers on every path that joins the two, because the claim is shared by every workflow.
- **C6 Unsubscribe action.** `unsubscribe_customer` takes no settings. There is no Subscribe action: consent must come from the person.
- **C8 Export, erase, uninstall.** Every row is exported. Erase keeps `unsubscribed` and deletes `subscribed`. The opt-in order meta stays with the order and goes on a remove-all uninstall.
- **C9 One rule (v1.1).** `Consent::accepts_marketing( $status, $opt_in )`: not unsubscribed, and opted in while opt-in mode applies. Email delivery, cart reminders and the condition field `customer.accepts_marketing` ("Customer can receive marketing emails") all decide through it, read when the field is read. It describes consent only: a customer with no billing email reads yes while the mode is off.
- **P1 Ref keys in the index.** `run_emails` also holds `order:N`, `cart:N`, `review:N` and `user:N` from a run's refs and loop items; product and coupon refs are never indexed. **P1b** Export and erase use the person's strict keys: the account whose login email it is, never one only billed to it. The wider set only cancels waiting runs that mail the address.
- **P2 Paging.** Erase deletes the index rows of the keys it used, so the next page doesn't find the run again.
- **P3 Text and rule values.** Erase blanks text Set variable values and free-text values in every `rules` list (Condition, Switch, Get data and its descriptor). Numbers, money, yes/no, dates and keys stay, and the workflow's own graph stays. A failed run it changed can't run again, as a blanked filter would match nearly every order.
- **P4 Loop rows.** A run about several people (loop rows over orders, customers, carts or reviews, and a subject not the person's) is not cancelled. Erase blanks only her rows and inner rows of her iteration, and a step's scope value only when her row is its last. A waiting one keeps its scope's rule values and its index rows, and erase reports it retained. A run whose subject is hers is blanked whole, other people's loop rows included (over-erase). A waiting run linked to her only by a ref in a step value, with no loop rows, counts as hers and is cancelled: rare, and privacy-safe.
- **P5 Call children.** The child is indexed as it is created with the caller's innermost person loop item, else its trigger refs, else (a chain) the caller's own keys. Erase blanks its text inputs; numbers, yes/no and addresses stay.
- **P6 No backfill.** 1.1 dev runs written before DB 14 lack ref rows; dev sites reset.

**Why.**
- A store that asks for consent must be able to prove that marketing reaches only those who gave it. A read that fails open would mail exactly the people who said no.
- Erase reached only whole email strings. v1.1 runs hold names in variables, filters and inputs, and link people through refs.

**Rejected.**
- A new `consents` table plus a copy: idempotent copying, two tables to read while the install runs, one more table for every lifecycle path.
- A separate "show checkbox" setting before enforcing, a My account box, a Subscribe action, and `YayMatik::may_email_marketing()` in 1.1 (no caller).
- Telling the customer by comparing the rendered address with `customer.email`: a run with no customer (Manual, Interval, Called by) would mail `{{ trigger.email }}` with no opt-in.
- Blanking only Get data values; cancelling a waiting loop about several people; narrowing the over-erase in the person's own run.

**Cost.**
- Opt-in mode quietly stops marketing to everyone who hasn't ticked yet; the dialog lists the workflows and the count. A cart workflow that only emails staff stops too for shoppers who didn't opt in.
- A waiting run linked to the person only by a ref in a step value, with no loop rows, counts as hers and is cancelled.
- Over-erase in the person's own run loses some history about others.

## DD. Due dates

**Decision.** Confirmed (Dec 22; moves Dec 24). Plans: `.claude/plans/scheduling/due-dates.md` (PR a: the API, the sweep, claims and the checks), `.claude/plans/scheduling/due-dates-moves.md` (PR b: a run follows a moved date, `yaymatik_due_changed`, `due_runs`) and `.claude/plans/scheduling/due-dates-yearly.md` (PR c: yearly dates, Dec 25).

- **D1 API shape.** A `due` key on an extension trigger (`label`, `type`, `list`, `find`, optional `when`), not a separate list plus a generic "Date reached" trigger. Picker, `provides`, facts, `matches`, templates and `feature( triggers )` work unchanged: one trigger id per date. Both callbacks are required: `find` is what makes the checks right.
- **D2 Before / on / after.** Whole days only. "If nothing happened" is the plugin's job: the list returns open items only, `find` returns null once settled. The timing is `data.due = { when, days }` beside `config`, never inside it: `config` keys belong to the plugin.
- **D3 Sweep.** Store calendar days, one pending `yaymatik_due_sweep` at the next 08:00 store time (`WallClock::at()`), always kept scheduled through `DailyJobs`. The run day is the last store day whose 08:00 has passed: a job Action Scheduler runs at 00:30 sweeps the day before. One chain per trigger, a due day at a time, pages of 200 by cursor, 2 minutes apart; a full page with no next cursor (or one on or before its own) starts its good items, then ends the chain unfinished. Yesterday's fire days are caught up when yesterday's chain didn't finish (`yaymatik_due_swept_<trigger>`, moved forward only), only for items still ahead.
- **D4 Activation never fires for the past.** A fire day counts only when its 08:00 is after `activated_at`. Update keeps `activated_at`; Deactivate → Activate sets it again.
- **D5 Claims (DB 20).** `due:` + sha256( trigger | item | due day ), per workflow; `trigger_claims.expires_on` 2 days after the later of the due day and fire day, deleted by Cleanup; every other claim keeps `NULL` and never expires. A moved date that goes on re-keys in one transaction with the scope save (`INSERT IGNORE` the new key: free, old one expired, or taken); a failed query rolls back and waits, never reads as "taken".
- **D9 Edition.** Free: engine, due triggers and checks. Customer inactive stays Pro.
- **D10 Split.** PR a ships alone: a gone or moved date never reaches an action with effects; a run that already ran steps ends, and the sweep starts the new date on its fire day.
- **D11 First users.** The example plugin's reward expiry; YayLoyalty's points expiry and YayPricing's rule end are their teams' work after PR a.
- **D12 Also.** One wait for "can't read it now": `StepResult::unavailable()` and `Executor::UNAVAILABLE_BACKOFF` (2, 5, 15 minutes) shared by consent and `find`. The start check has no row, so it saves `position.check`. A test run takes the first item due within a year and never claims. Due claims hold no personal data and aren't exported or erased. Health id `due_sweep_job`. A plugin turned off between sweep and action: its actions are Skipped.
- **Checks (review, Dec 24).** "Still ahead" limits the sweep and the start check of a run with no step rows (the same date, no longer ahead: "<label> is already past.", claim released), not a later action: an owner may put a Wait past the date, and `find` decides. A condition after a Wait reads the facts as the last action check refreshed them; refreshed facts aren't asked of `matches` again. `{{ trigger.due_date }}` prints `Y-m-d`, as every date fact; `| date` gives the store format.
- **Yearly dates (PR c; replace D6).**
  - *Y1 API.* `due.type` `yearly`: the plugin gives the month-day it stores, not a date it computed. Every core reader resolves a third item shape.
  - *Y2 Range.* `from`, `to` are `MM-DD`, inclusive, never wrapping the year; no UTC keys. One index on (month-day, id) serves every page.
  - *Y3 Leap day.* 29 February → 28 February in a common year; that day's range asks `02-28` to `02-29`.
  - *Y4 Occurrence.* Core computes it: the swept due day in the sweep, the item's month-day in the year of the run's own `due_date` for a run. An "after 300" run checked the next year still reads its own occurrence.
  - *Y5 Claim.* `due:` + sha256( trigger | item | `YYYY` ), per workflow; expires 2 January of the year + 2, capped at 9999-12-31; one helper (`DueTiming::claim()`). An edited date never starts a second run that year. Rows live one to two years.
  - *Y6 No far rule* for yearly runs: the kept claim would otherwise lose the rest of the year's steps. A moved run may wait months on its pinned version.
  - *Y7 Same year only.* The sweep matches a live run only of the same year, so a waiting run of last year neither blocks nor moves this year's. Two runs of one item can overlap.
  - *Y8 `due_years`.* Occurrence year − `year`; below 1 not due. No `year`: due every year, fact empty. Core owns the key.
  - *Y9 Privacy.* Never pass `year` for a birthday: erase keeps dates and numbers.
  - *Y10 Id is the person,* so the once-a-year rule holds across edits.
  - *Y11 Test run.* Today to `12-31`, then `01-01` to yesterday (next year's occurrence): at most two `list` calls.
  - *Y12 Editor.* ", every year" on the card, as whole sentences.
  - *Y13 Free, DB 21, no new hook.*
  - *Rejected.* Computed dates ("N months after" is a `date` the plugin lists); a core account or first-order anniversary trigger (`wp_users.user_registered` has no index: a daily full scan); a shared birthday slot across plugins (later).
  - *Type change in a plugin update.* `date` → `yearly`: a waiting run resolves in its own year and keeps its date key until it moves; one extra send is possible when a completed date run's item moves later that year. `yearly` → `date`: `resolve()` is the identity. No migration.
- **Plain-date claims, corrected.** A claim expires 2 days after the later of its old due day and fire day; a changed timing sends again only when the new fire day comes after that expiry ("1 day after" → "10 days after" does; lowering N doesn't).
- **Moves (PR b; replace D7 and D8; D5's re-key is now part of the move).**
  - *One invariant.* `due_runs.due_on` always equals the run scope's `due_date`; they change together with the claim, in one transaction. No path writes the link alone, so no "link new, scope old" state hides a move.
  - *One move.* `DueRunStore::move( run, expect, build )` locks the runs row (`FOR UPDATE`), checks its status, lets `$build` decide on the locked row (move, end, same, leave), then writes claim, link, run and row. Lock order everywhere: runs row, `trigger_claims`, `due_runs`, `run_steps`. Two moves of one run: the second waits, then reads SAME or LOST; a Worker claim waits, then reads the new `wait_until`. It replaces `TriggerClaimStore::rekey()`: a `START TRANSACTION` inside another commits the outer one in MySQL, so the move holds its claim writes itself.
  - *Hook.* `yaymatik_due_changed( trigger_id, item_id )`, no date: core reads it through `find`. Reports are collected with no query and no registry (a hook fired before `init` must not cache the registries), looked up at `shutdown` (and every 500 once `init` ran) in one query per 200, and queued as `yaymatik_due_change` jobs of ≤ 50 items only for items a live run follows.
  - *By run state.* On a Wait or a hold: moved by d store days at the same wall-clock time; earlier and no longer ahead ends *past*. Queued or running: looked at again after 1 minute, 5 times. In a retry or check backoff: left to its check. Gone: every waiting run ends at once (`Cancellation::due_gone`); the claim goes only with no step rows.
  - *Hold.* The check before an action, for a later date, holds the action row (`position.retry.hold`, the try isn't counted) until d days later, in the move's transaction, then `Queue::reschedule()`; on wake it checks again. No early send and no step twice.
  - *Far.* d ≥ 28 store days with the new fire day still to come ends the run *moved*; the sweep starts a fresh run on the new fire day (in the same pass when it is that sweep).
  - *Sweep.* One link lookup per page finds the live runs of its items: a waiting one is moved, a busy one left to its check; never a second run.
  - *Start check with step rows.* A moved date goes on unsaved, so the check before the next action decides.
  - *Waits.* `Step::moved_wait()` shifts the run's current Wait; Wait until (Pro) lands on its next allowed time. For each frames and later Waits aren't touched.

**Why.**
- Plugins know their dates; core knows time, claims and runs. A list and a find let core own "once per item and date" and "never act on a stale date" without an event from the plugin.
- Days on the store calendar match what owners mean by "3 days before", across DST.
- Hashed keys have one shape, fit the column and never hold an email; an expiry keeps the table from growing with every date.

**Rejected.**
- A generic "Date reached" trigger naming a list (a second id that `feature()` and privacy must know).
- Settings inside `config` (would collide with a released plugin's keys).
- A rolling 24 h window; a per-workflow sweep hour (later); hours or minutes before a date.
- An `UPDATE` re-key (can't tell a held key from a failed query; reads an expired key as taken).
- Searching `runs.scope` to find an item's runs (PR b adds `due_runs`).
- The link row as the lock (D7): the run row is what the Worker and Cancellation take, so locking it first gives one order for all.
- Refreshing only the link on a report (D7): a later Wait would read the new link and the old scope, and the next report would see nothing to do.
- A date in the hook: a report could carry a stale date; `find` is the one source.
- Holding by spending a retry: a held action would run out of tries.

**Cost.**
- 20,000 items due on one day take 100 pages, about 3 h 20 min: the last start near 11:20.
- An Update that raises N loses items whose new fire day is already past; items already claimed for a due date get nothing again.
- One `find` per slice of every due run that reaches an action with effects.
- A move writes three tables in one transaction and holds the run row for a few ms.
- Reports reach runs in the next Action Scheduler pass, not in the request; a report lost with its process waits for the sweep or the next check.
- A run busy longer than 5 minutes runs on its old date until its next check, which holds or ends it.
- A far move runs the earlier steps again in the fresh run.

**For devs.**
- A due trigger never fires: `yaymatik_fire` on it starts nothing. Try one with `dev/example-extension` and `./run.sh due-sweep`, `due-changes`, `wake-run`, `due-reset`; `./run.sh check-due-dates` checks it at scale, and the move's locking on two connections. `tests/Contract/DueListContract.php` is what another plugin's tests extend.

## TR. Template registry

**Decision.** Plan: `.claude/plans/v11/template-registry.md`.

- **TR1 Core templates are PHP chains.** Each core template is a class whose steps are a chain, built by the same `TemplateBuilder` as other plugins' templates, and only when the catalog is sent. The admin app reads every template from the catalog; the TS definitions are gone.
- **TR2 Golden proof.** Before the move, golden files were dumped from the TS templates of both editions; the PHP registry must reproduce them byte for byte. Texts, graphs, settings and order did not change.
- **TR3 An endpoint, not a field.** `GET /workflows/:id/similar` answers when the Activate dialog opens. A field on the workflow would be read once and go stale when another tab activates a copy.
- **TR4 A notice, not a block.** Two similar workflows can be what the owner wants (a copy with other conditions, or two offers to compare); the dialog names them and Activate stays enabled.
- **TR5 The cross-sell exception.** Cross-sell versions are for different orders and run together, so another version is not named; the same template twice still is. It is `Template::runs_with_versions()`, not a group name in core.

**Why.** One registry for core and other plugins' templates keeps one chain format and one check. A workflow keeps its template id, so later features (the warning first) can tell where it came from.

**Rejected.** Moving the TS templates as they are (two formats, two checks). A `similar` list on each workflow in the list response. Blocking Activate. Hard-coding the cross-sell group name.

**Cost.** The catalog JSON grows by about 38 KB (3.6 KB gzipped) and its build by about 0.2 ms. Workflows made before 1.1 have no template id, so they never get the warning.

## VS. v1.1 scope

**Decision.** Confirmed 2026-12-08. Plans: `.claude/plans/v11/README.md`; v1.2 is the leader's list of Dec 7 (template library + extensions, connectors, segments + broadcasts, AI).

| ID | Decision | Why |
|---|---|---|
| VS1 | Runtime Free (For each, Get data, Interval, Call workflow, retries, replay, manual runs, Switch, Set variable, Stop, tags); A/B split and combo templates Pro | The runtime is free (P1); templates that combine products are Pro (D7) |
| VS2 | A Wait inside For each is allowed | The run position saves loop frames, so a run resumes at the same item |
| VS3 | Call workflow is async in 1.1; waiting for a result and a Return step come with "wait for event" (D14) | They can be added later as new files, without changing the 1.1 runtime |
| VS4 | Consent per channel, opt-in mode and transactional-only workflows ship with tags | They share the customer store and the consent check (D16) |
| VS5 | Slack message moves to v1.2 Connectors; retries stay in 1.1 | Connectors are v1.2 (leader, Dec 7; D30). Send email and extensions use retries now |
| VS6 | Order tags stay in 1.1, on the tags table | One table for customer and order tags |
| VS7 | Waiting runs on Update are still cancelled in 1.1 (P3) | Unchanged from v1.0 |
| VS8 | Get customers returns accounts only | Guests come through tags and segments |
| VS9 | The whole v1.1 Backlog ships in 1.1, not only picks | Each item has a plan |
| VS10 | Pro templates 19–21 are planned with the extensions, in `.claude/plans/ecosystem/` | Extensions stay in their own area; the v11 README lists them so v1.1 reads in one place |

## ST. Steps and triggers

**Decision.** Plan: `.claude/plans/v11/steps-and-triggers.md`.

- **ST1 Stock crossings from the save, not WooCommerce's stock notices.** `StockChanges` records the stored status and quantity before a save and compares them when WooCommerce sets the stock. `woocommerce_low_stock` fires on every order while stock stays low and never on an edit; `woocommerce_no_stock` the same for out of stock. Recording only what a save changes, and nothing for a new product, keeps a long process (an import, an Action Scheduler batch) from comparing a later change with a stale value.
- **ST2 Refuse, don't pause, for stock.** An import or a bulk edit can move a thousand products in a minute. Pausing would turn off the workflow the store wants on; refusing the starts past the ceiling and logging them keeps it on, and those products simply start nothing. Every other trigger keeps the pause.
- **ST3 Find coupon stores the code.** A code is what the store owner types and what rule values and the search box already hold. A coupon id would break when the coupon is recreated under the same code.
- **ST4 Stop waiting runs matches by subject, bounded.** A run is about a person when its subject is one of theirs: their orders (by email and account), account, carts, reviews and guest claim key. Runs about several people (interval, manual, called, webhook) never match, so the step never ends another customer's run. The order lookup and the runs found are capped at 500, so one step can't read a store's whole history.
- **ST5 Insert re-links to the first path.** An inserted step takes the lower step's place, and the lower step hangs from its first path (a Condition's Yes, a Switch's first case, an A/B split's first variant; `done` for a For each picked later). One edit, so autosave sees one change and the graph is never left with a handle-less link on a step that has paths.
- **ST6 Delete relinks one path.** Deleting a step with one link in and one path in use (a For each's done path) links the step above, on its own path, to the step below, which takes the deleted step's place with everything under it: an insert then a delete gives back the same graph. Without it, deleting an inserted step cut the flow, and the editor has no way to link steps again. A Condition with one path in use is relinked too, so its steps then run every time; the delete dialog says so. With two paths in use, or a For each's body steps, the steps stay unlinked and the delete dialog says they must be rebuilt.

**Why.** Each step closes a gap the v1.0 templates worked around: restock and low-stock emails, a fixed coupon in an email, ending a nurture series once the customer acts, and editing the middle of a flow without rebuilding it.

**Rejected.** WooCommerce's stock notices (ST1). Pausing stock workflows at the ceiling (ST2). A coupon id (ST3). Matching runs by the email in their scope, or a "covers others" flag (ST4).

**Cost.** Stock: two orders at once on one product can start Low or Out twice, and a change that bypasses WooCommerce's product objects isn't seen. Stop waiting runs: a guest's orders under another email aren't found, and a person's orders past the newest 500 aren't read.
