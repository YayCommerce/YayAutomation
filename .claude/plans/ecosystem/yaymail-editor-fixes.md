# Plan: YayMail email steps in YayMatik — design flow, variables, hand-over

## Goal
A YayMail (or YayMagic) email step in a YayMatik workflow is clear to use:
- the design is opt-in and opens the editor at once;
- variables are grouped and go where the cursor is;
- a copied design uses merge tags;
- Activate asks about the hand-over, as it does for the core Send email.

## Findings
| # | Report | Cause | Repo |
|---|---|---|---|
| A | "YayMatik variables" is one flat menu | The iframe `init` sends `path`, `label` and `type` per variable, with no group (`EditorFrame.tsx` `variables.map`). `yaymatik-tinymce.ts` lists them flat | both |
| B | Missing variables | The customer item has email, names, phone, billing country, `is_first_order`, `is_guest` and `unsubscribed` only (`DataItems/CustomerData.php`) | YayMatik |
| C | An inserted variable sometimes jumps to the start | Not reproduced yet. Two suspects in `base-rich-text-editor/index.tsx`: (1) the init effect depends on `handleOnChange` and `customButtonsRenderer`, so a new `onChange` from the parent removes and re-creates the editor, and the cursor goes to the start; (2) the sync effect calls `setContent()` when `getContent()` differs from `value`, and the `contenteditable` chip can make them differ | YayMail |
| D | No hand-over question on Activate | The server is right: `Handovers::overlaps()` finds `yaymail_send_email` (local workflow 51). The editor's `ActivateDialog` reads `workflow.handovers` from the last fetch, which has no step added since then. A hand-over held from an earlier activation (workflow 45) is never shown again | YayMatik |
| E | Start from without Customize sends the Message | `design_id` is set only by Customize email. Message stands above Design and reads as the main content | YayMail (+ YayMatik for opening the editor) |
| F | Customize keeps YayMail shortcodes | `DesignKind::start_from()` copies the source's elements as they are | YayMail |

`plugins/yaymail/src/YayMatik/` and `plugins/yaymagic-email-builder/src/YayMatik/` are the same files, kept in step by `sync.config.json`. The PHP fixes reach YayMagic that way.

## Approach

### 1. Design is opt-in, and choosing one opens the editor (E)
- YayMail step settings, top to bottom:
  - Subject
  - Message
  - toggle **Use a YayMail design** (new key `use_design`, off by default)
  - Start from (`show_if use_design`)
  - Design (`show_if use_design`)

  With the toggle off, the step sends the Message; nothing else shows. With it on, Message's help says it is sent only when the design is inactive.
- **Choosing Start from opens the editor at once.** New optional editor key `open_on: 'start_from'` (spec §5.6, additive): when that field changes to a non-empty value, the step panel opens the editor as Customize email does. `DesignKind::for_step()` then copies the source and transforms its tags (point 4). The Customize email button stays, to reopen.
- Turning the toggle off keeps `design_id`, but `build_email()` sends the Message. Validate skips design checks while it is off.
- Workflows saved before this change with a `design_id` and no `use_design` still send their design: `use_design` reads as true when `design_id` is set.

### 2. Variable groups (A)
- Core adds `group` to each variable in `init` (spec §5.6, additive; the plugin may ignore it):
  - **Static data** (customer, order, site, cart, …) → the data item's label, the same as Insert variable. Relations keep their section, for example "Order › Customer".
  - **Trigger facts** (`trigger.*`) → the trigger's label, for example "Wholesale request approved".
  - **Step outputs** (`steps.<id>.*`) → the step's label, for example "Generate coupon". When two steps share a label, they get a number in graph order, for example "Condition 1" and "Condition 2".
  - **Loop item** → "Loop item".
- YayMail builds one submenu per group, in the order core sends them, like its Shortcode menu.

### 3. New variables (B)
On the `customer` item, so they work in every email field, not only in YayMail:
- `customer.username` (`user_login`; empty for a guest)
- `customer.display_name`
- `customer.order_count` (paid orders, `CustomerStats`)
- `customer.total_spent` (money)
- block `customer.reset_password_button`: a button to WooCommerce's lost-password page with a new key (`get_password_reset_key()`). The key is made only when a run sends, never in Preview or Send test (link `#`). For a guest the block is empty. It also covers YayWholesale's set-password link (its plan, O2).

### 4. Shortcodes become merge tags on copy (F)
When `start_from()` copies a design, it replaces YayMail's customer and site shortcodes with locked chips (`<span class="yaymatik-tag">{{ … }}</span>`):

| Shortcode | Merge tag |
|---|---|
| `[yaymail_customer_first_name]` | `{{ customer.first_name }}` |
| `[yaymail_customer_last_name]` | `{{ customer.last_name }}` |
| `[yaymail_customer_name]` | `{{ customer.full_name }}` |
| `[yaymail_user_email]` | `{{ customer.email }}` |
| `[yaymail_customer_username]` | `{{ customer.username }}` |
| `[yaymail_site_name]` | `{{ site.name }}` |
| `[yaymail_site_url]` | `{{ site.url }}` |

Order shortcodes stay as they are: YayMail fills them from the run's order. The exact shortcode names are checked against `CommonShortcodes` while developing. A shortcode with no counterpart stays as it is.

### 5. Variables insert where the cursor is (C)
- Reproduce first, then fix the confirmed cause:
  - (1) keep `handleOnChange` and the buttons behind refs, so the init effect runs once per editor;
  - (2) skip `setContent()` when the only difference is the chips' `contenteditable`.
- Remember the selection (`editor.selection.getBookmark()` on `NodeChange` and `blur`) and restore it before `insertContent`. This applies to both the YayMatik and the Shortcode menus.

### 6. Activate asks about the hand-over (D)
- In the editor, Activate saves first (as it does now), then **re-fetches the workflow**, and only then opens `ActivateDialog`. The overlaps then come from the graph being activated.
- A hand-over held from before is shown in the dialog as checked (`handedOver && overlaps`), so the owner sees it every time and can uncheck it. Unchecking it sends the feature off the list (`handOver` excludes it, and Activate gives it back in the same write).

## Checkpoints
1. **YayMatik core** — Risk: 2 — `group` in `init`; `open_on` editor key (`Declaration`, `ExtensionEmailAction`/catalog, `EditorFrame`); the 5 customer variables; the Activate dialog (re-fetch, held hand-overs shown and able to be given back); spec §5.6, changelog, stubs, surface snapshot, `./run.sh meta-fixture`. Tests: Vitest for groups and numbering, for `open_on` and for the dialog; PHPUnit for the new fields and the reset block (no key in preview, empty for a guest).
2. **YayMail** — Risk: 2 — `use_design` toggle and field order; `open_on`; `build_email()` and `validate()` honour the toggle; grouped variable menu; cursor fix; shortcode → merge tag on copy; sync to YayMagic. Tests: customizer Vitest for the menu and the insert position; PHP for the copy transform and the old-workflow fallback. Browser: `/wcheck` on the full flow (toggle → Start from → editor opens with chips → insert variables mid-line → Activate shows the hand-over → one email).

## Out of Scope
- Order shortcodes → merge tags (decision 14a).
- YayWholesale's or YayLoyalty's own YayMail shortcodes.
- Merge tags inside YayMail's subject or heading elements beyond what YayMail already does.
- Changing core Send email's UI.

## Decisions
- 11: design is opt-in behind a toggle; choosing Start from opens the editor and copies with merge tags (user's UI).
- 12: groups: static data by its label; trigger facts by the trigger's label; step outputs by the step's label, numbered when two steps share one.
- 13a: username, display name, order count, total spent and a reset-password button.
- 14a: only customer and site shortcodes become merge tags.
- 15a: a held hand-over shows in the Activate dialog, checked.
- 16: branches below; YayMail in its own worktree.

## Meta
- Target branch: `feature/ecosystem-yaymail-editor-fixes` (YayMatik)
- Base branch: develop
- YayMail: worktree on `feat/yaymatik-editor-fixes` off `dev`; the main checkout (`production`, with an uncommitted `AddonWpMailController.php`) is not touched
