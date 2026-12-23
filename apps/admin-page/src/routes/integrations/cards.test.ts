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
  steps: 0,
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
  steps: 1,
});

describe('appCards', () => {
  it('puts what needs attention first, then what is in use, then the rest, then what is off or locked', () => {
    const cards = appCards({
      apps: [
        app('locked', { pro: true }),
        app('fresh'),
        app('used', { accounts: 2 }),
        app('moved', { accounts: 1, reenter: 1 }),
      ],
      plugins: [plugin('off', false), plugin('on', true)],
    });

    expect(cards.map((card) => card.id)).toEqual(['moved', 'on', 'used', 'fresh', 'locked', 'off']);
    expect(cards.map((card) => card.action)).toEqual(['manage', undefined, 'manage', 'connect', undefined, 'activate']);
  });
});
