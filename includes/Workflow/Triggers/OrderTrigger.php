<?php
namespace YayMatik\Workflow\Triggers;

use YayMatik\Workflow\DataItems\CustomerData;
use YayMatik\Workflow\DataItems\OrderData;
use YayMatik\Workflow\Core\Data\Ref;
use YayMatik\Workflow\Core\Runtime\TestSubject;
use YayMatik\Workflow\Core\Steps\Trigger;

defined( 'ABSPATH' ) || exit;

/** Base for WooCommerce order events. Event args hold at least `order_id`. */
abstract class OrderTrigger extends Trigger {

    /** Statuses of orders not placed yet: auto-drafts and block checkout drafts. */
    protected const DRAFT_STATUSES = [ 'auto-draft', 'new', 'checkout-draft' ];

    public function category(): string {
        return 'order';
    }

    public function provides(): array {
        return [ OrderData::ID, CustomerData::ID ];
    }

    public function subject( array $args ): string {
        return 'order:' . (int) ( $args['order_id'] ?? 0 );
    }

    /**
     * The order is also the customer: its billing details work for guests too.
     *
     * @param array $args
     */
    public function context( array $args ): ?array {
        $order = self::order( $args['order_id'] ?? 0 );
        return $order ? [
            OrderData::ID    => $order,
            CustomerData::ID => $order,
        ] : null;
    }

    /**
     * The customer is the order's billing details (`order:<id>`), so guests work too.
     *
     * @param array $args
     */
    public function refs( array $args ): ?array {
        $order = self::order( $args['order_id'] ?? 0 );
        if ( ! $order ) {
            return null;
        }
        $id = (int) $order->get_id();
        return [
            OrderData::ID    => new Ref( OrderData::ID, $id ),
            CustomerData::ID => new Ref( CustomerData::ID, OrderData::ID . ':' . $id ),
        ];
    }

    /**
     * A draft or trashed order is no order to test on: no id, so no refs.
     *
     * @param int $id
     */
    public function test_args( int $id ): array {
        return [ 'order_id' => TestSubject::order( $id ) ? $id : 0 ];
    }

    /**
     * A real order (not a refund or subscription), or null.
     *
     * @param mixed $order_id
     */
    protected static function order( $order_id ): ?\WC_Order {
        $order = wc_get_order( absint( $order_id ) );
        return $order instanceof \WC_Order && 'shop_order' === $order->get_type() ? $order : null;
    }

    protected static function is_draft( string $status ): bool {
        return in_array( $status, self::DRAFT_STATUSES, true );
    }
}
