import { forwardRef, type ComponentProps, type ReactNode } from 'react';
import { Sparkles } from 'lucide-react';
import { __ } from '@wordpress/i18n';

import { cn } from '@/lib/utils';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover';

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

/** A Mati button for a screen not built yet: it opens a card that says what it will do. `children` is the button, drawn where the real one will be. */
export function ComingWithMati({
  title,
  description,
  children,
  align = 'start',
}: {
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
