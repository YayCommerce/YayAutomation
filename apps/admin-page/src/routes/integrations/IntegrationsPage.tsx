import { IncomingTab } from '@edition/incoming';
import { useNavigate } from 'react-router';
import { __ } from '@wordpress/i18n';

import { cn } from '@/lib/utils';
import { Segmented, SegmentedItem } from '@/components/ui/segmented';
import { PageCard, PageTitle } from '@/components/widget/PageWidget';
import { tabBarClass, tabClass } from '@/routes/workflows/shared/ui/tabs';
import { AppsTab } from './AppsTab';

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
