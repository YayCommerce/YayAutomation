<?php
namespace YayMatik\Pro\Workflow\Core\Data;

defined( 'ABSPATH' ) || exit;

/** A person's latest real order, by billing email and by account: what Customer inactive counts as ordering. */
final class LastOrder {

    // Orders that don't count as ordering. `wc-checkout-draft` is added through a filter, so it's taken out by name; another plugin's status counts.
    private const NOT_REAL = [ 'wc-pending', 'wc-failed', 'wc-cancelled', 'wc-checkout-draft' ];

    /**
     * Same-second orders: the higher id is the last.
     *
     * @param array $person `billing_email` or `customer_id`.
     */
    public static function latest( array $person ): int {
        $ids = wc_get_orders(
            $person + [
                'type'    => 'shop_order',
                'status'  => self::real_statuses(),
                'limit'   => 1,
                'orderby' => 'date ID',
                'order'   => 'DESC',
                'return'  => 'ids',
            ]
        );
        return (int) ( $ids[0] ?? 0 );
    }

    /**
     * A real order of the same person placed after this one, by billing email or by account; 0 for none.
     *
     * @param \WC_Order $order
     */
    public static function newer( \WC_Order $order ): int {
        $people = [];
        if ( '' !== (string) $order->get_billing_email() ) {
            $people[] = [ 'billing_email' => (string) $order->get_billing_email() ];
        }
        // `customer_id => 0` would match every guest.
        if ( $order->get_customer_id() > 0 ) {
            $people[] = [ 'customer_id' => (int) $order->get_customer_id() ];
        }
        foreach ( $people as $person ) {
            $id     = self::latest( $person );
            $latest = $id && $id !== $order->get_id() ? wc_get_order( $id ) : null;
            // An anonymized order's billing email is a placeholder, not the person ordering.
            if ( $latest instanceof \WC_Order && ! $latest->get_meta( '_anonymized' ) && self::is_newer( self::place( $latest ), self::place( $order ) ) ) {
                return $id;
            }
        }
        return 0;
    }

    /**
     * Whether order `$a` comes after order `$b`: a later second, or the same second and a higher id.
     *
     * @param int[] $a [ created timestamp, id ].
     * @param int[] $b [ created timestamp, id ].
     */
    public static function is_newer( array $a, array $b ): bool {
        return $a[0] > $b[0] || ( $a[0] === $b[0] && $a[1] > $b[1] );
    }

    /** @return string[] `wc-` prefixed. */
    public static function real_statuses(): array {
        return array_values( array_diff( array_keys( wc_get_order_statuses() ), self::NOT_REAL ) );
    }

    /**
     * @param \WC_Order $order
     * @return int[] [ created timestamp, id ].
     */
    private static function place( \WC_Order $order ): array {
        $created = $order->get_date_created();
        return [ $created ? (int) $created->getTimestamp() : 0, (int) $order->get_id() ];
    }
}
