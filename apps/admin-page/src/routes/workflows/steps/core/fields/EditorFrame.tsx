import { useContext, useEffect, useRef, useState } from 'react';
import type { EmailPreview, StepId } from '@yaymatik/types';
import { Copy, Info, Paintbrush, X } from 'lucide-react';
import { __, sprintf } from '@wordpress/i18n';

import {
  AlertDialog,
  AlertDialogAction,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Button, LoadingButton } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogTitle } from '@/components/ui/dialog';
import { toast } from '@/components/ui/sonner';
import type { Config } from '../types';
import { visibleFields } from './catalogSchema';
import { useEditorTools, type EditorDesign } from './editorTools';
import { editorVariableGroups } from './editorVariables';
import { useEditorChannel, type EditorSend } from './useEditorChannel';
import { VariableScopeContext } from './variableScope';

/** A per-open channel id. Not `crypto.randomUUID()`: it's undefined on non-HTTPS WP sites. */
const newChannel = () =>
  Array.from(crypto.getRandomValues(new Uint8Array(16)), (byte) => byte.toString(16).padStart(2, '0')).join('');

/** The plugin's URL with `yaymatik_embed=1&yaymatik_channel=…` in its query, before any `#`. */
export const embedUrl = (url: string, channel: string) => {
  const embedded = new URL(url, window.location.href);
  embedded.searchParams.set('yaymatik_embed', '1');
  embedded.searchParams.set('yaymatik_channel', channel);
  return embedded.toString();
};

/** A saved value the select doesn't list yet (a design made in the editor) joins its options for this page load. */
const remember = (stepId: string, field: string, value: string | number, label?: string) => {
  const meta = window.yayMatikMeta.automation.steps[stepId as StepId]?.fields.find((f) => f.key === field);
  if (meta?.type !== 'select' || !meta.options) return;
  const option = meta.options.find((o) => o.value === String(value));
  if (option) option.label = label ?? option.label;
  else meta.options.push({ value: String(value), label: label ?? String(value) });
};

/** Whether the setting may be put back to this value: blank, or one of its options. */
const accepts = (stepId: string, field: string, value: string) => {
  const meta = window.yayMatikMeta.automation.steps[stepId as StepId]?.fields.find((f) => f.key === field);
  return value === '' || (meta?.options?.some((option) => option.value === value) ?? false);
};

/** Whether the step shows the setting the editor fills: a hidden one isn't used, so there's nothing to design. */
const showsField = (stepId: string, field: string, config: Config) => {
  const fields = window.yayMatikMeta.automation.steps[stepId as StepId]?.fields ?? [];
  const meta = fields.find((f) => f.key === field);
  return !meta || visibleFields(fields, config).includes(meta);
};

interface Opened {
  url: string;
  channel: string;
  sample: { orderId: number | null; userId: number | null };
}

/**
 * Under another plugin's step form: its editor button and the note that designs aren't versioned (§5.6). `openOn`:
 * the setting whose change to a value opens the editor by itself, what a new design is copied from. The form shows it
 * while there's no design, or while `copying`. Not drawn while the editor's own setting is hidden.
 */
export function editorFooter(
  stepId: string,
  editor: { field: string; button: string; openOn?: string },
  title: string,
) {
  return function EditorFooter({
    config,
    copying = false,
    onCopying,
  }: {
    config: Config;
    copying?: boolean;
    onCopying?: (copying: boolean) => void;
  }) {
    const tools = useEditorTools();
    const scope = useContext(VariableScopeContext);
    const { variables } = scope;
    const [opened, setOpened] = useState<Opened | null>(null);
    const [opening, setOpening] = useState(false);
    // The latest open(), for the effect: it's redefined each render.
    const openLatest = useRef<() => void>(() => undefined);
    const watched = editor.openOn ? config[editor.openOn] : undefined;
    const lastWatched = useRef(watched);
    useEffect(() => {
      const changed = watched !== lastWatched.current;
      lastWatched.current = watched;
      if (changed && watched !== undefined && watched !== null && watched !== '') openLatest.current();
    }, [watched]);
    if (!tools || !showsField(stepId, editor.field, config)) return null;

    const open = async () => {
      if (opening || opened) return;
      setOpening(true);
      try {
        const target = await tools.open();
        setOpened({ ...target, channel: newChannel() });
      } catch (error) {
        toast.error(error instanceof Error ? error.message : String(error));
      } finally {
        setOpening(false);
      }
    };

    openLatest.current = () => void open();
    const groups = editorVariableGroups(variables, scope);
    const value = config[editor.field] ?? '';
    const source = editor.openOn ? String(config[editor.openOn] ?? '') : '';
    const isBlankStart = !!editor.openOn && value === '' && source === '';
    const copiedFrom =
      value !== '' && !copying && source !== ''
        ? window.yayMatikMeta.automation.steps[stepId as StepId]?.fields
            .find((f) => f.key === editor.openOn)
            ?.options?.find((option) => option.value === source)?.label
        : undefined;

    return (
      // With the form's own gap-2 above any footer: gap-4 under the last setting.
      <div className="mt-2 flex flex-col gap-2">
        {copiedFrom && (
          <p className="text-muted-foreground text-xs/normal">
            {/* translators: %s: what the design was copied from, e.g. an email's name */}
            {sprintf(__('Copied from: %s', 'yaymatik-automation-for-woocommerce'), copiedFrom)}
          </p>
        )}
        <div className="flex flex-wrap gap-2">
          {copying ? (
            <Button variant="outline" size="sm" onClick={() => onCopying?.(false)}>
              {__('Keep the current design', 'yaymatik-automation-for-woocommerce')}
            </Button>
          ) : (
            <LoadingButton variant="outline" size="sm" loading={opening} onClick={open}>
              <Paintbrush />
              {isBlankStart ? __('Start with a blank design', 'yaymatik-automation-for-woocommerce') : editor.button}
            </LoadingButton>
          )}
          {editor.openOn && value !== '' && !copying && (
            <Button variant="outline" size="sm" onClick={() => onCopying?.(true)}>
              <Copy />
              {__('Copy from another email', 'yaymatik-automation-for-woocommerce')}
            </Button>
          )}
        </div>
        <p className="text-muted-foreground flex items-center gap-1.5 text-xs/normal">
          <Info className="size-3.5 shrink-0" aria-hidden />
          {__('Design changes apply to live emails at once.', 'yaymatik-automation-for-woocommerce')}
        </p>
        {opened && (
          <EditorFrame
            title={title}
            opened={opened}
            init={{
              value,
              config,
              sample: opened.sample,
              locale: document.documentElement.lang || 'en-US',
              variables: variables.map((variable) => ({
                path: variable.key,
                label: variable.label,
                type: variable.type,
                group: groups.get(variable.key) ?? '',
              })),
            }}
            onSave={(value, saved) => {
              remember(stepId, editor.field, value, saved);
              setOpened(null);
              tools.save(editor.field, value);
            }}
            onPreview={tools.preview}
            onRestore={(value) => {
              if (!editor.openOn || !accepts(stepId, editor.openOn, value)) return;
              // Not a choice of the owner's: it mustn't open the editor again.
              lastWatched.current = value;
              tools.save(editor.openOn, value);
            }}
            onClose={() => {
              setOpened(null);
              onCopying?.(false);
            }}
          />
        )}
      </div>
    );
  };
}

/** The plugin's page over the editor; asks before closing with unsaved changes. */
export function EditorFrame({
  title,
  opened,
  init,
  onSave,
  onPreview,
  onRestore,
  onClose,
}: {
  title: string;
  opened: Opened;
  init: Record<string, unknown>;
  onSave: (value: string | number, label?: string) => void;
  onPreview: (design: EditorDesign) => Promise<EmailPreview>;
  /** Puts the `open_on` setting back as it was before the owner's last choice. */
  onRestore?: (value: string) => void;
  onClose: () => void;
}) {
  const frame = useRef<HTMLIFrameElement>(null);
  const previews = useRef(0);
  const [dirty, setDirty] = useState(false);
  const [error, setError] = useState('');
  const [confirming, setConfirming] = useState(false);
  // The `open_on` value to put back when it closes now: the editor is still asking about the new one.
  const restore = useRef<string | undefined>(undefined);
  const close = () => {
    if (dirty) return setConfirming(true);
    if (restore.current !== undefined) onRestore?.(restore.current);
    onClose();
  };

  // Only the latest request's reply is sent: an earlier one may come back after it.
  const preview = async (design: EditorDesign, send: EditorSend) => {
    const request = ++previews.current;
    const reply = await onPreview(design).then(
      (email) => ({ subject: email.subject, html: email.html, issues: email.issues ?? [], sample: email.sample }),
      (failure: unknown) => ({
        subject: '',
        html: '',
        issues: [failure instanceof Error ? failure.message : String(failure)],
        sample: false,
      }),
    );
    if (request === previews.current) send('preview', reply);
  };

  useEditorChannel(frame, opened.channel, init, (message, send) => {
    if (message.type === 'change') {
      setDirty(message.dirty);
      restore.current = message.openOnValue;
      setError('');
    } else if (message.type === 'save') onSave(message.value, message.label);
    else if (message.type === 'cancel') {
      if (message.openOnValue !== undefined) {
        restore.current = undefined;
        onRestore?.(message.openOnValue);
      }
      close();
    } else if (message.type === 'preview') void preview(message, send);
    else setError(message.message);
  });

  return (
    <Dialog open onOpenChange={(open) => !open && close()}>
      {/* `nokey`: keys pressed in here mustn't reach ReactFlow's delete-selected-step shortcut. */}
      <DialogContent className="nokey inset-4 flex size-auto max-w-none translate-0 flex-col gap-0 overflow-hidden rounded-xl border-0 p-0 shadow-[0_24px_64px_rgb(0_0_0/0.25)] *:data-[slot=dialog-close]:hidden sm:max-w-none">
        <div className="flex items-center justify-between gap-4 border-b px-5 py-3">
          <div className="flex min-w-0 items-center gap-3">
            <DialogTitle className="shrink-0 text-base font-semibold">{title}</DialogTitle>
            <DialogDescription className={error ? 'text-destructive truncate text-xs' : 'sr-only'}>
              {error || __('Save in the editor to use the design in this step.', 'yaymatik-automation-for-woocommerce')}
            </DialogDescription>
          </div>
          <Button
            variant="ghost"
            size="icon-sm"
            aria-label={__('Close', 'yaymatik-automation-for-woocommerce')}
            onClick={close}
          >
            <X />
          </Button>
        </div>
        {/* No `sandbox`: the plugin's own admin page on this site (same origin). */}
        <iframe ref={frame} title={title} src={embedUrl(opened.url, opened.channel)} className="min-h-0 flex-1" />
        <AlertDialog open={confirming} onOpenChange={setConfirming}>
          <AlertDialogContent>
            <AlertDialogHeader>
              <AlertDialogTitle>{__('Discard your changes?', 'yaymatik-automation-for-woocommerce')}</AlertDialogTitle>
              <AlertDialogDescription>
                {__(
                  'The editor has changes you haven’t saved. Close it anyway?',
                  'yaymatik-automation-for-woocommerce',
                )}
              </AlertDialogDescription>
            </AlertDialogHeader>
            <AlertDialogFooter>
              <AlertDialogCancel>{__('Keep editing', 'yaymatik-automation-for-woocommerce')}</AlertDialogCancel>
              <AlertDialogAction onClick={onClose}>
                {__('Discard', 'yaymatik-automation-for-woocommerce')}
              </AlertDialogAction>
            </AlertDialogFooter>
          </AlertDialogContent>
        </AlertDialog>
      </DialogContent>
    </Dialog>
  );
}
