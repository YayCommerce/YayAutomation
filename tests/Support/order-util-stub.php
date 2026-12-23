<?php
// phpcs:disable Squiz.Classes.ClassFileName -- a stub of WooCommerce's class, named for what it stands in for.
namespace Automattic\WooCommerce\Utilities;

if ( ! class_exists( OrderUtil::class ) ) {
    /** The order store switch: HPOS unless a test sets `$GLOBALS['yaymatik_test_hpos']` false. */
    class OrderUtil {

        public static function custom_orders_table_usage_is_enabled(): bool {
            return $GLOBALS['yaymatik_test_hpos'] ?? true;
        }
    }
}
