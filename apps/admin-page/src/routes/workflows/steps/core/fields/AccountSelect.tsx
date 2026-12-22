import { Plus } from 'lucide-react';
import { __ } from '@wordpress/i18n';

import { Select, SelectContent, SelectItem, SelectSeparator, SelectTrigger, SelectValue } from '@/components/ui/select';
import { useAccountsQuery } from '@/routes/integrations/api/integrations.query';

const ADD = 'add';

/** Catalog `account`: the app's saved accounts, and "Add account", which opens the app in Integrations in a new tab. */
export function AccountSelect({
  app,
  id,
  value,
  onChange,
  invalid,
}: {
  app: string;
  id: string;
  value: unknown;
  onChange: (value: number) => void;
  invalid: boolean;
}) {
  const { data: accounts = [] } = useAccountsQuery(app);
  // A value no item matches would leave the trigger blank, without the placeholder.
  const known = accounts.some((account) => account.id === value);
  return (
    <Select
      value={known ? String(value) : ''}
      onValueChange={(next) => {
        if (next === ADD) window.open(`#/integrations/apps/${app}?add=1`, '_blank');
        else onChange(Number(next));
      }}
    >
      <SelectTrigger id={id} className="w-full" aria-invalid={invalid}>
        <SelectValue placeholder={__('Choose an account', 'yaymatik-automation-for-woocommerce')} />
      </SelectTrigger>
      <SelectContent>
        {accounts.map((account) => (
          <SelectItem key={account.id} value={String(account.id)}>
            {account.status === 'reenter'
              ? `${account.label} (${__('re-enter the key', 'yaymatik-automation-for-woocommerce')})`
              : account.label}
          </SelectItem>
        ))}
        {accounts.length > 0 && <SelectSeparator />}
        <SelectItem value={ADD}>
          <Plus aria-hidden /> {__('Add account', 'yaymatik-automation-for-woocommerce')}
        </SelectItem>
      </SelectContent>
    </Select>
  );
}
