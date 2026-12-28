<?php
namespace YayMatik\Pro\Workflow\Triggers;

use YayMatik\Pro\Workflow\Core\Data\LastOrder;
use YayMatik\Workflow\Triggers\OrderTrigger;
use YayMatik\Workflow\Core\Runtime\Cancellation;
use YayMatik\Workflow\Core\Steps\Field;

defined( 'ABSPATH' ) || exit;

/** A person's last real order is a number of days old, found by `InactiveSweep`. Event args hold `order_id`, `days`. */
class CustomerInactive extends OrderTrigger {

    public const ID = 'customer_inactive';

    /** @var callable fn( \WC_Order $order ): int, see `LastOrder::newer()`. */
    private $newer;

    /**
     * @param callable|null $newer Null = `LastOrder::newer()`.
     */
    public function __construct( ?callable $newer = null ) {
        $this->newer = $newer ?? [ LastOrder::class, 'newer' ];
    }

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return __( 'Customer inactive', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'A customer has not ordered for a number of days', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'hourglass';
    }

    public function category(): string {
        return 'customer';
    }

    /**
     * @param array $config
     */
    public function claims_per_workflow( array $config ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- the contract every trigger shares.
        return true;
    }

    public function fields(): array {
        return [
            Field::number( 'days', __( 'Days without an order', 'yaymatik-automation-for-woocommerce' ) )
                ->required()
                ->default( 90 )
                ->min( 7 )
                ->max( 730 ),
            Field::toggle( 'stop_on_order', __( 'Stop when the customer orders again', 'yaymatik-automation-for-woocommerce' ) )
                ->default( true )
                ->help( __( 'Ends a waiting run when the customer places a new order (any status except pending payment, failed, cancelled or draft). Checked when the run resumes after a Wait. Runs already waiting keep the setting they started with.', 'yaymatik-automation-for-woocommerce' ) ),
        ];
    }

    public function summary(): string {
        /* translators: {{ config.days }}: number of days; keep {{ … }} as it is. */
        return __( 'When {{ config.days }} days without an order', 'yaymatik-automation-for-woocommerce' );
    }

    /**
     * Whole days: the field rules only check the range. A missing stop setting is off, unlike a new trigger's.
     *
     * @param mixed $config
     */
    public function sanitize( $config ): array {
        $raw    = $config;
        $config = Field::sanitize_all( $this->fields(), $config );
        if ( is_numeric( $config['days'] ) ) {
            $config['days'] = (int) round( $config['days'] );
        }
        // `Field` reads a missing toggle as its default, on: a workflow saved before the setting existed must keep going.
        $config['stop_on_order'] = is_array( $raw ) && ! empty( $raw['stop_on_order'] );
        return $config;
    }

    /**
     * With the setting on, a newer real order of the customer ends the run, checked once each time it wakes.
     *
     * @param string $subject
     * @param array  $config
     * @param bool   $woke
     */
    public function stop_reason( string $subject, array $config, bool $woke ): ?string {
        if ( ! $woke || empty( $config['stop_on_order'] ) ) {
            return null;
        }
        $order = self::order( (int) substr( $subject, strlen( 'order:' ) ) );
        // Gone: the next step's refs skip the run. Anonymized: its billing email is no longer the person.
        if ( ! $order || $order->get_meta( '_anonymized' ) ) {
            return null;
        }
        try {
            $newer = (int) ( $this->newer )( $order );
        } catch ( \Throwable $e ) {
            // A failed read never ends a run.
            return null;
        }
        return $newer > 0 ? Cancellation::customer_ordered( $newer ) : null;
    }

    public function listen( callable $emit ): void {
        add_action(
            'yaymatik_customer_inactive',
            function ( $order_id, $days ) use ( $emit ) {
                $emit(
                    [
                        'order_id' => (int) $order_id,
                        'days'     => (int) $days,
                    ]
                );
            },
            10,
            2
        );
    }

    public function context( array $args ): ?array {
        $context = parent::context( $args );
        return $context ? $context + [ 'days' => (int) ( $args['days'] ?? 0 ) ] : null;
    }

    public function matches( array $context, array $config ): bool {
        return (int) $context['days'] === (int) $config['days'];
    }
}
