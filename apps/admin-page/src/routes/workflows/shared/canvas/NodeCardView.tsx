import { useContext, useEffect, useRef, type ReactNode } from 'react';
import { Handle, Position, useUpdateNodeInternals, type NodeProps } from '@xyflow/react';
import type { WorkflowNodeData, WorkflowNodeKind } from '@yaymatik/types';
import { Check, CircleAlert, X, type LucideIcon } from 'lucide-react';
import { __ } from '@wordpress/i18n';

import { cn } from '@/lib/utils';
import { dueSummary } from '../../model/due';
import { handlesOf, nodeWidth } from '../../model/graph';
import { needsPro } from '../../model/proUsage';
import { plainSummary, stepOf, SummaryText } from '../../steps';
import { loopNote } from '../../steps/core/data';
import { kindIcons, StepTile } from '../../steps/core/StepTile';
import { StepEyebrow } from '../ui/StepTile';
import { CanvasGraphContext, sourceHandleStyle, targetHandleStyle, type FlowNode } from './flow';
import { LoopBody } from './LoopBody';

/**
 * How a step card marks an issue: amber "Needs setup" (its panel was left unfinished) or red "Error"
 * (after a failed Activate / Update). Same values as the panel's `Feedback`.
 */
export type IssueMode = 'review' | 'error';

export const kindMeta: Record<WorkflowNodeKind, { label: string; icon: LucideIcon; choose: string }> = {
  trigger: {
    label: __('Trigger', 'yaymatik-automation-for-woocommerce'),
    icon: kindIcons.trigger,
    choose: __('Choose a trigger', 'yaymatik-automation-for-woocommerce'),
  },
  condition: {
    label: __('Condition', 'yaymatik-automation-for-woocommerce'),
    icon: kindIcons.condition,
    choose: __('Choose a condition', 'yaymatik-automation-for-woocommerce'),
  },
  action: {
    label: __('Action', 'yaymatik-automation-for-woocommerce'),
    icon: kindIcons.action,
    choose: __('Choose an action', 'yaymatik-automation-for-woocommerce'),
  },
};

/** Where handle `index` of `count` leaves the card (and its label and "+" sit): two at 30% and 70%, more in equal slots. */
export const handleLeft = (index: number, count: number) =>
  count < 2 ? '50%' : count === 2 ? `${30 + 40 * index}%` : `${(100 * (index + 0.5)) / count}%`;

/** Past two paths, a label gets its slot and is cut only when longer. */
const pillWidth = (count: number) => (count > 2 ? Math.floor(nodeWidth(count) / count) - 8 : undefined);

/** A condition's paths get a mark beside their label; other handles show the label alone. */
const handleMarks: Record<string, { icon: LucideIcon; className: string }> = {
  then: { icon: Check, className: 'text-kind-action' },
  otherwise: { icon: X, className: 'text-muted-foreground' },
};

/**
 * Card body + handles. No form access, so it also renders on the read-only template preview.
 * Tile, then an eyebrow (kind · plugin), the step's name and a one-line summary. Not chosen yet: a
 * dashed card that asks for the step. `issue` adds a badge on the top-right corner.
 */
/**
 * React Flow measures a node's handles when it mounts, not when they change: a case or path added, deleted or moved
 * would leave its edges unlinked or starting where the old handles were.
 */
function useRemeasureHandles(id: string, handleIds: string) {
  const updateNodeInternals = useUpdateNodeInternals();
  const measured = useRef(handleIds);
  useEffect(() => {
    if (measured.current === handleIds) return;
    measured.current = handleIds;
    updateNodeInternals(id);
  }, [id, handleIds, updateNodeInternals]);
}

export function NodeCardView({
  id,
  type,
  data,
  selected,
  issue,
  className,
  actions,
  children,
}: {
  id: string;
  type: WorkflowNodeKind;
  data: WorkflowNodeData;
  selected?: boolean;
  issue?: IssueMode;
  className?: string;
  /** Extra controls on the card's right side. */
  actions?: ReactNode;
  children?: ReactNode;
}) {
  const { label: kindLabel, choose } = kindMeta[type];
  const graph = useContext(CanvasGraphContext);
  const stepDef = stepOf(data);
  const due = stepDef?.due ? dueSummary(data.due, stepDef.due) : null;
  const base = stepDef?.summary(data.config, graph.fieldsOf(id));
  const summary = due && base ? `${due} · ${base}` : (due ?? base);
  const note = stepDef?.container ? loopNote(stepDef.loopItem(data.config)) : null;
  // Kept as saved while YayMatik Pro isn't here: greyed like a step whose plugin is off.
  const needs = needsPro({ data });
  const handles = handlesOf(graph, { id, kind: type, data });
  useRemeasureHandles(id, handles.map((handle) => handle.id).join('\n'));

  return (
    <div className={cn('group relative', className)} style={{ width: nodeWidth(handles.length) }}>
      {type !== 'trigger' && <Handle type="target" position={Position.Top} style={targetHandleStyle} />}

      <div
        className={cn(
          'text-card-foreground relative flex min-h-21.5 flex-wrap items-start gap-x-3 rounded-xl border px-3.5 py-3',
          !stepDef ? 'bg-card/70 border-muted-foreground/40 border-dashed' : 'bg-card shadow-xs',
          // The step's plugin is off: greyed, still selectable and deletable.
          (stepDef?.inactive || needs) && 'opacity-60 grayscale',
          // Selected: a primary ring, so the card keeps its size.
          selected
            ? 'border-primary ring-primary shadow-primary/30 border-solid shadow-lg ring-1'
            : issue === 'error'
              ? 'border-destructive/60'
              : issue === 'review'
                ? 'border-warning-accent/70'
                : stepDef && 'border-border',
        )}
      >
        <StepTile kind={type} icon={stepDef?.icon} empty={!stepDef} size="lg" />
        <div className="flex min-w-0 flex-1 flex-col">
          <StepEyebrow kind={type} kindLabel={kindLabel} stepLabel={stepDef?.label} plugin={stepDef?.plugin} />
          {/* Name and summary are cut to one line; the tooltip has them in full. */}
          <div
            title={stepDef?.label}
            className={cn('truncate text-sm/5', stepDef ? 'font-semibold' : 'text-muted-foreground-600 font-medium')}
          >
            {stepDef?.label ?? choose}
          </div>
          {summary !== undefined && (
            <div
              title={plainSummary(summary)}
              className="text-muted-foreground-600 [&_em]:text-muted-foreground [&_strong]:text-card-foreground truncate text-[13px]/4.75"
            >
              <SummaryText text={summary} />
            </div>
          )}
          {note && (
            <div title={note} className="text-muted-foreground truncate text-xs/4.5">
              {note}
            </div>
          )}
        </div>
        {handles.length > 0 && (
          <div className="relative -mx-3.5 mt-2.5 h-5.5 basis-[calc(100%+1.75rem)] text-xs font-semibold" aria-hidden>
            {handles.map((handle, index) => {
              const mark = type === 'condition' ? handleMarks[handle.id] : undefined;
              return (
                <span
                  key={handle.id}
                  className={branchPill}
                  title={handle.label}
                  style={{ left: handleLeft(index, handles.length), maxWidth: pillWidth(handles.length) }}
                >
                  {mark && <mark.icon className={cn('size-3.25 stroke-[2.5]', mark.className)} />}
                  <span className="truncate">{handle.label}</span>
                </span>
              );
            })}
          </div>
        )}

        {/* On the corner, out of flow: showing it never moves the card or its handles. */}
        {issue && (
          <span
            className={cn(
              'absolute -top-2.5 right-3 inline-flex h-5 items-center gap-1 rounded-full px-2 text-[11.5px] font-semibold whitespace-nowrap shadow-xs',
              issue === 'error' ? 'bg-destructive text-destructive-foreground' : 'bg-warning text-warning-foreground',
            )}
          >
            <CircleAlert className="size-3 stroke-[2.5]" aria-hidden />
            {issue === 'error'
              ? __('Error', 'yaymatik-automation-for-woocommerce')
              : __('Needs setup', 'yaymatik-automation-for-woocommerce')}
          </span>
        )}
      </div>
      {/* Padding, not margin: the pointer crosses into the control without leaving the card's hover. */}
      {actions && <div className="absolute top-1/2 left-full -translate-y-1/2 pl-2">{actions}</div>}
      {stepDef?.ends ? null : handles.length > 0 ? (
        handles.map((handle, index) => (
          <Handle
            key={handle.id}
            id={handle.id}
            type="source"
            position={Position.Bottom}
            style={{ ...sourceHandleStyle, left: handleLeft(index, handles.length) }}
          />
        ))
      ) : (
        <Handle type="source" position={Position.Bottom} style={sourceHandleStyle} />
      )}

      {children}
    </div>
  );
}

const branchPill =
  'bg-card absolute inline-flex h-5.5 -translate-x-1/2 items-center gap-1 rounded-full border pr-2.25 pl-1.75';

function ReadOnlyNodeCard({ id, type, data }: NodeProps<FlowNode>) {
  return <NodeCardView id={id} type={type} data={data} />;
}

export const readOnlyNodeTypes = {
  trigger: ReadOnlyNodeCard,
  condition: ReadOnlyNodeCard,
  action: ReadOnlyNodeCard,
  loopBody: LoopBody,
} satisfies Record<WorkflowNodeKind | 'loopBody', unknown>;
