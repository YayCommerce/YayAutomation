import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';

import { api } from '@/lib/api/api';
import { request } from '@/routes/workflows/api/workflow.api';

/** Mirrors PHP `LearnedFields::of()`. */
export interface LearnedField {
  key: string;
  type: 'text' | 'number' | 'boolean' | 'email';
  sample: string;
}

/** Mirrors PHP `IncomingHooks::present()`. */
export interface IncomingHook {
  url: string;
  /** '' when it can't be read since the site moved: only a new one helps. */
  secret: string;
  listening: boolean;
  /** Fields of the last test call; null until one comes after Listen. */
  sample: LearnedField[] | null;
  sampledAt: string | null;
}

/** Mirrors PHP `IncomingHooks::all()`. */
export interface IncomingHookRow {
  workflowId: string;
  workflow: string;
  url: string;
  lastCallAt: string | null;
  callsToday: number;
  status: 'receiving' | 'limited' | 'off';
}

const hooksKey = ['hooks'] as const;
const hookKey = (workflowId: string) => ['hook', workflowId] as const;

export const useHooksQuery = (enabled: boolean) =>
  useQuery({ queryKey: hooksKey, queryFn: () => request<IncomingHookRow[]>(api.get('hooks')), enabled });

/** Made on first ask. Polled while it listens, until the test call comes. */
export const useHookQuery = (workflowId: string) =>
  useQuery({
    queryKey: hookKey(workflowId),
    queryFn: () => request<IncomingHook>(api.get(`workflows/${workflowId}/hook`)),
    enabled: !!workflowId,
    refetchInterval: (query) => (query.state.data?.listening ? 2000 : false),
  });

export function useListenMutation(workflowId: string) {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (on: boolean) =>
      request<IncomingHook>(
        on ? api.post(`workflows/${workflowId}/hook/listen`) : api.delete(`workflows/${workflowId}/hook/listen`),
      ),
    onSuccess: (hook) => queryClient.setQueryData(hookKey(workflowId), hook),
  });
}

export function useRotateSecretMutation() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (workflowId: string) => request<IncomingHook>(api.post(`workflows/${workflowId}/hook/secret`)),
    onSuccess: (hook, workflowId) => {
      queryClient.setQueryData(hookKey(workflowId), hook);
      return queryClient.invalidateQueries({ queryKey: hooksKey });
    },
  });
}
