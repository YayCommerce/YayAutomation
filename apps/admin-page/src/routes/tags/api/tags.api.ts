import type { ResponsePromise } from 'ky';
import { __ } from '@wordpress/i18n';

import { api } from '@/lib/api/api';
import { getErrorJson } from '@/lib/helpers/response.helper';

/** A row of PHP `TagRoutes::page()`. */
export interface TagRow {
  key: string;
  name: string;
  customers: number;
  orders: number;
  usedIn: { id: string; name: string }[];
}

export interface TagPage {
  items: TagRow[];
  hasMore: boolean;
}

/** A failed request with the server's message (409: the name is taken; 503: the tables are being set up). */
export class TagError extends Error {
  constructor(
    message: string,
    readonly status?: number,
  ) {
    super(message);
  }
}

async function request<T>(response: ResponsePromise): Promise<T> {
  try {
    return await response.json<T>();
  } catch (error) {
    const json = await getErrorJson(error).catch(() => undefined);
    const status = (error as { response?: Response }).response?.status;
    throw new TagError(
      typeof json?.message === 'string'
        ? json.message
        : __('The server didn’t answer.', 'yaymatik-automation-for-woocommerce'),
      status,
    );
  }
}

export const listTags = (term: string, page: number) =>
  request<TagPage>(api.get('tags', { searchParams: { term, page: String(page) } }));

export const renameTag = (key: string, name: string) =>
  request<{ key: string; name: string }>(api.patch(`tags/${key}`, { json: { name } }));

export const deleteTag = (key: string) => request<{ deleted: true }>(api.delete(`tags/${key}`));
