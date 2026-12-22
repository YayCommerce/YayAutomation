import * as React from 'react';
import { Clock } from 'lucide-react';

import { cn } from '@/lib/utils';
import { InputGroup, InputGroupAddon, InputGroupButton, InputGroupInput } from '@/components/ui/input-group';

/** A native `HH:MM` time input whose own indicator is hidden, with the kit's clock button that opens the browser's picker. */
function TimeInput({
  className,
  pickerLabel,
  step = 60,
  ...props
}: Omit<React.ComponentProps<'input'>, 'type' | 'ref'> & { pickerLabel: string }) {
  const input = React.useRef<HTMLInputElement>(null);
  const openPicker = () => {
    input.current?.focus();
    // showPicker() is missing in older browsers and throws where the browser refuses it: the focused input still takes typing.
    try {
      input.current?.showPicker?.();
    } catch {
      return;
    }
  };
  return (
    <InputGroup className="w-40">
      <InputGroupInput
        ref={input}
        type="time"
        step={step}
        className={cn('min-w-0 flex-1 [&::-webkit-calendar-picker-indicator]:hidden', className)}
        {...props}
      />
      <InputGroupAddon align="inline-end">
        <InputGroupButton
          size="icon-md"
          className="text-muted-foreground"
          aria-label={pickerLabel}
          disabled={props.disabled}
          onClick={openPicker}
        >
          <Clock aria-hidden />
        </InputGroupButton>
      </InputGroupAddon>
    </InputGroup>
  );
}

export { TimeInput };
