import type { DueSetting, DueWhen } from '@yaymatik/types';
import { __, _n, sprintf } from '@wordpress/i18n';

const MAX_DUE_DAYS = 365;

/** A timing a run can start on, or null. Mirrors PHP `GraphSchema::due()` and `DueTiming::of()`. */
export function dueTiming(due: DueSetting | undefined, offered: DueWhen[]): DueSetting | null {
  if (!due || !offered.includes(due.when)) return null;
  if (due.when === 'on') return { when: 'on' };
  const days = due.days;
  return typeof days === 'number' && Number.isInteger(days) && days >= 1 && days <= MAX_DUE_DAYS
    ? { when: due.when, days }
    : null;
}

/** "3 days before", "On the day", "1 day after": a timing's choice, for `days`. */
export function dueChoiceLabel(when: DueWhen, days: number): string {
  if (when === 'on') return __('On the day', 'yaymatik-automation-for-woocommerce');
  return when === 'before'
    ? _n('day before', 'days before', days, 'yaymatik-automation-for-woocommerce')
    : _n('day after', 'days after', days, 'yaymatik-automation-for-woocommerce');
}

/** The card's line: "3 days before Reward expiry", ", every year" for a yearly date; null until the timing is set. */
export function dueSummary(
  due: DueSetting | undefined,
  meta: { label: string; type?: string; when: DueWhen[] },
): string | null {
  const timing = dueTiming(due, meta.when);
  if (!timing) return null;
  const yearly = meta.type === 'yearly';
  if (timing.when === 'on') {
    return yearly
      ? /* translators: %s: what is due, e.g. "Birthday" */
        sprintf(__('On the day of %s, every year', 'yaymatik-automation-for-woocommerce'), meta.label)
      : /* translators: %s: what is due, e.g. "Reward expiry" */
        sprintf(__('On the day of %s', 'yaymatik-automation-for-woocommerce'), meta.label);
  }
  const days = timing.days!;
  if (yearly) {
    return timing.when === 'before'
      ? sprintf(
          /* translators: 1: number of days, 2: what is due, e.g. "Birthday" */
          _n(
            '%1$d day before %2$s, every year',
            '%1$d days before %2$s, every year',
            days,
            'yaymatik-automation-for-woocommerce',
          ),
          days,
          meta.label,
        )
      : sprintf(
          /* translators: 1: number of days, 2: what is due, e.g. "Birthday" */
          _n(
            '%1$d day after %2$s, every year',
            '%1$d days after %2$s, every year',
            days,
            'yaymatik-automation-for-woocommerce',
          ),
          days,
          meta.label,
        );
  }
  return timing.when === 'before'
    ? sprintf(
        /* translators: 1: number of days, 2: what is due, e.g. "Reward expiry" */
        _n('%1$d day before %2$s', '%1$d days before %2$s', days, 'yaymatik-automation-for-woocommerce'),
        days,
        meta.label,
      )
    : sprintf(
        /* translators: 1: number of days, 2: what is due, e.g. "Reward expiry" */
        _n('%1$d day after %2$s', '%1$d days after %2$s', days, 'yaymatik-automation-for-woocommerce'),
        days,
        meta.label,
      );
}
