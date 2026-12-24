import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';

import {
  checkAccount,
  createAccount,
  deleteAccount,
  getAccounts,
  getApps,
  getRemoteList,
  updateAccount,
  type AccountInput,
} from './integrations.api';

const appsKey = ['apps'] as const;
const accountsKey = (app: string) => ['accounts', app] as const;

export const useAppsQuery = () => useQuery({ queryKey: appsKey, queryFn: getApps });

/** Refetched on focus: an account added in another tab shows up in a step's picker. */
export const useAccountsQuery = (app: string) =>
  useQuery({ queryKey: accountsKey(app), queryFn: () => getAccounts(app), enabled: !!app });

/** Create (no `id`) or update; the app's list and the cards' counts reload after. */
export function useSaveAccount(app: string, id?: number) {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (input: AccountInput) => (id ? updateAccount(id, input) : createAccount(input)),
    onSuccess: () =>
      Promise.all([
        queryClient.invalidateQueries({ queryKey: accountsKey(app) }),
        queryClient.invalidateQueries({ queryKey: appsKey }),
      ]),
  });
}

export function useDeleteAccount(app: string) {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: deleteAccount,
    onSettled: () =>
      Promise.all([
        queryClient.invalidateQueries({ queryKey: accountsKey(app) }),
        queryClient.invalidateQueries({ queryKey: appsKey }),
      ]),
  });
}

export const useCheckAccount = () =>
  useMutation({ mutationFn: ({ input, id }: { input: AccountInput; id?: number }) => checkAccount(input, id) });

const remoteListKey = (app: string, list: string, account: number | null) =>
  ['remote-list', app, list, account] as const;

/** The server keeps a list an hour, so it isn't refetched on focus; Refresh asks the service again. */
export function useRemoteList(app: string, list: string, account: number | null) {
  const queryClient = useQueryClient();
  const key = remoteListKey(app, list, account);
  const query = useQuery({
    queryKey: key,
    queryFn: () => getRemoteList(app, list, account!),
    enabled: !!app && account !== null,
    staleTime: Infinity,
    retry: false,
    refetchOnWindowFocus: false,
  });
  const refresh = useMutation({
    mutationFn: () => getRemoteList(app, list, account!, true),
    onSuccess: (items) => queryClient.setQueryData(key, items),
  });
  return { query, refresh };
}
