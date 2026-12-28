<?php
namespace YayMatik\Workflow\Templates\FirstOrderThankYou;

defined( 'ABSPATH' ) || exit;

/** First-order thank-you with free shipping on the next order. */
final class FirstOrderFreeShipping extends FirstOrderTemplate {

    public const ID = 'first-order-thank-you-free-shipping';

    public function name(): string {
        return __( 'First-order thank-you: free shipping', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'Thank customers when their first order is completed, with a free shipping coupon for their next order, valid for 30 days.', 'yaymatik-automation-for-woocommerce' );
    }

    public function steps(): array {
        return self::chain(
            [
                'discount_type' => 'free_shipping',
                'amount'        => null,
            ],
            __( 'As a thank you, your next order ships free:', 'yaymatik-automation-for-woocommerce' )
        );
    }
}
