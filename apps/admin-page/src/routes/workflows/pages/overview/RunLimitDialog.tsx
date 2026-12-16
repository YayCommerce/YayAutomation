import { useId, useState, type FormEvent } from 'react';
import type { Workflow } from '@yaymatik/types';
import { __ } from '@wordpress/i18n';

import { Button, LoadingButton } from '@/components/ui/button';
import {
  Dialog,
  DialogClose,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { toast } from '@/components/ui/sonner';
import { useUpdateWorkflowMutation } from '../../api/workflow.query';
import { parseLimit } from './runLimit';

function LimitField({
  label,
  value,
  error,
  onChange,
}: {
  label: string;
  value: string;
  error?: string;
  onChange: (value: string) => void;
}) {
  const id = useId();
  return (
    <div className="grid gap-2">
      <Label htmlFor={id}>{label}</Label>
      <Input
        id={id}
        inputMode="numeric"
        value={value}
        placeholder={__('No limit', 'yaymatik-automation-for-woocommerce')}
        onChange={(event) => onChange(event.target.value)}
        aria-invalid={!!error}
        aria-describedby={error ? `${id}-error` : undefined}
      />
      {error && (
        <p id={`${id}-error`} className="text-destructive text-[13px]">
          {error}
        </p>
      )}
    </div>
  );
}

/** Mount it to open it; it starts from the saved limit and calls `onClose` when done. A limit applies at once, also to an active workflow. */
export function RunLimitDialog({ workflow, onClose }: { workflow: Workflow; onClose: () => void }) {
  const saved = workflow.settings.runLimit;
  const [hour, setHour] = useState(saved.perHour?.toString() ?? '');
  const [day, setDay] = useState(saved.perDay?.toString() ?? '');
  const updateMutation = useUpdateWorkflowMutation();
  const perHour = parseLimit(hour);
  const perDay = parseLimit(day);

  const submit = (event: FormEvent) => {
    event.preventDefault();
    if ('error' in perHour || 'error' in perDay) {
      return;
    }
    updateMutation.mutate(
      { id: workflow.id, settings: { runLimit: { perHour: perHour.value, perDay: perDay.value } } },
      {
        onSuccess: () => {
          toast.success(__('Run limit saved', 'yaymatik-automation-for-woocommerce'));
          onClose();
        },
        onError: (error) => toast.error(error.message),
      },
    );
  };

  return (
    <Dialog open onOpenChange={(open) => !open && !updateMutation.isPending && onClose()}>
      <DialogContent className="sm:max-w-md">
        <form onSubmit={submit} noValidate className="grid gap-4">
          <DialogHeader>
            <DialogTitle>{__('Run limit', 'yaymatik-automation-for-woocommerce')}</DialogTitle>
            <DialogDescription>
              {__(
                'Limit how many runs this workflow starts. Per hour counts the last 60 minutes, per day the last 24 hours. Leave a field empty for no limit.',
                'yaymatik-automation-for-woocommerce',
              )}
            </DialogDescription>
          </DialogHeader>
          <LimitField
            label={__('Runs per hour', 'yaymatik-automation-for-woocommerce')}
            value={hour}
            error={'error' in perHour ? perHour.error : undefined}
            onChange={setHour}
          />
          <LimitField
            label={__('Runs per day', 'yaymatik-automation-for-woocommerce')}
            value={day}
            error={'error' in perDay ? perDay.error : undefined}
            onChange={setDay}
          />
          <p className="text-muted-foreground text-sm">
            {__(
              "Runs over the limit are skipped, not delayed. An order or cart skipped this way usually won't start this workflow again. Runs that start at the same moment may go slightly over the limit.",
              'yaymatik-automation-for-woocommerce',
            )}
          </p>
          <DialogFooter>
            <DialogClose asChild>
              <Button variant="outline" disabled={updateMutation.isPending}>
                {__('Cancel', 'yaymatik-automation-for-woocommerce')}
              </Button>
            </DialogClose>
            <LoadingButton
              type="submit"
              loading={updateMutation.isPending}
              disabled={'error' in perHour || 'error' in perDay || updateMutation.isPending}
            >
              {__('Save', 'yaymatik-automation-for-woocommerce')}
            </LoadingButton>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}
