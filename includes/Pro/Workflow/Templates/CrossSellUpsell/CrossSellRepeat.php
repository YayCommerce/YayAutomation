<?php
namespace YayMatik\Pro\Workflow\Templates\CrossSellUpsell;

use YayMatik\Workflow\Core\Templates\Chain;

defined( 'ABSPATH' ) || exit;

/** Cross-sells after a returning customer's order. */
final class CrossSellRepeat extends CrossSellTemplate {

    public const ID = 'cross-sell-repeat-buyers';

    public function name(): string {
        return __( 'Cross-sell to repeat buyers', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( '7 days after a returning customer’s order is completed, suggest products that go well with what they bought.', 'yaymatik-automation-for-woocommerce' );
    }

    public function steps(): array {
        return self::chain( [ Chain::rule( 'customer.paid_order_count', 'greater_than', '1' ) ], self::has_cross_sells(), 7, null, self::cross_sell_email() );
    }
}
