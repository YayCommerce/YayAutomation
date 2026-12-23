import { describe, expect, it } from 'vitest';

import { facts, normalize } from './schema';

describe('webhook received', () => {
  it('keeps valid learned fields once, as PHP LearnedFields::sanitize() does', () => {
    const { fields } = normalize({
      fields: [
        { key: 'customer.email', type: 'email', sample: 'mia@example.com' },
        { key: 'customer.email', type: 'text', sample: '' },
        { key: 'has space', type: 'text', sample: '' },
        { key: 'points', type: 'weird', sample: 250 },
        'junk',
      ],
    });
    expect(fields).toEqual([
      { key: 'customer.email', type: 'email', sample: 'mia@example.com' },
      { key: 'points', type: 'text', sample: '250' },
    ]);
  });

  it('makes each field a typed trigger fact', () => {
    expect(
      facts({
        fields: [
          { key: 'customer.email', type: 'email', sample: '' },
          { key: 'points', type: 'number', sample: '1' },
          { key: 'vip', type: 'boolean', sample: 'true' },
        ],
      }).map((fact) => [fact.key, fact.type]),
    ).toEqual([
      ['trigger.customer.email', 'string'],
      ['trigger.points', 'number'],
      ['trigger.vip', 'boolean'],
    ]);
  });
});
