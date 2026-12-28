import { describe, expect, it } from 'vitest';

import { steps } from '@/routes/workflows/steps';

const contact = steps.add_brevo_contact!;

describe('Brevo', () => {
  it('starts with the customer’s email and name', () => {
    expect(contact.defaults()).toEqual({
      account: null,
      list: null,
      email: '{{ customer.email }}',
      first_name: '{{ customer.first_name }}',
      last_name: '{{ customer.last_name }}',
    });
  });

  it('needs an account, then a list', () => {
    expect(contact.firstIssue(contact.normalize({}))?.field).toBe('account');
    expect(contact.firstIssue(contact.normalize({ account: 7 }))?.field).toBe('list');
    expect(contact.firstIssue(contact.normalize({ account: 7, list: { value: '12', label: 'Customers' } }))).toBeNull();
  });
});
