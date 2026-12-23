import { describe, expect, it } from 'vitest';

import { steps } from '@/routes/workflows/steps';
import { cleanTags } from '.';

const contact = steps.add_mailchimp_contact!;
const tags = steps.add_mailchimp_tags!;
const audience = { value: 'a1b2c3', label: 'Store customers' };

describe('Mailchimp', () => {
  it('keeps tags as PHP saves them', () => {
    expect(cleanTags([' vip ', 'VIP', '  ', 'x'.repeat(120)])).toEqual(['vip', 'x'.repeat(100)]);
    expect(cleanTags(Array.from({ length: 60 }, (_, i) => `t${i}`))).toHaveLength(50);
  });

  it('starts with the customer’s email and name, no tags and no double opt-in', () => {
    expect(contact.defaults()).toEqual({
      account: null,
      audience: null,
      email: '{{ customer.email }}',
      first_name: '{{ customer.first_name }}',
      last_name: '{{ customer.last_name }}',
      tags: [],
      double_opt_in: false,
    });
  });

  it('needs an account, then an audience; tags only to add tags', () => {
    expect(contact.firstIssue(contact.normalize({}))?.field).toBe('account');
    expect(contact.firstIssue(contact.normalize({ account: 7 }))?.field).toBe('audience');
    expect(contact.firstIssue(contact.normalize({ account: 7, audience }))).toBeNull();
    expect(tags.firstIssue(tags.normalize({ account: 7, audience }))?.field).toBe('tags');
    expect(tags.firstIssue(tags.normalize({ account: 7, audience, tags: ['vip'] }))).toBeNull();
  });
});
