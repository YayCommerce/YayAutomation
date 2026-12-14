import { useEffect, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';

import { PREVIEW_COUNT_CAP, useQueryPreview } from '../../core/fields/queryPreview.query';
import type { GetDataConfig } from './schema';

const DEBOUNCE_MS = 400;

/** The settings once they have stopped changing, so a rule being typed isn't sent on every key. */
function useSettled<T>(value: T) {
  const [settled, setSettled] = useState(value);
  useEffect(() => {
    const timer = setTimeout(() => setSettled(value), DEBOUNCE_MS);
    return () => clearTimeout(timer);
  }, [value]);
  return settled;
}

/** "Found 1,000+": the first rows and the count of what the filters find now. */
export function QueryPreview({
  step,
  config,
  valid,
  noun,
}: {
  step: string;
  config: GetDataConfig;
  /** The settings pass their checks: nothing is asked of the server before. */
  valid: boolean;
  /** What the step finds, plural: "orders". */
  noun: string;
}) {
  const settled = useSettled(config);
  const { data, error, isPending } = useQueryPreview(
    step,
    settled,
    valid && JSON.stringify(settled) === JSON.stringify(config),
  );
  if (!valid) return null;

  const count = data?.count ?? 0;
  const shown =
    count > PREVIEW_COUNT_CAP
      ? `${new Intl.NumberFormat().format(PREVIEW_COUNT_CAP)}+`
      : new Intl.NumberFormat().format(count);
  return (
    <div className="bg-muted/60 flex flex-col gap-1.5 rounded-[10px] p-2.5 text-sm" aria-live="polite">
      {error ? (
        <p className="text-destructive">{error.message}</p>
      ) : isPending || !data ? (
        <p className="text-muted-foreground">{__('Looking…', 'yaymatik-automation-for-woocommerce')}</p>
      ) : (
        <>
          <p className="font-semibold">
            {sprintf(
              /* translators: 1: how many, e.g. "12" or "1,000+", 2: what is found, e.g. "orders" */
              __('Found %1$s %2$s now', 'yaymatik-automation-for-woocommerce'),
              shown,
              noun,
            )}
          </p>
          {data.rows.length > 0 && (
            <ul className="text-muted-foreground flex flex-col gap-0.5 text-[12.5px]">
              {data.rows.map((row) => (
                <li key={row.id} className="truncate">
                  {row.label}
                </li>
              ))}
            </ul>
          )}
          <p className="text-muted-foreground text-[12px]">
            {__('The run reads the list again when it starts.', 'yaymatik-automation-for-woocommerce')}
          </p>
        </>
      )}
    </div>
  );
}
