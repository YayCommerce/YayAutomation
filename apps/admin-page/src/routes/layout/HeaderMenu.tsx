import { SegmentsNavItem } from '@edition/segments';
import { Plug, Settings, Tag, Workflow } from 'lucide-react';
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
        <NavLink to="/tags">
          <Tag className="size-4 stroke-2" />
          <span className="max-sm:hidden">{__('Tags', 'yaymatik-automation-for-woocommerce')}</span>
        </NavLink>
      </HeaderNavMenuItem>
      <HeaderNavMenuItem asChild>
        <NavLink to="/integrations">
          <Plug className="size-4 stroke-2" />
          <span className="max-sm:hidden">{__('Integrations', 'yaymatik-automation-for-woocommerce')}</span>
        </NavLink>
      </HeaderNavMenuItem>
      <HeaderNavMenuItem asChild>
        <NavLink to="/settings">
          <Settings className="size-4 stroke-2" />
          <span className="max-sm:hidden">{__('Settings', 'yaymatik-automation-for-woocommerce')}</span>
        </NavLink>
      </HeaderNavMenuItem>
    </HeaderNavMenuList>
  );
}
