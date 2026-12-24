import { describe, expect, it } from 'vitest';

import type { AppTypeMeta, IntegrationPlugin } from './api/integrations.api';
import { appCards } from './cards';

const app = (id: string, extra: Partial<AppTypeMeta> = {}): AppTypeMeta => ({
  id,
  label: id,
  description: '',
  icon: 'key-round',
  kind: 'api',
  usedIn: '',
  secretLabel: 'API key',
  secretTip: '',
  namePlaceholder: '',
  setup: [],
  fields: [],
  accounts: 0,
  reenter: 0,
  ...extra,
});

const plugin = (id: string, active: boolean): IntegrationPlugin => ({
  id,
  label: id,
  description: '',
  active,
  logo: '',
  icon: '',
});

describe('appCards', () => {
  it('puts plugins first, then what needs attention, what is in use, the rest, what is off, what is not installed', () => {
    const cards = appCards({
      apps: [app('fresh'), app('used', { accounts: 2 }), app('moved', { accounts: 1, reenter: 1 })],
      plugins: [
        { ...plugin('missing', false), installed: false, slug: 'missing' },
        plugin('off', false),
        plugin('on', true),
      ],
    });

    expect(cards.map((card) => card.id)).toEqual(['on', 'off', 'missing', 'moved', 'used', 'fresh']);
    expect(cards.map((card) => card.action)).toEqual([undefined, 'activate', 'install', 'manage', 'manage', 'connect']);
  });
});
