<?php
namespace YayMatik\Workflow\Core\Data;

defined( 'ABSPATH' ) || exit;

/** Tells each listener a product's stock quantity or status before and after a change made through WooCommerce's product objects. */
final class StockChanges {

    /** @var callable[] fn( array $event, \WC_Product $product ): void */
    private static $listeners = [];

    /** @var string[] Product id => its status before the save in progress. */
    private static $statuses = [];

    /** @var array[] Product id => [ quantity before the change, whether a save recorded it ]. */
    private static $quantities = [];

    /**
     * Hooks once per request, however many triggers listen.
     *
     * @param callable $listener
     */
    public static function listen( callable $listener ): void {
        if ( ! self::$listeners ) {
            add_action( 'woocommerce_before_product_object_save', [ self::class, 'on_save' ] );
            add_action( 'woocommerce_after_product_object_save', [ self::class, 'on_saved' ] );
            add_action( 'woocommerce_product_before_set_stock', [ self::class, 'on_before_set_stock' ] );
            add_action( 'woocommerce_variation_before_set_stock', [ self::class, 'on_before_set_stock' ] );
            add_action( 'woocommerce_product_set_stock', [ self::class, 'on_set_stock' ] );
            add_action( 'woocommerce_variation_set_stock', [ self::class, 'on_set_stock' ] );
            add_action( 'woocommerce_product_set_stock_status', [ self::class, 'on_set_stock_status' ], 10, 3 );
            add_action( 'woocommerce_variation_set_stock_status', [ self::class, 'on_set_stock_status' ], 10, 3 );
        }
        self::$listeners[] = $listener;
    }

    /**
     * Admin "Add New" saves a post it made first, so a new product has an id but no stored stock status yet.
     *
     * @param mixed $product
     */
    public static function on_save( $product ): void {
        if ( $product instanceof \WC_Product ) {
            $id = (int) $product->get_id();
            self::record_save( $id, $id > 0 && metadata_exists( 'post', $id, '_stock_status' ), $product->get_changes(), $product->get_data() );
        }
    }

    /**
     * What a save is about to change: `$data` still holds the values as read.
     *
     * @param int   $id
     * @param bool  $known
     * @param array $changes
     * @param array $data
     */
    public static function record_save( int $id, bool $known, array $changes, array $data ): void {
        unset( self::$statuses[ $id ] );
        if ( ! $known ) {
            return;
        }
        if ( array_key_exists( 'stock_status', $changes ) ) {
            self::$statuses[ $id ] = (string) ( $data['stock_status'] ?? '' );
        }
        if ( array_key_exists( 'stock_quantity', $changes ) ) {
            self::$quantities[ $id ] = [ $data['stock_quantity'] ?? null, true ];
        }
    }

    /**
     * A save whose write changed nothing fires no stock hook: what it recorded must not outlive it.
     *
     * @param mixed $product
     */
    public static function on_saved( $product ): void {
        if ( $product instanceof \WC_Product ) {
            self::forget_save( (int) $product->get_id() );
        }
    }

    /**
     * Keeps an order's quantity, recorded before its save.
     *
     * @param int $id
     */
    public static function forget_save( int $id ): void {
        unset( self::$statuses[ $id ] );
        if ( ! empty( self::$quantities[ $id ][1] ) ) {
            unset( self::$quantities[ $id ] );
        }
    }

    /**
     * An order's stock change: the product still holds the old quantity. On a save it holds the new one already.
     *
     * @param mixed $product
     */
    public static function on_before_set_stock( $product ): void {
        if ( $product instanceof \WC_Product ) {
            self::record_quantity( (int) $product->get_id(), $product->get_stock_quantity() );
        }
    }

    /**
     * @param int   $id
     * @param mixed $quantity
     */
    public static function record_quantity( int $id, $quantity ): void {
        if ( empty( self::$quantities[ $id ][1] ) ) {
            self::$quantities[ $id ] = [ $quantity, false ];
        }
    }

    /**
     * @param mixed $product
     */
    public static function on_set_stock( $product ): void {
        if ( $product instanceof \WC_Product ) {
            $event = self::quantity_event( (int) $product->get_id(), $product->get_stock_quantity() );
            if ( $event ) {
                self::tell( $event, $product );
            }
        }
    }

    /**
     * The recorded quantity, used up; null when nothing was recorded.
     *
     * @param int   $id
     * @param mixed $quantity
     */
    public static function quantity_event( int $id, $quantity ): ?array {
        if ( ! array_key_exists( $id, self::$quantities ) ) {
            return null;
        }
        $from = self::$quantities[ $id ][0];
        unset( self::$quantities[ $id ] );
        return [
            'product_id' => $id,
            'from_qty'   => null === $from || '' === $from ? null : (float) $from,
            'to_qty'     => null === $quantity || '' === $quantity ? null : (float) $quantity,
        ];
    }

    /**
     * @param mixed $product_id
     * @param mixed $status
     * @param mixed $product
     */
    public static function on_set_stock_status( $product_id, $status, $product ): void {
        $event = $product instanceof \WC_Product ? self::status_event( (int) $product_id, (string) $status ) : null;
        if ( $event ) {
            self::tell( $event, $product );
        }
    }

    /**
     * The recorded status, used up; null when nothing was recorded.
     *
     * @param int    $id
     * @param string $status
     */
    public static function status_event( int $id, string $status ): ?array {
        if ( ! array_key_exists( $id, self::$statuses ) ) {
            return null;
        }
        $from = self::$statuses[ $id ];
        unset( self::$statuses[ $id ] );
        return [
            'product_id'  => $id,
            'from_status' => $from,
            'to_status'   => $status,
        ];
    }

    /**
     * @param array       $event
     * @param \WC_Product $product
     */
    private static function tell( array $event, \WC_Product $product ): void {
        foreach ( self::$listeners as $listener ) {
            $listener( $event, $product );
        }
    }
}
