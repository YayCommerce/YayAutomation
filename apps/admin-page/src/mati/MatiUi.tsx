import { forwardRef, useState, type ComponentProps, type ReactNode } from 'react';
import { Sparkles, ThumbsDown, ThumbsUp } from 'lucide-react';
import { __ } from '@wordpress/i18n';

import { cn } from '@/lib/utils';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover';
import { toast } from '@/components/ui/sonner';
import { Textarea } from '@/components/ui/textarea';
import { errorMessage } from '@/routes/workflows/api/workflow.api';
import { sendMatiFeedback, type MatiItem } from './mati.api';

export function MatiPreviewBadge() {
  return (
    <Badge
      variant="primary-soft"
      title={__('Mati is in preview. Answers come from an AI model.', 'yaymatik-automation-for-woocommerce')}
    >
      {__('Preview', 'yaymatik-automation-for-woocommerce')}
    </Badge>
  );
}

export function MatiIcon({ className }: { className?: string }) {
  return <Sparkles className={cn('text-primary size-4 shrink-0', className)} aria-hidden />;
}

/** "Answers come from an AI model": under every Mati answer. */
export function MatiNote() {
  return (
    <p className="text-muted-foreground text-xs">
      {__(
        'Mati is in preview. Its answers come from an AI model and can be wrong.',
        'yaymatik-automation-for-woocommerce',
      )}
    </p>
  );
}

/** Thumbs up or down with an optional note; thanks once sent. */
export function MatiFeedback({ item, refText, question }: { item: MatiItem; refText: string; question: string }) {
  const [yes, setYes] = useState<boolean | null>(null);
  const [note, setNote] = useState('');
  const [sent, setSent] = useState(false);
  const [sending, setSending] = useState(false);

  const send = (answer: boolean, withNote = '') => {
    setSending(true);
    sendMatiFeedback({ item, yes: answer, note: withNote, ref: refText })
      .then(() => setSent(true))
      .catch((error) => toast.error(errorMessage(error)))
      .finally(() => setSending(false));
  };

  if (sent) {
    return (
      <p className="text-muted-foreground text-xs">
        {__('Thanks, that helps.', 'yaymatik-automation-for-woocommerce')}
      </p>
    );
  }
  return (
    <div className="flex flex-col gap-2">
      <div className="flex items-center gap-1">
        <span className="text-muted-foreground mr-1 text-xs">{question}</span>
        <Button
          size="icon-sm"
          disabled={sending}
          variant={yes === true ? 'primary-soft' : 'ghost'}
          aria-label={__('Yes', 'yaymatik-automation-for-woocommerce')}
          onClick={() => {
            setYes(true);
            send(true);
          }}
        >
          <ThumbsUp className="size-4" />
        </Button>
        <Button
          size="icon-sm"
          disabled={sending}
          variant={yes === false ? 'primary-soft' : 'ghost'}
          aria-label={__('No', 'yaymatik-automation-for-woocommerce')}
          onClick={() => setYes(false)}
        >
          <ThumbsDown className="size-4" />
        </Button>
      </div>
      {yes === false && (
        <div className="flex flex-col gap-2">
          <Textarea
            value={note}
            onChange={(event) => setNote(event.target.value)}
            placeholder={__('What did you expect instead? (optional)', 'yaymatik-automation-for-woocommerce')}
            rows={2}
          />
          <Button
            size="sm"
            variant="outline"
            className="self-start"
            disabled={sending}
            onClick={() => send(false, note)}
          >
            {__('Send', 'yaymatik-automation-for-woocommerce')}
          </Button>
        </div>
      )}
    </div>
  );
}

/**
 * A Mati button for a screen not built yet: it opens a card that says what it will do and asks
 * "Would you use this?". `children` is the button, drawn where the real one will be.
 */
export function ComingWithMati({
  item,
  title,
  description,
  children,
  align = 'start',
}: {
  item: MatiItem;
  title: string;
  description: string;
  children: ReactNode;
  align?: 'start' | 'center' | 'end';
}) {
  return (
    <Popover>
      <PopoverTrigger asChild>{children}</PopoverTrigger>
      <PopoverContent align={align} className="flex w-80 flex-col gap-3">
        <div className="flex items-center gap-2">
          <MatiIcon />
          <span className="text-sm font-semibold">{title}</span>
          <MatiPreviewBadge />
        </div>
        <p className="text-muted-foreground text-[13px]">
          <span className="text-foreground font-medium">
            {__('Coming with Mati.', 'yaymatik-automation-for-woocommerce')}
          </span>{' '}
          {description}
        </p>
        <MatiFeedback
          item={item}
          refText={title}
          question={__('Would you use this?', 'yaymatik-automation-for-woocommerce')}
        />
      </PopoverContent>
    </Popover>
  );
}

/** The small outline button every Mati entry point uses. A ref, so a popover can open from it. */
export const MatiButton = forwardRef<HTMLButtonElement, { label: string } & ComponentProps<typeof Button>>(
  ({ label, className, ...props }, ref) => (
    <Button ref={ref} size="sm" variant="outline" className={cn('gap-1.5', className)} {...props}>
      <MatiIcon />
      {label}
    </Button>
  ),
);
