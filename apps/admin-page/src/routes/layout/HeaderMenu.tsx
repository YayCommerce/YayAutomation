import { SegmentsNavItem } from '@edition/segments';
import { Settings, Workflow } from 'lucide-react';
import { NavLink } from 'react-router';
import { __ } from '@wordpress/i18n';

import { HeaderNavMenuItem, HeaderNavMenuList } from '@/components/ui/navmenu-header';

export default function HeaderMenu() {
  return (
    <HeaderNavMenuList>
      <HeaderNavMenuItem asChild>
        <NavLink to="/workflows">
          <Workflow className="size-4 stroke-2" />
          <span className="max-sm:hidden">{__('Workflows', 'yaymatik-automation-for-woocommerce')}</span>
        </NavLink>
      </HeaderNavMenuItem>
      {SegmentsNavItem && <SegmentsNavItem />}
      <HeaderNavMenuItem asChild>
        <NavLink to="/settings">
          <Settings className="size-4 stroke-2" />
          <span className="max-sm:hidden">{__('Settings', 'yaymatik-automation-for-woocommerce')}</span>
        </NavLink>
      </HeaderNavMenuItem>
    </HeaderNavMenuList>
  );
}
