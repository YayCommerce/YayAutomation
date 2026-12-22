import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';

import {
  checkAccount,
  createAccount,
  deleteAccount,
  getAccounts,
  getApps,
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
