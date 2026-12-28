<?php
namespace YayMatik\Pro\Workflow\Templates\CrossSellUpsell;

use YayMatik\Workflow\Core\Templates\Chain;

defined( 'ABSPATH' ) || exit;

/** Upsells with a coupon a month after an order. */
final class UpsellAfter30Days extends CrossSellTemplate {

    public const ID = 'upsell-after-30-days';

    public function name(): string {
        return __( 'Upsell after 30 days', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( '30 days after an order is completed, suggest upgrades to what the customer bought, with a 15% off coupon valid for 14 days.', 'yaymatik-automation-for-woocommerce' );
    }

    public function steps(): array {
        $email = Chain::customer_email(
            __( 'Ready for an upgrade, {{ customer.first_name }}?', 'yaymatik-automation-for-woocommerce' ),
            __( 'Upgrade what you love', 'yaymatik-automation-for-woocommerce' ),
            array_merge(
                [
                    __( 'It’s been a month since your order {{ order.number }}. Here are a few upgrades you might like:', 'yaymatik-automation-for-woocommerce' ),
                    '{{ order.upsell_products }}',
                ],
                self::coupon_lines()
            )
        );
        return self::chain(
            [],
            Chain::rule( 'order.has_upsells', 'is_true' ),
            30,
            [
                'amount'      => 15,
                'expiry_days' => 14,
            ],
            $email
        );
    }
}
