import { useContext, useState } from 'react';
import { Plus, Trash2 } from 'lucide-react';
import { __, sprintf } from '@wordpress/i18n';

import { cn } from '@/lib/utils';
import { Button } from '@/components/ui/button';
import { FieldError } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip';
import { FieldIssueContext, useShowErrors } from '@/routes/workflows/steps/core/fields/feedback';
import { useDeletePath } from '@/routes/workflows/steps/core/fields/paths';
import type { StepFormProps } from '@/routes/workflows/steps/core/types';
import {
  countError,
  MAX_PATHS,
  MIN_PATHS,
  newVariant,
  normalize,
  totalOf,
  variantError,
  type AbSplitConfig,
  type Variant,
} from './schema';

/** One row per path: its name and share of runs, then the running total. */
export function AbSplitForm({ config, onChange }: StepFormProps<AbSplitConfig>) {
  const [value, setValue] = useState(() => normalize(config));
  const update = (variants: Variant[]) => {
    const next = { ...value, variants };
    setValue(next);
    onChange(next);
  };
  const setVariant = (index: number, variant: Variant) =>
    update(value.variants.map((each, i) => (i === index ? variant : each)));
  const remove = useDeletePath((index) => update(value.variants.filter((_, i) => i !== index)));

  const showErrors = useShowErrors();
  const issue = useContext(FieldIssueContext);
  const total = totalOf(value.variants);
  const count = showErrors ? countError(value.variants) : null;

  return (
    <div className="flex flex-col gap-3">
      <p className="text-muted-foreground text-sm">
        {__('Each run takes one path at random, by its share.', 'yaymatik-automation-for-woocommerce')}
      </p>
      {count && <FieldError>{count}</FieldError>}
      {value.variants.map((variant, index) => {
        const error = showErrors
          ? (variantError(variant, value.variants) ?? (issue?.path === index ? issue.message : null))
          : null;
        return (
          <div key={variant.id} className="flex flex-col gap-1.5">
            <div className="flex items-center gap-2">
              <Input
                className="h-8 flex-1"
                value={variant.label}
                placeholder={sprintf(
                  /* translators: %d: path number, starting at 1 */
                  __('Path %d', 'yaymatik-automation-for-woocommerce'),
                  index + 1,
                )}
                aria-label={__('Path name', 'yaymatik-automation-for-woocommerce')}
                aria-invalid={!!error}
                onChange={(event) => setVariant(index, { ...variant, label: event.target.value })}
              />
              <div className="flex items-center gap-1">
                <Input
                  type="number"
                  min={1}
                  max={99}
                  step={1}
                  className="h-8 w-18"
                  value={variant.weight || ''}
                  aria-label={__('Share', 'yaymatik-automation-for-woocommerce')}
                  aria-invalid={!!error}
                  onChange={(event) =>
                    setVariant(index, {
                      ...variant,
                      weight: event.target.value === '' ? 0 : Number(event.target.value),
                    })
                  }
                />
                <span className="text-muted-foreground text-sm">%</span>
              </div>
              <Tooltip>
                <TooltipTrigger asChild>
                  <Button
                    variant="ghost"
                    size="icon-sm"
                    aria-label={__('Delete path', 'yaymatik-automation-for-woocommerce')}
                    disabled={value.variants.length <= MIN_PATHS}
                    onClick={() => remove.request(index, variant.id)}
                  >
                    <Trash2 />
                  </Button>
                </TooltipTrigger>
                <TooltipContent>{__('Delete path', 'yaymatik-automation-for-woocommerce')}</TooltipContent>
              </Tooltip>
            </div>
            {error && <FieldError>{error}</FieldError>}
          </div>
        );
      })}

      <div className="flex items-center justify-between gap-2">
        <Button
          variant="outline"
          size="sm"
          disabled={value.variants.length >= MAX_PATHS}
          onClick={() => update([...value.variants, newVariant()])}
        >
          <Plus />
          {__('Add path', 'yaymatik-automation-for-woocommerce')}
        </Button>
        <span className={cn('text-sm font-medium', total !== 100 && 'text-destructive')}>
          {sprintf(
            /* translators: %d: the shares added up, in percent */
            __('Total: %d%%', 'yaymatik-automation-for-woocommerce'),
            total,
          )}
        </span>
      </div>
      {total !== 100 && showErrors && (
        <FieldError>{__('The shares must add up to 100%.', 'yaymatik-automation-for-woocommerce')}</FieldError>
      )}
      {remove.dialog}
    </div>
  );
}
