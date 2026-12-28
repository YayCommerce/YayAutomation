<?php
namespace YayMatik\Workflow\Core\Data;

use YayMatik\Workflow\Core\Query\OrderTables;
use YayMatik\Workflow\Core\Storage\Schema;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter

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
        list( $set, $params ) = self::paid_set( $user_id, $email );
        if ( '' === $set ) {
            return [
                'count'     => 0,
                'spent'     => 0.0,
                'last_paid' => null,
            ];
        }
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS paid, COALESCE(SUM(s.total), 0) AS total, MAX(s.created) AS newest FROM ({$set}) s", $params ), ARRAY_A );
        self::check();
        // Refund totals are stored negative.
        list( $refunds_sql, $refunds_params ) = self::refunds_sql( $set, $params );
        $refunds                              = (float) $wpdb->get_var( $wpdb->prepare( $refunds_sql, $refunds_params ) );
        self::check();
        return [
            'count'     => (int) ( $row['paid'] ?? 0 ),
            // Two floats: 150.7 - 50.7 would miss "total spent is 100".
            'spent'     => round( (float) ( $row['total'] ?? 0 ) + $refunds, 8 ),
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
        list( $set, $params ) = self::paid_set( $user_id, $email );
        if ( '' === $set ) {
            return [];
        }
        $ids = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT DISTINCT m.meta_value FROM %i m JOIN %i i ON i.order_item_id = m.order_item_id WHERE m.meta_key = '_product_id' AND i.order_item_type = 'line_item' AND i.order_id IN (SELECT s.id FROM ({$set}) s)",
                array_merge( [ $wpdb->prefix . 'woocommerce_order_itemmeta', $wpdb->prefix . 'woocommerce_order_items' ], $params )
            )
        );
        self::check();
        return array_map( 'strval', $ids );
    }

    /**
     * The person's paid orders as rows of `id`, `total`, `created`: SQL with placeholders and their values; '' with no
     * account and no email.
     *
     * @param int    $user_id
     * @param string $email
     * @return array [ string $sql, array $params ]
     */
    private static function paid_set( int $user_id, string $email ): array {
        global $wpdb;
        $email = strtolower( trim( $email ) );
        if ( $user_id <= 0 && '' === $email ) {
            return [ '', [] ];
        }
        $statuses = array_map( fn( string $status ) => 'wc-' . $status, wc_get_is_paid_statuses() );
        if ( ! $statuses ) {
            return [ '', [] ];
        }
        $in = Schema::in( count( $statuses ), '%s' );
        if ( OrderTables::hpos() ) {
            $person = [];
            $values = [];
            if ( $user_id > 0 ) {
                $person[] = 'o.customer_id = %d';
                $values[] = $user_id;
            }
            if ( '' !== $email ) {
                $person[] = 'o.billing_email = %s';
                $values[] = $email;
            }
            $person = implode( ' OR ', $person );
            return [
                "SELECT o.id AS id, o.total_amount AS total, o.date_created_gmt AS created FROM %i o WHERE o.type = 'shop_order' AND o.status IN ({$in}) AND ({$person})",
                array_merge( [ OrderTables::names()['orders'] ], $statuses, $values ),
            ];
        }
        // The person's orders first, as their own list: an OR of the two meta values reads every order.
        $mine   = [];
        $values = [];
        if ( $user_id > 0 ) {
            $mine[]   = "SELECT u.post_id FROM %i u WHERE u.meta_key = '_customer_user' AND u.meta_value = %d";
            $values[] = $wpdb->postmeta;
            $values[] = $user_id;
        }
        if ( '' !== $email ) {
            $mine[]   = "SELECT e.post_id FROM %i e WHERE e.meta_key = '_billing_email' AND e.meta_value = %s";
            $values[] = $wpdb->postmeta;
            $values[] = $email;
        }
        $mine = implode( ' UNION ', $mine );
        return [
            "SELECT p.ID AS id, CAST(t.meta_value AS DECIMAL(26,8)) AS total, p.post_date_gmt AS created FROM ({$mine}) mo
            STRAIGHT_JOIN %i p ON p.ID = mo.post_id
            LEFT JOIN %i t ON t.post_id = p.ID AND t.meta_key = '_order_total'
            WHERE p.post_type = 'shop_order' AND p.post_status IN ({$in})",
            array_merge( $values, [ $wpdb->posts, $wpdb->postmeta ], $statuses ),
        ];
    }

    /**
     * The sum of the refunds of a set of orders: SQL with placeholders and their values.
     *
     * @param string $set From `paid_set()`.
     * @param array  $params Its values.
     * @return array [ string $sql, array $params ]
     */
    private static function refunds_sql( string $set, array $params ): array {
        global $wpdb;
        if ( OrderTables::hpos() ) {
            return [
                "SELECT COALESCE(SUM(r.total_amount), 0) FROM %i r WHERE r.type = 'shop_order_refund' AND r.parent_order_id IN (SELECT s.id FROM ({$set}) s)",
                array_merge( [ OrderTables::names()['orders'] ], $params ),
            ];
        }
        return [
            "SELECT COALESCE(SUM(CAST(t.meta_value AS DECIMAL(26,8))), 0) FROM %i r LEFT JOIN %i t ON t.post_id = r.ID AND t.meta_key = '_order_total' WHERE r.post_type = 'shop_order_refund' AND r.post_parent IN (SELECT s.id FROM ({$set}) s)",
            array_merge( [ $wpdb->posts, $wpdb->postmeta ], $params ),
        ];
    }

    /** @throws \RuntimeException When the last query failed. */
    private static function check(): void {
        global $wpdb;
        if ( '' !== $wpdb->last_error ) {
            throw new \RuntimeException( esc_html( 'Could not read the orders of the customer: ' . $wpdb->last_error ) );
        }
    }
}
