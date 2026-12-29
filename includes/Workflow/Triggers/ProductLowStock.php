<?php
namespace YayMatik\Workflow\Triggers;

defined( 'ABSPATH' ) || exit;

/** A product managing its stock falls to its low stock amount, still above the out of stock amount. */
class ProductLowStock extends StockTrigger {

    public const ID = 'product_low_stock';

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return __( 'Low stock', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'A product’s stock falls to its low stock amount', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'package';
    }

    public function summary(): string {
        return __( 'When a product’s stock runs low', 'yaymatik-automation-for-woocommerce' );
    }

    protected function crosses( array $event, \WC_Product $product ): bool {
        if ( ! array_key_exists( 'to_qty', $event ) || true !== $product->get_manage_stock() ) {
            return false;
        }
        return self::runs_low( $event['from_qty'], $event['to_qty'], (float) wc_get_low_stock_amount( $product ), abs( (float) get_option( 'woocommerce_notify_no_stock_amount', 0 ) ) );
    }

    /**
     * @param float|null $from
     * @param float|null $to
     * @param float      $low
     * @param float      $out
     */
    public static function runs_low( ?float $from, ?float $to, float $low, float $out ): bool {
        return null !== $from && null !== $to && $from > $low && $to <= $low && $to > $out;
    }
}
