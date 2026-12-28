<?php
namespace YayMatik\Workflow\Templates\DailyOrderDigest;

use YayMatik\Workflow\Core\Templates\Template;

defined( 'ABSPATH' ) || exit;

/** Email the store team a count and total of the last 24 hours' orders, every morning. */
final class DailyOrderDigest extends Template {

    public const ID = 'daily-order-digest';

    public function workflow(): string {
        return 'daily_order_digest';
    }

    public function category(): string {
        return 'alerts';
    }

    public function created(): string {
        return '2026-12-14';
    }

    public function name(): string {
        return __( 'Daily order digest', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'Every morning, email the store team how many orders came in over the last 24 hours and what they added up to.', 'yaymatik-automation-for-woocommerce' );
    }

    public function steps(): array {
        return [
            [
                'id'     => 'trigger',
                'step'   => 'interval',
                'config' => [
                    'unit'          => 'days',
                    'every_minutes' => '15',
                    'every_hours'   => '1',
                    'every_days'    => '1',
                    'time'          => '08:00',
                    'weekdays'      => [],
                ],
            ],
            [
                'id'     => 'orders',
                'step'   => 'get_orders',
                'config' => [
                    'match' => 'all',
                    'rules' => [
                        [
                            'field'     => 'order.status',
                            'operator'  => 'is_any_of',
                            'value'     => [ 'processing', 'completed' ],
                            'valueType' => 'value',
                        ],
                        [
                            'field'     => 'order.created_date',
                            'operator'  => 'in_last',
                            'value'     => '24',
                            'unit'      => 'hours',
                            'valueType' => 'value',
                        ],
                    ],
                    'sort'  => 'desc',
                ],
            ],
            [
                'id'     => 'email',
                'step'   => 'send_internal_email',
                'config' => [
                    // Blank: the site admin email.
                    'recipients' => '',
                    'subject'    => __( 'Orders in the last 24 hours on {{ site.name }}', 'yaymatik-automation-for-woocommerce' ),
                    'message'    => __( '{{ steps.orders.count }} orders, {{ steps.orders.total }} in the last 24 hours.', 'yaymatik-automation-for-woocommerce' ),
                ],
            ],
        ];
    }
}
