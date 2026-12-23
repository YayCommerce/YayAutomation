import { IncomingTab } from '@edition/incoming';
import { HelpCircleIcon } from 'lucide-react';
import { useNavigate } from 'react-router';
import { __ } from '@wordpress/i18n';

import { cn } from '@/lib/utils';
import { Segmented, SegmentedItem } from '@/components/ui/segmented';
import { HelpTip } from '@/components/ui/tooltip';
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
            <HelpTip
              // The tab's styles turn off pointer events on icons, so the tip needs its own target.
              trigger={
                <span className="inline-flex">
                  <HelpCircleIcon className="text-muted-foreground size-4" />
                </span>
              }
              content={__(
                'A web address other apps call to send data to your store, for example a form tool sending a new lead.',
                'yaymatik-automation-for-woocommerce',
              )}
            />
          </SegmentedItem>
        </Segmented>
        <div className="min-h-96">{tab === 'apps' ? <AppsTab /> : <IncomingTab />}</div>
      </div>
    </PageCard>
  );
}
