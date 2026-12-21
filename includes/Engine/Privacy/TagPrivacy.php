<?php
namespace YayMatik\Engine\Privacy;

use YayMatik\Utils\Logger;
use YayMatik\Workflow\Core\Storage\Schema;
use YayMatik\Workflow\Core\Tags\TagStore;

defined( 'ABSPATH' ) || exit;

/** The tags of a person for WordPress's privacy tools: the account whose email it is, the address's own links, its orders'. */
final class TagPrivacy {

    /** Tagged orders an export lists; the rest are counted. */
    public const MAX_ORDERS = 200;

    /**
     * Export items: the customer's tags, then the tagged orders'; none while the tables are being installed.
     *
     * @param string $email Normalized.
     */
    public static function export( string $email ): array {
        if ( ! Schema::tags_ready() ) {
            return [];
        }
        try {
            $tags   = TagStore::customer_tags( self::owner( $email ) );
            $orders = TagStore::orders_tags( self::order_ids( $email ) );
        } catch ( \RuntimeException $e ) {
            // The rest of the export (carts, runs) still goes out.
            Logger::error( 'Export could not read tags: ' . $e->getMessage() );
            return [];
        }
        $items = [];
        if ( $tags ) {
            $items[] = self::item( 'yaymatik-tags-customer', [ self::value( __( 'Customer tags', 'yaymatik-automation-for-woocommerce' ), implode( ', ', $tags ) ) ] );
        }
        $rows = [];
        foreach ( array_slice( $orders, 0, self::MAX_ORDERS, true ) as $order_id => $names ) {
            $order = wc_get_order( $order_id );
            /* translators: %s: order number */
            $rows[] = self::value( sprintf( __( 'Order #%s', 'yaymatik-automation-for-woocommerce' ), $order ? $order->get_order_number() : $order_id ), implode( ', ', $names ) );
        }
        if ( count( $orders ) > self::MAX_ORDERS ) {
            /* translators: %d: number of tagged orders */
            $rows[] = self::value( __( 'Orders not listed', 'yaymatik-automation-for-woocommerce' ), sprintf( __( 'and %d more', 'yaymatik-automation-for-woocommerce' ), count( $orders ) - self::MAX_ORDERS ) );
        }
        if ( $rows ) {
            $items[] = self::item( 'yaymatik-tags-orders', $rows );
        }
        return $items;
    }

    /**
     * Erases the customer's tags (the account whose email it is, and the address's links). Order tags stay with the orders.
     *
     * @param string $email Normalized.
     * @return array{removed: bool, retained: bool, messages: string[]}
     */
    public static function erase( string $email ): array {
        $result = [
            'removed'  => false,
            'retained' => true,
            'messages' => [ __( 'Some customer tags could not be erased. See WooCommerce → Status → Logs (yaymatik).', 'yaymatik-automation-for-woocommerce' ) ],
        ];
        if ( ! Schema::tags_ready() ) {
            Logger::error( 'Erase could not remove tags: the tag tables are being installed.' );
            return $result;
        }
        try {
            $removed = TagStore::erase_customer( self::owner( $email ) ) > 0;
            $kept    = (bool) TagStore::orders_tags( self::order_ids( $email ) );
        } catch ( \RuntimeException $e ) {
            Logger::error( 'Erase could not remove tags: ' . $e->getMessage() );
            return $result;
        }
        return [
            'removed'  => $removed,
            'retained' => $kept,
            'messages' => $kept ? [ __( 'Tags on this customer’s orders are kept with the orders: they are store labels, not personal data.', 'yaymatik-automation-for-woocommerce' ) ] : [],
        ];
    }

    /**
     * The account whose email this is, with the address; else the address as a guest. Never an account found only by a billing email.
     *
     * @param string $email
     */
    private static function owner( string $email ): array {
        $user = get_user_by( 'email', $email );
        return [
            'user_id' => $user ? (int) $user->ID : 0,
            'email'   => $email,
        ];
    }

    /**
     * The ids of the orders with this billing email.
     *
     * @param string $email
     * @return int[]
     */
    private static function order_ids( string $email ): array {
        if ( ! function_exists( 'wc_get_orders' ) ) {
            return [];
        }
        return array_map(
            'intval',
            (array) wc_get_orders(
                [
                    'billing_email' => $email,
                    'limit'         => -1,
                    'return'        => 'ids',
                    'type'          => 'shop_order',
                ]
            )
        );
    }

    /**
     * @param string $id
     * @param array  $data
     */
    private static function item( string $id, array $data ): array {
        return [
            'group_id'    => 'yaymatik-tags',
            'group_label' => __( 'Tags', 'yaymatik-automation-for-woocommerce' ),
            'item_id'     => $id,
            'data'        => $data,
        ];
    }

    /**
     * @param string $name
     * @param string $value
     */
    private static function value( string $name, string $value ): array {
        return [
            'name'  => $name,
            'value' => $value,
        ];
    }
}
