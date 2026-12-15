import { getSettings, gmdateI18n } from '@wordpress/date';

/** 'HH:MM', 00:00–23:59: the stored time of day (Wait until, Interval). */
export const TIME = /^(?:[01]\d|2[0-3]):[0-5]\d$/;

/** A stored 'HH:MM' in the site's time format, e.g. "9:15 am"; anything else as it is. */
export const timeText = (time: unknown) =>
  TIME.test(String(time)) ? gmdateI18n(getSettings().formats.time, `1970-01-01T${time}:00Z`) : String(time ?? '');

const dayLabel = (raw: unknown) =>
  window.yayMatikMeta.automation.steps.interval?.fields
    .find((f) => f.key === 'weekdays')
    ?.options?.find((option) => option.value === String(raw))?.label ?? String(raw);

/** "Mon–Fri", "Mon, Wed, Sat–Sun"; three or more days in a row read as a range. */
export function weekdayText(days: unknown): string {
  const sorted = [...new Set(Array.isArray(days) ? days.map(Number) : [])].filter((d) => d >= 1 && d <= 7).sort();
  const parts: string[] = [];
  for (let i = 0; i < sorted.length;) {
    let end = i;
    while (end + 1 < sorted.length && sorted[end + 1] === sorted[end] + 1) end++;
    const run = sorted.slice(i, end + 1).map(dayLabel);
    parts.push(...(run.length >= 3 ? [`${run[0]}–${run[run.length - 1]}`] : run));
    i = end + 1;
  }
  return parts.join(', ');
}
