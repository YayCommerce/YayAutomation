<?php
namespace YayMatik\Workflow\Triggers;

use YayMatik\Workflow\Core\Data\Ref;
use YayMatik\Workflow\Core\Data\StockChanges;
use YayMatik\Workflow\Core\Steps\Trigger;
use YayMatik\Workflow\DataItems\ProductData;

defined( 'ABSPATH' ) || exit;

/** Base for a product's stock crossing a line. Event args: `product_id` and the quantity or status before and after. */
abstract class StockTrigger extends Trigger {

    private const LIVE_STATUSES = [ 'publish', 'private' ];

    /**
     * Whether this change crosses the trigger's line, read when it happens.
     *
     * @param array       $event
     * @param \WC_Product $product
     */
    abstract protected function crosses( array $event, \WC_Product $product ): bool;

    public function category(): string {
        return 'product';
    }

    public function fields(): array {
        return [];
    }

    public function provides(): array {
        return [ ProductData::ID ];
    }

    public function pauses_at_ceiling(): bool {
        return false;
    }

    /**
     * @param callable $emit
     */
    public function listen( callable $emit ): void {
        StockChanges::listen(
            function ( array $event, \WC_Product $product ) use ( $emit ) {
                if ( $this->crosses( $event, $product ) ) {
                    $emit( $event );
                }
            }
        );
    }

    public function subject( array $args ): string {
        return 'product:' . (int) ( $args['product_id'] ?? 0 );
    }

    public function context( array $args ): ?array {
        $product = self::live_product( $args['product_id'] ?? 0 );
        return $product ? [ ProductData::ID => $product ] : null;
    }

    public function refs( array $args ): ?array {
        $product = self::live_product( $args['product_id'] ?? 0 );
        return $product ? [ ProductData::ID => new Ref( ProductData::ID, (int) $product->get_id() ) ] : null;
    }

    /**
     * The product when it is published or private; a variation must be enabled (`publish`, not `private`) in such a parent.
     *
     * @param mixed $product_id
     */
    private static function live_product( $product_id ): ?\WC_Product {
        $product = wc_get_product( absint( $product_id ) );
        if ( ! $product instanceof \WC_Product ) {
            return null;
        }
        if ( $product->is_type( 'variation' ) ) {
            $live = 'publish' === $product->get_status( 'edit' ) && in_array( get_post_status( $product->get_parent_id() ), self::LIVE_STATUSES, true );
        } else {
            $live = in_array( $product->get_status( 'edit' ), self::LIVE_STATUSES, true );
        }
        return $live ? $product : null;
    }

    /**
     * A variable product that doesn't manage its own stock takes its status from its variations.
     *
     * @param \WC_Product $product
     */
    protected static function follows_variations( \WC_Product $product ): bool {
        return $product->is_type( 'variable' ) && true !== $product->get_manage_stock();
    }
}
