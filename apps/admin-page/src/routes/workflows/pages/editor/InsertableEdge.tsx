import { useState } from 'react';
import { useStore } from '@tanstack/react-form';
import { EdgeLabelRenderer, type EdgeProps } from '@xyflow/react';
import type { StepId, WorkflowGraph } from '@yaymatik/types';
import { Plus } from 'lucide-react';
import { __, sprintf } from '@wordpress/i18n';

import { cn } from '@/lib/utils';
import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip';
import { insertNode } from '../../model/graph';
import { createId } from '../../model/ids';
import { CurvedEdge, curvePath, LEAD } from '../../shared/canvas/CurvedEdge';
import { kindMeta } from '../../shared/canvas/NodeCardView';
import { stepOf } from '../../steps';
import { useEditorContext } from './editor.context';
import { useWorkflowFormContext } from './useWorkflowForm';
import { AddStepMenu, roundButton } from './WorkflowNodeCard';

/** Half the "+" button: it sits just above the straight lead into the lower card. */
const HALF_BUTTON = 16;

/** The card's title: its step, or what to choose while it has none. */
const cardLabel = (graph: WorkflowGraph, nodeId: string) => {
  const node = graph.nodes.find((each) => each.id === nodeId);
  return node ? (stepOf(node.data)?.label ?? kindMeta[node.kind].choose) : '';
};

/** The editor's line between two steps, with a "+" that inserts a step on it. */
export function InsertableEdge(props: EdgeProps) {
  const [hover, setHover] = useState(false);
  const show = { onMouseEnter: () => setHover(true), onMouseLeave: () => setHover(false) };
  return (
    <>
      <CurvedEdge {...props} />
      {/* The edge's own hover target is drawn by ReactFlow without handlers; this one shows the "+". */}
      <path
        d={curvePath(props.sourceX, props.sourceY, props.targetX, props.targetY)}
        fill="none"
        stroke="transparent"
        strokeWidth={24}
        {...show}
      />
      <EdgeLabelRenderer>
        <div
          className="nodrag nopan absolute"
          style={{
            transform: `translate(-50%, -50%) translate(${props.targetX}px, ${props.targetY - LEAD - HALF_BUTTON}px)`,
          }}
          {...show}
        >
          <InsertStepButton edgeId={props.id} source={props.source} target={props.target} hover={hover} />
        </div>
      </EdgeLabelRenderer>
    </>
  );
}

/** "+" on a line: shown on hover, on focus and while its menu is open. */
export function InsertStepButton({
  edgeId,
  source,
  target,
  hover,
}: {
  edgeId: string;
  source: string;
  target: string;
  hover: boolean;
}) {
  const form = useWorkflowFormContext();
  const { openPanel } = useEditorContext();
  const label = useStore(form.store, (state) =>
    sprintf(
      /* translators: 1: the upper step's name, 2: the lower step's name */
      __('Insert a step between %1$s and %2$s', 'yaymatik-automation-for-woocommerce'),
      cardLabel(state.values.graph, source),
      cardLabel(state.values.graph, target),
    ),
  );

  const insert = (kind: 'condition' | 'action', block?: StepId) => {
    const id = createId(kind);
    form.setFieldValue('graph', (graph) => insertNode(graph, edgeId, kind, id, block));
    // The link may have gone while the menu was open.
    if (form.state.values.graph.nodes.some((node) => node.id === id)) openPanel(id);
  };

  return (
    <DropdownMenu>
      <Tooltip>
        <TooltipTrigger asChild>
          <DropdownMenuTrigger asChild>
            <Button
              variant="outline"
              size="icon-sm"
              data-hover={hover}
              className={cn(
                roundButton,
                'pointer-events-none opacity-0 transition-opacity duration-200 motion-reduce:transition-none',
                'focus-visible:opacity-100 data-[hover=true]:opacity-100 data-[state=open]:opacity-100',
                // Hidden, it must not catch a pan or a click on the canvas; the keyboard still reaches it.
                'data-[hover=true]:pointer-events-auto data-[state=open]:pointer-events-auto',
              )}
              aria-label={label}
              onClick={(event) => event.stopPropagation()}
            >
              <Plus />
            </Button>
          </DropdownMenuTrigger>
        </TooltipTrigger>
        <TooltipContent>{__('Insert step', 'yaymatik-automation-for-woocommerce')}</TooltipContent>
      </Tooltip>
      <AddStepMenu onAdd={insert} />
    </DropdownMenu>
  );
}
