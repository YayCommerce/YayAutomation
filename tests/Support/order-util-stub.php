<?php
namespace Automattic\WooCommerce\Utilities;

if ( ! class_exists( OrderUtil::class ) ) {
    /** The order store switch: the tests read HPOS. */
    class OrderUtil {

        public static function custom_orders_table_usage_is_enabled(): bool {
            return true;
        }
    }
}
