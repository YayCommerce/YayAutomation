import { useState } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';

import {
  AlertDialog,
  AlertDialogAction,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Field } from '@/components/ui/field';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { useOptInImpactQuery } from './api/settings.query';
import { describedBy, SettingText, type ServerErrors } from './SettingFields';
import type { SettingsForm } from './settingsForm';

function WorkflowList({ title, names }: { title: string; names: string[] }) {
  if (!names.length) return null;
  return (
    <div className="space-y-1">
      <p className="text-foreground font-medium">{title}</p>
      <ul className="list-disc space-y-0.5 ps-5">
        {names.map((name, index) => (
          <li key={index}>{name}</li>
        ))}
      </ul>
    </div>
  );
}

/** What turning it on holds back, read when the dialog opens; confirming only sets the field, Save changes saves it. */
function OptInDialog({ open, onCancel, onConfirm }: { open: boolean; onCancel: () => void; onConfirm: () => void }) {
  const impact = useOptInImpactQuery(open);
  const count = impact.data?.optedIn;

  return (
    <AlertDialog open={open} onOpenChange={(next) => !next && onCancel()}>
      <AlertDialogContent>
        <AlertDialogHeader>
          <AlertDialogTitle>
            {__('Only email customers who opted in?', 'yaymatik-automation-for-woocommerce')}
          </AlertDialogTitle>
          <AlertDialogDescription>
            {__(
              'Marketing emails go only to customers who ticked the box at checkout or subscribed again. Transactional-only workflows still send.',
              'yaymatik-automation-for-woocommerce',
            )}
          </AlertDialogDescription>
        </AlertDialogHeader>
        <div className="text-muted-foreground space-y-3 text-sm">
          {impact.isPending && <Skeleton className="h-16 w-full" />}
          {impact.isError && <p className="text-destructive">{impact.error.message}</p>}
          {impact.data && (
            <>
              <WorkflowList
                title={__(
                  'These workflows stop emailing customers who haven’t opted in:',
                  'yaymatik-automation-for-woocommerce',
                )}
                names={impact.data.workflows.map((workflow) => workflow.name)}
              />
              <WorkflowList
                title={__(
                  'Cart workflows stop for shoppers who didn’t opt in on an earlier order, whoever they email:',
                  'yaymatik-automation-for-woocommerce',
                )}
                names={impact.data.cartWorkflows.map((workflow) => workflow.name)}
              />
              <p>
                {count === null || count === undefined
                  ? __('Couldn’t count the customers who opted in.', 'yaymatik-automation-for-woocommerce')
                  : sprintf(
                      /* translators: %d: number of customers */
                      _n(
                        '%d customer has opted in so far.',
                        '%d customers have opted in so far.',
                        count,
                        'yaymatik-automation-for-woocommerce',
                      ),
                      count,
                    )}
              </p>
            </>
          )}
          <p>{__('Use Send internal email for staff and partners.', 'yaymatik-automation-for-woocommerce')}</p>
        </div>
        <AlertDialogFooter>
          <AlertDialogCancel>{__('Cancel', 'yaymatik-automation-for-woocommerce')}</AlertDialogCancel>
          <AlertDialogAction onClick={onConfirm}>
            {__('Turn on', 'yaymatik-automation-for-woocommerce')}
          </AlertDialogAction>
        </AlertDialogFooter>
      </AlertDialogContent>
    </AlertDialog>
  );
}

/** Turning it on asks first; turning it off doesn't. */
export function OptInSetting({ form, serverErrors }: { form: SettingsForm; serverErrors: ServerErrors }) {
  const [confirming, setConfirming] = useState(false);
  const id = 'yaymatik-setting-marketingOptIn';
  const error = serverErrors.marketingOptIn;

  return (
    <form.Field name="marketingOptIn">
      {(field) => (
        <>
          <Field orientation="horizontal" data-invalid={!!error}>
            <SettingText
              id={id}
              label={__('Only email customers who opted in', 'yaymatik-automation-for-woocommerce')}
              description={__(
                'Adds a checkbox to the checkout. Marketing emails go only to customers who ticked it; order and account emails in transactional-only workflows still send.',
                'yaymatik-automation-for-woocommerce',
              )}
              error={error}
            />
            <Switch
              id={id}
              size="sm"
              checked={field.state.value}
              onCheckedChange={(checked) => (checked ? setConfirming(true) : field.handleChange(false))}
              aria-describedby={describedBy(id, error)}
              aria-invalid={!!error}
            />
          </Field>
          <OptInDialog
            open={confirming}
            onCancel={() => setConfirming(false)}
            onConfirm={() => {
              setConfirming(false);
              field.handleChange(true);
            }}
          />
        </>
      )}
    </form.Field>
  );
}
