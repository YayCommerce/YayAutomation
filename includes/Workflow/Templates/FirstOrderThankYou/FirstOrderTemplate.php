<?php
namespace YayMatik\Workflow\Templates\FirstOrderThankYou;

use YayMatik\Workflow\Core\Templates\Chain;
use YayMatik\Workflow\Core\Templates\Template;

defined( 'ABSPATH' ) || exit;

/** Thank a customer for their first completed order with a coupon for the next one; versions differ in the coupon and its line. */
abstract class FirstOrderTemplate extends Template {

    public function workflow(): string {
        return 'first_order_thank_you';
    }

    public function category(): string {
        return 'post_purchase';
    }

    public function created(): string {
        return '2026-10-07';
    }

    /**
     * @param array  $coupon Generate coupon settings over its defaults and 30 days.
     * @param string $offer
     */
    protected static function chain( array $coupon, string $offer ): array {
        $email = [
            'to'      => '{{ customer.email }}',
            'subject' => __( 'Thanks for your first order — a gift for your next one', 'yaymatik-automation-for-woocommerce' ),
            'heading' => __( 'Thanks for shopping with us', 'yaymatik-automation-for-woocommerce' ),
            'message' => Chain::email_message(
                [
                    __( 'Hi {{ customer.first_name | default: "there" }},', 'yaymatik-automation-for-woocommerce' ),
                    __( 'Thank you for your first order with {{ site.name }}. We hope you love it!', 'yaymatik-automation-for-woocommerce' ),
                    $offer,
                    Chain::COUPON_LINE,
                    __( 'Enter the code at checkout to use it.', 'yaymatik-automation-for-woocommerce' ),
                    __( "See you again soon,\n{{ site.name }}", 'yaymatik-automation-for-woocommerce' ),
                ]
            ),
        ];
        return [
            [
                'id'     => 'trigger',
                'step'   => 'order_status_changed',
                'config' => [
                    'from'          => [],
                    'to'            => [ 'completed' ],
                    'only_checkout' => false,
                ],
            ],
            [
                'id'     => 'condition',
                'step'   => 'condition',
                'config' => [
                    'match' => 'all',
                    'rules' => [ Chain::rule( 'customer.is_first_order', 'is_true' ), Chain::rule( 'customer.unsubscribed', 'is_false' ) ],
                ],
                'then'   => [
                    Chain::coupon( array_merge( [ 'expiry_days' => 30 ], $coupon ) ),
                    Chain::email( 'email', $email ),
                ],
            ],
        ];
    }
}
