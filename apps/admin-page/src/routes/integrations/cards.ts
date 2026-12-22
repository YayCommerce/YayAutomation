import { __, _n, sprintf } from '@wordpress/i18n';

import type { AppsResponse } from './api/integrations.api';

export type Kind = 'plugin' | 'service' | 'api';
/** `warn` needs attention, `on` in use, `off` not set up, off or locked. */
export type CardState = 'warn' | 'on' | 'off';

export interface AppCard {
  id: string;
  name: string;
  kind: Kind;
  steps: number;
  state: CardState;
  line: string;
  /** An app's lucide icon name; plugins have `logo` / `icon`. */
  appIcon?: string;
  logo?: string;
  icon?: string;
  action?: 'manage' | 'connect' | 'activate';
  pro?: boolean;
}

/** Needing attention, in use, not set up, then off (a plugin not active, or locked). */
const rank = (card: AppCard) => (card.pro || card.action === 'activate' ? 3 : { warn: 0, on: 1, off: 2 }[card.state]);

/** Every card in `rank` order, by name within each. */
export function appCards({ apps, plugins }: AppsResponse): AppCard[] {
  const cards: AppCard[] = [
    ...apps.map((app): AppCard => {
      const base = { id: app.id, name: app.label, kind: app.kind, steps: app.steps, appIcon: app.icon };
      if (app.pro) return { ...base, state: 'off', line: app.description, pro: true };
      if (app.reenter)
        return {
          ...base,
          state: 'warn',
          line: sprintf(
            /* translators: %d: number of accounts */
            _n(
              '%d account needs its key again',
              '%d accounts need their key again',
              app.reenter,
              'yaymatik-automation-for-woocommerce',
            ),
            app.reenter,
          ),
          action: 'manage',
        };
      if (app.accounts)
        return {
          ...base,
          state: 'on',
          line: sprintf(
            /* translators: %d: number of accounts */
            _n('%d account', '%d accounts', app.accounts, 'yaymatik-automation-for-woocommerce'),
            app.accounts,
          ),
          action: 'manage',
        };
      return { ...base, state: 'off', line: app.secretLabel, action: 'connect' };
    }),
    ...plugins.map((plugin): AppCard => ({
      id: plugin.id,
      name: plugin.label,
      kind: 'plugin',
      steps: plugin.steps,
      logo: plugin.logo,
      icon: plugin.icon,
      ...(plugin.active
        ? { state: 'on', line: __('Active', 'yaymatik-automation-for-woocommerce') }
        : { state: 'off', line: __('Not active', 'yaymatik-automation-for-woocommerce'), action: 'activate' }),
    })),
  ];
  return cards.sort((a, b) => rank(a) - rank(b) || a.name.localeCompare(b.name));
}
