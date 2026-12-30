import { useState } from 'react';
import type { WorkflowHandover } from '@yaymatik/types';
import { Sparkles, X } from 'lucide-react';
import { __, sprintf } from '@wordpress/i18n';

import { cn } from '@/lib/utils';
import { Button } from '@/components/ui/button';
import { matiOn } from '@/mati/mati.api';
import { ComingWithMati, MatiButton } from '@/mati/MatiUi';

/** On a workflow copied from a plugin's feature, before its first Activate: what a workflow adds over the plugin's own setting. */
export function IdeasBanner({ handover, className }: { handover: WorkflowHandover; className?: string }) {
  const [closed, setClosed] = useState(false);
  if (closed) return null;
  return (
    <div className={cn('bg-background rounded-lg border p-3 text-sm shadow-sm', className)}>
      <div className="flex items-start gap-2">
        <Sparkles className="text-primary mt-0.5 size-4 shrink-0" />
        <div className="grid gap-1.5">
          <p className="font-medium">
            {__('Take advantage of YayMatik power?', 'yaymatik-automation-for-woocommerce')}
          </p>
          <p className="text-muted-foreground">
            {sprintf(
              /* translators: %s: plugin name */
              __('This copies your %s settings. A workflow can also:', 'yaymatik-automation-for-woocommerce'),
              handover.plugin,
            )}
          </p>
          <ul className="list-disc ps-4">
            {handover.ideas.map((idea) => (
              <li key={idea}>{idea}</li>
            ))}
          </ul>
          {matiOn() && (
            <ComingWithMati
              item="add-ideas"
              title={__('Add these with Mati', 'yaymatik-automation-for-woocommerce')}
              description={__(
                'Pick the ideas you want and Mati adds them to this draft for you to review.',
                'yaymatik-automation-for-woocommerce',
              )}
            >
              <MatiButton
                className="justify-self-start"
                label={__('Add these with Mati', 'yaymatik-automation-for-woocommerce')}
              />
            </ComingWithMati>
          )}
          {handover.docsUrl && (
            <a className="text-primary underline" href={handover.docsUrl} target="_blank" rel="noreferrer">
              {__('Learn more', 'yaymatik-automation-for-woocommerce')}
            </a>
          )}
        </div>
        <Button
          variant="ghost"
          size="icon"
          className="-me-1 -mt-1 size-6"
          aria-label={__('Close', 'yaymatik-automation-for-woocommerce')}
          onClick={() => setClosed(true)}
        >
          <X className="size-4" />
        </Button>
      </div>
    </div>
  );
}
