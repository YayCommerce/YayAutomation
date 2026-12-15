import { useState } from 'react';
import type { RunDetail } from '@yaymatik/types';
import { RotateCcw } from 'lucide-react';
import { __ } from '@wordpress/i18n';

import {
  AlertDialog,
  AlertDialogAction,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import { toast } from '@/components/ui/sonner';
import { useReplayRunMutation } from '../../api/workflow.query';

/** "Replay run" for a failed run: asks first, then goes on from the failed step. */
export function ReplayRun({ workflowId, run }: { workflowId: string; run: RunDetail }) {
  const [asking, setAsking] = useState(false);
  const replay = useReplayRunMutation(workflowId);

  return (
    <>
      <Button
        variant="outline"
        size="sm"
        disabled={!run.canReplay || replay.isPending}
        title={run.replayBlocked ?? undefined}
        onClick={() => setAsking(true)}
      >
        <RotateCcw aria-hidden />
        {__('Replay run', 'yaymatik-automation-for-woocommerce')}
      </Button>
      <AlertDialog open={asking} onOpenChange={setAsking}>
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>{__('Replay this run?', 'yaymatik-automation-for-woocommerce')}</AlertDialogTitle>
            <AlertDialogDescription>
              {__(
                'Run again from the failed step. Emails already sent and coupons already made are not repeated; a custom step may do its work again. The error shown for this run is cleared.',
                'yaymatik-automation-for-woocommerce',
              )}
            </AlertDialogDescription>
          </AlertDialogHeader>
          <AlertDialogFooter>
            <AlertDialogCancel>{__('Cancel', 'yaymatik-automation-for-woocommerce')}</AlertDialogCancel>
            <AlertDialogAction
              onClick={() =>
                replay.mutate(run.id, {
                  onSuccess: () => toast.success(__('The run is queued.', 'yaymatik-automation-for-woocommerce')),
                  onError: (error) => toast.error(error.message),
                })
              }
            >
              {__('Replay run', 'yaymatik-automation-for-woocommerce')}
            </AlertDialogAction>
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>
    </>
  );
}
