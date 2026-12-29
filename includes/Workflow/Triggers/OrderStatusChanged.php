<?php
namespace YayMatik\Workflow\Triggers;

use YayMatik\Workflow\DataItems\OrderData;
use YayMatik\Workflow\Core\Runtime\TestSubject;
use YayMatik\Workflow\Core\Steps\Field;

defined( 'ABSPATH' ) || exit;

/** Fires when an order moves to another status; empty `from` / `to` means any. */
class OrderStatusChanged extends OrderTrigger {

    public const ID = 'order_status_changed';

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return __( 'Order status changed', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'Starts when an order moves to another status. Choose which status changes count.', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'shopping-bag';
    }

    public function fields(): array {
        $statuses = [ OrderData::class, 'statuses' ];
        return [
            Field::multiselect( 'from', __( 'Status changes from', 'yaymatik-automation-for-woocommerce' ), $statuses )
                ->placeholder( __( 'Any status', 'yaymatik-automation-for-woocommerce' ) )
                ->help( __( 'Leave empty for any previous status.', 'yaymatik-automation-for-woocommerce' ) ),
            Field::multiselect( 'to', __( 'Status changes to', 'yaymatik-automation-for-woocommerce' ), $statuses )
                ->placeholder( __( 'Any status', 'yaymatik-automation-for-woocommerce' ) )
                ->help( __( 'Leave empty for any new status.', 'yaymatik-automation-for-woocommerce' ) ),
            Field::toggle( 'only_checkout', __( 'Only run for checkout orders', 'yaymatik-automation-for-woocommerce' ) )
                ->help( __( 'Skips orders created by admin, REST API, import tools, and other non-checkout sources.', 'yaymatik-automation-for-woocommerce' ) ),
            Field::toggle( 'once_per_order', __( 'Run once per order', 'yaymatik-automation-for-woocommerce' ) )
                ->help( __( 'Starts at most once for each order, even if it reaches these statuses again. Orders that started this workflow before you turned this on can start it once more; an order is remembered for a year.', 'yaymatik-automation-for-woocommerce' ) ),
        ];
    }

    public function test_pick(): ?string {
        return 'order';
    }

    /**
     * The order's status now as `to`; the status before is lost, so `from` is empty.
     *
     * @param int $id
     */
    public function test_args( int $id ): array {
        $order = TestSubject::order( $id );
        return [
            'order_id' => $order ? $id : 0,
            'from'     => '',
            'to'       => $order ? $order->get_status() : '',
        ];
    }

    public function summary(): string {
        /* translators: {{ config.from }} and {{ config.to }}: order statuses; keep {{ … }} as it is. */
        return __( '{{ config.from }} → {{ config.to }}', 'yaymatik-automation-for-woocommerce' );
    }

    /**
     * Statuses are stored without the `wc-` prefix, so it keeps its own sanitize.
     *
     * @param mixed $config
     */
    public function sanitize( $config ): array {
        $config = is_array( $config ) ? $config : [];

        return [
            'from'           => self::status_list( $config['from'] ?? [] ),
            'to'             => self::status_list( $config['to'] ?? [] ),
            'only_checkout'  => ! empty( $config['only_checkout'] ),
            'once_per_order' => ! empty( $config['once_per_order'] ),
        ];
    }

    /**
     * Once per order with the setting on.
     *
     * @param array $config
     */
    public function claims_per_workflow( array $config ): bool {
        return ! empty( $config['once_per_order'] );
    }

    public function claim_days(): int {
        return 365;
    }

    public function listen( callable $emit ): void {
        add_action(
            'woocommerce_order_status_changed',
            function ( $order_id, $from, $to ) use ( $emit ) {
                $emit(
                    [
                        'order_id' => (int) $order_id,
                        'from'     => (string) $from,
                        'to'       => (string) $to,
                    ]
                );
            },
            20,
            3
        );
    }

    public function context( array $args ): ?array {
        $context = parent::context( $args );
        return $context ? $context + [
            'from' => (string) ( $args['from'] ?? '' ),
            'to'   => (string) ( $args['to'] ?? '' ),
        ] : null;
    }

    public function refs( array $args ): ?array {
        $refs = parent::refs( $args );
        return $refs ? $refs + [
            'from' => (string) ( $args['from'] ?? '' ),
            'to'   => (string) ( $args['to'] ?? '' ),
        ] : null;
    }

    public function matches( array $context, array $config ): bool {
        $order = $context[ OrderData::ID ];
        // A test run doesn't know the status before: '' leaves "from" out.
        return ( ! $config['from'] || '' === $context['from'] || in_array( $context['from'], $config['from'], true ) )
            && ( ! $config['to'] || in_array( $context['to'], $config['to'], true ) )
            && ( ! $config['only_checkout'] || self::from_checkout( $order ) );
    }

    /**
     * Placed by a shopper at checkout, not created in the admin, over REST or by an import.
     *
     * @param \WC_Order $order
     */
    private static function from_checkout( \WC_Order $order ): bool {
        return in_array( $order->get_created_via(), [ 'checkout', 'store-api' ], true ) || (bool) $order->get_cart_hash();
    }

    /**
     * @param mixed $raw
     */
    private static function status_list( $raw ): array {
        $list = [];
        foreach ( is_array( $raw ) ? $raw : [] as $status ) {
            $status = is_string( $status ) ? OrderData::status_slug( $status ) : '';
            if ( '' !== $status ) {
                $list[] = $status;
            }
        }
        return array_values( array_unique( $list ) );
    }
}
