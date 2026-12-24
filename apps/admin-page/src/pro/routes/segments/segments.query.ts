import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';

import { api } from '@/lib/api/api';
import { request } from '@/routes/workflows/api/workflow.api';
import type { CriteriaConfig } from '@/routes/workflows/steps/conditions/criteria/schema';

/** A saved segment. Mirrors PHP `SegmentStore`. */
export interface Segment extends CriteriaConfig {
  id: number;
  name: string;
  templateId: string;
}

/** A segment in the list: who matches now (null when its rules no longer check) and how many workflows and broadcasts use it. */
export interface SegmentRow extends Segment {
  count: number | null;
  workflows: number;
  broadcasts: number;
}

/** Mirrors PHP `SegmentTemplates::all()`; `plugin` is empty for core's. */
export interface SegmentTemplate extends CriteriaConfig {
  id: string;
  label: string;
  description: string;
  plugin: string;
}

/** Mirrors PHP `Segments::preview()`. */
export interface SegmentPreview {
  count: number;
  rows: { id: string; name: string; email: string; guest: boolean; orders: number; spent: string; last: string }[];
}

export type SegmentChanges = CriteriaConfig & { name: string; templateId?: string };

const keys = {
  all: ['segments'] as const,
  list: () => [...keys.all, 'list'] as const,
  detail: (id: number) => [...keys.all, 'detail', id] as const,
  count: (id: number) => [...keys.all, 'count', id] as const,
  templates: () => [...keys.all, 'templates'] as const,
  preview: (id: number, criteria: CriteriaConfig) => [...keys.all, 'preview', id, criteria] as const,
};

export const useSegmentsQuery = () =>
  useQuery({ queryKey: keys.list(), queryFn: () => request<SegmentRow[]>(api.get('segments')) });

/** One segment's count, for a store where the list leaves counts out. */
export const useSegmentCountQuery = (id: number) =>
  useQuery({
    queryKey: keys.count(id),
    retry: false,
    queryFn: () => request<{ count: number | null }>(api.get(`segments/${id}/count`)),
  });

export const useSegmentQuery = (id: number) =>
  useQuery({
    queryKey: keys.detail(id),
    enabled: id > 0,
    retry: false,
    queryFn: () => request<Segment>(api.get(`segments/${id}`)),
  });

export const useSegmentTemplatesQuery = () =>
  useQuery({
    queryKey: keys.templates(),
    staleTime: Infinity,
    queryFn: () => request<SegmentTemplate[]>(api.get('segments/templates')),
  });

/** Who matches the rules as they are now; `id`: the segment being edited, 0 for a new one. */
export const useSegmentPreview = (id: number, criteria: CriteriaConfig, enabled: boolean) =>
  useQuery({
    queryKey: keys.preview(id, criteria),
    enabled,
    retry: false,
    placeholderData: keepPreviousData,
    queryFn: () => request<SegmentPreview>(api.post('segments/preview', { json: { ...criteria, id } })),
  });

/** Creates when `id` is 0, else saves the segment. */
export function useSaveSegmentMutation(id: number) {
  const client = useQueryClient();
  return useMutation({
    mutationFn: (changes: SegmentChanges) =>
      request<Segment>(id ? api.put(`segments/${id}`, { json: changes }) : api.post('segments', { json: changes })),
    onSuccess: (segment) => {
      client.setQueryData(keys.detail(segment.id), segment);
      return client.invalidateQueries({ queryKey: keys.list() });
    },
  });
}

export function useDeleteSegmentMutation() {
  const client = useQueryClient();
  return useMutation({
    mutationFn: (id: number) => request<{ deleted: boolean }>(api.delete(`segments/${id}`)),
    onSuccess: () => client.invalidateQueries({ queryKey: keys.list() }),
  });
}
