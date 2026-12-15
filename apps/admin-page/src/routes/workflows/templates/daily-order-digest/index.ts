import { __ } from '@wordpress/i18n';

import { ROW_GAP } from '../../model/graph';
import { defineTemplate } from '../core/defineTemplate';

/** Email the store team a count and total of the last 24 hours' orders, every morning. */
export default defineTemplate({
  id: 'daily-order-digest',
  name: __('Daily order digest', 'yaymatik-automation-for-woocommerce'),
  description: __(
    'Every morning, email the store team how many orders came in over the last 24 hours and what they added up to.',
    'yaymatik-automation-for-woocommerce',
  ),
  category: 'alerts',
  workflow: 'daily_order_digest',
  createdAt: '2026-12-14',
  graph: {
    nodes: [
      {
        id: 'trigger',
        kind: 'trigger',
        position: { x: 0, y: 0 },
        data: {
          block: 'interval',
          config: { unit: 'days', every_minutes: '15', every_hours: '1', every_days: '1', time: '08:00', weekdays: [] },
        },
      },
      {
        id: 'orders',
        kind: 'action',
        position: { x: 0, y: ROW_GAP },
        data: {
          block: 'get_orders',
          config: {
            match: 'all',
            rules: [
              { field: 'order.status', operator: 'is_any_of', value: ['processing', 'completed'], valueType: 'value' },
              { field: 'order.created_date', operator: 'in_last', value: '24', unit: 'hours', valueType: 'value' },
            ],
            sort: 'desc',
          },
        },
      },
      {
        id: 'email',
        kind: 'action',
        position: { x: 0, y: ROW_GAP * 2 },
        data: {
          block: 'send_internal_email',
          config: {
            // Blank: the site admin email.
            recipients: '',
            subject: __('Orders in the last 24 hours on {{ site.name }}', 'yaymatik-automation-for-woocommerce'),
            message: __(
              '{{ steps.orders.count }} orders, {{ steps.orders.total }} in the last 24 hours.',
              'yaymatik-automation-for-woocommerce',
            ),
          },
        },
      },
    ],
    edges: [
      { id: 'e-trigger-orders', source: 'trigger', target: 'orders' },
      { id: 'e-orders-email', source: 'orders', target: 'email' },
    ],
  },
});
