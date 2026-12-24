import { useEffect, useMemo, useState } from 'react';
import { ChevronLeft } from 'lucide-react';
import { useNavigate, useParams, useSearchParams } from 'react-router';
import * as v from 'valibot';
import { __, _n, sprintf } from '@wordpress/i18n';

import { Button, LoadingButton } from '@/components/ui/button';
import { Field, FieldLabel } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Skeleton } from '@/components/ui/skeleton';
import { toast } from '@/components/ui/sonner';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { HelpTip } from '@/components/ui/tooltip';
import { errorMessage } from '@/routes/workflows/api/workflow.api';
import { queryScope } from '@/routes/workflows/steps/actions/get-data/GetDataForm';
import { schemaFor } from '@/routes/workflows/steps/actions/get-data/schema';
import { CriteriaForm } from '@/routes/workflows/steps/conditions/criteria/Form';
import type { CriteriaConfig } from '@/routes/workflows/steps/conditions/criteria/schema';
import { FeedbackContext } from '@/routes/workflows/steps/core/fields/feedback';
import { PREVIEW_COUNT_CAP } from '@/routes/workflows/steps/core/fields/queryPreview.query';
import { useVariableScope, VariableScopeContext } from '@/routes/workflows/steps/core/fields/variableScope';
import {
  useSaveSegmentMutation,
  useSegmentPreview,
  useSegmentQuery,
  useSegmentTemplatesQuery,
  type Segment,
} from './segments.query';
import { SlowNote } from './SlowNote';

const DEBOUNCE_MS = 400;

/** A segment's name and rules, from `/segments/:segmentId`, or a new one from `/segments/new?template=<id>`. */
export default function SegmentEditorPage() {
  const id = Number(useParams().segmentId ?? 0) || 0;
  const template = useSearchParams()[0].get('template');
  const segment = useSegmentQuery(id);
  const templates = useSegmentTemplatesQuery();

  if (id) {
    if (segment.error) return <Missing message={segment.error.message} />;
    return segment.data ? <Editor key={id} start={segment.data} /> : <Loading />;
  }
  if (template) {
    if (templates.error) return <Missing message={templates.error.message} />;
    if (!templates.data) return <Loading />;
    const found = templates.data.find((item) => item.id === template);
    if (!found)
      return <Missing message={__('This template isn’t available.', 'yaymatik-automation-for-woocommerce')} />;
    return (
      <Editor
        key={template}
        start={{ id: 0, name: found.label, match: found.match, rules: found.rules, templateId: found.id }}
      />
    );
  }
  return <Editor key="new" start={{ id: 0, name: '', match: 'all', rules: [], templateId: '' }} />;
}

function Loading() {
  return (
    <div className="mx-4 my-6 max-w-7xl 2xl:mx-auto">
      <Skeleton className="h-96 w-full rounded-lg" />
    </div>
  );
}

function Missing({ message }: { message: string }) {
  const navigate = useNavigate();
  return (
    <div className="bg-background mx-4 my-6 flex max-w-7xl flex-col items-start gap-3 rounded-lg border p-6 2xl:mx-auto">
      <p className="text-sm">{message}</p>
      <Button variant="outline" size="sm" onClick={() => navigate('/segments')}>
        {__('Back to segments', 'yaymatik-automation-for-woocommerce')}
      </Button>
    </div>
  );
}

/** The rules once they have stopped changing, so a value being typed isn't sent on every key. */
function useSettled<T>(value: T) {
  const [settled, setSettled] = useState(value);
  useEffect(() => {
    const timer = setTimeout(() => setSettled(value), DEBOUNCE_MS);
    return () => clearTimeout(timer);
  }, [value]);
  return settled;
}

function Editor({ start }: { start: Segment }) {
  const navigate = useNavigate();
  const [name, setName] = useState(start.name);
  const [criteria, setCriteria] = useState<CriteriaConfig>({ match: start.match, rules: start.rules });
  const [tried, setTried] = useState(false);
  const base = useVariableScope();
  const scope = useMemo(() => queryScope('customer', base), [base]);
  const save = useSaveSegmentMutation(start.id);
  const valid = v.safeParse(schemaFor('customer'), { ...criteria, sort: 'desc' }).success;
  const back = () => navigate('/segments');

  const submit = () => {
    setTried(true);
    if (!valid) return;
    if (!name.trim()) {
      toast.error(__('Give the segment a name.', 'yaymatik-automation-for-woocommerce'));
      return;
    }
    save.mutate(
      { name: name.trim(), ...criteria, templateId: start.templateId },
      { onSuccess: back, onError: (reason) => toast.error(errorMessage(reason)) },
    );
  };

  return (
    <div className="bg-background mx-4 my-6 flex max-w-7xl flex-col rounded-lg border 2xl:mx-auto">
      <div className="flex h-12 items-center gap-2 border-b px-4">
        <Button
          variant="ghost"
          size="icon-sm"
          aria-label={__('Back to segments', 'yaymatik-automation-for-woocommerce')}
          onClick={back}
        >
          <ChevronLeft />
        </Button>
        <span className="text-muted-foreground">{__('Segments', 'yaymatik-automation-for-woocommerce')}</span>
        <span className="text-muted-foreground" aria-hidden>
          /
        </span>
        <span className="flex-1 truncate font-medium">
          {name.trim() || __('New segment', 'yaymatik-automation-for-woocommerce')}
        </span>
        <Button variant="outline" size="sm" onClick={back} disabled={save.isPending}>
          {__('Cancel', 'yaymatik-automation-for-woocommerce')}
        </Button>
        <LoadingButton size="sm" loading={save.isPending} disabled={save.isPending} onClick={submit}>
          {__('Save segment', 'yaymatik-automation-for-woocommerce')}
        </LoadingButton>
      </div>

      <div className="grid gap-4 p-4 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.1fr)]">
        <div className="bg-card flex flex-col gap-5 rounded-lg border p-4 shadow-xs">
          <Field>
            <FieldLabel htmlFor="segment-name">{__('Name', 'yaymatik-automation-for-woocommerce')}</FieldLabel>
            <Input id="segment-name" value={name} maxLength={190} onChange={(event) => setName(event.target.value)} />
          </Field>
          <VariableScopeContext.Provider value={scope}>
            <FeedbackContext.Provider value={tried ? 'error' : 'none'}>
              <CriteriaForm
                filtering
                flat
                lead={
                  /* translators: %s: "all" or "any" */
                  __('Customers and guests where %s of these match:', 'yaymatik-automation-for-woocommerce')
                }
                config={criteria}
                onChange={setCriteria}
              />
            </FeedbackContext.Provider>
          </VariableScopeContext.Provider>
        </div>
        <SlowNote />
        <Preview id={start.id} criteria={criteria} valid={valid} />
      </div>
    </div>
  );
}

function Preview({ id, criteria, valid }: { id: number; criteria: CriteriaConfig; valid: boolean }) {
  const settled = useSettled(criteria);
  const { data, error, isPending, dataUpdatedAt } = useSegmentPreview(
    id,
    settled,
    valid && JSON.stringify(settled) === JSON.stringify(criteria),
  );
  const count = data?.count ?? 0;
  const shown =
    count > PREVIEW_COUNT_CAP
      ? `${new Intl.NumberFormat().format(PREVIEW_COUNT_CAP)}+`
      : new Intl.NumberFormat().format(count);

  return (
    <div className="bg-card flex flex-col gap-3 rounded-lg border p-4 shadow-xs" aria-live="polite">
      {!valid ? (
        <p className="text-muted-foreground text-sm">
          {__('Finish the rules to see who matches.', 'yaymatik-automation-for-woocommerce')}
        </p>
      ) : error ? (
        <p className="text-destructive text-sm">{error.message}</p>
      ) : isPending || !data ? (
        <p className="text-muted-foreground text-sm">{__('Looking…', 'yaymatik-automation-for-woocommerce')}</p>
      ) : (
        <>
          <div className="flex items-baseline justify-between gap-3">
            <p className="flex items-center gap-1.5 text-base font-semibold">
              {count === 0
                ? __('No customers match', 'yaymatik-automation-for-woocommerce')
                : sprintf(
                    /* translators: %s: how many, e.g. "12" or "1,000+" */
                    _n('%s customer matches', '%s customers match', count, 'yaymatik-automation-for-woocommerce'),
                    shown,
                  )}
              <HelpTip
                content={__(
                  'Segments update by themselves. Each time a workflow or broadcast uses one, it checks who matches at that moment.',
                  'yaymatik-automation-for-woocommerce',
                )}
              />
            </p>
            {dataUpdatedAt > 0 && (
              <span className="text-muted-foreground text-xs">
                {__('Updated just now', 'yaymatik-automation-for-woocommerce')}
              </span>
            )}
          </div>
          {(count === 0 || count > data.rows.length) && (
            <p className="text-muted-foreground text-[12.5px]">
              {count === 0
                ? __('Change a rule to widen it.', 'yaymatik-automation-for-woocommerce')
                : sprintf(
                    /* translators: %d: how many rows are shown, e.g. 10 */
                    __('Showing the first %d.', 'yaymatik-automation-for-woocommerce'),
                    data.rows.length,
                  )}
            </p>
          )}
          {data.rows.length > 0 && (
            <div className="overflow-x-auto">
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead>{__('Name', 'yaymatik-automation-for-woocommerce')}</TableHead>
                    <TableHead>{__('Email', 'yaymatik-automation-for-woocommerce')}</TableHead>
                    <TableHead className="text-right">{__('Orders', 'yaymatik-automation-for-woocommerce')}</TableHead>
                    <TableHead className="text-right">{__('Spent', 'yaymatik-automation-for-woocommerce')}</TableHead>
                    <TableHead>{__('Last order', 'yaymatik-automation-for-woocommerce')}</TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {data.rows.map((row) => (
                    <TableRow key={row.id}>
                      <TableCell>
                        {row.guest ? (
                          <span className="text-muted-foreground">
                            {__('Guest', 'yaymatik-automation-for-woocommerce')}
                          </span>
                        ) : (
                          row.name
                        )}
                      </TableCell>
                      <TableCell className="text-muted-foreground">{row.email}</TableCell>
                      <TableCell className="text-right tabular-nums">{row.orders}</TableCell>
                      <TableCell className="text-right tabular-nums">{row.spent}</TableCell>
                      <TableCell className="text-muted-foreground">{row.last}</TableCell>
                    </TableRow>
                  ))}
                </TableBody>
              </Table>
            </div>
          )}
        </>
      )}
    </div>
  );
}
