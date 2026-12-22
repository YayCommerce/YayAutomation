import { RefreshCw, TriangleAlert } from 'lucide-react';
import { __, sprintf } from '@wordpress/i18n';

import type { StepFieldMeta } from '@/types/localize';
import { cn } from '@/lib/utils';
import { Button } from '@/components/ui/button';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { useRemoteList } from '@/routes/integrations/api/integrations.query';
import { ConfigField } from './ConfigField';

/** What a `remote` select stores: the item's id and its name when picked. */
export interface RemoteChoice {
  value: string;
  label: string;
}

const isChoice = (value: unknown): value is RemoteChoice =>
  typeof (value as RemoteChoice | null)?.value === 'string' && typeof (value as RemoteChoice).label === 'string';

/**
 * Catalog `select` with `remote`: items from the service of the step's account, Refresh on the label
 * row. A saved item the service no longer lists still shows by its saved name, with a warning.
 */
export function RemoteSelect({
  field,
  id,
  app,
  account,
  value,
  onChange,
  invalid,
  errors,
}: {
  field: StepFieldMeta;
  id: string;
  app: string;
  account: number | null;
  value: unknown;
  onChange: (value: RemoteChoice) => void;
  invalid: boolean;
  errors: ({ message?: string } | undefined)[];
}) {
  const { query, refresh } = useRemoteList(app, field.remote ?? '', account);
  const items = query.data ?? [];
  const saved = isChoice(value) ? value : null;
  const listed = !!saved && items.some((item) => item.value === saved.value);
  const missing = !!saved && query.isSuccess && !listed;
  const failure = (refresh.error ?? (refresh.isSuccess ? null : query.error))?.message;

  let placeholder = field.placeholder ?? __('Choose an option', 'yaymatik-automation-for-woocommerce');
  if (account === null) placeholder = __('Choose an account first', 'yaymatik-automation-for-woocommerce');
  else if (query.isLoading) placeholder = __('Loading…', 'yaymatik-automation-for-woocommerce');

  return (
    <ConfigField
      label={field.label}
      htmlFor={id}
      description={field.help}
      errors={errors}
      inlineError={failure}
      action={
        <Button
          variant="link"
          size="sm"
          className="h-auto gap-1 px-0 text-[12.5px]"
          disabled={account === null || refresh.isPending}
          onClick={() => refresh.mutate()}
        >
          <RefreshCw className={cn('size-3.5', refresh.isPending && 'animate-spin')} aria-hidden />{' '}
          {__('Refresh', 'yaymatik-automation-for-woocommerce')}
        </Button>
      }
    >
      <Select
        value={saved?.value ?? ''}
        disabled={account === null}
        onValueChange={(next) => {
          const item = items.find((option) => option.value === next);
          if (item) onChange({ value: item.value, label: item.label });
        }}
      >
        <SelectTrigger id={id} className="w-full" aria-invalid={invalid}>
          <SelectValue placeholder={placeholder} />
        </SelectTrigger>
        <SelectContent>
          {saved && !listed && <SelectItem value={saved.value}>{saved.label}</SelectItem>}
          {items.map((item) => (
            <SelectItem key={item.value} value={item.value}>
              {item.label}
              {item.hint && <span className="text-muted-foreground">· {item.hint}</span>}
            </SelectItem>
          ))}
        </SelectContent>
      </Select>
      {missing && (
        <p className="text-warning-accent m-0 flex items-center gap-1.5 text-[12.5px]">
          <TriangleAlert className="size-3.5 shrink-0" aria-hidden />
          {sprintf(
            /* translators: %s: the saved item's name, e.g. "#orders" */
            __('%s is no longer in the list. Choose another one.', 'yaymatik-automation-for-woocommerce'),
            saved.label,
          )}
        </p>
      )}
    </ConfigField>
  );
}
