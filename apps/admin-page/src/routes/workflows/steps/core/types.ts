import type { ComponentType } from 'react';
import type { Run, RunDetail, RunStepRow, StepId, WorkflowNodeKind, WorkflowPlugin } from '@yaymatik/types';
import type { LucideIcon } from 'lucide-react';
import type * as v from 'valibot';

import type { CatalogStepMeta, StepMeta, StepOutputMeta } from '@/types/localize';
import type { DataField, FieldSource } from './data';
import type { OwnWidget } from './fields/StepForm';
import type { SummaryValues } from './summary';

export type Config = Record<string, unknown>;

export type RunContext = Pick<Run, 'waitUntil' | 'triggerId'> & Pick<RunDetail, 'graph'>;

/** What the step did, for run history ("Sent Completed order"); `summary` is its card text. */
export type StepResultText = (step: RunStepRow, run: RunContext, summary: string) => string;

export interface StepFormProps<TConfig> {
  /** Initial values. The form owns its state after mount. */
  config: TConfig;
  onChange: (config: TConfig) => void;
}

/** What a step folder passes to `defineStep()`. */
export interface StepSpec<TConfig extends Config> {
  id: StepId;
  kind: WorkflowNodeKind;
  /** For rules the catalog fields can't express (the PHP step's own `validate()`). */
  schema?: v.GenericSchema<TConfig>;
  /** A built step passes these only for sample text PHP doesn't keep. */
  defaults?: () => TConfig;
  /** Mirrors the PHP step's `sanitize()`. */
  normalize?: (config: Config) => TConfig;
  /** Data items the step reads besides its merge tags. Mirrors the PHP step's `uses()`. */
  uses?: (config: TConfig) => string[];
  /** Checks that need the fields at the step's place in the workflow. Mirrors the PHP step's `context_error()`. */
  contextIssue?: (config: TConfig, fields: FieldSource) => { message: string; field?: string } | null;
  /** Catalog summary placeholders a field can't write on its own (e.g. a condition's `{{ config.rules }}`). */
  summaryValues?: SummaryValues<TConfig>;
  /** A custom form, for what catalog fields can't draw. */
  Form?: ComponentType<StepFormProps<TConfig>>;
  /** Widgets for catalog fields the drawn form can't draw, by field key. */
  own?: Record<string, OwnWidget>;
  /** Drawn under the form with its latest values. `copying`: the form shows the editor's `openOn` setting over a value it has. */
  Footer?: ComponentType<{ config: TConfig; copying?: boolean; onCopying?: (copying: boolean) => void }>;
  /** Drawn in the panel header under the title. */
  Actions?: ComponentType;
  /** Its run history line, when the card summary doesn't say what it did. */
  result?: StepResultText;
  /** Drawn under its run history line, e.g. the request and response it sent. */
  Detail?: ComponentType<{ step: RunStepRow }>;
  /** Paths out that depend on the settings. Mirrors the PHP step's `handles( $config )`. */
  handles?: (config: TConfig) => StepHandleMeta[];
  /** Outputs that depend on the settings. Mirrors the PHP step's `outputs( $config )`. */
  outputs?: (config: TConfig) => StepOutputMeta[];
  /** A trigger's facts that depend on the settings, keyed `trigger.<key>`. Mirrors the PHP trigger's `configured()` and `facts()`. */
  facts?: (config: TConfig) => DataField[];
  /** The plugin, off now, whose data the settings read. Mirrors the PHP step's `inactive_plugin()`. */
  inactivePlugin?: (config: TConfig) => string | null;
  /** A container's item type (`order_item`). Mirrors the PHP step's `item_type()`. */
  loopItem?: (config: TConfig) => string | null;
}

export type StepHandleMeta = CatalogStepMeta['handles'][number];

/** A step with its config type erased. Every method normalizes first. */
export interface Step {
  id: StepId;
  kind: WorkflowNodeKind;
  label: string;
  description: string;
  plugin?: WorkflowPlugin;
  /** A trigger's data items for every run, an action's for the steps below it. */
  provides: string[];
  /** Data items needed whatever the config; the picker dims the action without them. */
  requires: string[];
  /** What later steps can read at `steps.<id>.<key>`. */
  outputs: (config: Config) => StepOutputMeta[];
  /** The trigger's facts its settings define; null when its catalog entry lists them all. */
  facts: (config: Config) => DataField[] | null;
  /** Its paths out, in order; none = one unnamed path. */
  handles: (config: Config) => StepHandleMeta[];
  container: boolean;
  /** Its failures can be tried again: the editor offers Retries. */
  retryable: boolean;
  /** Shown under Retries; '' for nothing. */
  retryNote: string;
  /** Ends the run: no step goes under it. */
  ends: boolean;
  category?: StepMeta['category'];
  /** Sends an email (PHP `EmailStep`): `customer` has an unsubscribe link, `staff` none. */
  email?: CatalogStepMeta['email'];
  /** A due-date trigger: what is due and the timings it offers. */
  due?: CatalogStepMeta['due'];
  defaults: () => Config;
  normalize: (config: Config) => Config;
  /** With the fields at the step (`fieldsAt()`), also the checks that need them. */
  firstIssue: (config: Config, fields?: FieldSource) => { message: string; field?: string } | null;
  firstError: (config: Config, fields?: FieldSource) => string | null;
  /** Well-formed merge tags in the fields that accept them. */
  tags: (config: Config) => { field: string; path: string }[];
  /** Whether the step's form draws this field, so an issue about it can show under it. */
  drawsField: (key: string) => boolean;
  /** Data items the step reads besides its merge tags, `site` excluded. */
  uses: (config: Config) => string[];
  inactivePlugin: (config: Config) => string | null;
  /** A container's item type (`order_item`); null for other steps. */
  loopItem: (config: Config) => string | null;
  /** Card text, with `SummaryText` marks; `fields` name the trigger's facts, the loop's item and step outputs. */
  summary: (config: Config, fields?: FieldSource) => string;
  icon?: LucideIcon;
  /** Omitted when the step has nothing to set. */
  Form?: ComponentType<StepFormProps<Config>>;
  Actions?: ComponentType;
  result?: StepResultText;
  Detail?: ComponentType<{ step: RunStepRow }>;
  /** The plugin's name when the step's plugin isn't active: drawn greyed, read-only, kept on save. */
  inactive?: string;
}
