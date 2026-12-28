import type {
  EmailPreview,
  EmailTestResult,
  RunDetail,
  RunItemsPage,
  RunMode,
  RunStatus,
  TestRunResult,
  TestSubjectLookup,
  Workflow,
  WorkflowGraph,
  WorkflowIssue,
  WorkflowRunsPage,
  WorkflowVersionsPage,
} from '@yaymatik/types';
import { HTTPError, type Options, type ResponsePromise } from 'ky';
import { __ } from '@wordpress/i18n';

import { api } from '@/lib/api/api';
import { getErrorJson, getErrorMsg } from '@/lib/helpers/response.helper';

/** REST client for `yaymatik/v1/workflows`. Errors are rethrown as `ApiError` with the server's message. */

/** Any thrown value as text for a toast. */
export const errorMessage = (reason: unknown) => (reason instanceof Error ? reason.message : String(reason));

export class ApiError extends Error {
  constructor(
    message: string,
    /** HTTP status; undefined for network errors and timeouts. */
    readonly status?: number,
    /** What the server's workflow validation rejected (400 `data.errors`). */
    readonly issues: WorkflowIssue[] = [],
    /** WP_Error code, e.g. `yaymatik_no_draft`. */
    readonly code?: string,
  ) {
    super(message);
  }
}

export async function request<T>(response: ResponsePromise): Promise<T> {
  try {
    return await response.json<T>();
  } catch (error) {
    let message: string | undefined;
    let issues: WorkflowIssue[] = [];
    let code: string | undefined;
    try {
      message = await getErrorMsg(error);
      const json = await getErrorJson(error);
      if (Array.isArray(json?.data?.errors)) issues = json.data.errors;
      if (typeof json?.code === 'string') code = json.code;
    } catch {
      // Error body isn't JSON (PHP fatal, proxy error page): fall back to the generic message.
    }
    throw new ApiError(
      message || __('Something went wrong. Please try again.', 'yaymatik-automation-for-woocommerce'),
      error instanceof HTTPError ? error.response.status : undefined,
      issues,
      code,
    );
  }
}

export const listWorkflows = () => request<Workflow[]>(api.get('workflows'));

/** Active workflows made from the same template, or another version of it, with the same trigger. */
export const listSimilarWorkflows = (id: string) =>
  request<Pick<Workflow, 'id' | 'name'>[]>(api.get(`workflows/${id}/similar`));

/**
 * Workflow ids are post ids. A non-numeric id can't exist and wouldn't match the REST route, so
 * answer "not found" here instead of showing WordPress's generic "no route" error.
 */
export const getWorkflow = (id: string) =>
  /^\d+$/.test(id)
    ? request<Workflow>(api.get(`workflows/${id}`))
    : Promise.reject(new ApiError(__('Workflow not found.', 'yaymatik-automation-for-woocommerce'), 404));

/** New inactive workflow. Issues are allowed. */
/** Without a name and graph the server creates a blank "New workflow" with an unchosen trigger. */
/** `template`: the library template's id, kept only for a template a module lists and doesn't hide. */
export const createWorkflow = (workflow: Partial<Pick<Workflow, 'name' | 'graph'>> & { template?: string } = {}) =>
  request<Workflow>(api.post('workflows', { json: workflow }));

/**
 * Saves the name and/or graph; issues are allowed. The server puts the graph into the live workflow
 * when inactive, or into the draft when active. `options` tunes the request (e.g. `retry`).
 */
/** `settings` takes the run limit and Transactional emails only; `replaces` changes through Hand over. */
export type WorkflowChanges = Partial<Pick<Workflow, 'name' | 'graph'>> & {
  settings?: Partial<Pick<Workflow['settings'], 'runLimit' | 'transactional'>>;
};

export const updateWorkflow = (id: string, changes: WorkflowChanges, options?: Pick<Options, 'retry'>) =>
  request<Workflow>(api.put(`workflows/${id}`, { ...options, json: changes }));

/** 400 with `issues` when the workflow has any. */
/** `handOver`: the plugin features it sends in the plugin's place once active; `giveBack`: held ones it stops sending. */
export const activateWorkflow = (id: string, handOver: string[] = [], giveBack: string[] = []) =>
  request<Workflow>(api.post(`workflows/${id}/activate`, { json: { handOver, giveBack } }));

/** Hands a plugin feature to the workflow, or (false) back to the plugin. */
export const handOverFeature = (id: string, feature: string, handOver: boolean) =>
  request<Workflow>(api.post(`workflows/${id}/handover`, { json: { feature, handOver } }));

/** A new inactive workflow copied from a plugin feature's settings. */
export const upgradeToWorkflow = (feature: string) =>
  request<Workflow>(api.post('workflows/upgrade', { json: { feature } }));

/** Always allowed. A draft, if any, becomes the workflow's content. */
export const deactivateWorkflow = (id: string) => request<Workflow>(api.post(`workflows/${id}/deactivate`));

/** Draft → live. 400 with `issues` when the draft has any; 409 without a draft. */
export const applyDraft = (id: string) => request<Workflow>(api.post(`workflows/${id}/apply`));

export const discardDraft = (id: string) => request<Workflow>(api.delete(`workflows/${id}/draft`));

export const deleteWorkflow = (id: string) => request<{ deleted: boolean }>(api.delete(`workflows/${id}`));

/** Version history, newest first, 10 per page. `page` is 1-based. */
export const listVersions = (id: string, page: number) =>
  request<WorkflowVersionsPage>(api.get(`workflows/${id}/versions`, { searchParams: { page } }));

/** One page of a workflow's runs, newest first. `page` is 1-based; no `statuses` = all; no `mode` = live and test. */
export const listRuns = (id: string, page: number, statuses: RunStatus[], mode?: RunMode) =>
  request<WorkflowRunsPage>(
    api.get(`workflows/${id}/runs`, {
      searchParams: { page, ...(statuses.length && { status: statuses.join(',') }), ...(mode && { mode }) },
    }),
  );

/** `POST /workflows/{id}/run-now`: a live run of an active Manual workflow, queued; answers with the run. */
export const runNow = (id: string) => request<RunDetail>(api.post(`workflows/${id}/run-now`));

/**
 * `POST /workflows/{id}/test-run`: runs the latest saved version on `subject` (an order or user id; 0 when the
 * trigger picks nothing) in the request, with no effects; answers with the finished run. 400 with `issues`.
 */
export const testRun = (id: string, subject: number) =>
  // The whole run happens in the request.
  request<TestRunResult>(api.post(`workflows/${id}/test-run`, { json: { subject }, timeout: 120000 }));

/** What a test would start on; `subject` 0 = the newest order. */
export const lookupTestSubject = (id: string, subject: number) =>
  request<TestSubjectLookup>(api.get(`workflows/${id}/test-subject`, { searchParams: { subject } }));

/** Run ids are row ids; a non-numeric one can't exist (e.g. a mistyped `?run=` link). */
export const getRun = (id: string) =>
  /^\d+$/.test(id)
    ? request<RunDetail>(api.get(`runs/${id}`))
    : Promise.reject(new ApiError(__('Run not found.', 'yaymatik-automation-for-woocommerce'), 404));

/** `POST /runs/{id}/replay`: a failed run goes on from its failed step; answers with the run. */
export const replayRun = (id: string) => request<RunDetail>(api.post(`runs/${id}/replay`));

/** One page of a loop's items in a run; `row` is the loop's row id, `page` 1-based. */
export const getRunItems = (runId: string, row: string, page: number) =>
  request<RunItemsPage>(api.get(`runs/${runId}/items`, { searchParams: { row, page } }));

/** `POST /workflows/{id}/editor`. */
export interface StepEditorTarget {
  url: string;
  sample: { orderId: number | null; userId: number | null };
}

/** An email step's unsaved config and the graph it sits in, as the editor has them. */
export interface EmailStepInput {
  nodeId: string;
  config: Record<string, unknown>;
  graph: WorkflowGraph;
  /** Preview only: an iframe editor's unsaved design in place of the step's `build`. */
  design?: { subject?: string; html: string };
}

/** Renders only: no coupon, no run. 400 with `issues` when the step's settings have any. */
export const previewEmail = (id: string, input: EmailStepInput) =>
  request<EmailPreview>(api.post(`workflows/${id}/preview`, { json: input }));

/** Another plugin's editor for a step (`editor` in its catalog): a same-origin URL and the sample Preview uses. */
export const openStepEditor = (id: string, input: EmailStepInput) =>
  request<StepEditorTarget>(api.post(`workflows/${id}/editor`, { json: input }));

/** Sends to the user's test address, subject prefixed "[Test]". 400 with `issues` as for Preview. */
export const sendTestEmail = (id: string, input: EmailStepInput) =>
  // A slow mail server can take longer than the client's usual timeout.
  request<EmailTestResult>(api.post(`workflows/${id}/send-test`, { json: input, timeout: 60000 }));
