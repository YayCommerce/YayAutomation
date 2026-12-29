<?php
namespace YayMatik\Workflow\Extension\Register;

use YayMatik\Workflow\Core\Data\DataItem;
use YayMatik\Workflow\Core\Email\UnsubscribeLink;
use YayMatik\Workflow\Core\Runtime\SystemClock;
use YayMatik\Workflow\Core\Steps\Trigger;
use YayMatik\Workflow\Extension\Health\Diagnostics;
use YayMatik\Workflow\Extension\Run\DueList;
use YayMatik\Workflow\Extension\Run\DueUnavailable;
use YayMatik\Workflow\Extension\Run\Guard;
use YayMatik\Workflow\Extension\Run\RefMap;

defined( 'ABSPATH' ) || exit;

/**
 * Another plugin's trigger, from its declaration. Its events come through `yaymatik_fire` (`Fire`), already mapped by `args()`.
 *
 * @internal
 */
final class ExtensionTrigger extends Trigger {

    use ExtensionStep;

    /** Payload key that tells apart two events with the same data; never a fact. */
    private const EVENT_ID = 'event_id';

    private const EVENT_ID_LENGTH = 64;

    private const FACT_BYTES = 1024;

    /**
     * @param string $module
     * @param string $id
     * @param array  $args From `Declaration::trigger()`.
     */
    public function __construct( string $module, string $id, array $args ) {
        $this->module = $module;
        $this->id     = $id;
        $this->args   = $args;
    }

    /** The module that declared it. */
    public function module(): string {
        return $this->module;
    }

    /**
     * The `due` key of a due-date trigger (§5.3), or null.
     *
     * @return array|null [ label, type, list, find, when ].
     */
    public function due(): ?array {
        return $this->args['due'] ?? null;
    }

    /** A due-date trigger's test run takes its first item; other extension triggers offer none. */
    public function test_pick(): ?string {
        return $this->due() ? '' : null;
    }

    /**
     * The first item due from today to a year ahead, with its due date; none: [].
     *
     * @param int $id
     * @throws DueUnavailable When the list can't be read.
     */
    public function test_args( int $id ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- nothing is picked.
        $item = $this->due() ? ( new DueList( new SystemClock() ) )->first( $this ) : null;
        return $item ? DueList::facts( $item ) + $item['args'] : [];
    }

    public function provides(): array {
        return $this->args['provides'];
    }

    public function facts(): array {
        return $this->args['facts'];
    }

    /**
     * The payload's `event_id`; '' without a usable one.
     *
     * @param array $payload
     */
    public function event_id( array $payload ): string {
        if ( ! array_key_exists( self::EVENT_ID, $payload ) ) {
            return '';
        }
        $id = $payload[ self::EVENT_ID ];
        if ( ( ! is_string( $id ) && ! is_int( $id ) ) || '' === $id || mb_strlen( (string) $id ) > self::EVENT_ID_LENGTH ) {
            $this->diagnose( 'event_id', sprintf( 'Payload key "%s" is not text of 1 to %d characters or a whole number; it was ignored.', self::EVENT_ID, self::EVENT_ID_LENGTH ) );
            return '';
        }
        return (string) $id;
    }

    /**
     * The event's args from a payload; null (no run) when it lacks what `provides` needs. Keys it
     * can't use are dropped, and a fact over 1 KB is cut, with a diagnostic.
     *
     * @param array $payload
     */
    public function args( array $payload ): ?array {
        $args  = [];
        $ids   = RefMap::keys( ( $this->args['items'] )() );
        $email = null;
        unset( $payload[ self::EVENT_ID ] );
        foreach ( $payload as $key => $value ) {
            if ( RefMap::EMAIL === $key ) {
                $email = $value;
                continue;
            }
            if ( isset( $this->facts()[ $key ] ) ) {
                $fact = $this->fact( (string) $key, $value );
                if ( null !== $fact ) {
                    $args[ $key ] = $fact;
                }
                continue;
            }
            if ( ! isset( $ids[ $key ] ) ) {
                $this->diagnose( 'payload', sprintf( 'Payload key "%s" is not an id or a declared fact; it was dropped.', $key ) );
                continue;
            }
            $id = is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) ) ? (int) $value : 0;
            if ( $id <= 0 ) {
                $this->diagnose( 'payload', sprintf( 'Payload key "%s" is not a positive id; it was dropped.', $key ) );
                continue;
            }
            $args[ $key ] = $id;
        }
        if ( isset( $email ) && ! array_intersect_key( $args, RefMap::IDS ) ) {
            $normalized = is_string( $email ) ? UnsubscribeLink::normalize( $email ) : '';
            if ( '' === $normalized ) {
                $this->diagnose( 'email', sprintf( 'Payload key "%s" is not an email address; it was ignored.', RefMap::EMAIL ) );
            } else {
                $args[ RefMap::EMAIL ] = $normalized;
            }
        }
        foreach ( $this->provides() as $item ) {
            if ( ! RefMap::gives( $item, $args, ( $this->args['items'] )() ) ) {
                $this->diagnose( 'fire', sprintf( 'The payload gives no "%s", which this trigger provides; no run was started.', $item ) );
                return null;
            }
        }
        return $args;
    }

    /**
     * Nothing to hook: the plugin fires `yaymatik_fire`.
     *
     * @param callable $emit
     */
    public function listen( callable $emit ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- events come through Fire.
    }

    /**
     * @param array $args
     */
    public function context( array $args ): ?array {
        return [ 'args' => $args ];
    }

    /**
     * @param array $args
     */
    public function refs( array $args ): ?array {
        return RefMap::refs( $args, ( $this->args['items'] )() ) + array_intersect_key( $args, $this->facts() );
    }

    /**
     * @param array $args
     */
    public function subject( array $args ): string {
        return RefMap::subject( $args, ( $this->args['items'] )() );
    }

    public function sample_facts(): array {
        $samples = array_intersect_key( (array) ( $this->args['sample_facts'] ?? [] ), $this->facts() );
        foreach ( $samples as $key => $value ) {
            $samples[ $key ] = DataItem::sample_value( $this->facts()[ $key ], $value );
        }
        return $samples;
    }

    /**
     * @param array $context
     * @param array $config
     */
    public function matches( array $context, array $config ): bool {
        if ( ! isset( $this->args['matches'] ) ) {
            return true;
        }
        return Guard::call(
            $this->module,
            'matches',
            fn() => (bool) ( $this->args['matches'] )( $context['args'], $config ),
            fn() => false
        );
    }

    /**
     * A due-date trigger claims per item and date itself, so `once_per` doesn't apply.
     *
     * @param array $config
     */
    public function claims_per_workflow( array $config ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- the contract every trigger shares.
        return ! $this->due() && 'subject' === ( $this->args['once_per'] ?? null );
    }

    public function client_meta(): array {
        $due = $this->due();
        return parent::client_meta() + ( $due ? [
            'due' => [
                'label' => $due['label'],
                'type'  => $due['type'],
                'when'  => $due['when'],
            ],
        ] : [] );
    }

    /**
     * A fact's value as stored: a scalar, text cut at 1 KB; null (dropped) for anything else.
     *
     * @param string $key
     * @param mixed  $value
     * @return string|int|float|bool|null
     */
    private function fact( string $key, $value ) {
        if ( ! is_scalar( $value ) ) {
            $this->diagnose( 'payload', sprintf( 'Fact "%s" is not a single value; it was dropped.', $key ) );
            return null;
        }
        if ( is_string( $value ) && strlen( $value ) > self::FACT_BYTES ) {
            $this->diagnose( 'payload', sprintf( 'Fact "%s" is over 1 KB; it was cut.', $key ) );
            return mb_strcut( $value, 0, self::FACT_BYTES, 'UTF-8' );
        }
        return $value;
    }

    /**
     * Dropped keys, unusable event ids and emails, and refused runs are separate callbacks, so the throttle never hides one behind the other.
     *
     * @param string $callback
     * @param string $message
     */
    private function diagnose( string $callback, string $message ): void {
        Diagnostics::record( $this->module, "{$callback} {$this->id}", $message );
    }
}
