import { __, _n, sprintf } from '@wordpress/i18n';

import { defineStep, value } from '../../core/defineStep';
import { timeText, weekdayText } from '../../core/time';
import { normalize, schema, type IntervalConfig } from './schema';

/** "Every 15 minutes", "Every 6 hours", "Every day at 9:00 AM", "Every 3 days at 9:00 AM". */
export function everyText(config: IntervalConfig): string {
  if (config.unit === 'minutes') {
    const count = Number(config.every_minutes);
    /* translators: %d: number of minutes */
    return sprintf(_n('Every %d minute', 'Every %d minutes', count, 'yaymatik-automation-for-woocommerce'), count);
  }
  if (config.unit === 'hours') {
    const count = Number(config.every_hours);
    /* translators: %d: number of hours */
    return sprintf(_n('Every %d hour', 'Every %d hours', count, 'yaymatik-automation-for-woocommerce'), count);
  }
  const count = Number(config.every_days);
  const at = timeText(config.time);
  if (count === 1) {
    /* translators: %s: a time of day, e.g. "9:00 AM" */
    return sprintf(__('Every day at %s', 'yaymatik-automation-for-woocommerce'), at);
  }
  /* translators: 1: number of days, 2: a time of day, e.g. "9:00 AM" */
  return sprintf(__('Every %1$d days at %2$s', 'yaymatik-automation-for-woocommerce'), count, at);
}

/** Form and checks come from includes/Workflow/Triggers/Interval.php `fields()`; the card reads the schedule as a sentence. */
export const intervalStep = defineStep<IntervalConfig>({
  id: 'interval',
  kind: 'trigger',
  schema,
  normalize,
  // PHP's time is blank by default, so a config without a time stays an issue.
  defaults: () => ({
    unit: 'days',
    every_minutes: '15',
    every_hours: '1',
    every_days: '1',
    time: '09:00',
    weekdays: [],
  }),
  summaryValues: {
    unit: (config) => value(everyText(config)),
    weekdays: ({ weekdays }) => value(weekdayText(weekdays) || __('Any day', 'yaymatik-automation-for-woocommerce')),
  },
});
