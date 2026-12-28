<?php
namespace YayMatik\Pro\Workflow\Templates\WinBack;

defined( 'ABSPATH' ) || exit;

/** Win-back with free shipping. */
final class WinBackFreeShipping extends WinBackTemplate {

    public const ID = 'win-back-free-shipping';

    public function name(): string {
        return __( 'Win-back + free shipping', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'When a customer hasn’t ordered for 90 days, send a free shipping coupon, valid for 14 days.', 'yaymatik-automation-for-woocommerce' );
    }

    public function steps(): array {
        return self::chain(
            [
                'discount_type' => 'free_shipping',
                'amount'        => null,
            ],
            __( 'It’s been a while since your last order. Here’s free shipping on your next order:', 'yaymatik-automation-for-woocommerce' )
        );
    }
}
