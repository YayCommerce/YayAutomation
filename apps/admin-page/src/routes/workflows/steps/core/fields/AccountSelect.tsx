import { Plus } from 'lucide-react';
import { __ } from '@wordpress/i18n';

import { Select, SelectContent, SelectItem, SelectSeparator, SelectTrigger, SelectValue } from '@/components/ui/select';
import { useAccountsQuery } from '@/routes/integrations/api/integrations.query';

const ADD = 'add';
const NONE = 'none';
const OTHER = 'other';

/**
 * Catalog `account`: the app's saved accounts ("None" first when it isn't required), `other` (a way
 * that needs no account, e.g. "A webhook URL") and "Add account", which opens the app in Integrations in a new tab.
 */
export function AccountSelect({
  app,
  id,
  value,
  onChange,
  optional,
  invalid,
  other,
}: {
  app: string;
  id: string;
  value: unknown;
  onChange: (value: number | null) => void;
  optional: boolean;
  invalid: boolean;
  other?: { label: string; chosen: boolean; onChoose: () => void };
}) {
  const { data: accounts = [] } = useAccountsQuery(app);
  // A value no item matches would leave the trigger blank, without the placeholder.
  const known = accounts.some((account) => account.id === value);
  return (
    <Select
      value={other?.chosen ? OTHER : known ? String(value) : optional && value === null ? NONE : ''}
      onValueChange={(next) => {
        if (next === ADD) window.open(`#/integrations/apps/${app}?add=1`, '_blank');
        else if (next === OTHER) other?.onChoose();
        else onChange(next === NONE ? null : Number(next));
      }}
    >
      <SelectTrigger id={id} className="w-full" aria-invalid={invalid}>
        <SelectValue placeholder={__('Choose an account', 'yaymatik-automation-for-woocommerce')} />
      </SelectTrigger>
      <SelectContent>
        {optional && <SelectItem value={NONE}>{__('None', 'yaymatik-automation-for-woocommerce')}</SelectItem>}
        {accounts.map((account) => (
          <SelectItem key={account.id} value={String(account.id)}>
            {account.status === 'reenter'
              ? `${account.label} (${__('re-enter the key', 'yaymatik-automation-for-woocommerce')})`
              : account.label}
          </SelectItem>
        ))}
        {other && <SelectItem value={OTHER}>{other.label}</SelectItem>}
        {(accounts.length > 0 || other) && <SelectSeparator />}
        <SelectItem value={ADD}>
          <Plus aria-hidden /> {__('Add account', 'yaymatik-automation-for-woocommerce')}
        </SelectItem>
      </SelectContent>
    </Select>
  );
}
