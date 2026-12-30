import { useState, type ReactNode } from 'react';
import type { WorkflowGraph } from '@yaymatik/types';
import { ChevronRight, LayoutTemplate, Loader2 } from 'lucide-react';
import { __ } from '@wordpress/i18n';

import { Dialog, DialogContent, DialogDescription, DialogTitle } from '@/components/ui/dialog';
import { DescribeWorkflow } from '@/mati/DescribeWorkflow';
import { matiOn } from '@/mati/mati.api';
import { MatiIcon, MatiPreviewBadge } from '@/mati/MatiUi';
import { StepTile } from '../../steps/core/StepTile';
import { WorkflowAppIcon } from '../layout/EditorLayout';

/** Near full-screen start page: the question, then two ways to start: browse templates, or choose a trigger. */
export function CreateWorkflowDialog({
  open,
  onOpenChange,
  onSelectTrigger,
  onBrowseTemplates,
  onCreateDraft,
  creating,
}: {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  onSelectTrigger: () => void;
  onBrowseTemplates: () => void;
  /** Mati's draft, created inactive and opened in the editor. */
  onCreateDraft: (name: string, graph: WorkflowGraph) => void;
  creating: boolean;
}) {
  const [describing, setDescribing] = useState(false);
  return (
    <Dialog
      open={open}
      onOpenChange={(next) => {
        if (!next) setDescribing(false);
        onOpenChange(next);
      }}
    >
      <DialogContent
        className="flex h-[calc(100vh-2rem)] flex-col gap-0 p-0 outline-none sm:max-w-[calc(100vw-2rem)]"
        // Focus the dialog itself, not the first card: no ring on open; Tab reaches the cards.
        onOpenAutoFocus={(event) => {
          event.preventDefault();
          (event.currentTarget as HTMLElement).focus();
        }}
      >
        <div className="flex h-12 shrink-0 items-center gap-2 border-b px-4">
          <WorkflowAppIcon />
          <DialogTitle className="text-sm font-medium">
            {__('New workflow', 'yaymatik-automation-for-woocommerce')}
          </DialogTitle>
        </div>

        <div className="flex flex-1 flex-col items-center justify-center gap-6 overflow-y-auto px-6 pb-16">
          {describing ? (
            <DescribeWorkflow onBack={() => setDescribing(false)} onOpen={onCreateDraft} opening={creating} />
          ) : (
            <>
              <div className="text-center">
                <h2 className="text-[22px] font-semibold tracking-tight">
                  {__('What do you want to automate?', 'yaymatik-automation-for-woocommerce')}
                </h2>
                <DialogDescription className="text-muted-foreground mt-1 text-[13.5px]">
                  {__(
                    'Start from a ready-made template, or build it step by step.',
                    'yaymatik-automation-for-woocommerce',
                  )}
                </DialogDescription>
              </div>

              <div className="grid w-full max-w-150 gap-3 sm:grid-cols-2">
                <StartCard
                  tile={
                    <span className="bg-primary/14 text-primary flex size-7.5 shrink-0 items-center justify-center rounded-lg">
                      <LayoutTemplate className="size-4" />
                    </span>
                  }
                  title={__('Browse templates', 'yaymatik-automation-for-woocommerce')}
                  description={__('Ready-made workflows to review and activate', 'yaymatik-automation-for-woocommerce')}
                  onClick={onBrowseTemplates}
                />
                <StartCard
                  tile={<StepTile kind="trigger" size="md" />}
                  title={__('Choose a trigger', 'yaymatik-automation-for-woocommerce')}
                  description={__('Build it step by step', 'yaymatik-automation-for-woocommerce')}
                  busy={creating}
                  onClick={onSelectTrigger}
                />
                {matiOn() && (
                  <div className="grid sm:col-span-2">
                    <StartCard
                      tile={
                        <span className="bg-primary/14 flex size-7.5 shrink-0 items-center justify-center rounded-lg">
                          <MatiIcon />
                        </span>
                      }
                      title={__('Describe it', 'yaymatik-automation-for-woocommerce')}
                      description={__(
                        'Tell Mati what you want; it drafts the workflow for you',
                        'yaymatik-automation-for-woocommerce',
                      )}
                      badge={<MatiPreviewBadge />}
                      onClick={() => setDescribing(true)}
                    />
                  </div>
                )}
              </div>
            </>
          )}
        </div>
      </DialogContent>
    </Dialog>
  );
}

function StartCard({
  tile,
  title,
  description,
  busy,
  badge,
  onClick,
}: {
  tile: ReactNode;
  title: string;
  description: string;
  badge?: ReactNode;
  /** Creating the workflow: a spinner replaces the arrow, and a second click does nothing. */
  busy?: boolean;
  onClick: () => void;
}) {
  return (
    <button
      type="button"
      disabled={busy}
      aria-busy={busy}
      onClick={onClick}
      className="bg-card hover:border-primary focus-visible:ring-ring/50 flex cursor-pointer items-center gap-3 rounded-xl border px-3.5 py-3 text-left transition-colors outline-none focus-visible:ring-[3px] disabled:cursor-wait"
    >
      {tile}
      <span className="min-w-0 flex-1">
        <span className="flex items-center gap-2 text-sm font-semibold">
          {title}
          {badge}
        </span>
        <span className="text-muted-foreground block text-[12.5px]">{description}</span>
      </span>
      {busy ? (
        <Loader2 className="text-muted-foreground size-4 shrink-0 animate-spin" aria-hidden />
      ) : (
        <ChevronRight className="text-muted-foreground size-4 shrink-0" aria-hidden />
      )}
    </button>
  );
}
