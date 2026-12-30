import { useState } from 'react';
import { useMutation } from '@tanstack/react-query';
import { ChevronLeft, Loader2 } from 'lucide-react';
import { useNavigate } from 'react-router';
import { __ } from '@wordpress/i18n';

import { Button } from '@/components/ui/button';
import { toast } from '@/components/ui/sonner';
import { Textarea } from '@/components/ui/textarea';
import { useCreateWorkflowMutation } from '@/routes/workflows/api/workflow.query';
import { draftWorkflow, type MatiDraft } from './mati.api';
import { ComingWithMati, MatiFeedback, MatiIcon, MatiNote, MatiPreviewBadge } from './MatiUi';

/** "Describe it": the owner writes a sentence, Mati answers with a draft to open in the editor, never active. */
export function DescribeWorkflow({ onBack }: { onBack: () => void }) {
  const [text, setText] = useState('');
  const draft = useMutation({ mutationFn: (request: string) => draftWorkflow(request) });

  return (
    <div className="flex w-full max-w-150 flex-col gap-4">
      <div className="flex items-center gap-2">
        <Button
          size="icon-sm"
          variant="ghost"
          onClick={onBack}
          aria-label={__('Back', 'yaymatik-automation-for-woocommerce')}
        >
          <ChevronLeft className="size-4" />
        </Button>
        <MatiIcon />
        <h2 className="text-lg font-semibold">{__('Describe it to Mati', 'yaymatik-automation-for-woocommerce')}</h2>
        <MatiPreviewBadge />
      </div>
      <Textarea
        autoFocus
        rows={4}
        value={text}
        onChange={(event) => setText(event.target.value)}
        placeholder={__(
          'e.g. When an order over $100 is paid, thank the customer by email and tag them VIP.',
          'yaymatik-automation-for-woocommerce',
        )}
      />
      <div className="flex items-center justify-between gap-2">
        <ComingWithMati
          item="MT10"
          title={__('Plan several workflows', 'yaymatik-automation-for-woocommerce')}
          description={__(
            'Describe a goal, like "win back customers", and Mati outlines a set of workflows that work together, then drafts each one.',
            'yaymatik-automation-for-woocommerce',
          )}
        >
          <button type="button" className="text-link text-[13px] hover:underline">
            {__('Plan several workflows instead', 'yaymatik-automation-for-woocommerce')}
          </button>
        </ComingWithMati>
        <Button disabled={text.trim().length < 3 || draft.isPending} onClick={() => draft.mutate(text.trim())}>
          {draft.isPending && <Loader2 className="size-4 animate-spin" aria-hidden />}
          {draft.isPending
            ? __('Drafting…', 'yaymatik-automation-for-woocommerce')
            : __('Draft it', 'yaymatik-automation-for-woocommerce')}
        </Button>
      </div>
      {draft.isError && <p className="text-destructive text-sm">{draft.error.message}</p>}
      {draft.data && <DraftResult draft={draft.data} request={draft.variables ?? ''} />}
    </div>
  );
}

function DraftResult({ draft, request }: { draft: MatiDraft; request: string }) {
  const navigate = useNavigate();
  const create = useCreateWorkflowMutation({
    onSaved: (workflow) => {
      toast.success(__('Draft created. Review it, then activate it.', 'yaymatik-automation-for-woocommerce'));
      navigate(`/workflows/${workflow.id}/edit`);
    },
    onFailed: (error) => toast.error(error.message),
  });
  const steps = window.yayMatikMeta.automation.steps;

  return (
    <section className="bg-primary/4 flex flex-col gap-3 rounded-lg border p-4" aria-live="polite">
      {draft.possible ? (
        <>
          <p className="text-sm font-semibold">{draft.name}</p>
          <p className="text-sm">{draft.reason}</p>
          <ol className="list-decimal space-y-0.5 pl-5 text-[13px]">
            {draft.graph.nodes.map((node) => (
              <li key={node.id}>{steps[node.data.block as keyof typeof steps]?.label ?? node.data.block}</li>
            ))}
          </ol>
          {draft.issues.length > 0 && (
            <div className="text-[13px]">
              <p className="font-medium">
                {__('Mati couldn’t finish these; fix them in the editor:', 'yaymatik-automation-for-woocommerce')}
              </p>
              <ul className="text-muted-foreground list-disc pl-5">
                {draft.issues.map((issue) => (
                  <li key={issue}>{issue}</li>
                ))}
              </ul>
            </div>
          )}
          <Button
            className="self-start"
            disabled={create.isPending}
            onClick={() => create.mutate({ name: draft.name, graph: draft.graph })}
          >
            {create.isPending && <Loader2 className="size-4 animate-spin" aria-hidden />}
            {__('Open the draft in the editor', 'yaymatik-automation-for-woocommerce')}
          </Button>
        </>
      ) : (
        <p className="text-sm">{draft.reason}</p>
      )}
      <MatiFeedback
        item="MT3"
        refText={request}
        question={__('Is this what you asked for?', 'yaymatik-automation-for-woocommerce')}
      />
      <MatiNote />
    </section>
  );
}
