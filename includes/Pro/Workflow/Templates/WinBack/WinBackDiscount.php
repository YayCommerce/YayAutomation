<?php
namespace YayMatik\Pro\Workflow\Templates\WinBack;

defined( 'ABSPATH' ) || exit;

/** Win-back with % off. */
final class WinBackDiscount extends WinBackTemplate {

    public const ID = 'win-back-discount';

    public function name(): string {
        return __( 'Win-back + discount', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'When a customer hasn’t ordered for 90 days, send a 15% off coupon, valid for 14 days.', 'yaymatik-automation-for-woocommerce' );
    }

    public function steps(): array {
        return self::chain(
            [
                'discount_type' => 'percent',
                'amount'        => 15,
            ],
            __( 'It’s been a while since your last order. Here’s {{ steps.coupon.amount }} off your next one:', 'yaymatik-automation-for-woocommerce' )
        );
    }
}
