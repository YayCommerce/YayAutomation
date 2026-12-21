<?php
namespace YayMatik\Workflow\Core\Runtime;

defined( 'ABSPATH' ) || exit;

/** The order or customer a test run starts on, as the picker finds and shows it. */
final class TestSubject {

    /** Statuses of an order no one placed yet, as the order triggers read them, or deleted. */
    private const HIDDEN = [ 'auto-draft', 'new', 'checkout-draft', 'trash' ];

    /** The newest real order's id: not a refund, a checkout draft or in the trash; 0 when there is none. */
    public static function latest_order(): int {
        $ids = wc_get_orders(
            [
                'type'    => 'shop_order',
                // Listed, as wc_get_orders() has no "not": the trash isn't an order status, so it stays out too.
                'status'  => array_values( array_diff( array_keys( wc_get_order_statuses() ), [ 'wc-checkout-draft' ] ) ),
                'orderby' => 'ID',
                'order'   => 'DESC',
                'limit'   => 1,
                'return'  => 'ids',
            ]
        );
        return (int) ( $ids[0] ?? 0 );
    }

    /**
     * A real order a test may run on, or null.
     *
     * @param int $id
     */
    public static function order( int $id ): ?\WC_Order {
        $order = $id > 0 ? wc_get_order( $id ) : false;
        return $order instanceof \WC_Order && 'shop_order' === $order->get_type() && ! in_array( $order->get_status(), self::HIDDEN, true ) ? $order : null;
    }

    /**
     * "#12 — Jane Doe, $45.00, Processing" (by the id typed, with the order number when a plugin changed it) or "#5 — Jane Doe (jane@example.com)"; null when there is no such order or customer.
     *
     * @param string $pick `order` or `customer`.
     * @param int    $id
     */
    public static function line( string $pick, int $id ): ?string {
        if ( 'customer' === $pick ) {
            $user = $id > 0 ? get_userdata( $id ) : false;
            return $user ? sprintf( '#%d — %s (%s)', $id, $user->display_name, $user->user_email ) : null;
        }
        $order = self::order( $id );
        if ( ! $order ) {
            return null;
        }
        $name   = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
        $number = (string) $order->get_order_number();
        return sprintf(
            '#%s — %s, %s, %s',
            (string) $id === $number || '' === $number ? $id : sprintf(
                /* translators: 1: order id, 2: the order number a plugin gave it. */
                __( '%1$d (Order #%2$s)', 'yaymatik-automation-for-woocommerce' ),
                $id,
                $number
            ),
            '' !== $name ? $name : __( 'Guest', 'yaymatik-automation-for-woocommerce' ),
            html_entity_decode( wp_strip_all_tags( wc_price( (float) $order->get_total(), [ 'currency' => $order->get_currency() ] ) ), ENT_QUOTES, 'UTF-8' ),
            wc_get_order_status_name( $order->get_status() )
        );
    }
}
