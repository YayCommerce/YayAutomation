<?php
namespace YayMatik\Pro\Workflow\Templates\CrossSellUpsell;

defined( 'ABSPATH' ) || exit;

/** Cross-sells with a coupon, for any completed order. */
final class CrossSellCoupon extends CrossSellTemplate {

    public const ID = 'cross-sell-coupon';

    public function name(): string {
        return __( 'Cross-sell with a coupon', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( '14 days after an order is completed, suggest products that go well with it, with a 10% off coupon valid for 14 days.', 'yaymatik-automation-for-woocommerce' );
    }

    public function steps(): array {
        return self::chain(
            [],
            self::has_cross_sells(),
            14,
            [
                'amount'      => 10,
                'expiry_days' => 14,
            ],
            self::cross_sell_email( self::coupon_lines() )
        );
    }
}
