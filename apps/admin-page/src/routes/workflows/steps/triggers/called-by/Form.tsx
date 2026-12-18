import { useState } from 'react';
import { Info, Plus, Trash2 } from 'lucide-react';
import { __ } from '@wordpress/i18n';

import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { FieldError } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { useShowErrors } from '../../core/fields/feedback';
import type { StepFormProps } from '../../core/types';
import {
  countError,
  emptyInput,
  inputError,
  inputKey,
  inputTypeLabels,
  LABEL_MAX,
  MAX_INPUTS,
  normalize,
  type CalledByConfig,
  type CalledByInput,
  type InputType,
} from './schema';

/** The inputs another workflow can send, each with a type; a key is made from the name once, and never changes. */
export function CalledByForm({ config, onChange }: StepFormProps<CalledByConfig>) {
  // Raw while typing: a key is only made when the name is left, so it doesn't change with every letter.
  const [inputs, setInputs] = useState(() => normalize(config).inputs);
  const showErrors = useShowErrors();
  const update = (next: CalledByInput[]) => {
    setInputs(next);
    onChange({ inputs: next });
  };
  const set = (index: number, patch: Partial<CalledByInput>) =>
    update(inputs.map((input, i) => (i === index ? { ...input, ...patch } : input)));
  const makeKey = (index: number) => {
    const input = inputs[index];
    if (input.key !== '' || input.label.trim() === '') return;
    set(index, {
      key: inputKey(
        input.label,
        inputs.map((other) => other.key),
      ),
    });
  };
  const count = showErrors ? countError(inputs) : null;

  return (
    <div className="flex flex-col gap-3">
      {count && <FieldError>{count}</FieldError>}
      {inputs.map((input, index) => {
        const error = showErrors ? inputError(input, inputs) : null;
        return (
          <div key={index} className="bg-muted/30 flex flex-col gap-2.5 rounded-xl border p-3">
            <div className="flex items-center gap-1">
              <Input
                className="h-8 flex-1"
                value={input.label}
                maxLength={LABEL_MAX}
                placeholder={__('Input name', 'yaymatik-automation-for-woocommerce')}
                aria-label={__('Input name', 'yaymatik-automation-for-woocommerce')}
                onChange={(event) => set(index, { label: event.target.value })}
                onBlur={() => makeKey(index)}
              />
              <Button
                variant="ghost"
                size="icon-sm"
                aria-label={__('Delete input', 'yaymatik-automation-for-woocommerce')}
                onClick={() => update(inputs.filter((_, i) => i !== index))}
              >
                <Trash2 />
              </Button>
            </div>
            <div className="flex items-center gap-2">
              <Select value={input.type} onValueChange={(type) => set(index, { type: type as InputType })}>
                <SelectTrigger className="h-8 w-32" aria-label={__('Type', 'yaymatik-automation-for-woocommerce')}>
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  {Object.entries(inputTypeLabels).map(([type, label]) => (
                    <SelectItem key={type} value={type}>
                      {label}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
              <Label className="flex items-center gap-1.5 text-[13px] font-normal">
                <Checkbox
                  checked={input.required}
                  onCheckedChange={(checked) => set(index, { required: checked === true })}
                />
                {__('Required', 'yaymatik-automation-for-woocommerce')}
              </Label>
            </div>
            <Input
              className="h-8"
              value={input.default}
              placeholder={__('Default value (optional)', 'yaymatik-automation-for-woocommerce')}
              aria-label={__('Default value', 'yaymatik-automation-for-woocommerce')}
              onChange={(event) => set(index, { default: event.target.value })}
            />
            {input.key !== '' && (
              <p className="text-muted-foreground text-[12px]">
                {__('Read it in later steps as', 'yaymatik-automation-for-woocommerce')}{' '}
                <code>{`{{ trigger.${input.key} }}`}</code>
              </p>
            )}
            {error && <FieldError>{error}</FieldError>}
          </div>
        );
      })}

      <div>
        <Button
          variant="outline"
          size="sm"
          disabled={inputs.length >= MAX_INPUTS}
          onClick={() => update([...inputs, emptyInput()])}
        >
          <Plus />
          {__('Add input', 'yaymatik-automation-for-woocommerce')}
        </Button>
      </div>

      <p className="text-muted-foreground flex items-center gap-1.5 text-[12.5px]">
        <Info className="size-3.25 shrink-0" aria-hidden />
        {__(
          'Another workflow starts this one with a Call workflow step and fills these in.',
          'yaymatik-automation-for-woocommerce',
        )}
      </p>
    </div>
  );
}
