import { useState } from 'react';
import { ChevronLeft, CircleCheck, Pencil, Plus, Trash2 } from 'lucide-react';
import { Link, useParams, useSearchParams } from 'react-router';
import { __, _n, sprintf } from '@wordpress/i18n';

import { formatDate } from '@/lib/helpers/date.helper';
import {
  AlertDialog,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Badge } from '@/components/ui/badge';
import { Button, LoadingButton } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { toast } from '@/components/ui/sonner';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { PageCard, PageTitle } from '@/components/widget/PageWidget';
import { errorMessage } from '@/routes/workflows/api/workflow.api';
import { AccountDialog } from './AccountDialog';
import type { Account, AppTypeMeta } from './api/integrations.api';
import { useAccountsQuery, useAppsQuery, useCheckAccount, useDeleteAccount } from './api/integrations.query';
import { AppTile, okBadge, warnBadge } from './ui';

const usedByLabel = (account: Account) =>
  account.usedBy.length
    ? sprintf(
        /* translators: %d: number of workflows */
        _n('%d workflow', '%d workflows', account.usedBy.length, 'yaymatik-automation-for-woocommerce'),
        account.usedBy.length,
      )
    : __('No workflows', 'yaymatik-automation-for-woocommerce');

function DeleteAccountDialog({ app, account, onClose }: { app: string; account: Account | null; onClose: () => void }) {
  const remove = useDeleteAccount(app);
  return (
    <AlertDialog open={!!account} onOpenChange={(open) => !open && !remove.isPending && onClose()}>
      <AlertDialogContent>
        <AlertDialogHeader>
          <AlertDialogTitle>
            {sprintf(
              /* translators: %s: account name */
              __('Delete “%s”?', 'yaymatik-automation-for-woocommerce'),
              account?.label ?? '',
            )}
          </AlertDialogTitle>
          <AlertDialogDescription>
            {remove.error
              ? errorMessage(remove.error)
              : __('Its key is removed from this site. This can’t be undone.', 'yaymatik-automation-for-woocommerce')}
          </AlertDialogDescription>
        </AlertDialogHeader>
        <AlertDialogFooter>
          <AlertDialogCancel disabled={remove.isPending}>
            {__('Cancel', 'yaymatik-automation-for-woocommerce')}
          </AlertDialogCancel>
          {/* Not AlertDialogAction: that closes the dialog before the request finishes. */}
          {!remove.error && (
            <LoadingButton
              variant="destructive"
              loading={remove.isPending}
              onClick={() => account && remove.mutate(account.id, { onSuccess: onClose })}
            >
              {__('Delete', 'yaymatik-automation-for-woocommerce')}
            </LoadingButton>
          )}
        </AlertDialogFooter>
      </AlertDialogContent>
    </AlertDialog>
  );
}

function AccountRow({ account, onEdit, onDelete }: { account: Account; onEdit: () => void; onDelete: () => void }) {
  const check = useCheckAccount();
  const inUse = account.usedBy.length > 0;
  return (
    <TableRow>
      <TableCell className="font-medium">
        <div className="flex items-center gap-2">
          {account.label}
          {account.status === 'reenter' && (
            <Badge variant="secondary" className={warnBadge}>
              {__('Re-enter the key', 'yaymatik-automation-for-woocommerce')}
            </Badge>
          )}
        </div>
      </TableCell>
      <TableCell className="text-muted-foreground font-mono text-xs">
        {account.last4 ? `•••• ${account.last4}` : '••••'}
      </TableCell>
      <TableCell className="text-muted-foreground" title={account.usedBy.map((workflow) => workflow.name).join(', ')}>
        {usedByLabel(account)}
      </TableCell>
      <TableCell className="text-muted-foreground">{formatDate(account.createdAt)}</TableCell>
      <TableCell>
        <div className="flex justify-end">
          <LoadingButton
            variant="ghost"
            size="icon-sm"
            aria-label={__('Check', 'yaymatik-automation-for-woocommerce')}
            loading={check.isPending}
            onClick={() =>
              check.mutate(
                {
                  input: { app: account.app, label: account.label, secret: '', fields: account.fields },
                  id: account.id,
                },
                {
                  onSuccess: (result) => (result.ok ? toast.success : toast.error)(result.message),
                  onError: (error) => toast.error(errorMessage(error)),
                },
              )
            }
          >
            <CircleCheck />
          </LoadingButton>
          <Button
            variant="ghost"
            size="icon-sm"
            aria-label={__('Edit', 'yaymatik-automation-for-woocommerce')}
            onClick={onEdit}
          >
            <Pencil />
          </Button>
          <Button
            variant="ghost"
            size="icon-sm"
            aria-label={__('Delete', 'yaymatik-automation-for-woocommerce')}
            title={
              inUse
                ? sprintf(
                    /* translators: %s: workflow names */
                    __('Used by %s', 'yaymatik-automation-for-woocommerce'),
                    account.usedBy.map((workflow) => workflow.name).join(', '),
                  )
                : undefined
            }
            disabled={inUse}
            onClick={onDelete}
          >
            <Trash2 />
          </Button>
        </div>
      </TableCell>
    </TableRow>
  );
}

function Accounts({ app }: { app: AppTypeMeta }) {
  const [params, setParams] = useSearchParams();
  const [editing, setEditing] = useState<Account | null>(null);
  const [deleting, setDeleting] = useState<Account | null>(null);
  const { data: accounts, error, isPending } = useAccountsQuery(app.id);
  const adding = params.get('add') === '1';
  const setAdding = (on: boolean) =>
    setParams(
      (old) => {
        const next = new URLSearchParams(old);
        if (on) next.set('add', '1');
        else next.delete('add');
        return next;
      },
      { replace: true },
    );

  return (
    <Card>
      <CardHeader className="border-b">
        <div className="flex items-start justify-between gap-3">
          <div className="flex flex-col gap-1.5">
            <CardTitle className="text-base">{__('Accounts', 'yaymatik-automation-for-woocommerce')}</CardTitle>
            <CardDescription>{app.description}</CardDescription>
          </div>
          <Button size="sm" onClick={() => setAdding(true)}>
            <Plus aria-hidden /> {__('Add account', 'yaymatik-automation-for-woocommerce')}
          </Button>
        </div>
      </CardHeader>
      <CardContent>
        <Table>
          <TableHeader>
            <TableRow>
              <TableHead>{__('Name', 'yaymatik-automation-for-woocommerce')}</TableHead>
              <TableHead>{app.secretLabel}</TableHead>
              <TableHead>{__('Used by', 'yaymatik-automation-for-woocommerce')}</TableHead>
              <TableHead>{__('Added', 'yaymatik-automation-for-woocommerce')}</TableHead>
              <TableHead className="w-28">
                <span className="sr-only">{__('Actions', 'yaymatik-automation-for-woocommerce')}</span>
              </TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            {accounts?.map((account) => (
              <AccountRow
                key={account.id}
                account={account}
                onEdit={() => setEditing(account)}
                onDelete={() => setDeleting(account)}
              />
            ))}
            {!isPending && !accounts?.length && (
              <TableRow>
                <TableCell colSpan={5} className="text-muted-foreground py-8 text-center text-[13px]">
                  {error ? errorMessage(error) : __('No accounts yet.', 'yaymatik-automation-for-woocommerce')}
                </TableCell>
              </TableRow>
            )}
          </TableBody>
        </Table>
      </CardContent>
      {adding && <AccountDialog app={app} open onClose={() => setAdding(false)} />}
      {editing && <AccountDialog app={app} account={editing} open onClose={() => setEditing(null)} />}
      <DeleteAccountDialog app={app.id} account={deleting} onClose={() => setDeleting(null)} />
    </Card>
  );
}

/** One app: its accounts. Opened from its card, or from a step's "Add account" (`?add=1`). */
export default function AppDetailPage() {
  const { appId = '' } = useParams();
  const { data, error, isPending } = useAppsQuery();
  const app = data?.apps.find((entry) => entry.id === appId && !entry.pro);

  return (
    <PageCard>
      <div className="flex flex-col gap-5">
        <Button variant="link" size="sm" className="text-muted-foreground h-auto self-start px-0" asChild>
          <Link to="/integrations">
            <ChevronLeft aria-hidden /> {__('Integrations', 'yaymatik-automation-for-woocommerce')}
          </Link>
        </Button>
        {app ? (
          <>
            <div className="flex items-center gap-3">
              <AppTile icon={app.icon} />
              <PageTitle>{app.label}</PageTitle>
              {app.reenter > 0 ? (
                <Badge variant="secondary" className={warnBadge}>
                  {__('Re-enter the key', 'yaymatik-automation-for-woocommerce')}
                </Badge>
              ) : (
                app.accounts > 0 && (
                  <Badge variant="secondary" className={okBadge}>
                    {__('Connected', 'yaymatik-automation-for-woocommerce')}
                  </Badge>
                )
              )}
            </div>
            <Accounts app={app} />
          </>
        ) : (
          !isPending && (
            <p className="text-muted-foreground text-[13px]">
              {error ? errorMessage(error) : __('This app isn’t available.', 'yaymatik-automation-for-woocommerce')}
            </p>
          )
        )}
      </div>
    </PageCard>
  );
}
