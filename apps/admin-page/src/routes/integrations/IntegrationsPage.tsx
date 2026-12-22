import { useNavigate } from 'react-router';
import { __ } from '@wordpress/i18n';

import { cn } from '@/lib/utils';
import { Segmented, SegmentedItem } from '@/components/ui/segmented';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { PageCard, PageTitle } from '@/components/widget/PageWidget';
import { tabBarClass, tabClass } from '@/routes/workflows/shared/ui/tabs';
import { AppsTab } from './AppsTab';

/** Read-only: rows come with the Webhook received trigger. */
function IncomingTab() {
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

/** Every app YayMatik connects to, and the site's incoming webhooks. */
export default function IntegrationsPage({ tab }: { tab: 'apps' | 'incoming' }) {
  const navigate = useNavigate();
  return (
    <PageCard>
      <div className="flex min-h-9 items-center">
        <PageTitle>{__('Integrations', 'yaymatik-automation-for-woocommerce')}</PageTitle>
      </div>
      <div className="mt-4">
        <Segmented
          value={tab}
          onValueChange={(value) => value && navigate(value === 'apps' ? '/integrations' : '/integrations/incoming')}
          shape="square"
          className={cn(tabBarClass, 'mb-5')}
        >
          <SegmentedItem value="apps" className={tabClass}>
            {__('Apps', 'yaymatik-automation-for-woocommerce')}
          </SegmentedItem>
          <SegmentedItem value="incoming" className={tabClass}>
            {__('Incoming webhooks', 'yaymatik-automation-for-woocommerce')}
          </SegmentedItem>
        </Segmented>
        {tab === 'apps' ? <AppsTab /> : <IncomingTab />}
      </div>
    </PageCard>
  );
}
