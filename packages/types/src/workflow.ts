/** Workflow document shape. The canvas maps it to ReactFlow nodes and edges. */

export type WorkflowNodeKind = 'trigger' | 'condition' | 'action';

/** A path out of a step (a condition's `then` / `otherwise`), from the step's catalog `handles`. Used as the edge `sourceHandle`. */
export type StepHandle = string;

/**
 * Step type. Core's have a TS folder (admin app `steps/<kind>/<id-in-kebab-case>/`) and a PHP class
 * (`includes/Workflow/<Kind>s/`); another plugin's step has only its PHP class.
 */
export type StepId =
  | 'order_created'
  | 'order_status_changed'
  | 'order_paid'
  | 'order_refunded'
  | 'order_note_added'
  | 'cart_abandoned'
  | 'checkout_abandoned'
  | 'customer_account_created'
  | 'customer_inactive'
  | 'customer_order_count_reaches'
  | 'customer_total_spend_reaches'
  | 'review_posted'
  | 'condition'
  | 'send_email'
  | 'send_internal_email'
  | 'generate_coupon'
  | 'wait'
  | 'wait_until'
  | 'set_variable'
  | 'for_each'
  | 'stop'
  | 'change_order_status'
  | 'add_order_note'
  | 'update_order_meta'
  | 'update_customer_meta'
  | 'change_customer_role'
  | 'resend_wc_email'
  | (string & {});

/** A due-date trigger's timing: whole days before or after the date, or on the day. */
export type DueWhen = 'before' | 'on' | 'after';

export interface DueSetting {
  when: DueWhen;
  /** 1–365; absent for `on`. */
  days?: number;
}

/** `type` (not `interface`) so it satisfies ReactFlow's `Record<string, unknown>` data constraint. */
export type WorkflowNodeData = {
  /** Null on a trigger or action whose step isn't chosen yet. */
  block: StepId | null;
  /** Step settings; may be incomplete while inactive. */
  config: Record<string, unknown>;
  /** Tries again after a failure that may pass (1–5); absent = none. */
  retries?: number;
  /** A due-date trigger's timing; absent until chosen. */
  due?: DueSetting;
};

export interface WorkflowNode {
  id: string;
  kind: WorkflowNodeKind;
  /** The container step this step sits in. */
  parentId?: string;
  position: { x: number; y: number };
  data: WorkflowNodeData;
}

export interface WorkflowEdge {
  id: string;
  source: string;
  target: string;
  /** Set only on edges leaving a step with handles. */
  sourceHandle?: StepHandle;
}

export interface WorkflowGraph {
  nodes: WorkflowNode[];
  edges: WorkflowEdge[];
}

export type WorkflowStatus = 'inactive' | 'active';

export interface WorkflowWarning {
  code: 'may_refire' | 'call_self' | 'call_target_gone' | 'call_target_off' | 'call_not_called_by' | 'call_inputs_changed';
  nodeId: string;
  message: string;
}

/** Runs a workflow may start in the last 60 minutes and the last 24 hours; null = no limit. */
export interface RunLimit {
  perHour: number | null;
  perDay: number | null;
}

export interface WorkflowSettings {
  runLimit: RunLimit;
  /** Plugin features this workflow sends in the plugin's place. */
  replaces: string[];
  /** Emails every customer, unsubscribed or not, with no unsubscribe link. Never with a cart trigger. */
  transactional: boolean;
  /** The library template it was made from; null for one made from scratch, or before 1.1. */
  template: string | null;
}

/** A plugin's own automation this workflow sends too, or was handed. */
export interface WorkflowHandover {
  feature: string;
  label: string;
  /** The plugin's name. */
  plugin: string;
  settingsUrl: string;
  /** Up to 3 lines: what a workflow can do beyond the plugin's own setting. */
  ideas: string[];
  docsUrl: string;
  /** The live graph sends it too: same trigger, and a step emails the customer. */
  overlaps: boolean;
  /** Some customers don't reach the email (a condition without an email on every branch). */
  conditional: boolean;
  /** The owner chose this workflow to send it in the plugin's place. */
  handedOver: boolean;
  /** Other workflows that send it in the plugin's place now. */
  alsoSentBy: { id: string; name: string }[];
}

/** A saved workflow, as returned by the REST API. */
export interface Workflow {
  id: string;
  name: string;
  status: WorkflowStatus;
  /** Live graph: the one that runs. */
  graph: WorkflowGraph;
  /** Draft changes of an active workflow; null when there are none (always null while inactive). */
  draft: WorkflowGraph | null;
  /** ISO date of the last change to the live graph, status or name. Draft saves don't move it. */
  updatedAt: string;
  /** ISO date of the last draft save; null without a draft. */
  draftUpdatedAt: string | null;
  /** Activated at least once. Inactive + false = "Draft" (never activated); inactive + true = "Inactive". */
  everActivated: boolean;
  /** ISO date the workflow was last activated; null while inactive. */
  activatedAt: string | null;
  /** Saved at once, outside the graph and its draft. */
  settings: WorkflowSettings;
  /** ISO date of the newest version (draft saves included): "Last updated". */
  lastVersionAt: string;
  /** What blocks Activate / Update, found by the server: the live graph's, and the draft's (null without one). */
  issues: { live: WorkflowIssue[]; draft: WorkflowIssue[] | null };
  /** What the server wants known but never blocks anything: the live graph's, and the draft's (null without one). */
  warnings: { live: WorkflowWarning[]; draft: WorkflowWarning[] | null };
  /** Runs started in the last 30 days, any status. */
  runs30d: number;
  /** ISO date the newest run started; null when it never ran. */
  lastRunAt: string | null;
  /** How the newest run stands or ended; null when it never ran. */
  lastRunStatus: RunStatus | null;
  /** Null when it never ran. */
  lastRunId: string | null;
  waitingRuns: number;
  /** Interval workflows: ticks skipped because a run was still going, since it was last turned on. */
  skippedTicks: number;
  /** ISO date of the last skipped tick; null when none. */
  lastSkippedAt: string | null;
  /** Starts refused over the run limit since it was last turned on. */
  refusedRuns: number;
  /** ISO date of the last refused start; null when none. */
  lastRefusedAt: string | null;
  handovers: WorkflowHandover[];
  /** Deactivate and Update only: how many waiting runs they cancelled. */
  cancelledRuns?: number;
}

export type WorkflowVersionAction = 'created' | 'edited' | 'activated' | 'deactivated';

export interface WorkflowVersion {
  id: string;
  /** Last thing done to this version. */
  action: WorkflowVersionAction;
  /** Display name of who did it; null when that user has been deleted. */
  user: string | null;
  /** ISO date of that action. */
  createdAt: string;
  graph: WorkflowGraph;
  /** `draft`: the draft changes, or the content of a never-activated workflow. `active`: running now. */
  status: 'draft' | 'active' | null;
}

/** A page of `GET /workflows/:id/versions`, newest first. */
export interface WorkflowVersionsPage {
  items: WorkflowVersion[];
  hasMore: boolean;
}

/** Plugin that triggers and actions are grouped under: a PHP module id (`Workflow\ModuleRegistry`). */
export type WorkflowPlugin = 'woocommerce' | 'yaymatik' | (string & {});

/** Library chip a template is filed under. Labels live in the admin app. */
export type TemplateCategory = 'recover_carts' | 'post_purchase' | 'customer_lifecycle' | 'alerts';

/**
 * The workflow a template is a version of (e.g. the abandoned cart versions). Versions show each
 * other under "Other versions"; "Most popular" sorts by workflow. Another plugin's template names its own.
 */
export type TemplateWorkflow =
  | (string & {})
  | 'abandoned_cart'
  | 'abandoned_checkout'
  | 'first_order_thank_you'
  | 'cross_sell_upsell'
  | 'review_request'
  | 'welcome'
  | 'win_back'
  | 'high_value_order_alert'
  | 'daily_order_digest';

/** Pre-built workflow shown in the template library. Use template creates an inactive draft from `graph`. */
export interface WorkflowTemplate {
  id: string;
  name: string;
  description: string;
  category: TemplateCategory;
  workflow: TemplateWorkflow;
  /** ISO date. Sort key for "Newest". */
  createdAt: string;
  graph: WorkflowGraph;
  /** Another plugin's template (PHP `Module::template()`): its module id, for its own group in the library. */
  plugin?: WorkflowPlugin;
  /** "Before you start" lines the plugin wrote. */
  before?: string[];
}

/** Codes shared by the TS `validateWorkflow()` and PHP `Validator::errors()`. */
export type WorkflowIssueCode =
  | 'name_required'
  | 'no_trigger'
  | 'no_action'
  | 'unlinked'
  | 'no_block'
  | 'invalid_config'
  | 'missing_data'
  | 'cart_tracking_off'
  | 'setup_issue'
  | 'missing_plugin'
  | 'needs_pro'
  | 'transactional_cart';

/** Something that blocks Activate or Update. `nodeId` is set when the issue belongs to one step. */
export interface WorkflowIssue {
  code: WorkflowIssueCode;
  message: string;
  nodeId?: string;
  /** `invalid_config`: the step's config key the issue is about, when PHP knows it. */
  field?: string;
  /** `invalid_config` of a condition: the rule's place, `[item]` or `[group, rule]`. */
  rule?: number[];
  /** `invalid_config` of a Switch: the case's place. */
  case?: number;
  /** `invalid_config` of an A/B split: the path's place. */
  path?: number;
  /** `unlinked` only: every step not connected to the trigger. Workflow-level, so no `nodeId`. */
  nodeIds?: string[];
}

/** `POST /workflows/{id}/preview`: an email step as the recipient would see it. Renders only. */
export interface EmailPreview {
  subject: string;
  heading: string;
  /** The whole email as sent (WooCommerce wrapper with styles inlined, or a plugin's own document), for an iframe. */
  html: string;
  /** Who it goes to, variables filled in. */
  to: string;
  /** Made-up values: the store has no paid order (or the trigger supplies none). */
  sample: boolean;
  /** The number of the order whose data it shows; null with made-up values. */
  order: string | null;
  /** A trigger with a customer but no order or cart: the account whose data it shows; else null. */
  customer: string | null;
  /** Product grids the email shows filled with the store's newest products: no recent order has any. */
  sampleProducts: ProductGridKind[];
  /** With a `design`: what's wrong with its merge tags, one message each. */
  issues?: string[];
}

/** `ProductGrid` kinds: what `order.cross_sell_products` and `order.upsell_products` show. */
export type ProductGridKind = 'cross_sells' | 'upsells';

/** `POST /workflows/{id}/send-test`: the test email went to the logged-in user. */
export interface EmailTestResult {
  sentTo: string;
  /** With the "[Test] " prefix. */
  subject: string;
  sample: boolean;
  sampleProducts: ProductGridKind[];
}

export type RunStatus = 'queued' | 'running' | 'waiting' | 'completed' | 'failed' | 'cancelled' | 'skipped';

/** `test`: a test run of the latest saved version, which sent and changed nothing. */
export type RunMode = 'live' | 'test';

/** One run of a workflow, as `GET /workflows/{id}/runs` lists it. Dates are ISO 8601 in UTC. */
export interface Run {
  id: string;
  workflowId: string;
  /** Version the run pinned when it started; it follows that graph to the end. */
  versionId: string;
  triggerId: string;
  /** What the run is about, e.g. `order:12`. */
  subject: string;
  status: RunStatus;
  /** Why it failed, was skipped or was cancelled; null otherwise. */
  error: string | null;
  waitUntil: string | null;
  /** Run whose step caused this one; null when an event started it. */
  parentRunId: string | null;
  rootRunId: string;
  depth: number;
  mode: RunMode;
  startedAt: string | null;
  finishedAt: string | null;
}

export type RunStepStatus = 'running' | 'completed' | 'skipped' | 'failed' | 'waiting' | 'cancelled';

export interface RunStep {
  id: string;
  runId: string;
  /** Node id in the pinned version's graph. */
  stepId: string;
  iteration: number;
  status: RunStepStatus;
  /** Step config with merge tags unrendered. */
  input: Record<string, unknown>;
  /** The step's declared outputs. */
  output: Record<string, unknown>;
  error: string | null;
  /** The path it took, on a step with paths. */
  handle: string | null;
  attempt: number;
  startedAt: string | null;
  finishedAt: string | null;
}

/** What a run is about, for people. */
export interface RunSubject {
  /** E.g. "Order #1012". */
  subjectLabel: string;
  /** Admin URL of the order; null once it's gone. */
  subjectUrl: string | null;
}

/** A row of `GET /workflows/{id}/runs`. */
export interface RunListItem extends Run, RunSubject {
  stepsRun: number;
}

/** A page of `GET /workflows/{id}/runs?status=a,b&page=n`, newest first. */
export interface WorkflowRunsPage {
  items: RunListItem[];
  /** All runs matching the filter, across pages. */
  total: number;
  perPage: number;
}

/** `POST /workflows/{id}/test-run`: the finished test run. */
export interface TestRunResult {
  run: RunDetail;
  /** False: the trigger's settings would not start a live run for this order. */
  matched: boolean;
}

/** `GET /workflows/{id}/test-subject?subject=`: what a test run would start on. */
export interface TestSubjectLookup {
  /** What the trigger asks for; '' = nothing to pick, null = it offers no test run. */
  pick: TestPick | null;
  /** The id looked up; the newest order's when none was asked for. */
  subject: number;
  /** "#12 — Jane Doe, $45.00, Processing"; null when there is no such order or customer. */
  line: string | null;
}

/** What a trigger's test run starts on: an order or customer id the user picks, or '' for nothing to pick. */
export type TestPick = 'order' | 'customer' | '';

/** `GET /runs/{id}`. */
export interface RunDetail extends Run, RunSubject {
  /** The trigger's facts at event time, e.g. "Points earned: 42". */
  facts: { label: string; value: string }[];
  /** Admin URL of the order that ended a cancelled cart run; null for anything else. */
  stoppedByOrderUrl: string | null;
  /** The pinned version's graph; null when that version is gone. */
  graph: WorkflowGraph | null;
  /** A failed run that can be run again from its failed step. */
  canReplay: boolean;
  /** Why a failed run can't be run again now; null when it can, or when it hasn't failed. */
  replayBlocked: string | null;
  steps: RunStepRow[];
}

/** A step's row in run detail. */
export interface RunStepRow extends RunStep {
  /** Step type id from the pinned version's graph; null when the node isn't there. */
  stepType: StepId | null;
  /** The name of the path it took; null without one, or when this site can't read the step. */
  handleLabel: string | null;
  /** How many more tries the step has been given (its Retries setting); 0 = none. */
  retries: number;
  /** When the step's next try is due; null unless the run is waiting for it. */
  nextTryAt: string | null;
  /** Held before an action because its due date moved later: until when, and the new date; null otherwise. */
  held: { until: string | null; label: string; date: string } | null;
  /** A Call workflow row: the run it started, for people; null when it started none. */
  calledRun?: { id: string; workflowId: string | null; label: string; url: string | null } | null;
  /** A loop's first page of items; null on a loop inside an item, which reads its own by page. */
  items?: RunItemsPage | null;
  /** The item a running loop is on; null when it isn't running. */
  currentItem?: number | null;
}

/** A loop item for people, named when the run is read. */
export interface RunItem {
  label: string;
  url: string | null;
  deleted: boolean;
}

/** One page of a loop's items, 20 a page: `GET /runs/{id}/items?row=&page=`. */
export interface RunItemsPage {
  count: number;
  /** 1-based. */
  page: number;
  pages: number;
  /** `item`: what the loop item was (an order, a customer…); null when the run didn't keep it or it has no name. */
  list: { index: number; path: string; item?: RunItem | null; steps: RunStepRow[] }[];
}
