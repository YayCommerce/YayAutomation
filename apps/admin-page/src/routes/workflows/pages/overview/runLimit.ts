import type { RunLimit } from '@yaymatik/types';
import { __, sprintf } from '@wordpress/i18n';

export const RUN_LIMIT_MAX = 100000;

/** Empty = no limit; otherwise a whole number from 1 to 100,000. */
export function parseLimit(text: string): { value: number | null } | { error: string } {
  const trimmed = text.trim();
  if (trimmed === '') {
    return { value: null };
  }
  const value = Number(trimmed);
  if (!/^\d+$/.test(trimmed) || value < 1 || value > RUN_LIMIT_MAX) {
    return {
      error: __('Enter a whole number from 1 to 100,000, or leave it empty.', 'yaymatik-automation-for-woocommerce'),
    };
  }
  return { value };
}

/** "100 per hour, 500 per day"; null without a limit. */
export function limitText({ perHour, perDay }: RunLimit): string | null {
  const parts: string[] = [];
  if (perHour !== null) {
    /* translators: %s: number of runs */
    parts.push(sprintf(__('%s per hour', 'yaymatik-automation-for-woocommerce'), perHour.toLocaleString()));
  }
  if (perDay !== null) {
    /* translators: %s: number of runs */
    parts.push(sprintf(__('%s per day', 'yaymatik-automation-for-woocommerce'), perDay.toLocaleString()));
  }
  return parts.length ? parts.join(', ') : null;
}
