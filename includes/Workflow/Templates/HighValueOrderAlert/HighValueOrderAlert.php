<?php
namespace YayMatik\Workflow\Templates\HighValueOrderAlert;

use YayMatik\Workflow\Core\Templates\Template;

defined( 'ABSPATH' ) || exit;

/** Email the store team when a big order is paid. */
final class HighValueOrderAlert extends Template {

    public const ID = 'high-value-order-alert';

    public function workflow(): string {
        return 'high_value_order_alert';
    }

    public function category(): string {
        return 'alerts';
    }

    public function created(): string {
        return '2026-09-28';
    }

    public function name(): string {
        return __( 'High-value order alert', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'Email the store team when an order of an amount you choose or more is paid, so big orders get attention fast.', 'yaymatik-automation-for-woocommerce' );
    }

    public function steps(): array {
        return [
            [
                'id'     => 'trigger',
                'step'   => 'order_status_changed',
                'config' => [
                    'from'          => [ 'pending', 'on-hold', 'failed' ],
                    'to'            => [ 'processing', 'completed' ],
                    'only_checkout' => false,
                ],
            ],
            [
                'id'     => 'condition',
                'step'   => 'condition',
                // Ships valid, so the draft has no issues; the user can adjust the amount.
                'config' => [
                    'match' => 'all',
                    'rules' => [
                        [
                            'field'    => 'order.total',
                            'operator' => 'greater_or_equal',
                            'value'    => '500',
                        ],
                    ],
                ],
                'then'   => [
                    [
                        'id'     => 'email',
                        'step'   => 'send_internal_email',
                        'config' => [
                            // Blank: the site admin email.
                            'recipients' => '',
                            'subject'    => __( 'High-value order {{ order.number }} - {{ order.total }}', 'yaymatik-automation-for-woocommerce' ),
                            'message'    => __( "A high-value order was placed on {{ site.name }}.\n\nOrder: {{ order.number }}\nTotal: {{ order.total }}\nCustomer: {{ customer.first_name }} {{ customer.last_name }} ({{ customer.email }})\n\nItems:\n{{ order.items }}", 'yaymatik-automation-for-woocommerce' ),
                        ],
                    ],
                ],
            ],
        ];
    }
}
