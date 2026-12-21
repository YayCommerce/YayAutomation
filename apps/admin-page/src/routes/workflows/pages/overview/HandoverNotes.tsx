import type { Workflow, WorkflowHandover } from '@yaymatik/types';
import { __, sprintf } from '@wordpress/i18n';

import { Button } from '@/components/ui/button';
import { toast } from '@/components/ui/sonner';
import { errorMessage } from '../../api/workflow.api';
import { useHandOverMutation } from '../../api/workflow.query';

/** Under the summary: the plugin automations this workflow sends in the plugin's place, or sends too. */
export function HandoverNotes({ workflow }: { workflow: Workflow }) {
  const handOver = useHandOverMutation();
  const active = workflow.status === 'active';
  const notes = workflow.handovers.filter((handover) => handover.handedOver || (handover.overlaps && active));
  if (!notes.length) return null;

  const set = (handover: WorkflowHandover, on: boolean) =>
    handOver.mutate(
      { id: workflow.id, feature: handover.feature, handOver: on },
      { onError: (error) => toast.error(errorMessage(error)) },
    );

  return (
    <div className="text-muted-foreground mt-2 grid gap-1 text-sm">
      {notes.map((handover) => (
        <p key={handover.feature} className="flex flex-wrap items-center gap-x-2">
          <span>{noteText(handover, active)}</span>
          {(handover.handedOver || active) && (
            <Button
              variant="link"
              size="sm"
              className="h-auto p-0"
              disabled={handOver.isPending}
              onClick={() => set(handover, !handover.handedOver)}
            >
              {handover.handedOver
                ? sprintf(
                    /* translators: %s: plugin name */
                    __('Give back to %s', 'yaymatik-automation-for-woocommerce'),
                    handover.plugin,
                  )
                : __('Send from this workflow only', 'yaymatik-automation-for-woocommerce')}
            </Button>
          )}
        </p>
      ))}
    </div>
  );
}

function noteText(handover: WorkflowHandover, active: boolean): string {
  if (!handover.handedOver) {
    return sprintf(
      /* translators: 1: plugin name, 2: what the plugin sends */
      __('%1$s also sends “%2$s”. Customers may get both.', 'yaymatik-automation-for-woocommerce'),
      handover.plugin,
      handover.label,
    );
  }
  if (!handover.overlaps) {
    return sprintf(
      /* translators: 1: what the plugin sends, 2: plugin name */
      __('This workflow no longer sends “%1$s”, so %2$s sends it again.', 'yaymatik-automation-for-woocommerce'),
      handover.label,
      handover.plugin,
    );
  }
  if (!active) {
    return sprintf(
      /* translators: 1: plugin name, 2: what the plugin sends */
      __('Turned off, so %1$s sends “%2$s” again.', 'yaymatik-automation-for-woocommerce'),
      handover.plugin,
      handover.label,
    );
  }
  return sprintf(
    /* translators: 1: what the plugin sends, 2: plugin name */
    __('Sends “%1$s” in place of %2$s.', 'yaymatik-automation-for-woocommerce'),
    handover.label,
    handover.plugin,
  );
}
