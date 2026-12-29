<?php
namespace YayMatik\Workflow\Triggers;

defined( 'ABSPATH' ) || exit;

/** A product's stock status becomes Out of stock. */
class ProductOutOfStock extends StockTrigger {

    public const ID = 'product_out_of_stock';

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return __( 'Out of stock', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'A product’s stock status becomes Out of stock', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'bell';
    }

    public function summary(): string {
        return __( 'When a product sells out', 'yaymatik-automation-for-woocommerce' );
    }

    protected function crosses( array $event, \WC_Product $product ): bool {
        return 'outofstock' === ( $event['to_status'] ?? '' )
            && 'outofstock' !== ( $event['from_status'] ?? '' )
            && ! self::follows_variations( $product );
    }
}
