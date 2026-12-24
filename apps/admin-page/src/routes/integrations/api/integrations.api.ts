import { api } from '@/lib/api/api';
import { request } from '@/routes/settings/api/request';

/** PHP `AppType::to_client()` plus the counts `IntegrationRoutes::apps()` adds. */
export interface AppTypeMeta {
  id: string;
  label: string;
  description: string;
  /** A lucide name. */
  icon: string;
  kind: 'service' | 'api';
  /** Which steps use its connections. */
  usedIn: string;
  /** What the secret is called, e.g. "API key". */
  secretLabel: string;
  /** What the secret is, for a help tip; '' for none. */
  secretTip: string;
  /** The connection name's example. */
  namePlaceholder: string;
  /** Steps to get the secret, shown when adding a connection. */
  setup: {
    title: string;
    body: string;
    link?: { label: string; url: string };
    copy?: { label: string; text: string };
  }[];
  /** Plain fields a connection keeps beside its secret. */
  fields: { key: string; label: string; placeholder?: string; default?: string; tip?: string }[];
  /** Steps that sign in with it. */
  accounts: number;
  /** Accounts whose secret can't be read since the site moved. */
  reenter: number;
  /** Needs YayMatik Pro: shown locked. */
}

/** A plugin with steps, other than YayMatik and WooCommerce. */
export interface IntegrationPlugin {
  id: string;
  label: string;
  description: string;
  active: boolean;
  /** One-colour SVG drawn as a mask; '' when off and never seen this load. */
  logo: string;
  /** wordpress.org icon of a Yay plugin; ''. */
  icon: string;
  /** Set on a known Yay plugin that hasn't run here: false when not installed. */
  installed?: boolean;
  /** Its wordpress.org slug; '' when it isn't there. */
  slug?: string;
}

export interface AppsResponse {
  apps: AppTypeMeta[];
  plugins: IntegrationPlugin[];
}

/** PHP `Accounts::present()`: never the secret. */
export interface Account {
  id: number;
  app: string;
  label: string;
  fields: Record<string, string>;
  /** '' when the secret is short or can't be read. */
  last4: string;
  /** `reenter`: the key can't be read; `refused`: the service refused it on the last run, and it's still tried. */
  status: 'ok' | 'reenter' | 'refused';
  usedBy: { id: string; name: string }[];
  createdAt: string;
}

/** What the account form sends; a blank `secret` keeps the saved one. */
export interface AccountInput {
  app: string;
  label: string;
  secret: string;
  fields: Record<string, string>;
}

/** PHP `RemoteLists::get()`: one item of a service's list. */
interface RemoteItem {
  value: string;
  label: string;
  /** Muted after the label, e.g. "12 members"; ''. */
  hint: string;
}

export interface AccountCheck {
  ok: boolean;
  message: string;
  /** A name the service gives the account, e.g. the workspace's. */
  label?: string;
}

/** A refused request; `field` is the form field it's about. */
export class AccountError extends Error {
  constructor(
    message: string,
    readonly field = '',
  ) {
    super(message);
  }
}

const accountRequest = <T>(response: Parameters<typeof request>[0]) =>
  request<T>(response, (message, json) => {
    const field = (json as { data?: { field?: unknown } } | null)?.data?.field;
    return new AccountError(message, typeof field === 'string' ? field : '');
  });

export const getApps = () => request<AppsResponse>(api.get('apps'));

export const getAccounts = (app: string) => request<Account[]>(api.get('accounts', { searchParams: { app } }));

export const createAccount = (input: AccountInput) => accountRequest<Account>(api.post('accounts', { json: input }));

export const updateAccount = (id: number, input: AccountInput) =>
  accountRequest<Account>(api.put(`accounts/${id}`, { json: input }));

export const deleteAccount = (id: number) => accountRequest<{ deleted: true }>(api.delete(`accounts/${id}`));

/** A saved account (`id`), with the form's changes when given; or a new one from the form. */
export const checkAccount = (input: AccountInput, id?: number) =>
  accountRequest<AccountCheck>(api.post(id ? `accounts/${id}/check` : 'accounts/check', { json: input }));

/** `refresh` skips the server's hour-long cache. */
export const getRemoteList = (app: string, list: string, account: number, refresh = false) =>
  request<RemoteItem[]>(
    api.get(`remote-lists/${app}/${list}`, { searchParams: { account, ...(refresh ? { refresh: 1 } : {}) } }),
  );
