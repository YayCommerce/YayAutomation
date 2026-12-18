import { createContext, useContext } from 'react';
import type { StepId, WorkflowNodeKind } from '@yaymatik/types';
import type { LucideIcon } from 'lucide-react';

import { fieldSource, type FieldSource } from '../data';
import { availableVariables, type ListSource, type Variable } from '../variables';

/** A step as "Insert variable" shows it: on a tile like its card. */
interface ScopeStep {
  label: string;
  kind: WorkflowNodeKind;
  icon?: LucideIcon;
  /** Its card summary, plain: tells two steps of the same kind apart. */
  summary: string;
}

/** What "Insert variable" offers in the open step, and the steps its data comes from. */
export interface VariableScope {
  /** `availableVariables()` for the step. */
  variables: Variable[];
  /** `fieldsAt()` for the step: what its rules may compare. */
  fields: FieldSource;
  /** The lists the steps above give, for a For each's source. */
  lists: ListSource[];
  /** The workflow's trigger (its step `id` defines `trigger.<fact>`) and the data items it supplies; null until one is chosen. */
  trigger: (Omit<ScopeStep, 'summary'> & { id: StepId; provides: string[] }) | null;
  /** The steps above, by node id: their outputs are grouped under them. */
  steps: Record<string, ScopeStep>;
}

export const VariableScopeContext = createContext<VariableScope>({
  variables: availableVariables(
    { nodes: [], edges: [] },
    '',
    () => [],
    () => null,
    () => null,
  ),
  fields: fieldSource(null),
  lists: [],
  trigger: null,
  steps: {},
});

export const useVariableScope = () => useContext(VariableScopeContext);
