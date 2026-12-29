<?php
namespace YayMatik\Workflow\Triggers;

defined( 'ABSPATH' ) || exit;

/** A product's stock status goes from Out of stock to In stock; On backorder is not back. */
class ProductBackInStock extends StockTrigger {

    public const ID = 'product_back_in_stock';

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return __( 'Back in stock', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'A product’s stock status goes from Out of stock to In stock', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'package-check';
    }

    public function summary(): string {
        return __( 'When a product is back in stock', 'yaymatik-automation-for-woocommerce' );
    }

    protected function crosses( array $event, \WC_Product $product ): bool {
        return 'outofstock' === ( $event['from_status'] ?? '' )
            && 'instock' === ( $event['to_status'] ?? '' )
            && ! self::follows_variations( $product );
    }
}
