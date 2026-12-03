# Integrating a design editor with YayMatik

For YayMagic and YayMail: what your plugin changes so YayMatik's step "Send email designed in …" uses your editor and designs. The working example is this folder (`README.md` walks it step by step); the contract is `docs/extension-api.md` §5.5 (email) and §5.6 (iframe editor).

## Adapter callbacks

Replace each method of `YayMagic_YayMatik_Fake_Adapter.php`, same signature:

| Callback | Real adapter |
|---|---|
| `design_options()` | Your designs, id => name, for the step's select |
| `build_email( $config, $step )` | `subject` (from `$config['subject']`), `html` of design `$config['design_id']` rendered with `$step->order()` / `$step->user()` (never globals: a run is a background job), `wrap`. Throw when the design is gone: the step fails |
| `validate( $config, $available, $variables )` | `[ 'design_id' => message ]` when the design has order blocks and `order` isn't in `$available`, or a `{{ path }}` whose path isn't in `$variables`. Runs on save, on Activate and before each run |
| `editor_url( $context )` | Your editor's admin URL for `$context['value']`, on this site |
| `wrap()` (`wp_mail` filter, added by `hook_mail()`) | Don't wrap an email with the `X-YayMatik-Mark` header: YayMatik already wrapped it |

## The embed page

YayMatik opens `editor_url()` in a full-screen modal iframe with `yaymatik_embed=1&yaymatik_channel=…` added.

- Hide your admin chrome when `yaymatik_embed` is set.
- Speak postMessage v1 through `bridge.ts` (`useYayMatikBridge()`): it posts `ready`, receives `init`, and checks every message as YayMatik does.
- Show `init.variables` as your own Insert variable list.

## Tags as atomic tokens

Insert `{{ path }}` from `init.variables` as one token your editor can't split, restyle or autocorrect (a non-editable inline node). YayMatik renders the tags when it sends, after your `build`.

YayMatik also reads a tag your editor mangled: `&quot;`, `&#39;`, `&nbsp;` or inline HTML inside `{{ … }}`. Don't rely on it: a tag split across blocks still breaks. Read tags the same way in `validate` before comparing with `$variables` (the fake's regex doesn't: its body is a plain textarea), or a mangled unknown tag passes.

## Live preview

On each edit (debounced, e.g. 400 ms) and once after `init`, render your blocks on `init.sample` and call `requestPreview( html, init.config.subject )`. YayMatik replies `preview`: the whole email as it would send, `issues` for tags it can't read, `sample` when the values are made up. Show `html` in an `<iframe srcdoc sandbox>`, and the issues beside it. It's rendered for the preview only, never stored.

## Saving

Store the design first, then `save( id, name )`. YayMatik puts the id into the step, shows the name, closes the modal and refreshes its Preview. `change( id, true )` after an edit makes closing ask first; `cancel()` closes.

Designs aren't versioned with the workflow: an edit changes live emails at once. Before deleting a design, check `\YayMatik\Extension\YayMatik::references( '<your step id>', 'design_id' )`. On `yaymatik_workflow_deleted` ( id, graphs ), delete the workflow's designs that it no longer lists, and declare `editor.delete_note` (API 1.2).

## Testing

- PHPUnit for your adapter, as `tests/Unit/Ecosystem/YayMagicEditorTest.php` does for the fake.
- `wp yaymatik extension check` and PHPStan with the stubs (`dev/ecosystem/README.md`, For a product team).
- `./run.sh check-ecosystem --wp-env` with your plugin installed: the email stack's cells send your design from a background run.
- In the browser: add the step, open your editor, insert a variable, watch the preview, type an unknown tag and see it listed, save. Activate refuses the workflow while the design has an unknown tag.
