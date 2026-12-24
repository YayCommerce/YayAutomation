import { useEffect, useRef, type RefObject } from 'react';
import { __ } from '@wordpress/i18n';

/** Version 1 of the postMessage schema between the step panel and a plugin's iframe editor. */
export const EDITOR_SOURCE = 'yaymatik-editor';
export const EDITOR_VERSION = 1;
/** A value the step keeps: it fits a 191-character column. */
export const MAX_VALUE_LENGTH = 191;

/** What an editor page may send; any other `type` is ignored. */
export type EditorMessage =
  | { type: 'ready' }
  | { type: 'change'; value: unknown; dirty: boolean; openOnValue?: string }
  | { type: 'save'; value: string | number; label?: string }
  | { type: 'cancel'; openOnValue?: string }
  | { type: 'error'; message: string }
  | { type: 'preview'; subject?: string; html: string };

/** The message from this iframe, origin, channel and version, else null; an unusable `save` value reads as an `error`. */
export function readEditorMessage(
  event: Pick<MessageEvent, 'origin' | 'source' | 'data'>,
  frame: Window | null | undefined,
  channel: string,
): EditorMessage | null {
  const data = event.data as Record<string, unknown> | null;
  if (
    event.origin !== window.location.origin ||
    !frame ||
    event.source !== frame ||
    typeof data !== 'object' ||
    data === null ||
    data.source !== EDITOR_SOURCE ||
    data.version !== EDITOR_VERSION ||
    data.channel !== channel
  ) {
    return null;
  }
  const openOnValue = typeof data.open_on_value === 'string' ? { openOnValue: data.open_on_value } : {};
  switch (data.type) {
    case 'ready':
      return { type: 'ready' };
    case 'cancel':
      return { type: 'cancel', ...openOnValue };
    case 'change':
      return { type: 'change', value: data.value, dirty: data.dirty === true, ...openOnValue };
    case 'save': {
      const { value } = data;
      const fits =
        (typeof value === 'string' || (typeof value === 'number' && Number.isFinite(value))) &&
        String(value).length <= MAX_VALUE_LENGTH;
      if (!fits)
        return {
          type: 'error',
          message: __('The editor sent a value that can’t be saved.', 'yaymatik-automation-for-woocommerce'),
        };
      return { type: 'save', value, ...(typeof data.label === 'string' ? { label: data.label } : {}) };
    }
    case 'error':
      return { type: 'error', message: typeof data.message === 'string' ? data.message : '' };
    case 'preview':
      if (typeof data.html !== 'string') return null;
      return {
        type: 'preview',
        html: data.html,
        ...(typeof data.subject === 'string' ? { subject: data.subject } : {}),
      };
    default:
      return null;
  }
}

/** Posts one of core's messages to the iframe, on its channel and to this origin only. */
export type EditorSend = (type: string, payload: Record<string, unknown>) => void;

/** The iframe's messages on `channel`: `ready` is answered with `init`, the rest go to `onMessage` with a sender for replies. */
export function useEditorChannel(
  frame: RefObject<HTMLIFrameElement | null>,
  channel: string,
  init: Record<string, unknown>,
  onMessage: (message: Exclude<EditorMessage, { type: 'ready' }>, send: EditorSend) => void,
) {
  // The latest values, so the listener isn't re-added on every render.
  const latest = useRef({ init, onMessage });
  useEffect(() => {
    latest.current = { init, onMessage };
  });

  useEffect(() => {
    const listen = (event: MessageEvent) => {
      const target = frame.current?.contentWindow;
      const message = readEditorMessage(event, target, channel);
      if (!message) return;
      if (message.type !== 'ready') {
        latest.current.onMessage(message, (type, payload) =>
          post(frame.current?.contentWindow, channel, type, payload),
        );
        return;
      }
      post(target, channel, 'init', latest.current.init);
    };
    window.addEventListener('message', listen);
    return () => window.removeEventListener('message', listen);
  }, [frame, channel]);
}

function post(target: Window | null | undefined, channel: string, type: string, payload: Record<string, unknown>) {
  target?.postMessage(
    { source: EDITOR_SOURCE, version: EDITOR_VERSION, channel, type, ...payload },
    window.location.origin,
  );
}
