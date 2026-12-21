import { useMutation, useQueryClient } from '@tanstack/react-query';
import { __ } from '@wordpress/i18n';

import { api } from '@/lib/api/api';
import { getErrorJson } from '@/lib/helpers/response.helper';

/** A tag as PHP `TagRoutes` answers it. */
export interface TagRef {
  key: string;
  name: string;
}

// Its own fetch: `steps/` doesn't import `api/` (dev convention).
const createTag = async (name: string) => {
  try {
    return await api.post('tags', { json: { name } }).json<TagRef>();
  } catch (error) {
    const json = await getErrorJson(error).catch(() => undefined);
    throw new Error(
      typeof json?.message === 'string'
        ? json.message
        : __('Couldn’t create the tag. Try again.', 'yaymatik-automation-for-woocommerce'),
    );
  }
};

/** The tag a typed name means, made on the server when there is none. */
export const useCreateTag = () => {
  const client = useQueryClient();
  return useMutation({
    mutationFn: createTag,
    onSuccess: () => void client.invalidateQueries({ queryKey: ['search', 'tag'] }),
  });
};
