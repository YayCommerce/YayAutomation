<?php
namespace YayMatik\Workflow\Core\Query;

use Automattic\WooCommerce\Utilities\OrderUtil;

defined( 'ABSPATH' ) || exit;

/** Which store holds the orders, and where. */
final class OrderTables {

    /** Whether orders live in WooCommerce's own tables, whatever the compatibility sync does. */
    public static function hpos(): bool {
        return OrderUtil::custom_orders_table_usage_is_enabled();
    }

    /** @return array{orders: string, addresses: string, operational: string, meta: string, posts: string, postmeta: string} */
    public static function names(): array {
        global $wpdb;
        return [
            'orders'      => $wpdb->prefix . 'wc_orders',
            'addresses'   => $wpdb->prefix . 'wc_order_addresses',
            'operational' => $wpdb->prefix . 'wc_order_operational_data',
            'meta'        => $wpdb->prefix . 'wc_orders_meta',
            'posts'       => $wpdb->posts,
            'postmeta'    => $wpdb->postmeta,
        ];
    }
}
