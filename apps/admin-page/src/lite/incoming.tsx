import { __ } from '@wordpress/i18n';

import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';

/** Incoming webhooks come with YayMatik Pro's Webhook received trigger. */
export function IncomingTab() {
  return (
    <div className="overflow-x-auto">
      <Table>
        <TableHeader>
          <TableRow>
            <TableHead>{__('URL', 'yaymatik-automation-for-woocommerce')}</TableHead>
            <TableHead>{__('Workflow', 'yaymatik-automation-for-woocommerce')}</TableHead>
            <TableHead>{__('Last call', 'yaymatik-automation-for-woocommerce')}</TableHead>
            <TableHead className="text-right">{__('Calls today', 'yaymatik-automation-for-woocommerce')}</TableHead>
            <TableHead>{__('Status', 'yaymatik-automation-for-woocommerce')}</TableHead>
          </TableRow>
        </TableHeader>
        <TableBody>
          <TableRow>
            <TableCell colSpan={5} className="text-muted-foreground py-8 text-center text-[13px]">
              {__('No incoming webhooks yet.', 'yaymatik-automation-for-woocommerce')}
            </TableCell>
          </TableRow>
        </TableBody>
      </Table>
    </div>
  );
}
