import type { RunStepRow } from '@yaymatik/types';
import { ChevronDown } from 'lucide-react';
import { __ } from '@wordpress/i18n';

import { Collapsible, CollapsibleContent, CollapsibleTrigger } from '@/components/ui/collapsible';

/** PHP `OutgoingRequest::send()`'s `detail`, stored at `output['run-detail']`. */
export interface HttpDetail {
  line: string;
  request: string;
  response?: string;
}

export const httpDetail = (step: RunStepRow) => step.output['run-detail'] as HttpDetail | undefined;

function Part({ label, body, open }: { label: string; body: string; open?: boolean }) {
  return (
    <Collapsible defaultOpen={open}>
      <CollapsibleTrigger className="group text-muted-foreground-600 flex items-center gap-1 text-[13px] font-medium">
        <ChevronDown className="size-3.5 transition-transform group-data-[state=closed]:-rotate-90" aria-hidden />
        {label}
      </CollapsibleTrigger>
      <CollapsibleContent>
        <pre className="bg-muted text-muted-foreground-600 mt-2 mb-0 overflow-auto rounded-md px-3 py-2 font-mono text-xs/5 wrap-anywhere whitespace-pre-wrap">
          {body}
        </pre>
      </CollapsibleContent>
    </Collapsible>
  );
}

/** The request sent and the answer, under the step's line in run history; the answer open. */
export function HttpRunDetail({ step }: { step: RunStepRow }) {
  const detail = httpDetail(step);
  if (!detail) return null;
  return (
    <div className="mt-2 flex flex-col gap-2">
      <Part label={__('Request', 'yaymatik-automation-for-woocommerce')} body={detail.request} />
      {detail.response !== undefined && (
        <Part label={__('Response', 'yaymatik-automation-for-woocommerce')} body={detail.response} open />
      )}
    </div>
  );
}
