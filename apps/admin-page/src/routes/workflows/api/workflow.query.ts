import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import type { RunDetail, RunMode, RunStatus, Workflow } from '@yaymatik/types';

import {
  activateWorkflow,
  ApiError,
  applyDraft,
  createWorkflow,
  deactivateWorkflow,
  deleteWorkflow,
  discardDraft,
  getRun,
  getRunItems,
  getWorkflow,
  handOverFeature,
  listRuns,
  listSimilarWorkflows,
  listVersions,
  listWorkflows,
  lookupTestSubject,
  replayRun,
  runNow,
  testRun,
  updateWorkflow,
  upgradeToWorkflow,
  type WorkflowChanges,
} from './workflow.api';

export const workflowKeys = {
  all: ['workflows'] as const,
  list: () => [...workflowKeys.all, 'list'] as const,
  detail: (id: string) => [...workflowKeys.all, 'detail', id] as const,
  versions: (id: string) => [...workflowKeys.all, 'versions', id] as const,
  similar: (id: string) => [...workflowKeys.all, 'similar', id] as const,
  versionsPage: (id: string, page: number) => [...workflowKeys.versions(id), page] as const,
  runs: (id: string) => [...workflowKeys.all, 'runs', id] as const,
  runsPage: (id: string, page: number, statuses: RunStatus[], mode?: RunMode) =>
    [...workflowKeys.runs(id), statuses, mode ?? 'all', page] as const,
  testSubject: (id: string, subject: number) => [...workflowKeys.all, 'test-subject', id, subject] as const,
  run: (workflowId: string, runId: string) => [...workflowKeys.runs(workflowId), 'detail', runId] as const,
  runItems: (workflowId: string, runId: string, row: string, page: number) =>
    [...workflowKeys.run(workflowId, runId), 'items', row, page] as const,
};

// Something missing stays missing, so don't delay the message; retry anything else (blips, timeouts).
const retryUnlessNotFound = (failureCount: number, error: Error) =>
  !(error instanceof ApiError && error.status === 404) && failureCount < 2;

export function useWorkflowsQuery() {
  return useQuery({
    queryKey: workflowKeys.list(),
    queryFn: listWorkflows,
  });
}

/** Server state: the last saved workflow. The editable draft lives in the form, not here. */
export function useWorkflowQuery(id: string) {
  const queryClient = useQueryClient();

  return useQuery({
    queryKey: workflowKeys.detail(id),
    queryFn: () => getWorkflow(id),
    // Opened from the list: the row already holds this workflow, so render it right away.
    initialData: () => queryClient.getQueryData<Workflow[]>(workflowKeys.list())?.find((w) => w.id === id),
    initialDataUpdatedAt: () => queryClient.getQueryState(workflowKeys.list())?.dataUpdatedAt,
    retry: retryUnlessNotFound,
  });
}

/** Read on each opening of the Activate dialog, never from the cache: another tab may have activated one since. */
export function useSimilarWorkflowsQuery(id: string, open: boolean) {
  return useQuery({
    queryKey: workflowKeys.similar(id),
    queryFn: () => listSimilarWorkflows(id),
    enabled: open,
    staleTime: 0,
    gcTime: 0,
    // A refetch hides the notice while it runs, and a failed read should show none at once, not after retries.
    refetchOnWindowFocus: false,
    retry: false,
  });
}

/** One page of version history. Keeps showing the previous page while the next one loads. */
export function useWorkflowVersionsQuery(id: string, page: number) {
  return useQuery({
    queryKey: workflowKeys.versionsPage(id, page),
    queryFn: () => listVersions(id, page),
    placeholderData: keepPreviousData,
  });
}

/**
 * One page of a workflow's runs. Keeps showing the previous page while the next one loads, but not
 * the previous filter's rows under a new filter.
 */
export function useWorkflowRunsQuery(id: string, page: number, statuses: RunStatus[], mode?: RunMode) {
  const filterKey = workflowKeys.runsPage(id, page, statuses, mode).slice(0, -1);
  return useQuery({
    queryKey: workflowKeys.runsPage(id, page, statuses, mode),
    queryFn: () => listRuns(id, page, statuses, mode),
    placeholderData: (previous, previousQuery) =>
      previousQuery && JSON.stringify(previousQuery.queryKey.slice(0, -1)) === JSON.stringify(filterKey)
        ? previous
        : undefined,
  });
}

/** One run of the workflow, with its steps; none while `runId` is null. Under the workflow's runs key, so they refresh together. */
export function useRunQuery(workflowId: string, runId: string | null) {
  return useQuery({
    queryKey: workflowKeys.run(workflowId, runId ?? ''),
    queryFn: () => getRun(runId ?? ''),
    enabled: runId !== null,
    retry: retryUnlessNotFound,
    // Run now's run is queued: read it again until it ends or waits.
    refetchInterval: (query) => (isUnderway(query.state.data) ? RUN_REFETCH_MS : false),
  });
}

const RUN_REFETCH_MS = 2000;

const isUnderway = (run: RunDetail | undefined) => run?.status === 'queued' || run?.status === 'running';

/** The order or customer a test would start on, read as the id is typed; `subject` 0 = the newest order. */
export function useTestSubjectQuery(workflowId: string, subject: number, enabled: boolean) {
  return useQuery({
    queryKey: workflowKeys.testSubject(workflowId, subject),
    queryFn: () => lookupTestSubject(workflowId, subject),
    enabled,
    placeholderData: keepPreviousData,
  });
}

/** After a run starts: it is in the cache for its sheet, and the runs and "Last run" are read again. */
function useStartedRun(workflowId: string) {
  const queryClient = useQueryClient();
  return (run: RunDetail) => {
    queryClient.setQueryData(workflowKeys.run(workflowId, run.id), run);
    void queryClient.invalidateQueries({ queryKey: workflowKeys.runs(workflowId) });
    void queryClient.invalidateQueries({ queryKey: workflowKeys.detail(workflowId) });
    void queryClient.invalidateQueries({ queryKey: workflowKeys.list() });
  };
}

export function useRunNowMutation(workflowId: string) {
  const started = useStartedRun(workflowId);
  return useMutation({ mutationFn: () => runNow(workflowId), onSuccess: started });
}

export function useTestRunMutation(workflowId: string) {
  const started = useStartedRun(workflowId);
  return useMutation({
    mutationFn: (subject: number) => testRun(workflowId, subject),
    onSuccess: (result) => started(result.run),
  });
}

/** A page of a loop's items in a run, when the run didn't bring it. Under the run's key, so they refresh together. */
export function useRunItemsQuery(workflowId: string, runId: string, row: string, page: number, enabled: boolean) {
  return useQuery({
    queryKey: workflowKeys.runItems(workflowId, runId, row, page),
    queryFn: () => getRunItems(runId, row, page),
    enabled,
    placeholderData: keepPreviousData,
    retry: retryUnlessNotFound,
  });
}

interface MutationCallbacks {
  onSaved?: (saved: Workflow) => void;
  onFailed?: (error: Error) => void;
}

/**
 * Any request that returns the updated workflow. Seeds the detail cache with the result and refreshes
 * the list. `onSaved` / `onFailed` run even if the calling component has unmounted, unlike callbacks
 * passed to `mutate()`.
 */
function useWorkflowMutation<V extends { id?: string }>(
  mutationFn: (variables: V) => Promise<Workflow>,
  { onSaved, onFailed }: MutationCallbacks = {},
) {
  const queryClient = useQueryClient();

  return useMutation({
    mutationFn,
    // Stop an in-flight refetch from landing after the save and overwriting it with older data.
    onMutate: ({ id }) => (id ? queryClient.cancelQueries({ queryKey: workflowKeys.detail(id) }) : undefined),
    onSuccess: (saved) => {
      // Seeds the editor (right after a draft is created, and when re-opened) without a refetch.
      queryClient.setQueryData(workflowKeys.detail(saved.id), saved);
      // Not awaited: callers (e.g. opening a new draft) shouldn't wait for the list to refetch.
      void queryClient.invalidateQueries({ queryKey: workflowKeys.list() });
      // Every save can add or change a version.
      void queryClient.invalidateQueries({ queryKey: workflowKeys.versions(saved.id) });
      // Custom field names the saved graph reads or writes: fetched again by the next field that suggests them, not on each autosave.
      void queryClient.invalidateQueries({ queryKey: ['search', 'customer-meta-keys'], refetchType: 'none' });
      onSaved?.(saved);
    },
    onError: (error) => onFailed?.(error),
  });
}

type CreateVariables = Partial<Pick<Workflow, 'name' | 'graph'>> & { template?: string; id?: never };

export const useCreateWorkflowMutation = (callbacks?: MutationCallbacks) =>
  useWorkflowMutation<CreateVariables>(createWorkflow, callbacks);

export const useUpgradeMutation = () =>
  useWorkflowMutation(({ feature }: { feature: string; id?: never }) => upgradeToWorkflow(feature));

/** Rejects with `ApiError.issues`. */
export const useActivateMutation = () =>
  useWorkflowMutation(({ id, handOver, giveBack }: { id: string; handOver?: string[]; giveBack?: string[] }) =>
    activateWorkflow(id, handOver, giveBack),
  );

export const useHandOverMutation = () =>
  useWorkflowMutation(({ id, feature, handOver }: { id: string; feature: string; handOver: boolean }) =>
    handOverFeature(id, feature, handOver),
  );

export const useUpdateWorkflowMutation = (callbacks?: MutationCallbacks) =>
  useWorkflowMutation(({ id, ...changes }: { id: string } & WorkflowChanges) => updateWorkflow(id, changes), callbacks);

/**
 * Autosave's graph save. No ky retries: a failure shows at once (the status pill has Retry, and the
 * next edit saves again), instead of after several seconds of silent retries, e.g. when leaving.
 */
export const useAutosaveMutation = () =>
  useWorkflowMutation(({ id, graph }: Pick<Workflow, 'id' | 'graph'>) => updateWorkflow(id, { graph }, { retry: 0 }));

const workflowActions = {
  deactivate: deactivateWorkflow,
  apply: applyDraft,
  discard: discardDraft,
};

/** Deactivate, update (`apply`) or discard the draft. Update rejects with `ApiError.issues`. */
export function useWorkflowActionMutation(action: keyof typeof workflowActions, callbacks?: MutationCallbacks) {
  const queryClient = useQueryClient();
  return useWorkflowMutation(({ id }: { id: string }) => workflowActions[action](id), {
    ...callbacks,
    onSaved: (saved) => {
      // Deactivate and Update cancel waiting runs.
      if (action === 'deactivate' || action === 'apply') {
        void queryClient.invalidateQueries({ queryKey: workflowKeys.runs(saved.id) });
      }
      callbacks?.onSaved?.(saved);
    },
  });
}

/** Runs a failed run again; the run, the workflow ("Last run") and the run lists are read again. */
export function useReplayRunMutation(workflowId: string) {
  const queryClient = useQueryClient();

  return useMutation({
    mutationFn: (runId: string) => replayRun(runId),
    onSuccess: (run) => {
      queryClient.setQueryData(workflowKeys.run(workflowId, run.id), run);
      void queryClient.invalidateQueries({ queryKey: workflowKeys.detail(workflowId) });
      void queryClient.invalidateQueries({ queryKey: workflowKeys.runs(workflowId) });
      void queryClient.invalidateQueries({ queryKey: workflowKeys.list() });
    },
    // Refused: the run is not what the sheet shows (replayed elsewhere, its workflow turned off).
    onError: (_error, runId) => void queryClient.invalidateQueries({ queryKey: workflowKeys.run(workflowId, runId) }),
  });
}

export function useDeleteWorkflowMutation() {
  const queryClient = useQueryClient();

  return useMutation({
    mutationFn: (id: string) => deleteWorkflow(id),
    onSuccess: (_, id) => {
      queryClient.removeQueries({ queryKey: workflowKeys.detail(id) });
      queryClient.removeQueries({ queryKey: workflowKeys.versions(id) });
      queryClient.setQueryData<Workflow[]>(workflowKeys.list(), (list) => list?.filter((w) => w.id !== id));
    },
  });
}
