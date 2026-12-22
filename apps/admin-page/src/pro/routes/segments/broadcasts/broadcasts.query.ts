import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import type { EmailPreview, EmailTestResult } from '@yaymatik/types';

import { api } from '@/lib/api/api';
import { request } from '@/routes/workflows/api/workflow.api';

export type BroadcastStatus = 'draft' | 'scheduled' | 'sending' | 'sent';

/** Send email's settings a broadcast keeps; `to` is always each customer. */
export interface BroadcastEmail {
  subject: string;
  preheader: string;
  heading: string;
  message: string;
}

/** Mirrors PHP `Broadcasts::report()`: counts are null once run history cleanup removed the run. */
export interface BroadcastReport {
  /** Customers in the segment when it sent. */
  total: number | null;
  done: number | null;
  sent: number | null;
  failed: number | null;
  /** Unsubscribed before it sent. */
  skipped: number | null;
  /** Unsubscribed since it sent. */
  unsubscribed: number | null;
  startedAt: string | null;
  finishedAt: string | null;
  finished: boolean;
  error: string | null;
  failures: { email: string; reason: string; at: string | null }[];
}

/** Mirrors PHP `Broadcasts::rows()`. */
export interface BroadcastRow {
  id: number;
  subject: string;
  segmentId: number;
  /** Null once the segment is deleted. */
  segment: string | null;
  status: BroadcastStatus;
  /** Sent, scheduled for, or last changed. */
  date: string;
  report: Omit<BroadcastReport, 'failures'> | null;
}

/** Mirrors PHP `Broadcasts::detail()`. */
export interface Broadcast {
  id: number;
  segmentId: number;
  segment: string | null;
  email: BroadcastEmail;
  sendAt: string | null;
  status: BroadcastStatus;
  date: string;
  report: BroadcastReport | null;
}

export interface BroadcastChanges {
  segmentId: number;
  email: BroadcastEmail;
}

const POLL_MS = 3000;

/** The segments list shows how many broadcasts use each segment. */
const SEGMENTS_LIST = ['segments', 'list'];

const keys = {
  all: ['broadcasts'] as const,
  list: () => [...keys.all, 'list'] as const,
  detail: (id: number) => [...keys.all, 'detail', id] as const,
  audience: (segment: number) => [...keys.all, 'audience', segment] as const,
};

export const useBroadcastsQuery = () =>
  useQuery({
    queryKey: keys.list(),
    queryFn: () => request<BroadcastRow[]>(api.get('broadcasts')),
    refetchInterval: (query) => (query.state.data?.some((row) => row.status === 'sending') ? POLL_MS : false),
  });

export const useBroadcastQuery = (id: number) =>
  useQuery({
    queryKey: keys.detail(id),
    enabled: id > 0,
    retry: false,
    queryFn: () => request<Broadcast>(api.get(`broadcasts/${id}`)),
    refetchInterval: (query) => (query.state.data?.status === 'sending' ? POLL_MS : false),
  });

/** Who the segment holds now and how many of them unsubscribed. */
export const useAudienceQuery = (segment: number) =>
  useQuery({
    queryKey: keys.audience(segment),
    enabled: segment > 0,
    retry: false,
    queryFn: () =>
      request<{ total: number; unsubscribed: number }>(api.get('broadcasts/audience', { searchParams: { segment } })),
  });

/** Creates when `id` is 0, else saves; a scheduled broadcast goes back to a draft. */
export function useSaveBroadcastMutation() {
  const client = useQueryClient();
  return useMutation({
    mutationFn: ({ id, changes }: { id: number; changes: BroadcastChanges }) =>
      request<Broadcast>(
        id ? api.put(`broadcasts/${id}`, { json: changes }) : api.post('broadcasts', { json: changes }),
      ),
    onSuccess: (broadcast) => {
      client.setQueryData(keys.detail(broadcast.id), broadcast);
      return Promise.all([
        client.invalidateQueries({ queryKey: keys.list() }),
        client.invalidateQueries({ queryKey: SEGMENTS_LIST }),
      ]);
    },
  });
}

/** `sendAt` null sends now; a store time `Y-m-d H:i` schedules it. */
export function useSendBroadcastMutation() {
  const client = useQueryClient();
  return useMutation({
    mutationFn: ({ id, sendAt }: { id: number; sendAt: string | null }) =>
      request<Broadcast>(api.post(`broadcasts/${id}/send`, { json: sendAt ? { sendAt } : {} })),
    onSuccess: (broadcast) => {
      client.setQueryData(keys.detail(broadcast.id), broadcast);
      return client.invalidateQueries({ queryKey: keys.list() });
    },
  });
}

/** A new draft with the same segment and email. */
export function useCopyBroadcastMutation() {
  const client = useQueryClient();
  return useMutation({
    mutationFn: (id: number) => request<Broadcast>(api.post(`broadcasts/${id}/copy`)),
    onSuccess: (broadcast) => {
      client.setQueryData(keys.detail(broadcast.id), broadcast);
      return Promise.all([
        client.invalidateQueries({ queryKey: keys.list() }),
        client.invalidateQueries({ queryKey: SEGMENTS_LIST }),
      ]);
    },
  });
}

export function useDeleteBroadcastMutation() {
  const client = useQueryClient();
  return useMutation({
    mutationFn: (id: number) => request<{ deleted: boolean }>(api.delete(`broadcasts/${id}`)),
    onSuccess: () =>
      Promise.all([
        client.invalidateQueries({ queryKey: keys.all }),
        client.invalidateQueries({ queryKey: SEGMENTS_LIST }),
      ]),
  });
}

export const previewBroadcast = (changes: BroadcastChanges) =>
  request<EmailPreview>(api.post('broadcasts/preview', { json: changes }));

export const sendTestBroadcast = (changes: BroadcastChanges & { to: string }) =>
  request<EmailTestResult>(api.post('broadcasts/send-test', { json: changes }));
