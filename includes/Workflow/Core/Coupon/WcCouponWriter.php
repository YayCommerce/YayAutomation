<?php
namespace YayMatik\Workflow\Core\Coupon;

defined( 'ABSPATH' ) || exit;

/** WooCommerce coupons (`WC_Coupon`). */
final class WcCouponWriter implements CouponWriter {

    /** Meta on every coupon a workflow made. */
    public const META = '_yaymatik_generated';

    public const META_RUN  = '_yaymatik_run_id';
    public const META_NODE = '_yaymatik_node_id';
    public const META_KEY  = '_yaymatik_step_key';

    public function exists( string $code ): bool {
        return (bool) wc_get_coupon_id_by_code( $code );
    }

    public function lookup( string $code ): ?array {
        $id = wc_get_coupon_id_by_code( $code );
        // WooCommerce 11.0 keeps the id cached by code after a bulk or quick edit to Draft or a move to the
        // trash, so a persistent object cache would still hand it out.
        if ( $id && 'publish' !== get_post_status( $id ) ) {
            $id = 0;
        }
        if ( ! $id ) {
            // `wc_get_coupon_id_by_code()` finds published coupons only. A WP_Query `post_status` holding 'any' with
            // 'trash' gives only the trash, so the other statuses are named.
            $other = get_posts(
                [
                    'post_type'   => 'shop_coupon',
                    'title'       => $code,
                    'post_status' => [ 'draft', 'pending', 'private', 'future', 'trash' ],
                    'fields'      => 'ids',
                    'numberposts' => 1,
                ]
            );
            return $other ? [ 'published' => false ] : null;
        }
        $wc      = new \WC_Coupon( $id );
        $expires = $wc->get_date_expires();
        return [
            'published'     => true,
            'code'          => (string) $wc->get_code(),
            'discount_type' => (string) $wc->get_discount_type(),
            'amount'        => (float) $wc->get_amount(),
            'free_shipping' => (bool) $wc->get_free_shipping(),
            'expires'       => $expires ? $expires->getTimestamp() : null,
            'usage_limit'   => (int) $wc->get_usage_limit(),
            'usage_count'   => (int) $wc->get_usage_count(),
        ];
    }

    public function create( array $coupon ): int {
        $wc = new \WC_Coupon();
        $wc->set_code( $coupon['code'] );
        $wc->set_discount_type( $coupon['discount_type'] );
        $wc->set_amount( $coupon['amount'] );
        $wc->set_free_shipping( $coupon['free_shipping'] );
        $wc->set_date_expires( $coupon['expires'] );
        $wc->set_minimum_amount( null === $coupon['minimum_amount'] ? '' : $coupon['minimum_amount'] );
        $wc->set_individual_use( $coupon['individual_use'] );
        // WooCommerce checks these against the billing email at checkout, so guests are covered too.
        $wc->set_email_restrictions( '' === $coupon['email'] ? [] : [ $coupon['email'] ] );
        $wc->set_usage_limit( 1 );
        $wc->set_usage_limit_per_user( 1 );
        $wc->set_description( $coupon['description'] );
        $wc->update_meta_data( self::META, 'yes' );
        if ( $coupon['run_id'] > 0 ) {
            $wc->update_meta_data( self::META_RUN, $coupon['run_id'] );
            $wc->update_meta_data( self::META_NODE, $coupon['node_id'] );
        }
        if ( '' !== $coupon['step_key'] ) {
            $wc->update_meta_data( self::META_KEY, $coupon['step_key'] );
        }
        return (int) $wc->save();
    }

    public function find( string $step_key, int $run_id, string $node_id, bool $in_loop ): ?array {
        $ids = '' === $step_key ? [] : $this->ids(
            [
                [
                    'key'   => self::META_KEY,
                    'value' => $step_key,
                ],
            ]
        );
        if ( ! $ids && ! $in_loop && $run_id > 0 ) {
            // With no step key a coupon's run and node are its only mark, and outside a loop a node has one row.
            $ids = $this->ids(
                [
                    [
                        'key'   => self::META_RUN,
                        'value' => $run_id,
                    ],
                    [
                        'key'   => self::META_NODE,
                        'value' => $node_id,
                    ],
                    [
                        'key'     => self::META_KEY,
                        'compare' => 'NOT EXISTS',
                    ],
                ]
            );
        }
        if ( ! $ids ) {
            return null;
        }
        $wc      = new \WC_Coupon( $ids[0] );
        $expires = $wc->get_date_expires();
        return [
            'code'          => (string) $wc->get_code(),
            'discount_type' => (string) $wc->get_discount_type(),
            'amount'        => (float) $wc->get_amount(),
            'free_shipping' => (bool) $wc->get_free_shipping(),
            'expires'       => $expires ? $expires->getTimestamp() : null,
        ];
    }

    /**
     * @param array[] $meta
     * @return int[]
     */
    private function ids( array $meta ): array {
        return array_map(
            'intval',
            get_posts(
                [
                    'post_type'      => 'shop_coupon',
                    'post_status'    => 'any',
                    'fields'         => 'ids',
                    'posts_per_page' => 1,
                    'orderby'        => 'ID',
                    'order'          => 'ASC',
                    'meta_query'     => array_merge( [ 'relation' => 'AND' ], $meta ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- only on a second try.
                ]
            )
        );
    }
}
