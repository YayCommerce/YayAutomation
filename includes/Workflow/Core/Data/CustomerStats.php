<?php
namespace YayMatik\Workflow\Core\Data;

use YayMatik\Workflow\Core\Query\OrderTables;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WooCommerce order tables read directly.

// Own SQL: WooCommerce's totals don't subtract refunds and only know accounts.

/** A person's paid orders: an account plus a billing email; amounts are summed as stored, whatever their currency. */
final class CustomerStats {

    /**
     * @param int    $user_id
     * @param string $email
     * @return array{count: int, spent: float, last_paid: int|null} `last_paid` is the Unix time of the newest paid order.
     * @throws \RuntimeException When a query fails, so a database error never reads as "no orders".
     */
    public static function totals( int $user_id, string $email ): array {
        global $wpdb;
        $ids = self::paid_ids( $user_id, $email );
        if ( ! $ids ) {
            return [
                'count'     => 0,
                'spent'     => 0.0,
                'last_paid' => null,
            ];
        }
        if ( OrderTables::hpos() ) {
            $orders = OrderTables::names()['orders'];
            $row    = $wpdb->get_row(
                $wpdb->prepare(
                    'SELECT COUNT(*) AS paid, COALESCE(SUM(total_amount), 0) AS total, MAX(date_created_gmt) AS newest FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')',
                    array_merge( [ $orders ], $ids )
                ),
                ARRAY_A
            );
            self::check();
            $refunds = $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT COALESCE(SUM(total_amount), 0) FROM %i WHERE type = 'shop_order_refund' AND parent_order_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')',
                    array_merge( [ $orders ], $ids )
                )
            );
        } else {
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT COUNT(*) AS paid, COALESCE(SUM(CAST(t.meta_value AS DECIMAL(26,8))), 0) AS total, MAX(p.post_date_gmt) AS newest FROM %i p LEFT JOIN %i t ON t.post_id = p.ID AND t.meta_key = '_order_total' WHERE p.ID IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')',
                    array_merge( [ $wpdb->posts, $wpdb->postmeta ], $ids )
                ),
                ARRAY_A
            );
            self::check();
            $refunds = $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT COALESCE(SUM(CAST(t.meta_value AS DECIMAL(26,8))), 0) FROM %i r LEFT JOIN %i t ON t.post_id = r.ID AND t.meta_key = '_order_total' WHERE r.post_type = 'shop_order_refund' AND r.post_parent IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')',
                    array_merge( [ $wpdb->posts, $wpdb->postmeta ], $ids )
                )
            );
        }
        self::check();
        return [
            'count'     => (int) ( $row['paid'] ?? 0 ),
            // Refund totals are stored negative. Two floats: 150.7 - 50.7 would miss "total spent is 100".
            'spent'     => round( (float) ( $row['total'] ?? 0 ) + (float) $refunds, 8 ),
            'last_paid' => empty( $row['newest'] ) ? null : (int) strtotime( $row['newest'] . ' UTC' ),
        ];
    }

    /**
     * The accounts on orders billed to this email, in any status: a cancelled or refunded order is how a person falls back below a number.
     *
     * @param string $email
     * @return int[]
     * @throws \RuntimeException When the query fails.
     */
    public static function accounts( string $email ): array {
        global $wpdb;
        $email = strtolower( trim( $email ) );
        if ( '' === $email ) {
            return [];
        }
        if ( OrderTables::hpos() ) {
            $ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT o.customer_id FROM %i o WHERE o.type = 'shop_order' AND o.billing_email = %s AND o.customer_id > 0", OrderTables::names()['orders'], $email ) );
        } else {
            $ids = $wpdb->get_col(
                $wpdb->prepare(
                    "SELECT DISTINCT u.meta_value FROM %i e
                    STRAIGHT_JOIN %i p ON p.ID = e.post_id AND p.post_type = 'shop_order'
                    JOIN %i u ON u.post_id = e.post_id AND u.meta_key = '_customer_user'
                    WHERE e.meta_key = '_billing_email' AND e.meta_value = %s",
                    $wpdb->postmeta,
                    $wpdb->posts,
                    $wpdb->postmeta,
                    $email
                )
            );
        }
        self::check();
        return array_values( array_filter( array_unique( array_map( 'intval', $ids ) ) ) );
    }

    /**
     * Parent product ids of everything the person paid for; a variation counts as its parent.
     *
     * @param int    $user_id
     * @param string $email
     * @return string[]
     * @throws \RuntimeException When the query fails.
     */
    public static function product_ids( int $user_id, string $email ): array {
        global $wpdb;
        $ids = self::paid_ids( $user_id, $email );
        if ( ! $ids ) {
            return [];
        }
        $products = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT DISTINCT m.meta_value FROM %i m JOIN %i i ON i.order_item_id = m.order_item_id WHERE m.meta_key = '_product_id' AND i.order_item_type = 'line_item' AND i.order_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')',
                array_merge( [ $wpdb->prefix . 'woocommerce_order_itemmeta', $wpdb->prefix . 'woocommerce_order_items' ], $ids )
            )
        );
        self::check();
        return array_map( 'strval', $products );
    }

    /**
     * Ids of the person's paid orders, by account or billing email.
     *
     * @param int    $user_id
     * @param string $email
     * @return int[]
     * @throws \RuntimeException When a query fails.
     */
    private static function paid_ids( int $user_id, string $email ): array {
        global $wpdb;
        $email    = strtolower( trim( $email ) );
        $statuses = array_map( fn( string $status ) => 'wc-' . $status, wc_get_is_paid_statuses() );
        if ( ! $statuses || ( $user_id <= 0 && '' === $email ) ) {
            return [];
        }
        $hpos = OrderTables::hpos();
        $ids  = [];
        // Meta first on the posts tables: an OR of the two meta values reads every order.
        if ( $user_id > 0 ) {
            $ids = $hpos
                ? $wpdb->get_col(
                    $wpdb->prepare(
                        "SELECT id FROM %i WHERE type = 'shop_order' AND status IN (" . implode( ',', array_fill( 0, count( $statuses ), '%s' ) ) . ') AND customer_id = %d',
                        array_merge( [ OrderTables::names()['orders'] ], $statuses, [ $user_id ] )
                    )
                )
                : $wpdb->get_col(
                    $wpdb->prepare(
                        "SELECT p.ID FROM %i u STRAIGHT_JOIN %i p ON p.ID = u.post_id WHERE u.meta_key = '_customer_user' AND u.meta_value = %d AND p.post_type = 'shop_order' AND p.post_status IN (" . implode( ',', array_fill( 0, count( $statuses ), '%s' ) ) . ')',
                        array_merge( [ $wpdb->postmeta, $wpdb->posts, $user_id ], $statuses )
                    )
                );
            self::check();
        }
        if ( '' !== $email ) {
            $by_email = $hpos
                ? $wpdb->get_col(
                    $wpdb->prepare(
                        "SELECT id FROM %i WHERE type = 'shop_order' AND status IN (" . implode( ',', array_fill( 0, count( $statuses ), '%s' ) ) . ') AND billing_email = %s',
                        array_merge( [ OrderTables::names()['orders'] ], $statuses, [ $email ] )
                    )
                )
                : $wpdb->get_col(
                    $wpdb->prepare(
                        "SELECT p.ID FROM %i e STRAIGHT_JOIN %i p ON p.ID = e.post_id WHERE e.meta_key = '_billing_email' AND e.meta_value = %s AND p.post_type = 'shop_order' AND p.post_status IN (" . implode( ',', array_fill( 0, count( $statuses ), '%s' ) ) . ')',
                        array_merge( [ $wpdb->postmeta, $wpdb->posts, $email ], $statuses )
                    )
                );
            self::check();
            $ids = array_merge( (array) $ids, (array) $by_email );
        }
        return array_values( array_unique( array_map( 'intval', (array) $ids ) ) );
    }

    /** @throws \RuntimeException When the last query failed. */
    private static function check(): void {
        global $wpdb;
        if ( '' !== $wpdb->last_error ) {
            throw new \RuntimeException( esc_html( 'Could not read the orders of the customer: ' . $wpdb->last_error ) );
        }
    }
}
