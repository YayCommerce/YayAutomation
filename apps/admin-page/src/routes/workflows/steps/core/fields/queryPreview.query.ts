import { keepPreviousData, useQuery } from '@tanstack/react-query';

import { api } from '@/lib/api/api';

/** What `POST query/preview` gives: the first rows and a count that stops at 1,001. Mirrors PHP `QueryRoutes`. */
export interface QueryPreview {
  rows: { id: number; label: string }[];
  count: number;
}

/** Where the preview's count stops: past it the panel says "1,000+". Mirrors PHP `GetData::PREVIEW_COUNT_CAP`. */
export const PREVIEW_COUNT_CAP = 1000;

/** A Get data step's rows as its settings are now; only while `enabled` (the settings are valid). */
export const useQueryPreview = (step: string, config: unknown, enabled: boolean) =>
  useQuery({
    queryKey: ['query-preview', step, config],
    enabled,
    retry: false,
    // The last rows stay while the next settings load.
    placeholderData: keepPreviousData,
    queryFn: () => api.post('query/preview', { json: { step, config } }).json<QueryPreview>(),
  });
