<?php
namespace YayMatik\Engine\Privacy;

use YayMatik\Utils\Logger;
use YayMatik\Workflow\Core\Storage\Schema;
use YayMatik\Workflow\Core\Tags\TagStore;

defined( 'ABSPATH' ) || exit;

/** The tags of a person for WordPress's privacy tools: the account whose email it is, the address's own links, its orders'. */
final class TagPrivacy {

    /** Orders read for an export, per request. */
    public const MAX_ORDERS = 200;

    /**
     * Export items: the customer's tags, then each tagged order's; none while the tables are being installed.
     *
     * @param string $email Normalized.
     */
    public static function export( string $email ): array {
        if ( ! Schema::tags_ready() ) {
            return [];
        }
        $items = [];
        $tags  = TagStore::customer_tags( self::owner( $email ) );
        if ( $tags ) {
            $items[] = self::item( 'yaymatik-tags-customer', [ self::value( __( 'Customer tags', 'yaymatik-automation-for-woocommerce' ), implode( ', ', $tags ) ) ] );
        }
        list( $orders, $more ) = self::orders( $email );
        $rows                  = [];
        foreach ( $orders as $order_id ) {
            $order_tags = TagStore::order_tags( $order_id );
            if ( $order_tags ) {
                /* translators: %d: order number */
                $rows[] = self::value( sprintf( __( 'Order #%d', 'yaymatik-automation-for-woocommerce' ), $order_id ), implode( ', ', $order_tags ) );
            }
        }
        if ( $more ) {
            /* translators: %d: number of orders */
            $rows[] = self::value( __( 'Orders not listed', 'yaymatik-automation-for-woocommerce' ), sprintf( __( 'and %d more', 'yaymatik-automation-for-woocommerce' ), $more ) );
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
            'retained' => false,
            'messages' => [],
        ];
        if ( ! Schema::tags_ready() ) {
            Logger::error( 'Erase could not remove tags: the tag tables are being installed.' );
            $result['retained']   = true;
            $result['messages'][] = __( 'Some customer tags could not be erased. See WooCommerce → Status → Logs (yaymatik).', 'yaymatik-automation-for-woocommerce' );
            return $result;
        }
        try {
            $result['removed'] = TagStore::erase_customer( self::owner( $email ) ) > 0;
        } catch ( \RuntimeException $e ) {
            Logger::error( 'Erase could not remove tags: ' . $e->getMessage() );
            $result['retained']   = true;
            $result['messages'][] = __( 'Some customer tags could not be erased. See WooCommerce → Status → Logs (yaymatik).', 'yaymatik-automation-for-woocommerce' );
            return $result;
        }
        list( $orders ) = self::orders( $email );
        foreach ( $orders as $order_id ) {
            if ( TagStore::order_tags( $order_id ) ) {
                $result['retained']   = true;
                $result['messages'][] = __( 'Tags on this customer’s orders are kept with the orders: they are store labels, not personal data.', 'yaymatik-automation-for-woocommerce' );
                break;
            }
        }
        return $result;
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
     * Order ids with this billing email, up to MAX_ORDERS, and how many more there are.
     *
     * @param string $email
     * @return array{0: int[], 1: int}
     */
    private static function orders( string $email ): array {
        if ( ! function_exists( 'wc_get_orders' ) ) {
            return [ [], 0 ];
        }
        $found = wc_get_orders(
            [
                'billing_email' => $email,
                'limit'         => self::MAX_ORDERS,
                'paginate'      => true,
                'return'        => 'ids',
                'type'          => 'shop_order',
            ]
        );
        $ids   = array_map( 'intval', (array) ( $found->orders ?? [] ) );
        return [ $ids, max( 0, (int) ( $found->total ?? 0 ) - count( $ids ) ) ];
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
