import { Users } from 'lucide-react';
import { NavLink, type RouteObject } from 'react-router';
import { __ } from '@wordpress/i18n';

import { HeaderNavMenuItem } from '@/components/ui/navmenu-header';
import BroadcastPage from './routes/segments/broadcasts/BroadcastPage';
import SegmentEditorPage from './routes/segments/SegmentEditorPage';
import SegmentsPage from './routes/segments/SegmentsPage';
import SegmentTemplatesPage from './routes/segments/SegmentTemplatesPage';

/** PHP `Pro\Boot` registers the segment routes only with a license. */
const licensed = window.yayMatikPro.licensed;

export const segmentRoutes: RouteObject[] = licensed
  ? [
      {
        path: 'segments',
        children: [
          { index: true, element: <SegmentsPage /> },
          { path: 'templates', element: <SegmentTemplatesPage /> },
          { path: 'new', element: <SegmentEditorPage /> },
          { path: 'broadcasts/:broadcastId', element: <BroadcastPage /> },
          { path: ':segmentId', element: <SegmentEditorPage /> },
        ],
      },
    ]
  : [];

export const SegmentsNavItem = licensed
  ? () => (
      <HeaderNavMenuItem asChild>
        <NavLink to="/segments">
          <Users className="size-4 stroke-2" />
          <span className="max-sm:hidden">{__('Segments', 'yaymatik-automation-for-woocommerce')}</span>
        </NavLink>
      </HeaderNavMenuItem>
    )
  : null;
