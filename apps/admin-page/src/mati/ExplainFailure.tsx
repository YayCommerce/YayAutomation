import { useMutation } from '@tanstack/react-query';
import { Loader2 } from 'lucide-react';
import { __ } from '@wordpress/i18n';

import { Button } from '@/components/ui/button';
import { explainRun } from './mati.api';
import { MatiButton, MatiFeedback, MatiIcon, MatiNote, MatiPreviewBadge } from './MatiUi';

/** "Explain this failure" on a failed run: Mati's reason in plain words and up to three things to try. */
export function ExplainFailure({ runId }: { runId: string }) {
  const explain = useMutation({ mutationFn: () => explainRun(runId) });

  if (explain.isIdle) {
    return (
      <MatiButton
        label={__('Explain this failure', 'yaymatik-automation-for-woocommerce')}
        onClick={() => explain.mutate()}
      />
    );
  }
  return (
    <section className="bg-primary/4 flex flex-col gap-3 rounded-lg border p-4" aria-live="polite">
      <div className="flex items-center gap-2">
        <MatiIcon />
        <span className="text-sm font-semibold">{__('Why it failed', 'yaymatik-automation-for-woocommerce')}</span>
        <MatiPreviewBadge />
      </div>
      {explain.isPending && (
        <p className="text-muted-foreground flex items-center gap-2 text-sm">
          <Loader2 className="size-4 animate-spin" aria-hidden />
          {__('Mati is reading this run…', 'yaymatik-automation-for-woocommerce')}
        </p>
      )}
      {explain.isError && (
        <div className="flex flex-col items-start gap-2">
          <p className="text-destructive text-sm">{explain.error.message}</p>
          <Button size="sm" variant="outline" onClick={() => explain.mutate()}>
            {__('Try again', 'yaymatik-automation-for-woocommerce')}
          </Button>
        </div>
      )}
      {explain.data && (
        <>
          <p className="text-sm">{explain.data.reason}</p>
          {explain.data.fix.length > 0 && (
            <div>
              <p className="mb-1 text-[13px] font-medium">{__('Try this', 'yaymatik-automation-for-woocommerce')}</p>
              <ul className="list-disc space-y-1 pl-5 text-sm">
                {explain.data.fix.map((fix) => (
                  <li key={fix}>{fix}</li>
                ))}
              </ul>
            </div>
          )}
          {explain.data.confidence === 'low' && (
            <p className="text-muted-foreground text-xs">
              {__('Mati isn’t sure: the run doesn’t show much about why.', 'yaymatik-automation-for-woocommerce')}
            </p>
          )}
          <MatiFeedback
            item="explain"
            refText={`run ${runId}`}
            question={__('Was this right?', 'yaymatik-automation-for-woocommerce')}
          />
          <MatiNote />
        </>
      )}
    </section>
  );
}
