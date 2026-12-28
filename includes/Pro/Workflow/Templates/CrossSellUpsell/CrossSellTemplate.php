<?php
namespace YayMatik\Pro\Workflow\Templates\CrossSellUpsell;

use YayMatik\Workflow\Core\Templates\Chain;
use YayMatik\Workflow\Core\Templates\Template;

defined( 'ABSPATH' ) || exit;

/** Suggest more products some time after a completed order, checked again after the wait. */
abstract class CrossSellTemplate extends Template {

    public function workflow(): string {
        return 'cross_sell_upsell';
    }

    public function category(): string {
        return 'post_purchase';
    }

    public function created(): string {
        return '2026-10-07';
    }

    /** Each version is for different orders (first-time buyers, repeat buyers, upsells). */
    public function runs_with_versions(): bool {
        return true;
    }

    /**
     * @param array[]    $audience    Who the template is for, checked before waiting.
     * @param array      $suggestions "Has cross-sells / upsells", checked before and after waiting.
     * @param int        $days
     * @param array|null $coupon      Generate coupon settings over its defaults.
     * @param array      $email
     */
    protected static function chain( array $audience, array $suggestions, int $days, ?array $coupon, array $email ): array {
        $send = array_merge( null === $coupon ? [] : [ Chain::coupon( $coupon ) ], [ Chain::email( 'email', $email ) ] );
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
                    'rules' => array_merge( $audience, [ $suggestions ] ),
                ],
                'then'   => [
                    Chain::wait( 'wait', $days, 'days' ),
                    [
                        'id'     => 'still-valid',
                        'step'   => 'condition',
                        'config' => [
                            'match' => 'all',
                            'rules' => [ Chain::rule( 'order.status', 'is', 'completed' ), $suggestions, Chain::rule( 'customer.unsubscribed', 'is_false' ) ],
                        ],
                        'then'   => $send,
                    ],
                ],
            ],
        ];
    }

    protected static function has_cross_sells(): array {
        return Chain::rule( 'order.has_cross_sells', 'is_true' );
    }

    /** The coupon's two paragraphs. */
    protected static function coupon_lines(): array {
        return [ __( 'Use this coupon for {{ steps.coupon.amount }} off your next order:', 'yaymatik-automation-for-woocommerce' ), Chain::COUPON_LINE ];
    }

    /**
     * @param string[] $extra Paragraphs after the products.
     */
    protected static function cross_sell_email( array $extra = [] ): array {
        return Chain::customer_email(
            __( 'Picked for you, {{ customer.first_name }}', 'yaymatik-automation-for-woocommerce' ),
            __( 'You might also like', 'yaymatik-automation-for-woocommerce' ),
            array_merge(
                [
                    __( 'Thanks again for your order {{ order.number }}. These go well with what you bought:', 'yaymatik-automation-for-woocommerce' ),
                    '{{ order.cross_sell_products }}',
                ],
                $extra
            )
        );
    }
}
