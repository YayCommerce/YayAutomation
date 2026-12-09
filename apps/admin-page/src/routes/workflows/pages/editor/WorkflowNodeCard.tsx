import { useContext, type MouseEvent } from 'react';
import { useStore } from '@tanstack/react-form';
import type { NodeProps } from '@xyflow/react';
import type { StepHandle, StepId, WorkflowNodeKind } from '@yaymatik/types';
import { GitBranch, Play, Plus, Replace, Trash2 } from 'lucide-react';
import { __ } from '@wordpress/i18n';

import { Button } from '@/components/ui/button';
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip';
import { addNode, handlesOf, hasChild } from '../../model/graph';
import { createId } from '../../model/ids';
import { CanvasGraphContext, type FlowNode } from '../../shared/canvas/flow';
import { handleLeft, kindMeta, NodeCardView } from '../../shared/canvas/NodeCardView';
import { conditionSteps, stepOf } from '../../steps';
import { useEditorContext } from './editor.context';
import { useWorkflowFormContext } from './useWorkflowForm';

/** Round outline control, like the "+" buttons. `nodrag` stops ReactFlow from treating a click as a drag start. */
const roundButton = 'nodrag size-8 rounded-full';

/**
 * Hidden until the card is hovered (or the control is focused / its menu open), then fades and grows
 * in. `slideFrom` adds a short slide toward its resting place.
 */
const onHover = (slideFrom: 'left' | 'top') =>
  [
    // `!`: the kit button's own `transition-default` would otherwise decide what animates.
    'opacity-0 scale-75 transition-[opacity,scale,translate,color,background-color,border-color]! duration-200! ease-out! motion-reduce:transition-none!',
    slideFrom === 'left' ? '-translate-x-1.5' : '-translate-y-1.5',
    'group-hover:opacity-100 group-hover:scale-100 group-hover:translate-0',
    'focus-visible:opacity-100 focus-visible:scale-100 focus-visible:translate-0',
    'data-[state=open]:opacity-100 data-[state=open]:scale-100 data-[state=open]:translate-0',
  ].join(' ');

/**
 * Editable card: adds a hover control on its right (swap the trigger, delete any other step) and "+"
 * controls below. `nodeTypes` maps each kind here. Clicking the card opens its panel (the canvas's
 * `onNodeClick`), so the controls stop propagation.
 */
function WorkflowNodeCard({ id, type, data, selected }: NodeProps<FlowNode>) {
  const { openNodeId, openPanel, issueModes, requestDelete } = useEditorContext();
  const graph = useContext(CanvasGraphContext);
  const stepDef = stepOf(data);
  // Steps hang off a chosen trigger (its data decides what they can use), a chosen action or a condition; not under a
  // step that ends the run, nor under a condition this site can't read (its paths are kept as saved).
  const canAdd =
    (type === 'condition' || !!data.block) && !stepDef?.ends && !(stepDef?.inactive && type === 'condition');
  const handles = handlesOf(graph, { id, kind: type, data });

  const control =
    type === 'trigger' ? (
      data.block && (
        <Tooltip>
          <TooltipTrigger asChild>
            <Button
              variant="outline"
              size="icon-sm"
              className={`${roundButton} ${onHover('left')}`}
              aria-label={__('Change trigger', 'yaymatik-automation-for-woocommerce')}
              onClick={(event: MouseEvent) => {
                event.stopPropagation();
                openPanel(id, true);
              }}
            >
              <Replace />
            </Button>
          </TooltipTrigger>
          <TooltipContent>{__('Change trigger', 'yaymatik-automation-for-woocommerce')}</TooltipContent>
        </Tooltip>
      )
    ) : (
      <Tooltip>
        <TooltipTrigger asChild>
          <Button
            variant="outline"
            size="icon-sm"
            className={`${roundButton} ${onHover('left')}`}
            aria-label={__('Delete step', 'yaymatik-automation-for-woocommerce')}
            onClick={(event: MouseEvent) => {
              event.stopPropagation();
              requestDelete([id]);
            }}
          >
            <Trash2 />
          </Button>
        </TooltipTrigger>
        <TooltipContent>{__('Delete step', 'yaymatik-automation-for-woocommerce')}</TooltipContent>
      </Tooltip>
    );

  return (
    <NodeCardView
      id={id}
      type={type}
      data={data}
      selected={selected || openNodeId === id}
      issue={issueModes.get(id)}
      className="cursor-pointer"
      actions={control}
    >
      {!canAdd ? null : handles.length > 0 ? (
        handles.map((handle, index) => (
          <AddNodeButton key={handle.id} nodeId={id} handle={handle.id} left={handleLeft(index, handles.length)} />
        ))
      ) : (
        <AddNodeButton nodeId={id} left="50%" />
      )}
    </NodeCardView>
  );
}

/** "+" under a source handle. Hidden once that handle already has a child. */
function AddNodeButton({ nodeId, handle, left }: { nodeId: string; handle?: StepHandle; left: string }) {
  const form = useWorkflowFormContext();
  const { openPanel } = useEditorContext();
  // Subscribe to just this boolean so the button re-renders only when it flips.
  const occupied = useStore(form.store, (state) => hasChild(state.values.graph, nodeId, handle));

  if (occupied) return null;

  // The new step's panel opens right away: an action on its picker, a condition on its settings.
  const add = (kind: 'condition' | 'action', block?: StepId) => {
    const id = createId(kind);
    form.setFieldValue('graph', (graph) => addNode(graph, nodeId, kind, handle, id, block));
    openPanel(id);
  };

  // Non-modal: a modal menu locks scroll with `overflow` on <body>, which shifts the page under the admin bar.
  return (
    <DropdownMenu modal={false}>
      {/* The padding bridges the gap under the card, so the pointer can reach "+" without losing the hover. */}
      <div
        className="nodrag absolute top-full -translate-x-1/2 pt-3"
        style={{ left }}
        onClick={(event) => event.stopPropagation()}
      >
        <DropdownMenuTrigger asChild>
          <Button
            variant="outline"
            size="icon-sm"
            className={`${roundButton} ${onHover('top')}`}
            aria-label={__('Add step', 'yaymatik-automation-for-woocommerce')}
          >
            <Plus />
          </Button>
        </DropdownMenuTrigger>
      </div>
      {/* Portaled, but React events still bubble to the node; keep menu clicks from opening its settings. */}
      <DropdownMenuContent onClick={(event) => event.stopPropagation()}>
        {conditionSteps.map((stepDef) => {
          const Icon = stepDef.icon ?? GitBranch;
          return (
            <DropdownMenuItem key={stepDef.id} onSelect={() => add('condition', stepDef.id)}>
              <Icon />
              {stepDef.label}
            </DropdownMenuItem>
          );
        })}
        <DropdownMenuItem onSelect={() => add('action')}>
          <Play />
          {kindMeta.action.label}
        </DropdownMenuItem>
      </DropdownMenuContent>
    </DropdownMenu>
  );
}

export const nodeTypes = {
  trigger: WorkflowNodeCard,
  condition: WorkflowNodeCard,
  action: WorkflowNodeCard,
} satisfies Record<WorkflowNodeKind, unknown>;
