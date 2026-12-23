import type { Workflow, WorkflowHandover, WorkflowIssue } from '@yaymatik/types';
import { useNavigate } from 'react-router';
import { __, sprintf } from '@wordpress/i18n';

import { toast } from '@/components/ui/sonner';
import { ApiError, errorMessage } from '../../api/workflow.api';
import { useActivateMutation, useWorkflowActionMutation } from '../../api/workflow.query';
import type { EditorNavState } from '../nav/editor.nav';
import { cancelledRunsText } from './WorkflowActions';

/** "YayLoyalty stops sending “Points expiring email”." per feature. */
const takenOverText = (taken: WorkflowHandover[]) =>
  taken
    .map((handover) =>
      sprintf(
        /* translators: 1: plugin name, 2: what the plugin sends */
        __('%1$s stops sending “%2$s”.', 'yaymatik-automation-for-woocommerce'),
        handover.plugin,
        handover.label,
      ),
    )
    .join(' ');

export interface ActivateOptions {
  /** The overlapping plugin features it sends in the plugin's place, as the Activate dialog left them checked. */
  handOver?: string[];
  /** The ones it holds that the dialog left unchecked: the plugin sends them again. */
  giveBack?: string[];
  /** Runs first; false stops (e.g. the editor's save failed and it said so). */
  before?: () => Promise<boolean>;
  onSuccess?: () => void;
  /** The server refused for these issues. Default: a toast that offers the editor. */
  onIssues?: (issues: WorkflowIssue[], error: ApiError) => void;
}

/**
 * Activate and Deactivate for one workflow, shared by the editor, the Overview and the list: same
 * requests, toasts and refusal handling. Whether to offer Activate is `canActivate()` /
 * `activateIssues()` (model/validation), checked where the button is.
 */
export function useActivateWorkflow(workflow: Workflow) {
  const navigate = useNavigate();
  const activateMutation = useActivateMutation();
  const deactivateMutation = useWorkflowActionMutation('deactivate');

  const offerEditor = (error: ApiError) =>
    toast.error(error.message, {
      action: {
        label: __('Fix in editor', 'yaymatik-automation-for-woocommerce'),
        onClick: () =>
          navigate(`/workflows/${workflow.id}/edit`, { state: { showIssues: true } satisfies EditorNavState }),
      },
    });

  const activate = async ({ handOver, giveBack, before, onSuccess, onIssues }: ActivateOptions = {}) => {
    if (before && !(await before())) return;
    try {
      const activated = await activateMutation.mutateAsync({ id: workflow.id, handOver, giveBack });
      const held = workflow.handovers.filter((handover) => handover.handedOver).map((handover) => handover.feature);
      const taken = activated.handovers.filter(
        (handover) => handover.handedOver && !!handOver?.includes(handover.feature) && !held.includes(handover.feature),
      );
      toast.success(__('Workflow activated', 'yaymatik-automation-for-woocommerce'), {
        description: taken.length ? takenOverText(taken) : undefined,
      });
      onSuccess?.();
    } catch (error) {
      if (error instanceof ApiError && error.issues.length) {
        if (onIssues) onIssues(error.issues, error);
        else offerEditor(error);
      } else {
        toast.error(errorMessage(error));
      }
    }
  };

  const deactivate = async ({ before, onSuccess }: Omit<ActivateOptions, 'onIssues'> = {}) => {
    if (before && !(await before())) return;
    try {
      const deactivated = await deactivateMutation.mutateAsync({ id: workflow.id });
      toast.success(__('Workflow deactivated', 'yaymatik-automation-for-woocommerce'), {
        description: cancelledRunsText(deactivated.cancelledRuns),
      });
      onSuccess?.();
    } catch (error) {
      toast.error(errorMessage(error));
    }
  };

  return {
    activate,
    deactivate,
    pending: activateMutation.isPending || deactivateMutation.isPending,
  };
}
