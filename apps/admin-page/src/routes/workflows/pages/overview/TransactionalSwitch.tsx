import { useId, useState } from 'react';
import type { Workflow, WorkflowGraph } from '@yaymatik/types';
import { __ } from '@wordpress/i18n';

import {
  AlertDialog,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { LoadingButton } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { toast } from '@/components/ui/sonner';
import { Switch } from '@/components/ui/switch';
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip';
import { useUpdateWorkflowMutation } from '../../api/workflow.query';
import { stepOf } from '../../steps';

const startsWithCart = (graph: WorkflowGraph | null) =>
  !!graph?.nodes.some((node) => node.kind === 'trigger' && stepOf(node.data)?.category === 'cart');

/** Beside Run limit. Turning it on asks first; a cart workflow can't turn it on, and can always turn it off. */
export function TransactionalSwitch({ workflow }: { workflow: Workflow }) {
  const id = useId();
  const [confirming, setConfirming] = useState(false);
  const updateMutation = useUpdateWorkflowMutation();
  const on = workflow.settings.transactional;
  const cart = !on && (startsWithCart(workflow.graph) || startsWithCart(workflow.draft));

  const save = (transactional: boolean) =>
    updateMutation.mutate(
      { id: workflow.id, settings: { transactional } },
      {
        onSuccess: () => {
          setConfirming(false);
          toast.success(
            transactional
              ? __('Transactional emails only is on', 'yaymatik-automation-for-woocommerce')
              : __('Transactional emails only is off', 'yaymatik-automation-for-woocommerce'),
          );
        },
        onError: (error) => toast.error(error.message),
      },
    );

  const control = (
    <div className="flex items-center gap-2">
      <Switch
        id={id}
        size="sm"
        checked={on}
        disabled={cart || updateMutation.isPending}
        onCheckedChange={(checked) => (checked ? setConfirming(true) : save(false))}
      />
      <Label htmlFor={id} className="text-sm font-normal whitespace-nowrap">
        {__('Transactional emails only', 'yaymatik-automation-for-woocommerce')}
      </Label>
    </div>
  );

  return (
    <>
      {cart ? (
        <Tooltip>
          <TooltipTrigger asChild>{control}</TooltipTrigger>
          <TooltipContent>
            {__(
              'Cart reminders are marketing emails, so a cart workflow can’t be transactional-only.',
              'yaymatik-automation-for-woocommerce',
            )}
          </TooltipContent>
        </Tooltip>
      ) : (
        control
      )}
      <AlertDialog
        open={confirming}
        onOpenChange={(open) => !open && !updateMutation.isPending && setConfirming(false)}
      >
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>
              {__('Send transactional emails only?', 'yaymatik-automation-for-woocommerce')}
            </AlertDialogTitle>
            <AlertDialogDescription>
              {__(
                'Customers who unsubscribed or didn’t opt in still get this workflow’s emails, with no unsubscribe link. Use it only for order and account messages, never for offers.',
                'yaymatik-automation-for-woocommerce',
              )}
            </AlertDialogDescription>
          </AlertDialogHeader>
          <AlertDialogFooter>
            <AlertDialogCancel disabled={updateMutation.isPending}>
              {__('Cancel', 'yaymatik-automation-for-woocommerce')}
            </AlertDialogCancel>
            {/* Not AlertDialogAction: that closes the dialog before the request finishes. */}
            <LoadingButton
              loading={updateMutation.isPending}
              disabled={updateMutation.isPending}
              onClick={() => save(true)}
            >
              {__('Turn on', 'yaymatik-automation-for-woocommerce')}
            </LoadingButton>
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>
    </>
  );
}
