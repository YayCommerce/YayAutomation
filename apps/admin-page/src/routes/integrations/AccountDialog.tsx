import { useState } from 'react';
import { Copy, ExternalLink } from 'lucide-react';
import { __, sprintf } from '@wordpress/i18n';

import { Button, LoadingButton } from '@/components/ui/button';
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { AccountError, type Account, type AccountInput, type AppTypeMeta } from './api/integrations.api';
import { useCheckAccount, useSaveAccount } from './api/integrations.query';
import { CheckResult } from './ui';

/** One labelled input inside a dialog, as `RunLimitDialog` lays them out. */
function DialogField({
  id,
  label,
  value,
  onChange,
  placeholder,
  help,
  error,
  secret,
}: {
  id: string;
  label: string;
  value: string;
  onChange: (value: string) => void;
  placeholder?: string;
  help?: string;
  error?: string;
  secret?: boolean;
}) {
  return (
    <div className="grid gap-2">
      <Label htmlFor={id}>{label}</Label>
      <Input
        id={id}
        value={value}
        onChange={(event) => onChange(event.target.value)}
        placeholder={placeholder}
        type={secret ? 'password' : 'text'}
        autoComplete={secret ? 'new-password' : 'off'}
        aria-invalid={!!error}
      />
      {error ? (
        <p className="text-destructive text-[13px]">{error}</p>
      ) : (
        help && <p className="text-muted-foreground text-[13px]">{help}</p>
      )}
    </div>
  );
}

/** The app's numbered steps to get its secret, with a link to open and a text to copy. */
function SetupSteps({ steps }: { steps: AppTypeMeta['setup'] }) {
  const [copied, setCopied] = useState(false);
  return (
    <ol className="m-0 flex list-none flex-col gap-3 p-0">
      {steps.map((step, index) => (
        <li key={step.title} className="flex gap-3">
          <span className="bg-primary/10 text-primary flex size-6 shrink-0 items-center justify-center rounded-full text-xs font-semibold">
            {index + 1}
          </span>
          <div className="flex min-w-0 flex-col gap-1.5">
            <span className="text-sm font-medium">{step.title}</span>
            <span className="text-muted-foreground text-[13px]">{step.body}</span>
            {(step.link || step.copy) && (
              <div className="flex gap-2">
                {step.link && (
                  <Button size="sm" variant="outline" asChild>
                    <a href={step.link.url} target="_blank" rel="noreferrer">
                      <ExternalLink aria-hidden /> {step.link.label}
                    </a>
                  </Button>
                )}
                {step.copy && (
                  <Button
                    type="button"
                    size="sm"
                    variant="ghost"
                    onClick={() => {
                      // No clipboard outside https or localhost: the Open Slack link carries the same manifest.
                      navigator.clipboard
                        ?.writeText(step.copy!.text)
                        .then(() => setCopied(true))
                        .catch(() => setCopied(false));
                    }}
                  >
                    <Copy aria-hidden />{' '}
                    {copied ? __('Copied', 'yaymatik-automation-for-woocommerce') : step.copy.label}
                  </Button>
                )}
              </div>
            )}
          </div>
        </li>
      ))}
    </ol>
  );
}

/** Add an account of an app, or edit one (`account`): its secret is never shown, only replaced. */
export function AccountDialog({
  app,
  account,
  open,
  onClose,
}: {
  app: AppTypeMeta;
  account?: Account;
  open: boolean;
  onClose: () => void;
}) {
  const [input, setInput] = useState<AccountInput>(() => ({
    app: app.id,
    label: account?.label ?? '',
    secret: '',
    fields: Object.fromEntries(app.fields.map((field) => [field.key, account?.fields[field.key] ?? ''])),
  }));
  const save = useSaveAccount(app.id, account?.id);
  const check = useCheckAccount();
  const change = (next: Partial<AccountInput>) => {
    setInput((old) => ({ ...old, ...next }));
    check.reset();
    save.reset();
  };
  const failure = save.error ?? check.error;
  const shownFields = ['label', 'secret', ...app.fields.map((field) => field.key)];
  const onField = failure instanceof AccountError && shownFields.includes(failure.field) ? failure.field : '';
  const fieldError = (key: string) => (onField === key ? failure?.message : undefined);
  const formError = failure && !onField ? failure.message : undefined;
  const reenter = account?.status === 'reenter';

  return (
    <Dialog open={open} onOpenChange={(next) => !next && !save.isPending && onClose()}>
      <DialogContent className="sm:max-w-lg">
        <form
          className="grid gap-4"
          onSubmit={(event) => {
            event.preventDefault();
            save.mutate(input, { onSuccess: onClose });
          }}
        >
          <DialogHeader>
            <DialogTitle>
              {account
                ? sprintf(
                    /* translators: %s: app name, e.g. "Other APIs" */
                    __('Edit a %s account', 'yaymatik-automation-for-woocommerce'),
                    app.label,
                  )
                : sprintf(
                    /* translators: %s: app name, e.g. "Other APIs" */
                    __('Add a %s account', 'yaymatik-automation-for-woocommerce'),
                    app.label,
                  )}
            </DialogTitle>
            <DialogDescription>
              {sprintf(
                /* translators: %s: what the secret is called, e.g. "API key" */
                __(
                  'Saved once, then picked in any step that signs in to it. The %s stays on this site and is hidden after you save.',
                  'yaymatik-automation-for-woocommerce',
                ),
                app.secretLabel,
              )}
            </DialogDescription>
          </DialogHeader>
          <DialogField
            id="account-label"
            label={__('Name', 'yaymatik-automation-for-woocommerce')}
            placeholder={app.namePlaceholder}
            value={input.label}
            onChange={(label) => change({ label })}
            error={fieldError('label')}
          />
          {!account && app.setup.length > 0 && <SetupSteps steps={app.setup} />}
          {app.fields.map((field) => (
            <DialogField
              key={field.key}
              id={`account-${field.key}`}
              label={field.label}
              placeholder={field.placeholder}
              help={field.help}
              value={input.fields[field.key] ?? ''}
              onChange={(value) => change({ fields: { ...input.fields, [field.key]: value } })}
              error={fieldError(field.key)}
            />
          ))}
          <DialogField
            id="account-secret"
            secret
            label={app.secretLabel}
            placeholder={
              account && !reenter
                ? account.last4
                  ? sprintf(
                      /* translators: %s: last 4 characters of the saved key */
                      __('•••• %s (leave blank to keep it)', 'yaymatik-automation-for-woocommerce'),
                      account.last4,
                    )
                  : __('Saved (leave blank to keep it)', 'yaymatik-automation-for-woocommerce')
                : undefined
            }
            help={
              reenter
                ? __(
                    'The saved key can’t be used: the service refused it, or the site moved. Enter it again.',
                    'yaymatik-automation-for-woocommerce',
                  )
                : undefined
            }
            value={input.secret}
            onChange={(secret) => change({ secret })}
            error={fieldError('secret')}
          />
          {check.data && <CheckResult ok={check.data.ok} message={check.data.message} />}
          {formError && <p className="text-destructive text-[13px]">{formError}</p>}
          <DialogFooter className="sm:justify-between">
            <LoadingButton
              type="button"
              variant="outline"
              loading={check.isPending}
              onClick={() => {
                save.reset();
                check.mutate(
                  { input, id: account?.id },
                  {
                    onSuccess: (result) => {
                      if (result.ok && result.label && !input.label.trim()) {
                        setInput((old) => ({ ...old, label: result.label! }));
                      }
                    },
                  },
                );
              }}
            >
              {__('Check', 'yaymatik-automation-for-woocommerce')}
            </LoadingButton>
            <div className="flex gap-2">
              <Button type="button" variant="outline" onClick={onClose} disabled={save.isPending}>
                {__('Cancel', 'yaymatik-automation-for-woocommerce')}
              </Button>
              <LoadingButton type="submit" loading={save.isPending}>
                {__('Save', 'yaymatik-automation-for-woocommerce')}
              </LoadingButton>
            </div>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}
