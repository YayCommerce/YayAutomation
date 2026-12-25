<?php
namespace YayMatik\Pro\Workflow\Templates\CrossSellUpsell;

use YayMatik\Workflow\Core\Templates\Chain;

defined( 'ABSPATH' ) || exit;

/** Cross-sells after a first order. */
final class CrossSellFirstTime extends CrossSellTemplate {

    public const ID = 'cross-sell-first-time-buyers';

    public function name(): string {
        return __( 'Cross-sell to first-time buyers', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( '7 days after a first order is completed, suggest products that go well with what the customer bought.', 'yaymatik-automation-for-woocommerce' );
    }

    public function steps(): array {
        return self::chain( [ Chain::rule( 'customer.paid_order_count', 'equal', '1' ) ], self::has_cross_sells(), 7, null, self::cross_sell_email() );
    }
}
