import { useState } from 'react';
import { Copy, ExternalLink, Eye, EyeOff } from 'lucide-react';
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
import { InputGroup, InputGroupAddon, InputGroupButton, InputGroupInput } from '@/components/ui/input-group';
import { Label } from '@/components/ui/label';
import { HelpTip } from '@/components/ui/tooltip';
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
  tip,
  error,
  secret,
}: {
  id: string;
  label: string;
  value: string;
  onChange: (value: string) => void;
  placeholder?: string;
  help?: string;
  tip?: string;
  error?: string;
  secret?: boolean;
}) {
  const [shown, setShown] = useState(false);
  return (
    <div className="grid gap-2">
      <div className="flex items-center gap-1.5">
        <Label htmlFor={id}>{label}</Label>
        {tip && <HelpTip content={tip} />}
      </div>
      {secret ? (
        <InputGroup>
          <InputGroupInput
            id={id}
            value={value}
            onChange={(event) => onChange(event.target.value)}
            placeholder={placeholder}
            type={shown ? 'text' : 'password'}
            autoComplete="new-password"
            aria-invalid={!!error}
          />
          <InputGroupAddon align="inline-end">
            <InputGroupButton
              size="icon-md"
              aria-label={
                shown
                  ? __('Hide', 'yaymatik-automation-for-woocommerce')
                  : __('Show', 'yaymatik-automation-for-woocommerce')
              }
              aria-pressed={shown}
              onClick={() => setShown(!shown)}
            >
              {shown ? <EyeOff /> : <Eye />}
            </InputGroupButton>
          </InputGroupAddon>
        </InputGroup>
      ) : (
        <Input
          id={id}
          value={value}
          onChange={(event) => onChange(event.target.value)}
          placeholder={placeholder}
          autoComplete="off"
          aria-invalid={!!error}
        />
      )}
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

/** Add a connection to an app, or edit one (`account`): its secret is never shown, only replaced. */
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
    fields: Object.fromEntries(
      app.fields.map((field) => [field.key, account ? (account.fields[field.key] ?? '') : (field.default ?? '')]),
    ),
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
  const custom = app.kind === 'api';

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
                    /* translators: %s: connection name, e.g. "Acme workspace" */
                    __('Edit %s', 'yaymatik-automation-for-woocommerce'),
                    account.label,
                  )
                : custom
                  ? __('Connect a custom API', 'yaymatik-automation-for-woocommerce')
                  : sprintf(
                      /* translators: %s: app name, e.g. "Slack" */
                      __('Connect %s', 'yaymatik-automation-for-woocommerce'),
                      app.label,
                    )}
            </DialogTitle>
            <DialogDescription>
              {app.usedIn} {__('Your key is stored encrypted on this site.', 'yaymatik-automation-for-woocommerce')}
            </DialogDescription>
          </DialogHeader>
          <DialogField
            id="account-label"
            label={__('Name', 'yaymatik-automation-for-woocommerce')}
            placeholder={app.namePlaceholder}
            value={input.label}
            onChange={(label) => change({ label })}
            help={__('Use a name you’ll recognize.', 'yaymatik-automation-for-woocommerce')}
            error={fieldError('label')}
          />
          {!account && app.setup.length > 0 && <SetupSteps steps={app.setup} />}
          {app.fields.map((field) => (
            <DialogField
              key={field.key}
              id={`account-${field.key}`}
              label={field.label}
              placeholder={field.placeholder}
              tip={field.tip}
              value={input.fields[field.key] ?? ''}
              onChange={(value) => change({ fields: { ...input.fields, [field.key]: value } })}
              error={fieldError(field.key)}
            />
          ))}
          <DialogField
            id="account-secret"
            secret
            label={app.secretLabel}
            tip={app.secretTip}
            placeholder={
              account && !reenter
                ? account.last4
                  ? sprintf(
                      /* translators: %s: last 4 characters of the saved key */
                      __('•••• %s · leave empty to keep it', 'yaymatik-automation-for-woocommerce'),
                      account.last4,
                    )
                  : __('Saved · leave empty to keep it', 'yaymatik-automation-for-woocommerce')
                : undefined
            }
            help={
              reenter
                ? __(
                    'This site moved to a new address, so the saved key can’t be read. Paste the key again.',
                    'yaymatik-automation-for-woocommerce',
                  )
                : account?.status === 'refused'
                  ? __(
                      'The service refused this key on the last run. Check it, or paste a new one.',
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
          <DialogFooter className={custom ? undefined : 'sm:justify-between'}>
            {!custom && (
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
                {__('Test connection', 'yaymatik-automation-for-woocommerce')}
              </LoadingButton>
            )}
            <div className="flex gap-2">
              <Button type="button" variant="outline" onClick={onClose} disabled={save.isPending}>
                {__('Cancel', 'yaymatik-automation-for-woocommerce')}
              </Button>
              <LoadingButton type="submit" loading={save.isPending}>
                {account
                  ? __('Save', 'yaymatik-automation-for-woocommerce')
                  : __('Connect', 'yaymatik-automation-for-woocommerce')}
              </LoadingButton>
            </div>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}
