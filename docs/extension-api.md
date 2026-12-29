# YayMatik Extension API v1 — contract

**Status:** **agreed by Jack, Nov 13 10:25; public surface simplified Nov 13 11:47** (arrays, `yaymatik_fire`, `Step`) (written Nov 12 from develop 6be688a). Ships in YayMatik **1.0** (leader's decision, Nov 16). Decisions Q1–Q12 in §15, their reasons in [workflow-core-decisions.md § EX](workflow-core-decisions.md); checkpoints and the two PRs in §17 and `.claude/plans/dev/034-extension-api.md`.

Labels: **[Certain]** = read in code / official docs; **[Likely]** = standard practice or strong inference; **[Guess]** = depends on a plugin's code we have not seen.

---

## 1. Goals and rules

- A Yay plugin (YayMail, YayMagic, YayCurrency, YayPricing, YayWholesale) or a third-party plugin adds **triggers, actions, data items, data fields (conditions + merge tags), templates and an iframe editor** to YayMatik from its own code (J6), in free and Pro alike (J10).
- **Declarative** (J3): an extension passes args arrays and callables to a registrar. It never extends a YayMatik class. Core wraps the callables in internal adapters, so internal classes can change without breaking anyone.
- **Stable and narrow** (J2, G6): everything in this file is semver'd. Anything not in this file is internal, even when it is technically reachable (`YayMatik\Workflow\*`, every `yaymatik_*` hook not listed in §11).
- **A broken extension never breaks core** (§9); **a deactivated extension never breaks a workflow** (§10, J9).
- **Runs look the same** for core and extension steps: canvas summary, run detail, Skipped / Failed reasons, unsubscribe, mail log, privacy export / erase (G2, G5).
- **One API in Free and Pro.** An extension's own license is its own business: it registers what its license covers. Core gates its own Pro steps (`tier`); a template that uses one shows only with Pro.

**Example:** [`dev/example-extension/`](../dev/example-extension/acme-rewards.php) uses every piece of this contract (an imaginary loyalty plugin, "Acme Rewards"); `./run.sh check-extension` runs it end to end.

## 2. Entry point

```php
add_action( 'yaymatik_register', function ( \YayMatik\Extension\Registrar $r ) {
    $m = $r->module( [
        'id'           => 'yaymail',
        'label'        => 'YayMail',
        'description'  => __( 'Emails designed in YayMail.', 'yaymail' ),
        'logo'         => plugins_url( 'assets/yaymatik-logo.svg', __FILE__ ),
        'requires_api' => '1.0',
    ] );
    $m->action( 'yaymail_send_email', [ /* §5 */ ] );
    $m->template( 'yaymail_order_paid', [ /* §7 */ ] );
} );
```

A trigger is started from the plugin's own code, where the event happens (§5.3):

```php
do_action( 'yaymatik_fire', 'yaywholesale_approved', [ 'user_id' => $user_id, 'role' => $role ] );
```

- `yaymatik_register` fires **once**, the first time the registry is read (at the latest `init` priority 0; Runtime.php:38–39). Hook it on `plugins_loaded` or at file load. A plugin loaded after YayMatik still works. **[Certain]**
- If YayMatik is not active neither hook does anything: the integration needs no `class_exists` check. **[Certain]**
- Registering after the action has fired → ignored + `_doing_it_wrong()` + a diagnostic (§9).
- `$r->module()` always returns a `Module` handle. When the module is rejected (bad id, `requires_api` not met, …) the handle is inert: its methods accept calls and do nothing, so the plugin never fatals on a `WP_Error`. `$m->ok(): bool` tells which.
- Declarations are **arrays**; every callback is any PHP callable: a closure, `[ $this, 'method' ]` or a function name. A plugin can keep its integration in one class with named methods.

## 3. Versioning, deprecation, compatibility

| Item | Rule |
|---|---|
| API version | `\YayMatik\Extension\YayMatik::API_VERSION` (e.g. `'1.1.0'`), independent of `YAYMATIK_VERSION` |
| `requires_api` | Module refused (diagnostic "needs YayMatik with Extension API x.y") when MAJOR differs or the required MINOR is newer |
| Optional parts | Additions come in MINOR versions: `requires_api` covers the whole module; for an optional part, compare `$r->api_version()` |
| MINOR may | add optional declaration keys, field types and data type names, `Step` methods, postMessage types core ignores if unknown, core steps |
| MAJOR only | remove or rename a key, a class, a method, a hook; make an optional key required; change a callback's parameters or return meaning; change a stored id or config key (core or extension) |
| Callback args | Core only **appends** parameters, never reorders. Parameters are arrays, scalars, the interfaces in §4 or WordPress / WooCommerce objects — never internal classes |
| Unknown declaration key | Ignored; `_doing_it_wrong()` under `WP_DEBUG` (an extension written for 1.2 still loads on 1.1; it checks `api_version()` for the part) |
| Deprecation | `_deprecated_argument()` / `_deprecated_hook()` / `_deprecated_function()`; kept at least **2 MINOR releases and 6 months**; removed only in the next MAJOR; listed in §16 Changelog |
| Next MAJOR | New entry hook `yaymatik_register_v2`; `yaymatik_register` keeps firing for one more MAJOR |
| Stored ids | Step ids, config keys, data item ids, field keys, output keys and template ids are **never renamed** once released — by core (§12) or by the extension. Renaming a config key makes the next save drop the stored value (core keeps declared keys only). Add a new key and read the old one instead |

## 4. Public surface (namespace `YayMatik\Extension`)

A plugin touches **arrays, one `do_action` and one `Step` object**. Everything else (`YayMatik\Workflow\*`) is internal: core converts the arrays into its own field, type and ref classes, so those can change.

| Piece | Surface |
|---|---|
| hook `yaymatik_register` → `Registrar` | `module( array ): Module`, `api_version(): string` |
| `Module` | `ok()`, `trigger( id, array )`, `action( id, array )`, `data_item( id, array )`, `data_fields( item_id, array )`, `template( id, array )`, `feature( id, array )` (§7.1, API 1.1), `category( id, label )`. Each returns `bool` |
| hook **`yaymatik_fire`** | `do_action( 'yaymatik_fire', string $trigger_id, array $payload )` — starts a trigger; the optional payload key `event_id` tells apart two events with the same data, and `email` gives a guest known only by email (§5.3) |
| header **`X-YayMatik-Mark`** | On every email YayMatik sends: the step's key (`key()`, e.g. `1234.1795775379`), or `test` for Send test. A design plugin leaves a marked email unwrapped; a mail plugin keys its log by it |
| hook **`yaymatik_email_status`** | `do_action( 'yaymatik_email_status', string $mark, string $status, string $reason = '' )` — `delivered`, `opened`, `clicked`, `bounced`, `sent` or `failed`; run detail shows the furthest stage (sent < delivered < opened < clicked; `failed` and `bounced` are final), so a late report never undoes a later one. Core records `sent` / `failed` itself from `wp_mail` |
| hook **`yaymatik_email_hold`** | `apply_filters( 'yaymatik_email_hold', string $reason, array $send )` — asked right before an email step sends (not on a test run); a non-empty reason skips the step and shows in run detail. `$send`: `to`, `audience`, `workflow_id`, `features` (the §7.1 features the workflow holds now), `mark` |
| hook **`yaymatik_email_sent`** | `do_action( 'yaymatik_email_sent', array $send )` — the email step's mail was accepted, once per step (a retry of a sent step fires nothing); `$send` as `yaymatik_email_hold` |
| `Step` (interface) | The one object `handle` and `build` get (§4.3) |
| `CustomerView`, `CartView` (interfaces) | What data-field callbacks on `customer` / `cart` receive (§6) |
| `YayMatik` | `YayMatik::API_VERSION`, `YayMatik::references( step_id, field )` (§5.6), `YayMatik::is_trigger_active( trigger_id ): bool` (§5.3), `YayMatik::is_replaced( feature_id ): bool`, `YayMatik::handover( feature_id ): array` and `YayMatik::upgrade_url( feature_id ): string` (§7.1, API 1.1) |

### 4.1 Settings

A step's form, keyed by config key:

```php
'settings' => [
    'role' => [
        'type'     => 'select',
        'label'    => __( 'Role', 'my-plugin' ),
        'options'  => [ $this, 'role_options' ], // an array, or a callable returning one
        'required' => true,                      // or a message string
        'default'  => 'silver',
    ],
],
```

| Key | Meaning |
|---|---|
| `type` | `text`, `textarea`, `html`, `number`, `select`, `multiselect`, `toggle`, `emails`, `notice`, `number_unit` |
| `label` | Required |
| `options` | `select` / `multiselect`: value ⇒ label, or a callable returning that |
| `units` | `number_unit`: unit ⇒ label; the first is the default |
| `text` | `notice`: the text shown |
| `required` | `true`, or the message to show when blank; its only placeholder is `{{ step }}` (the step's label) |
| `default`, `help`, `placeholder`, `min`, `max` | As named |
| `variables` | `true`: accepts `{{ … }}` merge tags (Insert variable) |
| `show_if` | `[ setting => value ]` (value or list of values): shown only then; a hidden setting is never checked |

### 4.2 Data types

Facts, outputs and data fields name their type as a string: `string`, `number`, `money`, `boolean`, `date`, `enum`, `list` (with `'of' => 'string'`, any type name) and `entity` (with `'item' => 'order'`). Condition operators come from the type. An unknown name refuses the declaration (§9). A `money` value with no `display` prints as `wc_price()` does in merge tags and run detail: a data field on `order`, `refund` or `cart` in that one's currency, on `order_item` in its order's, anywhere else (a customer included) in the shop's; a fact or an output in the shop's. Conditions compare the number.

### 4.3 `Step`

| Method | Returns |
|---|---|
| `order()` | `WC_Order`, or null (no order in this run, or made-up preview data); in a For each over orders, the item's order |
| `user()` | the customer's `WP_User`: the order's account when the run has an order with one, else the payload `user_id`'s user; null for a guest; in a For each over orders or customers, the item's customer, never the payload's |
| `customer_email()` | string, `''` when none; in a For each over orders or customers, the item's |
| `cart()` | `CartView`, or null |
| `item( string $id )` | the loaded object of the module's own data item (e.g. `yaywholesale_request`), or null; core items have the getters above |
| `get( string $path )` | any value by merge-tag path: `trigger.role`, `customer.first_name`, `steps.coupon.code`; a path to an entity (`order`) is null |
| `render( string $text, bool $html = false )` | `$text` with its `{{ … }}` merge tags filled (escaped for HTML when `$html`) |
| `is_preview()` | sample or made-up data: true in Preview / Send test |
| `done( array $outputs = [] )` | finish the step; outputs must be declared |
| `skip( string $reason )` | nothing to do; the run goes on (G5) |
| `fail( string $reason, bool $retry = false )` | an error; `on_error` decides. `$retry` true marks a passing one (a timeout, a remote 503): the step is tried again after a wait when its workflow gives it Retries (§5.4) |
| `is_test()` | the step must do nothing real: true in `handle` during a test run, and in an email's `build` during Send test and a test run. An action with a side effect (award, role, any write) skips when it is true; reading is fine |
| `unsubscribe_url()` | email actions only (§5.5) |
| `key()` | the run step's key (API 1.1): an opaque string (the run-step row and its run's start), the same when the run is replayed and never reused, even after YayMatik's tables are recreated or a backup is restored; `''` outside a run. An action that grants something (role, points, coupon) stores it with the grant and, when it already has the key, returns the same `done()` without granting again. Store the key with the grant in one atomic write (a ledger row with a unique key, written with the effect), so a crash between them or two requests at once can't grant twice |

`handle` returns what `done()` / `skip()` / `fail()` return. Anything else → Failed "The step returned no result." + diagnostic.

## 5. Steps

### 5.1 Ids and ownership
- Every id an extension declares starts with **its module id + `_`**: `yaymail_send_email`, `yaycurrency_switched`, data item `yaywholesale_request`, field `yaycurrency_rate` on `order`. Core enforces it, so a step always belongs to the plugin it needs (proposal finding 6) and core can never collide with it later. Ids: `^[a-z][a-z0-9_]{2,63}$` (merge-tag paths allow `[a-z_][a-z0-9_]*`, Template.php:17). **[Certain]**
- Reserved module ids: `yaymatik`, `woocommerce`, `wordpress`, `core`, `steps`, `trigger`, `run`, `site`.
- First owner wins (as today, ModuleRegistry.php:56,91,147), but a second claim now records a diagnostic instead of disappearing silently.

### 5.2 Keys shared by triggers and actions

| Key | Required | Meaning |
|---|---|---|
| `label`, `description` | yes | Translated strings |
| `icon` | no | A name from core's icon list (`StepIcons::NAMES`, published in the docs); default the module logo |
| `category` | no | A core category or one the module declared with `$m->category()` (open list, labels from the server; StepPicker.tsx:25–33 and localize.d.ts:78 become open) |
| `settings` | no | The settings form, §4.1 (server-driven, no JS) |
| `summary` | no | Canvas line; its only placeholders are `{{ config.<field> }}` (Step.php:42) |
| `validate` | no | `fn( array $config, array $available, array $variables ): array` — checks settings can't express. Return `[]` when fine, or `[ setting_key => message ]` (`''` as key for a step-level message). `$available` = data item ids the step can read there (from the trigger and steps above), e.g. to say "this design uses order blocks, but this workflow's trigger has no order". `$variables` = the merge-tag paths usable at the step (`init.variables`' paths), e.g. to refuse a tag in a design that isn't one. Runs on save, on Activate and before each run of the step: a design edited after Activate with an unknown tag fails the step |
| `setup_issue` | no | `fn(): string` — `''` when fine, else why it can't run on this site (shown on Activate) |

**Placeholders.** Every value YayMatik fills in a `summary`, `result` or `required` message is `{{ root.key }}` (`{{ step }}` alone in `required`); `%s` is only for a plugin's own `sprintf()`. No filters, and an inserted value is never read for placeholders again. A placeholder with another root, or with a filter, writes a diagnostic (and `_doing_it_wrong()` under `WP_DEBUG`) and stays as written; the step is kept, since the check reads translated text and a translation must not drop a step. In a translated string, the translators comment says to keep `{{ … }}` as it is, e.g. `/* translators: {{ config.points }}: a number; keep {{ … }} as it is. */`.

### 5.3 Trigger

A trigger is a description; the plugin starts it with `yaymatik_fire`.

```php
$m->trigger( 'yaywholesale_approved', [
    'label'       => __( 'Wholesale request approved', 'yaywholesale' ),
    'description' => __( 'Starts when you approve a customer as a wholesaler.', 'yaywholesale' ),
    'category'    => 'customer',
    'provides'    => [ 'customer' ],
    'facts'       => [ 'role' => [ 'label' => __( 'Approved role', 'yaywholesale' ), 'type' => 'enum', 'options' => [ $this, 'role_options' ] ] ],
] );
```

| Key | Required | Meaning |
|---|---|---|
| `provides` | yes | Data item ids every run has, from `customer`, `order`, `cart`, `review` and the module's own data items, e.g. `[ 'customer' ]` |
| `facts` | no | `[ key => [ 'label', 'type', 'options'? ] ]` — values true only at event time (currency from / to, a form's answers), passed in the payload under the same keys; they read as `trigger.<key>` in conditions, Insert variable and run detail; an enum fact prints its option's label in run detail and merge tags without a filter, conditions compare the key. Limits: scalar types only (string, number, money, boolean, date, enum; for an entity use a payload id); at most 10 keys, each value ≤ 1 KB, JSON-safe (over → cut + diagnostic); **no personal data except emails** (emails are indexed by `run_emails`; names / phones would escape erase — reach a person through `user_id` / `order_id`); keys are stored ids, never renamed; not ending in `_id`, not `email`, not a data item id; fact keys are per trigger: another trigger may use the same key with another type |
| `matches` | no | `fn( array $payload, array $config ): bool` — this workflow's settings accept the event |
| `once_per` | no | `'subject'` = once per workflow per subject (core `trigger_claims`), default none |
| `sample_facts` | no | Preview values for `facts`; an enum value that isn't an option becomes the first option |
| `due` | no | Makes it a due-date trigger, started by YayMatik from a list of dates, not by `yaymatik_fire` (below, API 1.1) |

**Firing:** `do_action( 'yaymatik_fire', $trigger_id, array $payload )`, whenever the event happens.

- YayMatik inactive → nothing happens (a plain `do_action`). No active workflow uses the trigger → returns at once (active-trigger cache): cheap anywhere, checkout included. Firing before `init` is allowed: the event waits for `init`, so plugins that register later in the request are in.
- **Payload keys:** `order_id`, `user_id`, `cart_id`, `review_id`, and `<data_item>_id` for the module's own data items, become the run's data. `customer` comes from the first of order → cart → review → user → email, as core order triggers do: a `user_id` beside an `order_id` doesn't change `customer` (`Step::user()` still falls back to it for a guest order). Every other key but `event_id` and `email` must be a declared fact. Unknown keys are dropped + diagnostic; a payload missing what `provides` needs → no run + diagnostic.
- **`event_id`** (optional payload key, text or a whole number, at most 64 characters): events with the same trigger and payload in one request count once, so two real ones (two 20-point awards to one customer in a bulk action) need different ids, e.g. the plugin's log row id. It isn't a fact: `matches`, conditions, merge tags and the run never see it. It doesn't change the subject or `once_per`, and it doesn't stop a repeat in a later request. Each id is its own run, so the run limits count it: 1000 runs of a workflow in 60 seconds, or 100 started by other runs on one subject, turn the workflow off. An unusable one is ignored + diagnostic.
- **`email`** (optional payload key, API 1.1): a guest known only by an email address, such as a request sent without an account. It is the customer only when no `order_id`, `cart_id`, `review_id` or `user_id` is in the payload; beside one it is dropped without a diagnostic. Lowercased and trimmed, it must pass `is_email()`, else it is ignored + diagnostic (and a trigger that `provides` `customer` starts no run). The customer has the email and nothing else (§6.1); YayMatik never looks up an account by it, so `Step::user()` is null. The subject is `email:<sha256 of the email>`, so `once_per: subject` counts once per email and no plain email is in the subject; Workflow runs shows the email. Not a fact: nothing else in the run holds it, and privacy export / erase by that email find the run (§8). `event_id` works beside it: `[ 'email' => $email, 'event_id' => "ywhs_req_{$id}_submitted" ]`. Beside the module's own `<item>_id`, the email is still the subject: `once_per: subject` then counts once per email, not per item, and the run is found by the email, not by `privacy_subjects`.
- **Before work that can't be undone** (claiming a reminder that is sent once), ask `\YayMatik\Extension\YayMatik::is_trigger_active( $trigger_id )`: false = no active workflow uses the trigger, so the event would reach nobody. It reads the same cached list as `yaymatik_fire`. True doesn't promise a run: `matches`, `once_per` or the run limits can still refuse the event, and a workflow that needs YayMatik Pro counts while Pro is off, though it doesn't start. When the list can't be read it returns true. Outside `yaymatik_register`, guard the call with `is_callable( [ '\YayMatik\Extension\YayMatik', 'is_trigger_active' ] )`: unlike a `do_action`, it is a fatal error while YayMatik is off or older than API 1.1.
- **Subject** is derived, first found: order → cart → review → user → email → the module's data item. Core shapes (`order:12`, `cart:9`, `review:3`, `user:5`, `email:<sha256>`), so privacy export / erase cover the run with no extra code; a module data item subject needs `privacy_subjects` (§8).
- Payload values are JSON-safe scalars (they go through Action Scheduler). The event goes through the same path as core triggers: collected during the request, runs started at shutdown (Dispatcher.php:77–90), `once_per`, run ceiling.
- Fired from inside a run (an action that causes the event): the loop guard applies; a workflow never restarts itself through its own runs.

**Repeats and throttling are the plugin's job**, before it fires (no core `dedupe` in v1, Q5):
```php
add_action( 'acme_points_earned', function ( $user_id, $points ) {
    $key = 'acme_ym_' . $user_id;
    if ( get_transient( $key ) ) {
        return;                                   // once per customer per hour
    }
    set_transient( $key, 1, HOUR_IN_SECONDS );
    do_action( 'yaymatik_fire', 'acme_rewards_points_earned', [ 'user_id' => (int) $user_id, 'points' => (int) $points ] );
}, 10, 2 );
```
Don't use Skipped runs for this: a Skipped run (Dispatcher.php:205–208) is a refusal a person should see in Workflow runs.

Prefer **a core trigger + a condition** over a new trigger: "Order paid in EUR" is Order paid + `order.currency is EUR`; a new trigger that hooks WooCommerce directly repeats bugs core already fixed (proposal finding 4: `woocommerce_payment_complete` misses COD / BACS). There are no "derived" triggers in v1.


#### Due-date triggers (API 1.1)

YayMatik owns time, the plugin owns its facts: the plugin lists what is due and finds one item now; YayMatik starts a workflow a set number of days before, on or after each date, once, and checks the date again before it acts.

```php
$m->trigger( 'acme_rewards_reward_expires', [
    'label'       => __( 'Reward expires', 'acme-rewards' ),
    'description' => __( 'Starts a set number of days before a reward expires, or on the day.', 'acme-rewards' ),
    'category'    => 'customer',
    'provides'    => [ 'customer', 'acme_rewards_reward' ],
    'facts'       => [ 'points' => [ 'label' => __( 'Points', 'acme-rewards' ), 'type' => 'number' ] ],
    'due'         => [
        'label' => __( 'Reward expiry', 'acme-rewards' ),   // "3 days before Reward expiry"; also the label of {{ trigger.due_date }}
        'type'  => 'date',                                   // 'date' (a store calendar day), 'datetime' (a UTC time) or 'yearly' (below)
        'list'  => [ $this, 'due_rewards' ],
        'find'  => [ $this, 'find_reward' ],
        'when'  => [ 'before', 'on' ],                       // optional: the choices offered; default all three
    ],
] );
```

- `label`, `type`, `list` and `find` are required; a missing or wrong one refuses the trigger (§9). `once_per` is ignored: YayMatik claims each item and date per workflow itself. `provides` follows the usual rule.
- **`list( array $range ): array`**: the open items due in the range, in the plugin's own order by `due`, then `id` (a numeric id sorts as a number). `$range` keys: `from`, `to` (store dates `Y-m-d`, both inclusive); `from_utc`, `to_utc` (the same range in UTC `Y-m-d H:i:s`, half-open, for a `datetime` list stored in UTC); `after` (null for the first page, else `[ 'due', 'id' ]` of the previous page's last item exactly as you returned them: return only items after it); `limit` (200: more are dropped with a diagnostic). YayMatik asks one store day at a time, so one indexed range query serves it. Keys may be added to `$range` later, never removed.
- **Item** = `[ 'id' => string, 'due' => string, 'payload' => array ]`. `id`: your key for the item, 1–64 characters of `A-Z a-z 0-9 _ . : -` (never an email), stable while the item lives. `due`: `Y-m-d` for `date`, UTC `Y-m-d H:i:s` for `datetime`; days are counted on its store date. `payload`: what `yaymatik_fire` takes (ids, `email`, declared facts), without `event_id`.
- A bad item is skipped with a diagnostic; the rest of the page goes on. The last item of a full page is the cursor even when skipped, as long as its `due` and `id` are text. A page whose last item has no text `due` or `id`, or that ends on or before the cursor it was given, still starts its good items, then stops that list for the day.
- **`find( string $id ): ?array`**: the item now, `[ 'due', 'payload' ]`, or `null` when it is gone or settled (coupon used, quote accepted, points spent). YayMatik calls it when a run starts and before every action with effects, so a moved or settled item never gets a stale message.
- **Errors and time.** A throw in `list` stops that trigger's list for the day; the next day's run catches up on the missed day. A throw in `find` never loses the run: it waits 2, 5 and 15 minutes, then ends Failed with "Couldn't check <label>: <message>", and can be replayed. A page of `list` over 10 s or a `find` over 2 s writes a "slow" diagnostic.
- **Claims and a changed timing.** A run claims its workflow, item and due date until 2 days after the later of the due day and the fire day. An Update that changes the timing sends an item again only when its new fire day comes after that claim expired: "1 day after" → "10 days after", changed on the same day, sends again on the new fire day, and so does "3 days before" → "10 days after"; lowering N doesn't, as the new fire day comes while the claim lives.
- **What YayMatik does.** The owner picks *N days before*, *on the day* or *N days after* (N 1–365), stored beside the config as `data.due = { when, days }` (a template step takes `'due' => [ 'when' => 'before', 'days' => 3 ]`). Every day at 08:00 store time YayMatik lists the items whose fire day is today (and yesterday's when that list didn't finish), skips items no longer ahead (a date already past for *before* and *on*), and starts one run per workflow, item and due date. A workflow activated after 08:00 starts from the next day: activating never fires for the past. Every run holds the core fact `trigger.due_date` (a date, labelled with `due.label`); a due-date trigger can't declare a fact `due_date`. The run's subject is the payload's, as for `yaymatik_fire`.
- **Date moved or gone.** A run follows its item's date. Gone (`find` gives `null`): the run ends, "<label> is no longer due.". Moved to a day no longer ahead: it ends, "<label> moved to a day already past.". Moved later by 28 days or more (and the new fire day still to come): it ends, "<label> moved to <Y-m-d>.", and the new date starts a fresh run on its fire day. Otherwise it moves: a run waiting on a Wait waits the same number of days more or less, at the same time of day; before an action with effects, an earlier date runs the action, and a later one holds the step until the same number of days later, then checks the date again, so nothing goes out early and no step runs twice. A run that hasn't run a step yet keeps the rules it starts with (an earlier or later date whose fire day isn't to come goes on with the new date; a later one still to come ends it for its own run).
- **Report a change: `do_action( 'yaymatik_due_changed', $trigger_id, $item_id )`.** Fire it when you move, settle or delete an item, with your trigger id and the item's id only: YayMatik reads the date through `find`, so pass no date. The call is cheap and safe to fire for every item of an import: before `shutdown` it only collects (no query), then YayMatik looks the items up in one query per 200, drops those no run follows, and queues a background job for the rest (usually run within a minute). The job moves or ends their waiting runs as above; for a moved date, a run busy at that moment is looked at again a minute later (up to 5 times); for a gone item, a busy run ends at its next check. Without the report, nothing is lost but time: the daily list moves a waiting run once its new fire day comes, and the check before the next action holds or ends it; a run on a long Wait may then wake at its old time first. A report fired before `init` is kept, and so is one fired during `shutdown` (from your own shutdown handler, at any priority): YayMatik looks its reports up last. One for an inactive trigger or a bad id is dropped.
- `yaymatik_fire` on a due-date trigger starts nothing and writes a diagnostic. `is_trigger_active()` works as for any trigger. A test run asks `list` for a short page (`limit` 20) from today to a year ahead, takes its first good item and claims nothing; with none it is refused, "Nothing is due in the next year.", and a `list` that throws or returns what can't be read refuses it with "Couldn't read <label>: …".
- `{{ trigger.due_date }}` prints `Y-m-d`, as every date fact; `{{ trigger.due_date | date }}` prints it in the store's date format.
- **Example and tests.** `dev/example-extension/acme-rewards.php` declares this trigger over its own table `acme_reward_expiry` (`KEY expires_on (expires_on, reward_id)`: one indexed range query per page), with the template "Reward expires in 3 days" and `wp acme-rewards expire <login> <Y-m-d>`, `use <id>`, `extend <id> <Y-m-d> [--no-report]` (`use` and `extend` fire `yaymatik_due_changed`; `--no-report` stands for a plugin that can't). `tests/Contract/DueListContract.php` checks a `list` and `find` against these rules with no YayMatik class: copy it into your plugin's PHPUnit, extend it, and fill in `due()`, `make_items()`, `settle()` and `move()` over your real storage; when `settle()` and `move()` go through your own code that reports, it also checks each fires `yaymatik_due_changed` with your trigger id and the item's id.

##### Yearly dates (`type` `yearly`)

A date that comes back every year (a birthday, a membership anniversary): the plugin gives the month and day it stores; YayMatik works out each year's occurrence and starts a workflow once a year per item.

```php
'due' => [
    'label' => __( 'Membership anniversary', 'acme-rewards' ),
    'type'  => 'yearly',
    'list'  => fn( array $range ) => $this->due_dates( 'member', $range ),
    'find'  => fn( string $id ) => $this->find_date( 'member', $id ),
],
// list() item: [ 'id' => '5', 'due' => '05-20', 'year' => 2020, 'payload' => [ 'user_id' => 5 ] ]; find() gives the same without 'id'
```

- **Range.** `from`, `to` are month-days `MM-DD`, both inclusive, never across New Year; `after` and `limit` as above; no `from_utc` / `to_utc`. One index on (month-day, id) serves every page. A plugin that stores full dates needs a month-day column (or a generated one) to stay indexed; a birthday kept in user meta has no index, so every morning's list would read every user. On 28 February of a common year YayMatik asks `'02-28'` to `'02-29'`: a 29 February date falls on the 28th that year.
- **Item.** `due` is `MM-DD` of a real day (29 February counts). `year`, optional, is the base date's year, an int from 1 to 9999; absent or null means none (pass a nullable column's null as it is). A numeric string is refused, as for `id`: cast what `$wpdb` gives (`(int) $row['since_year']`). A bad `due` or `year` skips the item with a diagnostic.
- **`trigger.due_years`.** With a `year`, a run holds the core fact `trigger.due_years` (a number, "Years"): the occurrence's year minus `year` ("7 years with us"). An occurrence before the first anniversary (`due_years` below 1) is not due: the list skips it with no diagnostic, and `find` reads as gone. With no `year` the item is due every year and the fact is empty. A yearly trigger can't declare a fact `due_years`.
- **Privacy.** Never pass `year` for a birthday: erasing a person keeps a run's dates and numbers, so a birth year would outlive them. A birthday email then can't say the age.
- **The id is the person.** One run per workflow, item and year: an edited date never starts a second run that year, so the item id must stay the same across edits. A plugin keyed by row maps it to the user id.
- **Each run reads its own year.** A run checks `find`'s month-day in the year of its own `trigger.due_date`, so an "after 300 days" run checked the next year still reads its own occurrence. A moved date never ends a waiting run as *moved*: the run waits for the new day (or holds before its next action), however far, so the rest of that year's steps still run. A run of last year still waiting neither blocks nor follows this year's run.
- **Limits.** A date edited from 30 December to 2 January is sent for both years, days apart. A date edited to a day whose fire day has passed, with no run, isn't sent that year (the list looks back one day only). A yearly claim lives one to two years (to 2 January two years on): for 50,000 customers on one workflow, up to about 100,000 rows, about 20 MB.
- **The trap of `date`.** A plugin that computes the next occurrence itself and declares `date` must keep `find` answering the occurrence its id stands for, not the next one from today: once the day has passed, its `find` would give next year's date, and a run still waiting would move by a year. Declare `yearly` instead.
- **Test run.** It asks today to `'12-31'`, then, when that has no good item, `'01-01'` to yesterday (at most two calls), and shows the next occurrence on or after today. An item whose base year is this year and whose day is today or still ahead isn't due yet, so it is skipped.
- **Example and tests.** The example declares `acme_rewards_birthday` (no `year`) and `acme_rewards_member_anniversary` (`year` = the year they joined) over its table `acme_customer_dates` (`KEY md (kind, md, user_id)`), the template "Birthday coupon", and `wp acme-rewards birthday <login> <MM-DD> [--no-report]`, `member <login> <Y-m-d>`. `tests/Contract/YearlyDueListContract.php` is the yearly contract: `make_items()` takes `[ 'MM-DD', ?year ]` pairs.

### 5.4 Action

```php
$m->action( 'yaywholesale_set_role', [
    'label'       => __( 'Set wholesale role', 'yaywholesale' ),
    'description' => __( 'Moves the customer to another wholesale role.', 'yaywholesale' ),
    'category'    => 'customer',
    'needs'       => [ 'customer' ],
    'settings'    => [ 'role' => [ 'type' => 'select', 'label' => __( 'Role', 'yaywholesale' ), 'options' => [ $this, 'role_options' ], 'required' => true ] ],
    'summary'     => __( 'Set role to {{ config.role }}', 'yaywholesale' ),
    'result'      => __( 'Role is now {{ output.role }}', 'yaywholesale' ),
    'outputs'     => [ 'role' => [ 'label' => __( 'New role', 'yaywholesale' ), 'type' => 'enum', 'options' => [ $this, 'role_options' ] ] ],
    'handle'      => [ $this, 'handle_set_role' ],
] );

public function handle_set_role( array $config, $step ) {
    $user = $step->user();
    if ( ! $user ) {
        return $step->skip( __( 'Guests can’t have a wholesale role.', 'yaywholesale' ) );
    }
    if ( $step->is_test() ) {
        return $step->skip( __( 'A test changes no role.', 'yaywholesale' ) );
    }
    update_user_meta( $user->ID, '_yaywholesale_role', $config['role'] );
    return $step->done( [ 'role' => $config['role'] ] );
}
```

| Key | Required | Meaning |
|---|---|---|
| `needs` | no | Data item ids the action needs whatever its config (e.g. `[ 'order' ]`); an unknown id refuses the declaration |
| `handle` | yes unless `email` | `fn( array $config, Step $step )` → `$step->done( outputs )`, `$step->skip( reason )` or `$step->fail( reason )` |
| `outputs` | no | `[ key => [ 'label', 'type', 'options'?, 'display'?, 'block'? ] ]` — readable by later steps at `steps.<node>.<key>`; an enum output with `options` prints its option's label in `result` and in merge tags without a filter, the stored value stays the key (a value that isn't an option prints as it is); `display` `fn( array $outputs, bool $html ): string` gives the text of the output's merge tag from the step's stored outputs (HTML is kses'd), `block` marks it as an email block; only declared keys are stored; `delivery` is reserved (an email's delivery status) |
| `sample_outputs` | no | `fn( array $config ): array` for previews of later steps; in a test run, the steps after an action that skipped read these |
| `on_error` | no | `'stop'` (default) or `'continue'` |
| `retry` | no | `true` shows the step's Retries setting (0–5 tries after the first, waits of 1, 5, 15 minutes, 1 and 3 hours) in the editor; the step asks for a try with `$step->fail( reason, true )`. Not with `email`: an email action's send is always retried when Retries is set |
| `result` | no | Run-detail line; its only placeholders are `{{ output.<key> }}` and `{{ config.<field> }}` (a select and an enum output read as their option's label), e.g. `'Sent to {{ output.to }}'`; default the `summary` |
| `emits` | no | Trigger ids this action can set off; the editor warns (`may_refire`) when one is its workflow's own trigger. The runtime loop guard needs none: a run never restarts its own workflow through its own events |
| `email` | no | Email capability, §5.5 |
| `editor` | no | Iframe editor, §5.6 |

**Second try (retry and replay).** The step runs again on the same row with the same `$step->key()`. A step that grants something checks the key first (§4.3 `key()`); with no ledger it may repeat. After the last try, `on_error` decides.

**Skipped vs Failed (G5):** `$step->skip( reason )` = nothing went wrong, there was nothing to do (unsubscribed, already done, plugin missing); the run goes on. `$step->fail( reason )` = an error; `on_error` decides. A reason is one translated sentence ending with a period, plain text, no HTML, no secrets, no more personal data than the step's own output.

### 5.5 Email capability (G1 + G2)

```php
'email' => [
    'audience'  => 'customer',            // or 'staff': no unsubscribe, no List-Unsubscribe
    'recipient' => 'to',                  // a key of 'settings' (merge tags allowed), or 'customer' = {{ customer.email }}
    'build'     => [ $this, 'build_email' ], // fn( array $config, Step $step ): array
],

public function build_email( array $config, $step ): array {
    // $step->order() / $step->user(): null = no order or customer here, or made-up sample data (use your own sample).
    return [
            'subject' => '…',
            'html'    => '…',             // a body (wrap = true) or a whole document (wrap = false)
            'wrap'    => false,           // true: core puts it in WooCommerce's email template with the subject as heading
    ];
}
```

An action that declares `email` gets, with no other code:

| Core does | As today for Send email |
|---|---|
| **Preview** and **Send test** buttons in its panel, same dialog (desktop / mobile) | EmailPreview.php:52–96, B2 panel |
| Same sample: newest paid order with products for an order trigger, newest cart for a cart trigger, **newest customer account for a customer-only trigger** (Q4a; core Send email too), else made-up data (`$step->is_preview()` true, `$step->order()` / `$step->user()` null) | EmailPreview.php:171–228 (order / cart only today) |
| **Merge tags in the returned subject / HTML** (`{{ customer.first_name }}`, `{{ steps.coupon.code }}`) rendered by core with context escaping (Q4b) | Template::render_html, as Send email |
| Validator checks before Preview (this step only) | EmailPreview.php:117–138 |
| At run: render recipient, normalize, **Skipped "The customer unsubscribed from these emails."**, unsubscribe URL, `List-Unsubscribe` + one-click headers, send, **output `to`**, run detail "Sent to …", Failed "No valid email address." / "Couldn't send the email." | SendEmail.php:119–133, 173–193 |
| Send test: logged-in admin's address, subject prefixed `[Test] `, inert unsubscribe link, no List-Unsubscribe | EmailPreview.php:28, 78–96 |
| "Review the emails before you activate" on Use template (`audience` = customer) | meta.ts:30 hard-codes `send_email` today |

Rules:
- **Order of rendering:** the plugin renders its own blocks / shortcodes in `build` → core renders YayMatik merge tags → core adds the unsubscribe footer if the HTML has no `unsubscribe_url()` → send. Merge tags inside the plugin's design are not seen by YayMatik's Validator: a wrong tag renders empty (accepted, Q4b).
- **`build` runs in a background job** (Action Scheduler) when a run sends: no request, no logged-in user, no global `$post`. Blocks and shortcodes take the order / customer from `$step->order()` / `$step->user()`, never from globals. Preview runs in the admin and can hide this bug: test a real run.
- **No order needed:** an email action works with any trigger. Say what a design needs through `validate( $config, $available, $variables )` (order blocks need `order` in `$available`; each tag a path in `$variables`).
- **Unsubscribe link:** put `$step->unsubscribe_url()` in your footer (`#` in Preview / Send test; `$step->is_test()` is true in Send test). If the HTML doesn't contain it, core inserts the standard footer before `</body>` (or at the end when `wrap` is true). In Preview / Send test, where the link is `#` and a design may use `#` elsewhere, core goes by whether `build` called `unsubscribe_url()`. (Q6, agreed)
- **Recipient** `'customer'` makes the action need the `customer` data item, as if `needs` listed it: the picker and Activate say so on a trigger without one.
- **HTML trust:** email HTML from `build` is **not** run through kses — it comes from the plugin's own PHP, like a WooCommerce email, and a full document needs `<style>` / `<head>`. kses applies to values core inserts into **other** emails (data-field `display` HTML, block values; proposal N3). (Q7, agreed)
- `build` runs inside the isolation of §9: a throw → Preview shows the error, a run step Fails with "Couldn't build the email." + diagnostic.
- **Consent:** a `customer` email's send passes core's consent check. An unsubscribed recipient is Skipped. With opt-in mode on, recipient `'customer'`, or a setting whose value has a variable (`{{`), must have opted in, else Skipped "The customer hasn’t opted in to marketing emails."; a literal address in the setting is held back only by an unsubscribe. A consent read that fails retries on its own delays (2, 5, 15 minutes) whatever `retry` says. In a workflow marked transactional-only the check is skipped, `unsubscribe_url()` is `''` and core adds no footer or List-Unsubscribe. The workflow decides, not the action: there is no declaration key.
- Plugins that only re-send their own WooCommerce emails need nothing: core **Resend WooCommerce email** + filter `yaymatik_resendable_emails` already sends any `WC_Email` (ResendWcEmail.php:18), which YayMail already styles. **[Likely]**

### 5.6 Iframe editor (G3, stable per G6)

```php
'editor' => [
    'field'  => 'template_id',                    // the config key the editor fills; a `text` or `select` field the action declares
    'button' => __( 'Customize design', 'yaymail' ),
    'url'    => fn( array $ctx ): string => admin_url( 'admin.php?page=yaymail&embed=yaymatik&template=' . rawurlencode( $ctx['value'] ) ),
    'delete_note' => __( 'Its email designs in YayMail are deleted too.', 'yaymail' ), // optional
    'open_on'     => 'start_from',               // optional: another select setting, what a new design is copied from; choosing a value opens the editor
],
```

- The URL **must be same-origin** with the admin (`admin_url()`). `url` is a callable, so core checks its result each time it builds the URL: another origin is refused + diagnostic (at registration core only checks that `url` is callable). No cross-origin editors in v1 (no SaaS), so origin checks are exact. **[Certain]** on the browser rule; **[Likely]** that this fits YayMail / YayMagic (both are WP admin apps).
- `$ctx`: `value` (current reference, `''` when none), `workflow_id`, `node_id`, `step` (id), `config` (unsaved config), `variables` (the merge-tag paths usable at the step, as `init.variables`). Core appends `yaymatik_embed=1&yaymatik_channel=<random>`. Another origin, a throw or a non-string → the editor doesn't open ("This step's editor couldn't be opened.") + diagnostic.
- Core opens the URL in a **full-screen modal** iframe (no `sandbox`: the page is the plugin's own trusted admin page; WP admin's `X-Frame-Options: SAMEORIGIN` allows it).

**postMessage schema v1** — every message is `{ source: 'yaymatik-editor', version: 1, channel, type, … }`:

| Direction | `type` | Payload | Core does |
|---|---|---|---|
| iframe → core | `ready` | — | replies `init` |
| core → iframe | `init` | `value`, `config`, `sample: { orderId: number\|null, userId: number\|null }`, `locale`, `variables: [{ path, label, type, group }]` (merge tags usable at this step, for the editor's own Insert variable; core renders them, Q4b). `group`: the heading to list it under: the data item (`Customer`, `Order › Customer`), the trigger's or step's label (numbered when two share one), `Loop item` | — |
| iframe → core | `change` | `value`, `dirty: boolean`, `open_on_value?` (string) | remembers; closing with `dirty` asks to confirm; closing with `open_on_value` puts it in the `open_on` setting, as `cancel` does. The next `change` replaces both |
| iframe → core | `save` | `value` (string \| number, ≤ 191 chars), `label?` (plain text for the panel) | puts `value` in `config[field]`, closes, refreshes Preview; the next autosave runs the step's `validate` server-side (invalid → field error as usual) |
| iframe → core | `cancel` | `open_on_value?` (string) | puts `open_on_value` in the `open_on` setting when it's `''` or one of its options, without opening the editor again; closes (confirm if dirty) |
| iframe → core | `preview` | `html` (the unsaved design, the editor's own blocks already rendered on `init.sample`), `subject?` (plain text; `''` when left out) | renders it as the email would send: merge tags, wrap, unsubscribe footer. Never stored. Replies `preview` to the latest request only |
| core → iframe | `preview` | `subject`, `html` (the whole email, for an iframe `srcdoc`), `issues` (one message per malformed or unknown tag, or why it couldn't render), `sample` (made-up values) | — |
| iframe → core | `error` | `message` | shows it in the modal header |

- Core accepts a message only when `event.origin === location.origin`, `event.source === iframe.contentWindow` and `channel` matches; it posts with `targetOrigin = location.origin`. Unknown `type` → ignored (forward compatible). Values are never HTML (G3).
- The design behind the reference lives in the plugin, outside YayMatik versions: editing it changes **live** workflows at once, unlike core Send email whose message is part of the versioned config (design C8). Accepted for v1 (Q3): the panel under the button says "Design changes apply to live emails at once."
- Deleting a step does not delete the plugin's template: old versions may still point at it. `\YayMatik\Extension\YayMatik::references( step_id, field ): array` lists every value still used by any version or draft.
- Deleting a workflow deletes its versions, and its waiting runs can't go on without them. After the delete, core fires `do_action( 'yaymatik_workflow_deleted', int $id, array $graphs )`, `$graphs` being every version's and draft's graph the workflow had. The plugin deletes what it made for the workflow that `references()` no longer lists: a workflow duplicated from it may share a value. A throw is logged and the workflow stays deleted, but the plugins after it on the hook don't run: catch your own errors. (Q8, revised)
- `delete_note` (optional): plain text the delete dialog adds, once per plugin, when a step of the workflow has `field` filled. Declare it only if the plugin deletes something on `yaymatik_workflow_deleted`.
- The button and its note show only while `field` does: with a `show_if` on `field`, a hidden setting hides them too.
- `open_on` (optional): another `select` setting of the action, naming what a new design is copied from. The form shows one of the two: `open_on` while `field` is empty, with “Start with a blank design” (opens the editor with `open_on` empty); then `field`, with “Copied from: …”, `button` and “Copy from another email”, which shows `open_on` again. So report “no design yet” from `validate` on `open_on`. Choosing another `field` value by hand empties `open_on`. When the owner sets it to a non-empty value, core opens the editor, as if the button was clicked. Not `field` itself. An editor that asks before it acts on the new value sends `cancel` with the old one as `open_on_value` when the owner says no.

## 6. Data items and data fields (conditions + merge tags)

In YayMatik a **condition** is a rule on a data field (one core condition step, `condition`; GraphSchema allows no other condition step). So "add a condition" = add a field with `conditional` on. No new condition step kinds in v1.

### 6.1 Fields on a core data item
```php
$m->data_fields( 'order', [
    'yaycurrency_rate' => [
        'label' => __( 'Exchange rate used', 'yaycurrency' ),
        'type'  => 'number',
        'value' => [ $this, 'order_rate' ], // fn( WC_Order $order ): float
    ],
] );
```
Field keys start with the module id + `_`. Keys: `label`, `type` (§4.2), `value` (required), `display` `fn( $object, bool $html ): string` (HTML is kses'd; without it an enum prints its label and a money value a price, §4.2), `options` `fn(): array` (enum / list), `help`, `timestamp`, `merge_tag` (default true), `conditional` (default true), `block` (email block, HTML, kses'd), `sample` (preview value; an enum value that isn't an option becomes the first option), `user_meta` (API 1.1: a `customer` field of type `string`, `number` or `enum` stored in one custom field of the account; Get customers and segments can then filter on it, and a guest never matches. A key YayMatik may not read is refused).

What `value` receives per core item (**public object types**):

| Item | Object | Note |
|---|---|---|
| `order` | `WC_Order` | |
| `order_item` | `WC_Order_Item_Product` | |
| `refund` | `WC_Order_Refund` | |
| `review` | `WP_Comment` | |
| `customer` | **`CustomerView`**: `email()`, `user_id()` (0 for a guest), `first_name()`, `last_name()`, `order_id()` (0 unless from an order). A guest from a payload `email` (§5.3) has `email()` only: `user_id()` 0, `order_id()` 0, names empty | Today the object is a `WC_Order`, `WC_Customer`, internal `CartCustomer` or a reviewer depending on the trigger (RefResolver.php:65–79): not safe to expose |
| `cart` | **`CartView`**: `id()`, `email()`, `user_id()`, `currency()`, `total()`, `items()` (product_id, variation_id, quantity, line_total) | Today internal `SavedCart` |
| `site` | none (`value` gets null) | |

### 6.2 New data item
```php
$m->data_item( 'yaywholesale_request', [
    'label' => …, 'description' => …, 'icon' => …,
    'load'   => fn( string $id ): ?object,   // null = gone (step Skipped "… no longer exists.")
    'fields' => [ … same keys as 6.1 … ],
    'sample' => [ field => value ],
] );
```
A trigger provides it with the payload key `yaywholesale_request_id` (§5.3); an action reads it with `$step->item( 'yaywholesale_request' )`.

### 6.3 Not in v1
Derived items (`derives_from`), REST-searched option lists (`search`: product / category / coupon stay core-only; use `options`), meta-type fields.

## 7. Templates (J8)

```php
$m->template( 'yaymail_order_paid_email', [
    'label'            => __( 'Thank-you email designed in YayMail', 'yaymail' ),
    'description'      => __( '…', 'yaymail' ),
    'library_category' => 'post_purchase',       // the template library's categories: recover_carts, post_purchase, customer_lifecycle, alerts
    'workflow'         => 'yaymail_thank_you',   // optional, default the template id; groups versions ("Other versions"); starts with the module id + _
    'created'          => '2026-12-01',          // "Newest" sort
    'before'           => [ __( 'Design the email in YayMail after you add the template.', 'yaymail' ) ], // "Before you start" lines
    'steps'            => [
        [ 'id' => 'trigger', 'step' => 'order_paid' ],
        [ 'id' => 'check', 'step' => 'condition', 'config' => [ 'match' => 'all', 'rules' => [
            [ 'field' => 'customer.unsubscribed', 'operator' => 'is_false' ] ] ],
          'then' => [
            [ 'id' => 'email', 'step' => 'yaymail_send_email', 'config' => [ 'to' => '{{ customer.email }}', 'subject' => __( 'Thanks for your order, {{ customer.first_name | default: "there" }}', 'yaymail' ) ] ],
          ],
        ],
    ],
] );
```

- **Chain format**, not nodes / edges / positions: core builds the graph and lays it out (as it does for core templates). A condition takes `then` / `otherwise` and ends its list: the steps after it go under those. Each step has an `id`, unique in the template (lowercase letters, digits, `_` or `-`).
- A template may use **core public steps (§12)** and **its own module's steps** only. Templates that combine two plugins belong to YayMatik Pro (design P2).
- Ready content (subject / body) is translated by the plugin with its own text domain (J8). Store-specific values are never baked in at registration (proposal finding 5): use a variable, or leave the field blank where core fills it at run time (high-value alert: blank recipients = the admin email).
- Core checks each template **on the server** with the same checks as Use template / Activate (`GraphSchema::prepare` + `Validator::errors`). A template is hidden + diagnostic (under `WP_DEBUG` also `_doing_it_wrong()`) when `prepare` fails or it has a structural issue: no trigger, no action, an unlinked or unknown step, missing data, an unknown variable. A step that still needs setup (`setup_issue`, cart tracking off, a required field the template leaves empty) keeps it shown: Use template creates the draft, and Activate is blocked until the step is set up. The check runs when the plugin's steps or templates change, not on every page load.
- Browse templates shows a module's templates **in the main grid with core's**, each card with its plugins' logos (`pluginsOf`, plugins.ts:6), in the chosen sort (Most popular: after core's). There is no group heading; the **plugin filter** finds them. Templates of an inactive plugin are not shown.

### 7.1 Features a workflow can take over (API 1.1)

A plugin that sends its own automation (a points-expiring email) lets a workflow take it over: the owner gets YayMatik's control, and the customer gets the message once. The example plugin does all of it (`dev/example-extension/acme-rewards.php`, section 8, `send_points_email()`, `designer.php`).

```php
$m->feature( 'acme_points_expiring', [
    'label'        => __( 'Points expiring email', 'acme' ),
    'triggers'     => [ 'acme_points_expiring' ],                    // a workflow on one of these that emails the customer sends it too
    'settings_url' => admin_url( 'admin.php?page=acme&tab=emails' ), // the plugin's own setting
    'draft'        => [ $this, 'points_expiring_draft' ],            // optional: a template chain (§7) from the current settings
    'ideas'        => [ __( 'Send VIPs a bigger reminder with a coupon', 'acme' ) ], // optional, at most 3
    'docs_url'     => 'https://example.com/docs/acme/yaymatik',      // optional: "Learn more"
] );
```

- The id starts with the module id + `_`. `label` and `triggers` are required.
- **Overlap**: a workflow whose trigger is one of the feature's and that has a step emailing the customer (email capability, audience `customer`, §5.5), from any template or none.
- **Upgrade**: link "Use a YayMatik workflow" to `YayMatik::upgrade_url( $feature_id )` (empty without `draft`). YayMatik calls `draft`, creates an inactive workflow and opens it in the editor, with a banner of the feature's `ideas` and Learn more → `docs_url`.
- **Handing over is the owner's choice**: Activate asks for each feature the workflow overlaps ("Send it from this workflow only"), the ones it already holds checked; unchecking one gives it back. The workflow's Overview can give it back too. Nothing is handed over by itself.
- **`YayMatik::is_replaced( $feature_id )`** is true only while a workflow holding it is active, still overlaps, has every step registered, and has its YayMatik Pro steps available. Otherwise, an error included, it is false. A run limit doesn't count: it is the owner's own cap. The call reads one autoloaded option.
- **`YayMatik::handover( $feature_id )`**: `replaced` and the `workflows` holding it (`id`, `name`, `active`, `url`), to show in the plugin's setting who sends it.

The plugin's side:
1. Schedule as usual. Ask `is_replaced()` **right before sending**, not when scheduling: a workflow turned off in between must not leave the customer with nothing.
2. Without YayMatik, send: guard with `class_exists( '\YayMatik\Extension\YayMatik' )`.
3. Fire the feature's trigger (`yaymatik_fire`) whether or not it is replaced: the workflow starts from it.
4. A `draft` or template that takes over a feature emails **every** customer: a condition needs an email on each branch ("otherwise" included). Narrowing is the owner's own edit, and Activate then says only matching customers get it.
5. In the plugin's setting, show `handover()`: "Sent by YayMatik: <workflow>" or, when its workflow is off, that the plugin sends again.
6. A plugin limit on its own emails (a weekly cap per customer) follows the feature: hold the send with `yaymatik_email_hold` when `features` has one of yours, and count it on `yaymatik_email_sent`.

### 7.2 Segment templates (API 1.1)

YayMatik Pro's segments page lists ready-made groups of customers. A plugin adds its own:

```php
$m->segment_template( 'acme_collectors', [
    'label'       => __( 'Points collectors', 'acme' ),
    'description' => __( 'Customers with more than 500 points to spend.', 'acme' ), // optional
    'match'       => 'all',                                                          // optional: all (default) or any
    'rules'       => [
        [ 'field' => 'customer.acme_points', 'operator' => 'greater_than', 'value' => '500', 'valueType' => 'value' ],
    ],
] );
```

- The id starts with the module id + `_`. `label` and `rules` are required.
- Rules are a Condition's rules on `customer` fields that Get customers can filter on: core's, and a plugin's own with `user_meta` (§6.1). A template whose rules don’t check (a field that isn’t there or can’t be filtered) is not shown.
- Use opens the editor filled in; the owner saves it as their own segment. A template is never saved or run by itself.

## 8. Privacy

- Emails written through the run stores are indexed automatically (033 `run_emails`): export / erase find them. **[Certain]**
- Runs whose `subject` uses a core shape are found already (`PersonSubjects::for_email()`). A run started by a payload `email` holds that email as its customer, so the index finds it and erase replaces it with `[deleted]`.
- Other subjects: module key `'privacy_subjects' => fn( string $email ): string[]` — the plugin's subjects about that person (e.g. `yaywholesale_request:7`). Called by export and erase. Only subjects starting with the module id + `_` are kept (core finds its own shapes itself); a throw gives none and a diagnostic.

## 9. Error isolation and diagnostics

| Where | Today | v1 |
|---|---|---|
| Module / step / data item construction | `new $class()` unguarded (ModuleRegistry.php:55,90,146) | Declarations validated at registration; a bad one is refused, the rest of the module loads |
| `yaymatik_fire` handler | — (new; replaces a core-side `listen`) | Never throws into the plugin's request: a payload it can't map (unknown trigger, missing `provides`, bad keys) → no run or keys dropped + diagnostic |
| `matches` | inside `dispatch()` try (Dispatcher.php:196–239) | try/catch per workflow: a throw → that workflow doesn't run + diagnostic naming the module |
| `handle`, `validate`, `build`, `setup_issue`, option callables | Executor catches Throwable (Executor.php:284–295) | same; Failed with the reason; `build` also in Preview; a `handle` that returns no `done` / `skip` / `fail` → Failed "The step returned no result." |
| Catalog / meta for the editor | unguarded | per step and per data item: a throw leaves that one out (editor still opens) + diagnostic |
| Data field `value` / `display` / `options` | unguarded in Template / Criteria | throw → empty value (a condition reads "missing") + diagnostic |
| Fatal errors (E_ERROR, parse) | — | Not catchable in PHP; WordPress recovery mode handles them |

- **Diagnostics:** option `yaymatik_extension_errors`, last 50 entries (module, callback, message, time, count); one write per (module, callback) per 10 minutes; also `Logger::error`. Shown in **Health check › Extensions**: each module, its `requires_api`, errors in the last 24 h. No auto-disable beyond the existing run ceiling (Dispatcher.php:161–170). (Q12, agreed)

### 9.1 Check your extension

- **`wp yaymatik extension check [<module>]`** on any site with your plugin active: each extension module with its `requires_api`, then every problem its declarations and templates raise (the same checks as registration and Browse templates, run fresh in that request, not read from the 24 h store). Exits 1 when there is one. A template hidden only because it uses a YayMatik Pro step, on a site without Pro, is a note and doesn't fail the check. The problems also go to Health check › Extensions, as on any request, except unknown keys: ignored there, a problem here.
- **PHPStan stubs:** `stubs/yaymatik-extension-api.php` (`./run.sh extension-stubs` writes it from `includes/Extension`; `StubsTest` fails when they differ). Not in the plugin zip: copy it into your repo, and list it under `scanFiles` (not `stubFiles`, which PHPStan checks as strictly as its own stubs):

```neon
parameters:
  level: 5
  scanFiles:
    - stubs/yaymatik-extension-api.php
```

  With WordPress and WooCommerce stubs (`szepeviktor/phpstan-wordpress`, `php-stubs/woocommerce-stubs`), PHPStan then reports a misspelled API method, a missing argument and `new` on a facade.

## 10. Plugin deactivated or removed (J9)

When a plugin is off, its code doesn't run, so core can't ask it for a step's name. Core keeps a small **step index** (option `yaymatik_extension_steps`: step id ⇒ module id, module label, kind, step label, output keys), refreshed whenever the registry is built and its fingerprint changed. (Q1, agreed)

**The rule in one line (Q2, agreed; also in design §9, the decision log and the UI text):** *a workflow that uses a step from an inactive plugin can be opened, edited and saved, but not activated or updated; if it is already active it keeps running and skips that step with a reason.* Why: turning on a workflow we already know will skip its main step (often the email) misleads the store owner; stopping a running workflow on deactivation would cancel customers' waiting runs over a plugin update that takes a minute.

| Place | Behavior |
|---|---|
| Editor | Card greyed: "Needs YayMail — the plugin isn't active." Config is kept as stored, read-only; the step can be deleted. Later merge tags reading its outputs show as "from a step whose plugin is off" (not an error) |
| Save | Allowed. `GraphSchema::prepare` keeps a node with an unknown step **if the stored draft / live graph already has it**, with its saved config (read-only: what the editor sends for it is ignored); a *new* unknown step is still refused (GraphSchema.php:50–53) |
| Activate / Update | Blocked with issue `missing_plugin`: "This workflow uses YayMail, which isn't active. Activate YayMail to turn the workflow on." |
| Already-active workflow | Keeps running. A run reaching the step: **Skipped** with the reason "YayMail isn't active." and goes on (today Failed, Executor.php:280–283). A condition reading the plugin's data (`order.yaypricing_discount_total`) is Skipped with the same reason and its path ends; the index keeps each module's label for it. A missing **trigger** fires nothing. A step a plugin dropped while it stays active is not "inactive": it fails as an unknown step |
| Health check | New check `missing_plugin`: active workflows with steps from inactive plugins (count, workflow links, Plugins page link; no auto-fix). Fills design §9 row "step from a missing plugin" |
| Plugin re-activated | Everything works again; nothing was rewritten |

## 11. Hooks shipped in 1.0 (proposal N6)

| Hook | v1 status | Why |
|---|---|---|
| `yaymatik_register` | **public (new)** | The entry point |
| `yaymatik_fire` | **public (new)** | Starts an extension trigger (§5.3) |
| `yaymatik_workflow_deleted` | **public (new)** | The plugin deletes what it made for the workflow (§5.6) |
| `yaymatik_due_changed` | **public (new, API 1.1)** | A due item moved or settled: its waiting runs follow now (§5.3) |
| `yaymatik_resendable_emails` (filter) | public, stable | Tiny, already useful to WooCommerce-email plugins |
| `yaymatik_change_role_allow_all` (filter) | public, stable | Tiny, site-owner switch |
| `yaymatik_modules` | internal (Pro uses it) | Class-based; extensions use the registrar |
| `yaymatik_data_item_{id}_fields`, `yaymatik_trigger_provides`, `yaymatik_trigger_refs` | internal | Replaced by `data_fields` / `data_item` / the `yaymatik_fire` payload; core implements those on top of them |
| `yaymatik_cart_abandoned`, `yaymatik_customer_inactive` (actions) | experimental, not in this contract | Payload may change; use the core triggers |

## 12. Core steps usable by extension templates (G4)

Public and semver'd: the **ids, config keys and value shapes** below, the **condition operator ids** (Operators.php:12–17) and the **core data item / field keys** (catalog). The full list is generated from the catalog into [extension-api-core.md](extension-api-core.md) (`./run.sh extension-core`); a PHPUnit snapshot (`tests/Unit/Extension/CoreStepsTest.php`) fails when any of them changes, and `SurfaceTest` does the same for the public classes in `includes/Extension/`.

| Kind | Id | Config keys |
|---|---|---|
| Trigger | `order_created`, `order_paid`, `order_refunded`, `cart_abandoned`, `checkout_abandoned`, `customer_account_created`, `review_posted` | none |
| Trigger | `order_status_changed` | `from` (status[]), `to` (status[]), `only_checkout` (bool), `once_per_order` (bool; missing = off: start at most once per order, for a year) |
| Trigger | `order_note_added` | `note_type`, `contains`, `skip_yaymatik`; gives the data item `note` (`note.text`, `note.type`) |
| Trigger | `product_low_stock`, `product_out_of_stock`, `product_back_in_stock` | none; gives the data item `product` |
| Trigger | `customer_inactive` | `days`, `stop_on_order` (bool; missing = off: a resumed run ends when the customer has ordered since) |
| Trigger | `customer_order_count_reaches` / `customer_total_spend_reaches` | `count` / `amount` |
| Trigger | `user_logged_in` | `when` (`sign_in` \| `return` \| `auto`, at least one), `days` (1–365), `roles` (role slugs; empty = all roles) |
| Trigger | `customer_logged_in` | `when`, `days`, as `user_logged_in` |
| Trigger | `customer_tag_added` | `tag` (a tag key; empty = any tag), `name`; fact `tag` (the tag's name) |
| Condition | `condition` | `match` (`all`\|`any`), `rules[]` of `{ field, operator, value, valueType?, unit?, key? }` or a group `{ match, rules }` one level deep |
| Action | `send_email` | `to`, `subject`, `heading`, `message` (HTML, merge tags) |
| Action | `send_internal_email` | `recipients`, `subject`, `message` |
| Action | `wait` | `delay: { value, unit }` (minutes \| hours \| days \| weeks) |
| Action | `wait_until` | `time`, `weekdays` |
| Action | `generate_coupon` | `discount_type`, `amount`, `expiry_days`, `minimum_spend`, `individual_use`, `limit_to_customer`, `code_prefix`; outputs `code`, `amount`, `expires_at`, `box` |
| Action | `find_coupon` | `coupon` (a coupon code); outputs `code`, `amount`, `expires_at`, `box`, as `generate_coupon` |
| Action | `stop_waiting_runs` | `workflows` (workflow ids, 1–50); needs `customer`; output `count` |
| Action | `add_order_note`, `change_order_status`, `resend_wc_email`, `update_order_meta`, `update_customer_meta`, `change_customer_role` | as in the generated list |
| Action | `add_customer_tag`, `remove_customer_tag`, `add_order_tag`, `remove_order_tag` | `tag` (a tag key, `^[a-z0-9][a-z0-9-]{0,99}$`), `name` (up to 100 characters; Add makes a missing tag with it); output `changed` |
| Action | `unsubscribe_customer` | none; unsubscribes the customer's billing email from YayMatik's customer emails; output `changed` |

Core categories: triggers `order`, `cart`, `customer`, `review`, `product`; actions `email`, `order`, `coupon`, `customer`, `flow`.

## 13. Keep / fix / add / drop (vs develop 6be688a)

| | Item | Gain | Cost |
|---|---|---|---|
| Keep | Server-driven fields (no JS for forms) | Extensions need no build step | Complex forms need the iframe |
| Keep | Module = plugin, logo as one-colour SVG mask | Picker groups by plugin; library plugin filter | — |
| Keep | `StepResult` statuses, Executor's per-step catch, active-trigger listening, first-owner ids | Proven in 1.0 | — |
| Keep | Refs-only scope, JSON-safe args, loop guard, run ceiling | Same runtime rules for everyone | — |
| Fix | Inheritance contract → arrays, one `do_action`, one `Step` object; core adapters | Core refactors never fatal an extension; a plugin needs no YayMatik class but `Step` | Adapter layer to maintain; less freedom than subclasses |
| Fix | Trigger callbacks (`listen`, `refs`, `subject`) → `yaymatik_fire` with a payload | The plugin fires where the event happens; subject and privacy come from core shapes | Payload keys are a convention to document; module data items need `privacy_subjects` |
| Fix | No error isolation outside `handle` (N1) | One bad plugin can't take the site / editor down | try/catch at ~8 call sites, a diagnostics store |
| Fix | Unknown step = save error / Failed (N4, V11.9) | J9 | Step index option; Validator + Executor + editor changes |
| Fix | Two type vocabularies (finding 3) | One set of type names (strings) in the public API | Mapping names → core types and condition types inside core |
| Fix | Closed categories (N5) | Extensions add picker sections | TS types open up |
| Fix | Hard-coded step ids in EmailPreview, run detail, "sends customer email" (EmailPreview.php:113,144; runResults.ts:65; meta.ts:30) | Email extensions behave like Send email | Core email code reads capabilities instead of ids |
| Fix | Polymorphic / internal objects for `customer`, `cart` (new N8) | Stable callback argument | Two small view facades |
| Add | API version + `requires_api` | Plugins work across MINOR releases | Discipline on every release |
| Add | Email capability: Preview, Send test, delivery (G1, G2) | Unsubscribe / List-Unsubscribe compliance, "Sent to", same UI | Unsubscribe placement in full-document HTML (Q6) |
| Add | Iframe editor + postMessage (G3) | Drag-and-drop designers inside the workflow | Security surface; design edits outside versioning (Q3) |
| Add | PHP templates in chain format (J8) | Plugins ship ready workflows | Server-side validation, meta size grows |
| Add | Trigger `facts` (narrow); `privacy_subjects` | Event-time data without a plugin table | Validator / Insert variable / run detail learn trigger facts; no DB change |
| Drop | Core `dedupe` for triggers (Q5) | No DB_VERSION 9, no `trigger_claims` expiry column | Plugins dedupe before `yaymatik_fire` (§5.3 pattern) |
| Add | Health check › Extensions + `missing_plugin` | Site owner sees what broke | — |
| Add | Example plugin `dev/example-extension/` + contract tests + surface snapshot (J7) | Breaking change caught in CI | Snapshot updates on purpose only |
| Drop | Public `yaymatik_modules` / provides / refs filters for extensions | One way to integrate | Pro keeps them internally |
| Drop (v1) | Derived data items, Abilities bridge, JS panels in the editor, cross-origin iframes, extension condition steps | Smaller frozen surface | Later MINOR if asked |

## 14. Check against the four Yay plugins (J5)

Facts from each plugin's WordPress.org page (Nov 12). Extension code is each owner's task (J7).

| Plugin | Need | Contract piece | Gap / note |
|---|---|---|---|
| **YayMail** (WC email customizer, 50k+, templates tied to WC email types) | Action "Send email designed in YayMail": Preview, Send test, Customize design | `action` + `email` (`wrap: false`) + `editor` (`field: template_id`) | YayMail has no standalone "workflow email" template today: the extension must add a template kind not bound to a WC email, an embedded editor mode, and `render( template, order\|sample )`. It already has an AutomateWoo addon — reuse that pattern. **[Guess]** on its internals |
| | Template "Order paid → condition → YayMail email" | `template` with `order_paid` + `condition` + `yaymail_send_email` | First Preview before design: the step needs a default template so a new workflow previews something (extension) |
| **YayMagic** (pretty email builder; templates with or without an order; blocks render content or shortcodes from the chosen template) | "Send email designed in YayMagic" on any trigger: account created, inactive, milestones, review; order triggers when the design has order blocks | `action` + `email` + `editor`; `validate( $config, $available )` refuses order blocks without `order`; core renders YayMatik merge tags (Q4b); Preview of customer-only triggers uses a real customer (Q4a) | **Second golden consumer, the no-order path** (YayMail = order path). Extension: embedded editor mode, render by template id + `$step->order()` / `$step->user()`, shortcodes that don't read globals (`build` runs in a background job) |
| **YayCurrency** (switcher, choice kept in a cookie, Pro checkout in chosen currency, rate stored per order) | Currency data on orders / customers for conditions + emails | `data_fields( 'order', yaycurrency_rate, yaycurrency_total_default … )`; `order.currency` is core already (OrderData.php:140) | A customer's *current* currency is a cookie: not readable in a background run → only as a trigger fact |
| | Trigger "customer changed currency" — **not a real need; only a test of how easy a third-party trigger is** (Q5) | `trigger` with `facts` (`from`, `to`), dedupe before `yaymatik_fire`, payload `user_id` (logged-in only) | Not built: the example plugin's "Customer earned points" trigger tests the same pieces (`facts`, dedupe before `yaymatik_fire`, payload `user_id`) |
| **YayPricing** (rules with generated id; cart discounts use the id as coupon code; applied rules shown on the order since 3.1) | Data / conditions on rules and discounts applied to an order | `data_fields( 'order', yaypricing_rules (list, options = rule names), yaypricing_discount_total (money) )`; no order-item field | Covered. The applied rules are order meta written at checkout: the rule id lists `yaydp_product_pricing_rules`, `yaydp_cart_discount_rules`, `yaydp_checkout_fee_rules`, and the discounts in `_yaydp_rule_discounts`. A deleted rule shows its id |
| **YayWholesale** (roles, one role per wholesaler, request → approve / reject, min qty / amount) | Data on wholesale role, prices, minimums | `data_fields( 'customer', yaywholesale_role (enum), yaywholesale_status, is … )` via `CustomerView::user_id()`; `data_fields( 'cart', yaywholesale_minimum, yaywholesale_missing_amount (money) )` via `CartView`; no order field | Needs the view facades (N8). "Add $X more to unlock wholesale prices" for abandoned carts works with cart fields |
| | Triggers "request submitted", "approved", "rejected" | `trigger` provides `customer`; "approved" has fact `role`; fired with `yaymatik_fire` from its hooks `ywhs_account_registration_submitted`, `…_approved`, `…_rejected` (each gets `$request_id`): `user_id` when the request has an account, else `email` (§5.3). No `once_per`: re-approving a merchant starts a run again | The extension maps the request id to the account or email |

Result: every listed need maps to a contract piece; the gaps are on the plugins' side (embedded editors, render function, missing hooks) except **N8**, which is core's.

## 15. Decisions (all agreed, Nov 13)

| # | Decision |
|---|---|
| Q1 | Step index option `yaymatik_extension_steps` (no graph shape change) |
| Q2 | Missing plugin: open / edit / save yes; Activate / Update blocked (`missing_plugin`); already active keeps running, step Skipped with a reason. Written in §10, design §9, the decision log and the UI text |
| Q3 | Iframe design edits apply to live workflows at once; the panel says so |
| Q4 | Emails need not be about an order. YayMail = order path, YayMagic = no-order path; both golden consumers |
| Q4a | Preview of a customer-only trigger uses the newest real customer account (core Send email too) |
| Q4b | Core renders YayMatik merge tags in extension email subject / HTML; postMessage `init` carries `variables` |
| Q5 | No core `dedupe` (plugins dedupe before `yaymatik_fire`); `facts` kept, narrow (§5.3) |
| Q6 | Plugin places `unsubscribe_url()`; core inserts its footer before `</body>` when missing |
| Q7 | No kses on extension email HTML; kses on values core inserts into other emails |
| Q8 | `yaymatik_workflow_deleted` after a workflow's delete; `YayMatik::references()` for what's still in use |
| Q9 | Module id + `_` prefix enforced for every id |
| Q10 | Public facades, no `class_alias` |
| Q11 | No Abilities bridge; open categories; Health check › Extensions |
| Q12 | No auto-disable; diagnostics only |
| N8 | `CustomerView` / `CartView` for data-field callbacks on `customer` / `cart` |
| Split | Two PRs (§17) |

## 16. Changelog
- 1.0.0 (YayMatik 1.0): first stable version. `yaymatik_register` (`Registrar`, `Module`: triggers, actions, data items, data fields, categories, templates), `yaymatik_fire`, `Step`, `CustomerView`, `CartView`, `Api::VERSION`, `Api::references()`. postMessage schema v1. Example: `dev/example-extension/`. A plugin's templates share the library grid with core's (no group heading), found by the plugin filter. Placeholders in `summary` / `result` / `required` are `{{ config.<field> }}`, `{{ output.<key> }}` and `{{ step }}` (§5.2). Core triggers `user_logged_in`, `customer_logged_in` and data keys `customer.last_added_to_cart`, `customer.cart_item_count` (tier pro).
  Renamed before any extension shipped, so the version stays 1.0.0 (stored ids, config keys and template ids unchanged): interface `Run` → `Step`; action `run` → `handle`, `requires` → `needs`; trigger / action `fields` → `settings`; trigger `sample` → `sample_facts`; template `name` → `label`, `category` → `library_category`; `Registrar::supports()` removed (use `requires_api` or `api_version()`).
- 1.1.0 (YayMatik 1.1): `Module::feature()`, `YayMatik::is_replaced()`, `YayMatik::handover()` and `YayMatik::upgrade_url()` (§7.1). `Step::fail( $reason, $retry = false )` and the action key `retry` (§4.3, §5.4); a class implementing `Step` (a test double) must add the parameter; in a For each over orders or customers, `Step::order()`, `user()` and `customer_email()` read the loop item's order and customer, not the trigger's (an action in a loop acts on each item; a guest order gives no user); `Step::key()`; hook `yaymatik_email_status`; `validate` gets `$variables`, the step's variable paths; postMessage `preview` both ways (§5.6); merge tags read as written when a rich-text editor stored them with `&quot;`, `&#39;`, `&nbsp;` or inline HTML inside `{{ … }}`. Renamed before any extension shipped: namespace `YayMatik\Api` → `YayMatik\Extension` (`Api` read as the REST API), class `Api` → `YayMatik`, `Api::VERSION` → `YayMatik::API_VERSION` (`VERSION` read as the plugin's). Core alone implements `Step`: a plugin's own class implementing it (a test double) must add `key()`. Payload key `event_id` on `yaymatik_fire`; `YayMatik::is_trigger_active()` (§5.3). Enum step outputs print their option's label in merge tags and `result`, core steps' too (§5.4). Money facts, outputs and data fields with no `display` print as a price (§4.2). Payload key `email` on `yaymatik_fire`: a guest customer known only by email, subject `email:<sha256>` (§5.3, §6.1, §8). Added before 1.1 shipped: hook `yaymatik_workflow_deleted` and `editor.delete_note` (§5.6); Q8 revised, a workflow's delete takes its versions and stops its waiting runs, so what a plugin made for it can go too. Test runs: `handle` runs with real data and `is_test()` true; when it skips, the next steps read its `sample_outputs`; an email action's `build` runs and nothing is sent. Core trigger `manual` (Run now). `Module::segment_template()` (§7.2) and the data field key `user_meta` (§6.1). Tags: core trigger `customer_tag_added`, actions `add_customer_tag`, `remove_customer_tag`, `add_order_tag`, `remove_order_tag`, data keys `customer.tags` and `order.tags` (lists of tag keys; merge tags print the names). Consent: core action `unsubscribe_customer`, data key `customer.subscribed`; an email action's send follows opt-in mode and transactional-only workflows (§5.5). Due-date triggers: trigger key `due` with `list` and `find`, core fact `trigger.due_date`, template step key `due` (§5.3); hook `yaymatik_due_changed( $trigger_id, $item_id )`, and a run follows a moved date instead of ending (§5.3). Yearly due dates: `due.type` `yearly`, items with `due` `MM-DD` and `year`, core fact `trigger.due_years` (§5.3). Editor key `open_on`, `open_on_value` on `cancel`, `group` on `init.variables`, `variables` in the editor URL's `$ctx` (§5.6); Activate shows the features a workflow already holds, checked (§7.1). Claims and stops: config keys `order_status_changed.once_per_order` and `customer_inactive.stop_on_order`, both read as off when missing; data key `customer.accepts_marketing`, the rule email delivery and cart reminders follow (§12). Hooks `yaymatik_email_hold` and `yaymatik_email_sent`, so a plugin's own sending limit covers a workflow holding its feature (§7.1). Action output keys `display` and `block` (§5.4). Steps and triggers: core triggers `product_low_stock`, `product_out_of_stock`, `product_back_in_stock` (category `product`), actions `find_coupon` and `stop_waiting_runs`; `product` is a data item, so an extension may call `data_fields( 'product', … )`; data item `note` (`note.text`, `note.type`); data keys `order.payment_url` and `order.payment_button`. An extension trigger can't supply `product` or `note` (§12).

## 17. Checkpoints and PRs

One plan (`.claude/plans/dev/034-extension-api.md`), two PRs. PR A `jack/feature/034a-extension-api` from develop 6be688a; PR B `jack/feature/034b-extension-ui` from PR A's last commit, opened after PR A is merged. Risk 1 = docs / small, 2 = new code behind the API, 3 = touches save / run / email paths every workflow uses.

| PR | CP | Content | Risk |
|---|---|---|---|
| A | CP0 | This contract committed as `docs/extension-api.md`; design §5 / §8 / §9 / §10 (P4 → 1.1), decision log rows (incl. the Q2 rule), ROADMAP V12.2 / P4 | 1 |
| A | CP1 | Error isolation (§9 table) + diagnostics option + Health check › Extensions | 2 |
| A | CP2 | Registrar, `Module` handle (inert on refusal), id rules, API version / `requires_api`, field / type arrays, `yaymatik_fire` handler (payload → data, subject, facts; same Dispatcher path), `Step` (`done` / `skip` / `fail`), trigger + action adapters (`matches`, `once_per`, `handle`, `validate( $config, $available )`, `outputs`, `summary`), open categories (PHP + TS) | 2 |
| A | CP3 | Data items / `data_fields` with type names, `CustomerView` / `CartView`, kses on display / block HTML, trigger `facts` in Scope / `Step::get()` / Validator / Insert variable / conditions / run detail | 2 |
| A | CP4 | Missing plugin (§10): step index, GraphSchema keeps stored unknown nodes, Validator `missing_plugin`, Executor Skipped, editor card, Health check `missing_plugin` | 3 |
| A | CP5 | `privacy_subjects`; contract tests: public-surface snapshot, core-steps snapshot (G4) + generated `docs/extension-api-core.md`; `034a-pr.md` | 2 |
| B | CP6 | Email capability (G1 / G2 / G5): `build( $config, $step )`, `Step::unsubscribe_url()` / `is_test()`; EmailPreview + delivery service read capabilities, not step ids; customer sample (Q4a); merge tags in extension HTML (Q4b); render order; "sends customer email" by capability (meta.ts:30); run detail `result` (runResults.ts) | 3 |
| B | CP7 | Templates (J8): chain format → graph + layout, server validation, meta → TS registry, plugin group + logo, "Before you start" lines | 2 |
| B | CP8 | Iframe editor (G3): modal, postMessage v1 with `variables`, origin / source / channel checks, same-origin check of the built URL, save → config + validate, live-design notice, `Api::references()` | 3 |
| B | CP9 | Example plugin `dev/example-extension/` (every feature; written as a class with named methods; a points trigger with `facts` + dedupe before `yaymatik_fire`, a "Reward redeemed" trigger on its own data item with `once_per`, `privacy_subjects`, a `setup_issue`; a no-order email action with an iframe designer; a template); `./run.sh check-extension` (wp-env): register, run, deactivate → open / save / Skipped / Activate blocked, reactivate; measures for the PR (lines, concepts) | 2 |
| B | CP10 | `.pot` last, docs pass, `034b-pr.md` | 1 |
