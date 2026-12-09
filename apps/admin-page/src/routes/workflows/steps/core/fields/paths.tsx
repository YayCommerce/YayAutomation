import { createContext, useContext, useState } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';

import {
  AlertDialog,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';

/** How many steps hang under one of the open step's paths (its handle id). */
export const PathStepsContext = createContext<(handle: string) => number>(() => 0);

/** Deletes a path at once, or after a confirm when steps hang under it (they stay, unlinked); render `dialog`. */
export function useDeletePath(remove: (index: number) => void) {
  const stepsUnder = useContext(PathStepsContext);
  const [asking, setAsking] = useState<{ index: number; count: number } | null>(null);
  const request = (index: number, handle: string) => {
    const count = stepsUnder(handle);
    if (count) setAsking({ index, count });
    else remove(index);
  };
  const dialog = (
    <AlertDialog open={!!asking} onOpenChange={(open) => !open && setAsking(null)}>
      <AlertDialogContent>
        <AlertDialogHeader>
          <AlertDialogTitle>{__('Delete this path?', 'yaymatik-automation-for-woocommerce')}</AlertDialogTitle>
          <AlertDialogDescription>
            {sprintf(
              /* translators: %d: number of steps */
              _n(
                'The %d step on this path will be unlinked.',
                'The %d steps on this path will be unlinked.',
                asking?.count ?? 1,
                'yaymatik-automation-for-woocommerce',
              ),
              asking?.count ?? 1,
            )}
          </AlertDialogDescription>
        </AlertDialogHeader>
        <AlertDialogFooter>
          <AlertDialogCancel>{__('Cancel', 'yaymatik-automation-for-woocommerce')}</AlertDialogCancel>
          <Button
            variant="destructive"
            onClick={() => {
              if (asking) remove(asking.index);
              setAsking(null);
            }}
          >
            {__('Delete', 'yaymatik-automation-for-woocommerce')}
          </Button>
        </AlertDialogFooter>
      </AlertDialogContent>
    </AlertDialog>
  );
  return { request, dialog };
}
