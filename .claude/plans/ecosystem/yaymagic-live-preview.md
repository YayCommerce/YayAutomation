# Plan: YayMagic live preview, tags checked against variables, mangled tags read

## Goal
The fake YayMagic editor shows its unsaved design as the email would send and lists unknown tags (D31); an action's `validate` gets the step's variable paths, so Activate refuses a design with an unknown tag (D32); the tag engine reads tags a rich-text editor mangled (D36).

## Approach
- **Live preview (D31).** postMessage v1 gains iframe → core `preview` (`subject?`, `html`) and core → iframe `preview` (`subject`, `html` as sent, `issues` for unknown tags, `sample`). `useEditorChannel` reads it; `EditorFrame` calls the existing `workflows/{id}/preview` route with an optional `design` override. `EmailPreview` uses the override in place of `build`'s result, then merge tags, footer, wrap and inline styles as usual. Rendered for preview only, never stored. `docs/extension-api.md` §5.6 gets the rows.
- **Variables in `validate` (D32).** `validate( $config, $available, $variables )`: the paths usable at this step (`Validator::variables()`), at save / Activate and at run time. API 1.1.0 is unreleased: in its changelog, no bump.
- **Mangled tags (D36).** `Template::parse` cleans a tag's body before reading it: decodes `&quot;`, `&#39;`, `&nbsp;`, strips inline HTML tags. Same in `steps/core/template.ts`, with parity tests.
- **Fake editor.** A preview pane (iframe `srcdoc` of the reply, refreshed 400 ms after typing stops) with the issues list. The fake's `validate` refuses a tag that isn't a variable here. README updated.

## Checkpoints
1. Preview message, override, `validate` variables, tag cleanup, fake editor — Risk: 2 — PHPUnit for the tag cleanup, the override and `validate`'s variables; Vitest for the channel and `template.ts`; `/wcheck`: type in the fake editor, the preview updates, an unknown tag is listed; Activate refuses the saved design with it.

## Out of Scope
- The starter pack (`INTEGRATION.md`, `bridge.ts`): copy-scaffolds.
- Find coupon (D33): V11.

## Decisions
Confirmed: D31, D32, D36.
- P2.1 A previewed design is always wrapped, as both design plugins' `build` does; no `wrap` in the message — confirmed
- P2.2 With a design override, Preview skips the step's settings and `validate` checks (an unsaved new design has no id); unknown tags come back in `issues`, not as an error — confirmed
- P2.3 The run-time check gets the variables too: a design edited after Activate with an unknown tag fails the step ("Invalid settings: …") rather than sending a blank — confirmed
- P2.4 Mangled-tag cleanup in both PHP `Template` and TS `template.ts` — confirmed
- P2.5 Fake editor preview: iframe `srcdoc`, 400 ms after typing stops, issues as a list — confirmed
- P2.6 Curly quotes (“ ”) inside a tag aren't cleaned: no tested editor puts them there — confirmed
- P2.7 The variable list isn't cached per check: it costs only on very large workflows — confirmed
- P2.8 Push to #58 once the `/wcheck` passes — confirmed

## Meta
- Target branch: review/a-1
- Base branch: develop
