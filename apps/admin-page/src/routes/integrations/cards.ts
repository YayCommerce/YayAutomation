import { __, _n, sprintf } from '@wordpress/i18n';

import type { AppsResponse } from './api/integrations.api';

export type Kind = 'plugin' | 'service' | 'api';
/** `warn` needs attention, `on` in use, `off` not set up, off or locked. */
export type CardState = 'warn' | 'on' | 'off';

export interface AppCard {
  id: string;
  name: string;
  kind: Kind;
  state: CardState;
  line: string;
  /** An app's lucide icon name; plugins have `logo` / `icon`. */
  appIcon?: string;
  logo?: string;
  icon?: string;
  action?: 'manage' | 'connect' | 'activate' | 'install';
  /** What it does, under its name. */
  about: string;
  /** A Yay plugin this site doesn't have. */
  missing?: boolean;
  /** wordpress.org slug, for Install. */
  slug?: string;
}

/** Needing attention, in use, not set up, then off (a plugin not active), then not installed. */
const rank = (card: AppCard) =>
  card.missing ? 4 : card.action === 'activate' ? 3 : { warn: 0, on: 1, off: 2 }[card.state];

/** WordPress plugins first, then in `rank` order, by name within each. */
export function appCards({ apps, plugins }: AppsResponse): AppCard[] {
  const cards: AppCard[] = [
    ...apps.map((app): AppCard => {
      const base = { id: app.id, name: app.label, kind: app.kind, about: app.description, appIcon: app.icon };
      if (app.reenter)
        return {
          ...base,
          state: 'warn',
          line: sprintf(
            /* translators: %d: number of connections */
            _n('%d key needs updating', '%d keys need updating', app.reenter, 'yaymatik-automation-for-woocommerce'),
            app.reenter,
          ),
          action: 'manage',
        };
      if (app.accounts)
        return {
          ...base,
          state: 'on',
          line: sprintf(
            /* translators: %d: number of connections */
            _n('%d connection', '%d connections', app.accounts, 'yaymatik-automation-for-woocommerce'),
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
      about: plugin.description,
      logo: plugin.logo,
      icon: plugin.icon,
      ...(plugin.installed === false
        ? {
            state: 'off',
            line: __('Not installed', 'yaymatik-automation-for-woocommerce'),
            missing: true,
            ...(plugin.slug ? { action: 'install', slug: plugin.slug } : {}),
          }
        : plugin.active
          ? { state: 'on', line: __('Active', 'yaymatik-automation-for-woocommerce') }
          : {
              state: 'off',
              line: __('Not active', 'yaymatik-automation-for-woocommerce'),
              action: 'activate',
            }),
    })),
  ];
  const first = (card: AppCard) => (card.kind === 'plugin' ? 0 : 1);
  return cards.sort((a, b) => first(a) - first(b) || rank(a) - rank(b) || a.name.localeCompare(b.name));
}
