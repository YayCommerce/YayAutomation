import { useNavigate, useParams } from 'react-router';
import { __ } from '@wordpress/i18n';

import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import { BroadcastComposer } from './BroadcastComposer';
import { BroadcastReport } from './BroadcastReport';
import { useBroadcastQuery, type Broadcast } from './broadcasts.query';

const blank: Broadcast = {
  id: 0,
  segmentId: 0,
  segment: null,
  email: { subject: '', preheader: '', heading: '', message: '' },
  sendAt: null,
  status: 'draft',
  date: '',
  report: null,
};

/** `/segments/broadcasts/new`, or a broadcast: the composer until it starts sending, then its report. */
export default function BroadcastPage() {
  const id = Number(useParams().broadcastId) || 0;
  const broadcast = useBroadcastQuery(id);
  const navigate = useNavigate();

  if (!id) return <BroadcastComposer key="new" start={blank} />;
  if (broadcast.error) {
    return (
      <div className="bg-background mx-4 my-6 flex max-w-7xl flex-col items-start gap-3 rounded-lg border p-6 2xl:mx-auto">
        <p className="text-sm">{broadcast.error.message}</p>
        <Button variant="outline" size="sm" onClick={() => navigate('/segments?tab=broadcasts')}>
          {__('Back to broadcasts', 'yaymatik-automation-for-woocommerce')}
        </Button>
      </div>
    );
  }
  if (!broadcast.data) {
    return (
      <div className="mx-4 my-6 max-w-7xl 2xl:mx-auto">
        <Skeleton className="h-96 w-full rounded-lg" />
      </div>
    );
  }
  if (broadcast.data.status === 'sending' || broadcast.data.status === 'sent') {
    return <BroadcastReport broadcast={broadcast.data} />;
  }
  return <BroadcastComposer key={id} start={broadcast.data} />;
}
