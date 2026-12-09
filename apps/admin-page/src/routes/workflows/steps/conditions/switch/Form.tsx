import { useContext, useState } from 'react';
import { ArrowDown, ArrowUp, Info, Plus, Trash2, type LucideIcon } from 'lucide-react';
import { __, sprintf } from '@wordpress/i18n';

import { Button } from '@/components/ui/button';
import { FieldError } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip';
import { FieldIssueContext, useShowErrors } from '../../core/fields/feedback';
import { useDeletePath } from '../../core/fields/paths';
import type { StepFormProps } from '../../core/types';
import { CriteriaForm } from '../criteria/Form';
import {
  caseOwnError,
  countError,
  emptyCase,
  MAX_CASES,
  normalize,
  type SwitchCase,
  type SwitchConfig,
} from './schema';

/** Case boxes in order, each with its name and the Condition's rules editor; then Otherwise. */
export function SwitchForm({ config, onChange }: StepFormProps<SwitchConfig>) {
  const [value, setValue] = useState(() => normalize(config));
  const update = (cases: SwitchCase[]) => {
    const next = { ...value, cases };
    setValue(next);
    onChange(next);
  };
  const setCase = (index: number, item: SwitchCase) => update(value.cases.map((c, i) => (i === index ? item : c)));
  const move = (index: number, by: -1 | 1) => {
    const cases = [...value.cases];
    [cases[index], cases[index + by]] = [cases[index + by], cases[index]];
    update(cases);
  };
  const remove = useDeletePath((index) => update(value.cases.filter((_, i) => i !== index)));

  const showErrors = useShowErrors();
  const issue = useContext(FieldIssueContext);

  const count = showErrors ? countError(value.cases) : null;

  return (
    <div className="flex flex-col gap-3">
      {count && <FieldError>{count}</FieldError>}
      {value.cases.map((item, index) => {
        // A server issue names its case; one about the rules goes under its rule.
        const own = issue?.case === index ? issue : undefined;
        const rulesIssue = own?.rule ? { ...own, field: 'rules' } : undefined;
        const error = showErrors ? (caseOwnError(item, value.cases) ?? (own && !own.rule ? own.message : null)) : null;
        return (
          <div key={item.id} className="bg-muted/30 flex flex-col gap-2.5 rounded-xl border p-3">
            <div className="flex items-center gap-1">
              <Input
                className="h-8 flex-1"
                value={item.label}
                placeholder={sprintf(
                  /* translators: %d: case number, starting at 1 */
                  __('Case %d', 'yaymatik-automation-for-woocommerce'),
                  index + 1,
                )}
                aria-label={__('Case name', 'yaymatik-automation-for-woocommerce')}
                onChange={(event) => setCase(index, { ...item, label: event.target.value })}
              />
              <RowButton
                icon={ArrowUp}
                label={__('Move up', 'yaymatik-automation-for-woocommerce')}
                disabled={index === 0}
                onClick={() => move(index, -1)}
              />
              <RowButton
                icon={ArrowDown}
                label={__('Move down', 'yaymatik-automation-for-woocommerce')}
                disabled={index === value.cases.length - 1}
                onClick={() => move(index, 1)}
              />
              <RowButton
                icon={Trash2}
                label={__('Delete case', 'yaymatik-automation-for-woocommerce')}
                disabled={value.cases.length === 1}
                onClick={() => remove.request(index, item.id)}
              />
            </div>
            {error && <FieldError>{error}</FieldError>}
            <FieldIssueContext.Provider value={rulesIssue}>
              <CriteriaForm
                inCase
                config={{ match: item.match, rules: item.rules }}
                onChange={(rules) => setCase(index, { ...item, ...rules })}
              />
            </FieldIssueContext.Provider>
          </div>
        );
      })}

      <div>
        <Button
          variant="outline"
          size="sm"
          disabled={value.cases.length >= MAX_CASES}
          onClick={() => update([...value.cases, emptyCase()])}
        >
          <Plus />
          {__('Add case', 'yaymatik-automation-for-woocommerce')}
        </Button>
      </div>

      <p className="text-muted-foreground flex items-center gap-1.5 text-[12.5px]">
        <Info className="size-3.25 shrink-0" aria-hidden />
        {__(
          'The first case that matches takes its path. Otherwise the Otherwise path runs.',
          'yaymatik-automation-for-woocommerce',
        )}
      </p>
      {remove.dialog}
    </div>
  );
}

function RowButton({
  icon: Icon,
  label,
  disabled,
  onClick,
}: {
  icon: LucideIcon;
  label: string;
  disabled?: boolean;
  onClick: () => void;
}) {
  return (
    <Tooltip>
      <TooltipTrigger asChild>
        <Button variant="ghost" size="icon-sm" aria-label={label} disabled={disabled} onClick={onClick}>
          <Icon />
        </Button>
      </TooltipTrigger>
      <TooltipContent>{label}</TooltipContent>
    </Tooltip>
  );
}
