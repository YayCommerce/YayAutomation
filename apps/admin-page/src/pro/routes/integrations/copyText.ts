import { __ } from '@wordpress/i18n';

import { toast } from '@/components/ui/sonner';

/** Copies, and says whether it worked. */
export function copyText(text: string) {
  navigator.clipboard.writeText(text).then(
    () => toast.success(__('Copied.', 'yaymatik-automation-for-woocommerce')),
    () => toast.error(__('Couldn’t copy. Select the text and copy it.', 'yaymatik-automation-for-woocommerce')),
  );
}
