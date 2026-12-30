<?php
namespace YayMatik\Workflow\DataItems;

use YayMatik\Workflow\Core\Data\DataItem;
use YayMatik\Workflow\Core\Data\Type;

defined( 'ABSPATH' ) || exit;

/** A product (\WC_Product): a stock trigger's, or one item of a Get products list. */
final class ProductData extends DataItem {

    public const ID = 'product';

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return __( 'Product', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'One product of the store: its name, SKU, price and stock.', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'package';
    }

    /** Status slug => label. */
    public static function statuses(): array {
        return [
            'publish' => __( 'Published', 'yaymatik-automation-for-woocommerce' ),
            'draft'   => __( 'Draft', 'yaymatik-automation-for-woocommerce' ),
            'pending' => __( 'Pending review', 'yaymatik-automation-for-woocommerce' ),
            'private' => __( 'Private', 'yaymatik-automation-for-woocommerce' ),
        ];
    }

    /** Stock status slug => label; empty without WooCommerce. */
    public static function stock_statuses(): array {
        return function_exists( 'wc_get_product_stock_status_options' ) ? wc_get_product_stock_status_options() : [];
    }

    /**
     * A variation has no edit screen of its own: its parent's.
     *
     * @param \WC_Product $product
     */
    public static function admin_url( \WC_Product $product ): string {
        $id = $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id();
        return admin_url( 'post.php?post=' . (int) $id . '&action=edit' );
    }

    protected function define(): array {
        return [
            'name'           => [
                'label' => __( 'Product name', 'yaymatik-automation-for-woocommerce' ),
                'type'  => self::TYPE_STRING,
                'query' => [ 'column' => 'name' ],
                'value' => fn( \WC_Product $product ) => $product->get_name( 'edit' ),
            ],
            'sku'            => [
                'label' => __( 'SKU', 'yaymatik-automation-for-woocommerce' ),
                'type'  => self::TYPE_STRING,
                'query' => [ 'column' => 'sku' ],
                'value' => fn( \WC_Product $product ) => $product->get_sku( 'edit' ),
            ],
            'price'          => [
                'label'      => __( 'Product price', 'yaymatik-automation-for-woocommerce' ),
                'type'       => self::TYPE_NUMBER,
                'value_type' => Type::money(),
                'query'      => [ 'column' => 'price' ],
                'value'      => fn( \WC_Product $product ) => '' === $product->get_price( 'edit' ) ? null : (float) $product->get_price( 'edit' ),
                'display'    => fn( \WC_Product $product, bool $html ) => self::money( (float) $product->get_price( 'edit' ), '', $html ),
            ],
            'status'         => [
                'label'   => __( 'Product status', 'yaymatik-automation-for-woocommerce' ),
                'type'    => self::TYPE_ENUM,
                'query'   => [ 'column' => 'status' ],
                'value'   => fn( \WC_Product $product ) => $product->get_status( 'edit' ),
                'options' => [ self::class, 'statuses' ],
            ],
            'stock_status'   => [
                'label'   => __( 'Stock status', 'yaymatik-automation-for-woocommerce' ),
                'type'    => self::TYPE_ENUM,
                'query'   => [ 'column' => 'stock_status' ],
                'value'   => fn( \WC_Product $product ) => $product->get_stock_status( 'edit' ),
                'options' => [ self::class, 'stock_statuses' ],
            ],
            'stock_quantity' => [
                'label' => __( 'Stock quantity', 'yaymatik-automation-for-woocommerce' ),
                'type'  => self::TYPE_NUMBER,
                'query' => [ 'column' => 'stock' ],
                'value' => fn( \WC_Product $product ) => null === $product->get_stock_quantity( 'edit' ) ? null : (float) $product->get_stock_quantity( 'edit' ),
            ],
            'created_date'   => [
                'label'     => __( 'Product created date', 'yaymatik-automation-for-woocommerce' ),
                'type'      => self::TYPE_DATE,
                'query'     => [ 'column' => 'created' ],
                'value'     => fn( \WC_Product $product ) => $product->get_date_created( 'edit' ) ? $product->get_date_created( 'edit' )->date( 'Y-m-d' ) : '',
                'timestamp' => fn( \WC_Product $product ) => $product->get_date_created( 'edit' ) ? $product->get_date_created( 'edit' )->getTimestamp() : null,
                'display'   => fn( \WC_Product $product, bool $html ) => self::text( wc_format_datetime( $product->get_date_created( 'edit' ) ), $html ),
            ],
            'admin_url'      => [
                'label'       => __( 'Product admin URL', 'yaymatik-automation-for-woocommerce' ),
                'type'        => self::TYPE_STRING,
                'value'       => fn( \WC_Product $product ) => self::admin_url( $product ),
                'conditional' => false,
            ],
        ];
    }

    public function sample(): array {
        return [
            'name'           => __( 'Sample product', 'yaymatik-automation-for-woocommerce' ),
            'sku'            => 'SAMPLE-1',
            'price'          => [
                'value' => 20.0,
                'text'  => html_entity_decode( wp_strip_all_tags( wc_price( 20.0 ) ), ENT_QUOTES, 'UTF-8' ),
                'html'  => wc_price( 20.0 ),
            ],
            'status'         => 'publish',
            'stock_status'   => 'instock',
            'stock_quantity' => 10.0,
            'created_date'   => [
                'value' => wp_date( 'Y-m-d' ),
                'text'  => wp_date( (string) get_option( 'date_format', 'F j, Y' ) ),
            ],
            'admin_url'      => admin_url( 'edit.php?post_type=product' ),
        ];
    }
}
