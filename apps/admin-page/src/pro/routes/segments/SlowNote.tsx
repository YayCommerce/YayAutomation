import { Info } from 'lucide-react';

import { cn } from '@/lib/utils';
import { Alert, AlertDescription } from '@/components/ui/alert';

/** Why segments are slow on this store (PHP `Segments::slow()`); nothing when they aren't. */
export function SlowNote({ className }: { className?: string }) {
  const note = window.yayMatikPro.segmentsSlow;
  if (!note) return null;
  return (
    <Alert variant="muted" className={cn(className)}>
      <Info />
      <AlertDescription>{note}</AlertDescription>
    </Alert>
  );
}
