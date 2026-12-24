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
import { HelpTip } from '@/components/ui/tooltip';
import { PageCard, PageTitle } from '@/components/widget/PageWidget';
import { errorMessage } from '@/routes/workflows/api/workflow.api';
import { AccountDialog } from './AccountDialog';
import type { Account, AppTypeMeta } from './api/integrations.api';
import { useAccountsQuery, useAppsQuery, useCheckAccount, useDeleteAccount } from './api/integrations.query';
import { AppTile, okBadge, warnBadge } from './ui';

const anyTip = () =>
  __(
    'A service refused a key, or this site moved to a new address. Open the connection to update its key.',
    'yaymatik-automation-for-woocommerce',
  );

const reenterTip = () =>
  __(
    'This site moved to a new address, so the saved key can’t be read. Paste the key again.',
    'yaymatik-automation-for-woocommerce',
  );

const refusedTip = () =>
  __(
    'The service refused this key on the last run. Workflows keep trying it; check the key, or paste a new one.',
    'yaymatik-automation-for-woocommerce',
  );

/** A key that needs updating, and why. */
function ReenterBadge({ tip }: { tip: string }) {
  return (
    <span className="inline-flex items-center gap-1.5">
      <Badge variant="secondary" className={warnBadge}>
        {__('Key needs updating', 'yaymatik-automation-for-woocommerce')}
      </Badge>
      <HelpTip content={tip} />
    </span>
  );
}

const usedByLabel = (account: Account) =>
  account.usedBy.length
    ? sprintf(
        /* translators: %d: number of workflows */
        _n('%d workflow', '%d workflows', account.usedBy.length, 'yaymatik-automation-for-woocommerce'),
        account.usedBy.length,
      )
    : __('No workflows', 'yaymatik-automation-for-woocommerce');

/** Mounted anew each time it opens (keyed), so an earlier refusal never shows again. */
function DeleteAccountDialog({
  app,
  account,
  open,
  onClose,
}: {
  app: string;
  account: Account;
  open: boolean;
  onClose: () => void;
}) {
  const remove = useDeleteAccount(app);
  return (
    <AlertDialog open={open} onOpenChange={(next) => !next && !remove.isPending && onClose()}>
      <AlertDialogContent>
        <AlertDialogHeader>
          <AlertDialogTitle>
            {sprintf(
              /* translators: %s: connection name */
              __('Delete “%s”?', 'yaymatik-automation-for-woocommerce'),
              account.label,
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
              onClick={() => remove.mutate(account.id, { onSuccess: onClose })}
            >
              {__('Delete', 'yaymatik-automation-for-woocommerce')}
            </LoadingButton>
          )}
        </AlertDialogFooter>
      </AlertDialogContent>
    </AlertDialog>
  );
}

function AccountRow({
  account,
  canTest,
  onEdit,
  onDelete,
}: {
  account: Account;
  canTest: boolean;
  onEdit: () => void;
  onDelete: () => void;
}) {
  const check = useCheckAccount();
  const inUse = account.usedBy.length > 0;
  return (
    <TableRow>
      <TableCell className="font-medium">
        <div className="flex items-center gap-2">
          {account.label}
          {account.status !== 'ok' && <ReenterBadge tip={account.status === 'refused' ? refusedTip() : reenterTip()} />}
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
          {canTest && (
            <LoadingButton
              variant="ghost"
              size="icon-sm"
              aria-label={__('Test connection', 'yaymatik-automation-for-woocommerce')}
              title={__('Test connection', 'yaymatik-automation-for-woocommerce')}
              loading={check.isPending}
              onClick={() =>
                account.status === 'reenter'
                  ? onEdit()
                  : check.mutate(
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
          )}
          <Button
            variant="ghost"
            size="icon-sm"
            aria-label={__('Edit', 'yaymatik-automation-for-woocommerce')}
            onClick={onEdit}
          >
            <Pencil />
          </Button>
          {/* The title sits on a wrapper: a disabled button gets no hover in some browsers. */}
          <span
            className="inline-flex"
            title={
              inUse
                ? sprintf(
                    /* translators: %s: workflow names */
                    __('Used by %s', 'yaymatik-automation-for-woocommerce'),
                    account.usedBy.map((workflow) => workflow.name).join(', '),
                  )
                : undefined
            }
          >
            <Button
              variant="ghost"
              size="icon-sm"
              aria-label={__('Delete', 'yaymatik-automation-for-woocommerce')}
              disabled={inUse}
              onClick={onDelete}
            >
              <Trash2 />
            </Button>
          </span>
        </div>
      </TableCell>
    </TableRow>
  );
}

function Accounts({ app }: { app: AppTypeMeta }) {
  const [params, setParams] = useSearchParams();
  const [editing, setEditing] = useState<Account | null>(null);
  const [deleting, setDeleting] = useState<Account | null>(null);
  // Kept after closing, so the title doesn't empty while the dialog fades out.
  const [lastDeleting, setLastDeleting] = useState<Account | null>(null);
  const [deletes, setDeletes] = useState(0);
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
            <CardTitle className="text-base">{__('Connections', 'yaymatik-automation-for-woocommerce')}</CardTitle>
            <CardDescription>{app.description}</CardDescription>
          </div>
          <Button size="sm" onClick={() => setAdding(true)}>
            <Plus aria-hidden /> {__('Add connection', 'yaymatik-automation-for-woocommerce')}
          </Button>
        </div>
      </CardHeader>
      <CardContent>
        <Table>
          <TableHeader>
            <TableRow>
              <TableHead>{__('Name', 'yaymatik-automation-for-woocommerce')}</TableHead>
              <TableHead>{app.secretLabel}</TableHead>
              <TableHead>
                <span className="inline-flex items-center gap-1.5">
                  {__('Used by', 'yaymatik-automation-for-woocommerce')}
                  <HelpTip
                    content={__(
                      'Workflows using it. You can’t delete it while they do.',
                      'yaymatik-automation-for-woocommerce',
                    )}
                  />
                </span>
              </TableHead>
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
                canTest={app.kind !== 'api'}
                onEdit={() => setEditing(account)}
                onDelete={() => {
                  setDeleting(account);
                  setLastDeleting(account);
                  setDeletes((count) => count + 1);
                }}
              />
            ))}
            {!isPending && !accounts?.length && (
              <TableRow>
                <TableCell colSpan={5} className="text-muted-foreground py-8 text-center text-[13px]">
                  {error
                    ? errorMessage(error)
                    : __(
                        'No connections yet. Add one to use it in your workflows.',
                        'yaymatik-automation-for-woocommerce',
                      )}
                </TableCell>
              </TableRow>
            )}
          </TableBody>
        </Table>
      </CardContent>
      {adding && <AccountDialog app={app} open onClose={() => setAdding(false)} />}
      {editing && <AccountDialog app={app} account={editing} open onClose={() => setEditing(null)} />}
      {lastDeleting && (
        <DeleteAccountDialog
          key={deletes}
          app={app.id}
          account={lastDeleting}
          open={!!deleting}
          onClose={() => setDeleting(null)}
        />
      )}
    </Card>
  );
}

/** One app: its connections. Opened from its card, or from a step's "Add connection" (`?add=1`). */
export default function AppDetailPage() {
  const { appId = '' } = useParams();
  const { data, error, isPending } = useAppsQuery();
  const app = data?.apps.find((entry) => entry.id === appId);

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
                <ReenterBadge tip={anyTip()} />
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
