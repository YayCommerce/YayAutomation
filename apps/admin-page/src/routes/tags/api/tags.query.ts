import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';

import { deleteTag, listTags, renameTag } from './tags.api';

const tagsKey = ['tags'] as const;

/** One page of the Tags page; the last page stays while the next one loads. */
export const useTagsQuery = (term: string, page: number) =>
  useQuery({
    queryKey: [...tagsKey, term, page],
    queryFn: () => listTags(term, page),
    placeholderData: keepPreviousData,
    retry: 1,
  });

/** After a change, the pages here and the tag pickers' lists read again. */
const useRefresh = () => {
  const client = useQueryClient();
  return () => {
    void client.invalidateQueries({ queryKey: tagsKey });
    void client.invalidateQueries({ queryKey: ['search', 'tag'] });
  };
};

export const useRenameTag = () => {
  const refresh = useRefresh();
  return useMutation({
    mutationFn: ({ key, name }: { key: string; name: string }) => renameTag(key, name),
    onSuccess: refresh,
  });
};

export const useDeleteTag = () => {
  const refresh = useRefresh();
  return useMutation({ mutationFn: deleteTag, onSuccess: refresh });
};
