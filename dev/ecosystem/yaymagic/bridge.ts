/**
 * YayMatik's postMessage schema v1, from inside an editor page it opened (docs/extension-api.md §5.6).
 * Copy into the editor's React app. It checks each message as YayMatik does: this origin, from
 * `window.parent`, `source` and `version`, this page's channel.
 */
import { useCallback, useEffect, useRef, useState } from 'react';

const SOURCE = 'yaymatik-editor';
const VERSION = 1;

export interface YayMatikVariable {
  /** Insert as `{{ path }}`, one atomic token: a rich-text editor must not split or restyle it. */
  path: string;
  label: string;
  type: string;
}

export interface YayMatikInit {
  /** The step's current value (`''` when none), e.g. the design id. */
  value: string | number;
  /** The step's unsaved settings; `config.subject` is the subject (it stays in YayMatik's panel). */
  config: Record<string, unknown>;
  /** What to render your own blocks with in a preview. */
  sample: { orderId: number | null; userId: number | null };
  locale: string;
  variables: YayMatikVariable[];
}

export interface YayMatikPreview {
  subject: string;
  /** The whole email as YayMatik would send it: show it in an `<iframe srcdoc>`. */
  html: string;
  /** One message per tag YayMatik can't read at this step. */
  issues: string[];
  /** Made-up values: the store has no order or customer to show. */
  sample: boolean;
}

/** Null when the page wasn't opened by YayMatik: no channel in its URL. */
const channel = () => new URLSearchParams(window.location.search).get('yaymatik_channel');

/**
 * The page's side of the channel: posts `ready` once, keeps `init` and the latest `preview` reply,
 * and sends the rest. Send `save` only after the design is stored.
 */
export function useYayMatikBridge() {
  const [init, setInit] = useState<YayMatikInit | null>(null);
  const [preview, setPreview] = useState<YayMatikPreview | null>(null);
  const id = useRef(channel());

  const send = useCallback((type: string, payload: Record<string, unknown> = {}) => {
    if (!id.current) return;
    window.parent.postMessage(
      {
        source: SOURCE,
        version: VERSION,
        channel: id.current,
        type,
        ...payload,
      },
      window.location.origin,
    );
  }, []);

  useEffect(() => {
    const listen = (event: MessageEvent) => {
      const data = event.data as Record<string, unknown> | null;
      if (
        event.origin !== window.location.origin ||
        event.source !== window.parent ||
        typeof data !== 'object' ||
        data === null ||
        data.source !== SOURCE ||
        data.version !== VERSION ||
        data.channel !== id.current
      ) {
        return;
      }
      if (data.type === 'init') setInit(data as unknown as YayMatikInit);
      if (data.type === 'preview') setPreview(data as unknown as YayMatikPreview);
    };
    window.addEventListener('message', listen);
    send('ready');
    return () => window.removeEventListener('message', listen);
  }, [send]);

  return {
    /** Opened by YayMatik: show its variables, hide your own Save-and-leave flow. */
    embedded: id.current !== null,
    init,
    preview,
    /** After each edit: YayMatik asks before closing while `dirty`. */
    change: (value: string | number, dirty: boolean) => send('change', { value, dirty }),
    /** The stored design: `value` (≤ 191 characters) goes into the step, `label` shows in its panel. */
    save: (value: string | number, label?: string) => send('save', { value, label }),
    cancel: () => send('cancel'),
    /** Shown in the modal's header. */
    error: (message: string) => send('error', { message }),
    /** The unsaved design, your blocks rendered on `init.sample`; debounce it. YayMatik replies to the latest only. */
    requestPreview: (html: string, subject?: string) => send('preview', { html, subject }),
  };
}
