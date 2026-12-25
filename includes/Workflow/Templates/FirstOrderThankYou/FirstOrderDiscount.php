<?php
namespace YayMatik\Workflow\Templates\FirstOrderThankYou;

defined( 'ABSPATH' ) || exit;

/** First-order thank-you with % off the next order. */
final class FirstOrderDiscount extends FirstOrderTemplate {

    public const ID = 'first-order-thank-you-discount';

    public function name(): string {
        return __( 'First-order thank-you: % off next order', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'Thank customers when their first order is completed, with a 10% off coupon for their next order, valid for 30 days.', 'yaymatik-automation-for-woocommerce' );
    }

    public function steps(): array {
        return self::chain(
            [
                'discount_type' => 'percent',
                'amount'        => 10,
            ],
            __( 'As a thank you, here is {{ steps.coupon.amount }} off your next order:', 'yaymatik-automation-for-woocommerce' )
        );
    }
}
