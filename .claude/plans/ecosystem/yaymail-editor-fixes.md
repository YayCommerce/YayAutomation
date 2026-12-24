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
- **Changing Start from when the step already has a design asks first:** "Replace your design with a copy of “X”? Your changes to it are lost." Cancel puts the old value back. Only a confirmed change copies again.
- No fallback for workflows saved before `use_design`: YayMatik hasn't shipped, so none exist outside dev sites (decision 22).

### 2. Variable groups (A)
- Core adds `group` to each variable in `init` (spec §5.6, additive; the plugin may ignore it):
  - **Static data** (customer, order, site, cart, …) → the data item's label, the same as Insert variable. Relations keep their section, for example "Order › Customer".
  - **Trigger facts** (`trigger.*`) → the trigger's label, for example "Wholesale request approved".
  - **Step outputs** (`steps.<id>.*`) → the step's label, for example "Generate coupon". When two steps share a label, they get a number in graph order, for example "Condition 1" and "Condition 2".
  - **Loop item** → "Loop item".
- YayMail builds one submenu per group, in the order core sends them, like its Shortcode menu.

### 3. New variables (B)
Core data fields, so they work in every email field, not only in YayMail:
- `customer.username` (`user_login`; empty for a guest)
- `customer.display_name` (empty for a guest)
- block `site.reset_password_button`: an `EmailButton` to WooCommerce's Lost password page (`wc_lostpassword_url()`), next to `site.account_button`. It makes no key: the reader enters their email there. It also covers YayWholesale's set-password link (its plan, O2a).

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

- A shortcode is replaced only when its merge tag is a variable at this step. Core adds `variables` (the step's variable paths) to the `context` that `editor.url` gets (spec §5.6, additive). Otherwise the shortcode stays, so a copy never blocks Activate with "isn't a variable at this step".
- In text, the tag becomes a chip. Inside an HTML attribute (`href`, `src`, …) or a non-HTML element setting, it becomes a plain `{{ … }}`.
- Order shortcodes stay as they are: YayMail fills them from the run's order. The exact shortcode names are checked against `CommonShortcodes` while developing. A shortcode with no counterpart stays as it is.

### 5. Variables insert where the cursor is (C)
- Reproduce first, then fix the confirmed cause:
  - (1) keep `handleOnChange` and the buttons behind refs, so the init effect runs once per editor;
  - (2) skip `setContent()` when the only difference is the chips' `contenteditable`.
- Remember the selection (`editor.selection.getBookmark()` on `NodeChange` and `blur`) and restore it before `insertContent`. This applies to both the YayMatik and the Shortcode menus.

### 6. Activate asks about the hand-over (D)
- In the editor, Activate saves first (as it does now), then **re-fetches the workflow**, and only then opens `ActivateDialog`. The overlaps then come from the graph being activated.
- A hand-over held from before is shown in the dialog as checked (`handedOver && overlaps`), so the owner sees it every time and can uncheck it.
- `POST /workflows/{id}/activate` takes `handOver` (checked: added) and `giveBack` (held ones the owner unchecked: given back), in the same write. A held feature the dialog didn't show keeps its state (the Overview shows it).

## Checkpoints
1. **YayMatik core** — Risk: 2 — `group` in `init`; `open_on` editor key (`Declaration`, catalog, step panel); `variables` in the editor `context`; `customer.username`, `customer.display_name`, `site.reset_password_button`; the Activate dialog (re-fetch, held hand-overs shown), `handOver` + `giveBack`; spec §5.6 and §7.1, one 1.1.0 changelog entry, stubs, surface snapshot, `./run.sh meta-fixture`. Tests: Vitest for groups and numbering, `open_on` and the dialog; PHPUnit for the new fields and for `handOver` (add, give back, both in one write, a non-overlapping held feature kept).
2. **YayMail** — Risk: 2 — `use_design` toggle and field order; `open_on`; confirm before Start from replaces a design; `build_email()` and `validate()` honour the toggle; grouped variable menu; cursor fix; shortcode → merge tag on copy (only available variables; plain tags in attributes); sync to YayMagic. Tests: customizer Vitest for the menu and the insert position; PHP for the copy transform. Browser: `/wcheck` on the full flow (toggle → Start from → editor opens with chips → insert variables mid-line → change Start from asks first → Activate shows the hand-over → one email).

## Out of Scope
- Order shortcodes → merge tags (decision 14a).
- YayWholesale's or YayLoyalty's own YayMail shortcodes.
- Merge tags inside YayMail's subject or heading elements beyond what YayMail already does.
- Changing core Send email's UI.
- `customer.order_count`, `customer.total_spent` (decision 23).

## Decisions
- 11: design is opt-in behind a toggle; choosing Start from opens the editor and copies with merge tags (user's UI).
- 12: groups: static data by its label; trigger facts by the trigger's label; step outputs by the step's label, numbered when two steps share one.
- 13a: username, display name, order count, total spent and a reset-password button.
- 14a: only customer and site shortcodes become merge tags.
- 15a: a held hand-over shows in the Activate dialog, checked.
- 16: branches below; YayMail in its own worktree.
- 17: the reset-password button only links to WooCommerce's Lost password page, so it is a `site` block with no key and no per-customer risk.
- 18: changing Start from over an existing design asks before it replaces it.
- 19: a shortcode becomes a merge tag only when that variable exists at the step (core sends `variables` in the editor context); plain tags inside attributes.
- 20: `open_on`, `init.group` and `context.variables` go in one Extension API 1.1.0 changelog entry.
- 21: Activate's `handOver` is the full list of held overlapping features. Revised after review: an explicit `giveBack`, so a stale dialog never gives back a feature it didn't show.
- 22: no fallback for pre-`use_design` workflows: YayMail shipped the step in 4.4.9, but YayMatik hasn't shipped, so no such workflow exists outside dev sites.
- 23: `customer.order_count` and `customer.total_spent` are later work.
- 24: `customer.username` and `customer.display_name` are free (`CustomerData`), revised from Pro by the user. Pro already has `paid_order_count` and `total_spent`.

## Meta
- Target branch: `feature/ecosystem-yaymail-editor-fixes` (YayMatik)
- Base branch: develop
- YayMail: worktree on `feat/yaymatik-editor-fixes` off `dev`; the main checkout (`production`, with an uncommitted `AddonWpMailController.php`) is not touched
