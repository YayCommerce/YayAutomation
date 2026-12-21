<?php
namespace YayMatik\Workflow\Triggers;

use YayMatik\Workflow\Core\Data\DataItem;
use YayMatik\Workflow\Core\Data\Type;
use YayMatik\Workflow\Core\Runtime\Schedule;
use YayMatik\Workflow\Core\Steps\Field;
use YayMatik\Workflow\Core\Steps\Trigger;

defined( 'ABSPATH' ) || exit;

/** Every N minutes, hours or days, in store time. A run has no order or customer; `IntervalJob` starts it. Event args hold `tick` (Unix time) and `at` (when it started). */
class Interval extends Trigger {

    public const ID = 'interval';

    /** 'HH:MM', 00:00–23:59. */
    private const TIME = '/^(?:[01]\d|2[0-3]):[0-5]\d$/D';

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return __( 'Interval', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'Run on a schedule: every few minutes, hours or days', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'timer';
    }

    public function category(): string {
        return 'schedule';
    }

    public function provides(): array {
        return [];
    }

    public function fields(): array {
        return [
            Field::select( 'unit', __( 'Repeat every', 'yaymatik-automation-for-woocommerce' ), self::units() )
                ->default( Schedule::DAYS )
                ->required()
                ->help( __( 'Runs at fixed times in your store time zone, e.g. every 6 hours is 12 am, 6 am, 12 pm and 6 pm. A time that doesn’t exist on a daylight saving change is skipped. A new run starts only when the previous one has finished: a Wait step makes the next ticks skip until the run ends.', 'yaymatik-automation-for-woocommerce' ) ),
            Field::select( 'every_minutes', __( 'Minutes', 'yaymatik-automation-for-woocommerce' ), self::counts( Schedule::MINUTES ) )
                ->default( '15' )
                ->show_if( 'unit', Schedule::MINUTES ),
            Field::select( 'every_hours', __( 'Hours', 'yaymatik-automation-for-woocommerce' ), self::counts( Schedule::HOURS ) )
                ->default( '1' )
                ->show_if( 'unit', Schedule::HOURS ),
            Field::select( 'every_days', __( 'Days', 'yaymatik-automation-for-woocommerce' ), self::counts( Schedule::DAYS ) )
                ->default( '1' )
                ->show_if( 'unit', Schedule::DAYS ),
            // Blank by default: a config without a valid time stays an issue to fix, never 09:00. The editor starts new steps at 09:00.
            Field::text( 'time', __( 'At', 'yaymatik-automation-for-woocommerce' ) )
                ->placeholder( '09:00' )
                ->help( __( '24-hour time in your store time zone, e.g. 09:00.', 'yaymatik-automation-for-woocommerce' ) )
                ->show_if( 'unit', Schedule::DAYS ),
            Field::multiselect( 'weekdays', __( 'Days', 'yaymatik-automation-for-woocommerce' ), [ self::class, 'weekdays' ] )
                ->placeholder( __( 'Any day', 'yaymatik-automation-for-woocommerce' ) )
                ->help( __( 'Leave empty for any day. With every 2 days or more, any day is the only choice.', 'yaymatik-automation-for-woocommerce' ) ),
        ];
    }

    public function summary(): string {
        /* translators: {{ config.unit }}: how often, e.g. "Every 2 hours"; {{ config.weekdays }}: days, e.g. "Mon–Fri"; keep {{ … }} as it is. */
        return __( '{{ config.unit }} · {{ config.weekdays }}', 'yaymatik-automation-for-woocommerce' );
    }

    /** Unit => label. */
    public static function units(): array {
        return [
            Schedule::MINUTES => __( 'Minutes', 'yaymatik-automation-for-woocommerce' ),
            Schedule::HOURS   => __( 'Hours', 'yaymatik-automation-for-woocommerce' ),
            Schedule::DAYS    => __( 'Days', 'yaymatik-automation-for-woocommerce' ),
        ];
    }

    /** ISO day number '1' (Monday) – '7' => its short name. */
    public static function weekdays(): array {
        return [
            '1' => __( 'Mon', 'yaymatik-automation-for-woocommerce' ),
            '2' => __( 'Tue', 'yaymatik-automation-for-woocommerce' ),
            '3' => __( 'Wed', 'yaymatik-automation-for-woocommerce' ),
            '4' => __( 'Thu', 'yaymatik-automation-for-woocommerce' ),
            '5' => __( 'Fri', 'yaymatik-automation-for-woocommerce' ),
            '6' => __( 'Sat', 'yaymatik-automation-for-woocommerce' ),
            '7' => __( 'Sun', 'yaymatik-automation-for-woocommerce' ),
        ];
    }

    /**
     * The allowed counts of a unit => their labels.
     *
     * @param string $unit
     */
    private static function counts( string $unit ): array {
        $labels = [];
        foreach ( Schedule::EVERY[ $unit ] as $count ) {
            if ( Schedule::MINUTES === $unit ) {
                /* translators: %d: number of minutes */
                $labels[ $count ] = sprintf( _n( '%d minute', '%d minutes', $count, 'yaymatik-automation-for-woocommerce' ), $count );
            } elseif ( Schedule::HOURS === $unit ) {
                /* translators: %d: number of hours */
                $labels[ $count ] = sprintf( _n( '%d hour', '%d hours', $count, 'yaymatik-automation-for-woocommerce' ), $count );
            } else {
                /* translators: %d: number of days */
                $labels[ $count ] = sprintf( _n( '%d day', '%d days', $count, 'yaymatik-automation-for-woocommerce' ), $count );
            }
        }
        return $labels;
    }

    /**
     * A time not in 'HH:MM', and days of the week on an "every 2 days or more" schedule, get their own message.
     *
     * @param array $config
     */
    public function validate( array $config ) {
        $error = $this->field_error( $config );
        if ( $error ) {
            return $error;
        }
        if ( Schedule::DAYS !== $config['unit'] ) {
            return true;
        }
        if ( ! preg_match( self::TIME, $config['time'] ) ) {
            return $this->invalid( __( 'Enter a time, e.g. 09:00.', 'yaymatik-automation-for-woocommerce' ), 'time' );
        }
        if ( $config['weekdays'] && 1 !== (int) $config['every_days'] ) {
            return $this->invalid( __( 'Choose days of the week only when it repeats every 1 day.', 'yaymatik-automation-for-woocommerce' ), 'weekdays' );
        }
        return true;
    }

    /**
     * The ticks of a valid config; null for one that isn't.
     *
     * @param array $config Sanitized.
     * @param int   $since  Unix time the workflow was turned on.
     */
    public static function schedule( array $config, int $since ): ?Schedule {
        $unit = (string) $config['unit'];
        if ( ! isset( Schedule::EVERY[ $unit ] ) ) {
            return null;
        }
        $every = (int) $config[ 'every_' . $unit ];
        $time  = (string) $config['time'];
        if ( ! in_array( $every, Schedule::EVERY[ $unit ], true ) || ( Schedule::DAYS === $unit && ! preg_match( self::TIME, $time ) ) ) {
            return null;
        }
        list( $hour, $minute ) = Schedule::DAYS === $unit ? array_map( 'intval', explode( ':', $time ) ) : [ 0, 0 ];
        return new Schedule( $unit, $every, $hour, $minute, array_map( 'intval', (array) $config['weekdays'] ), $since, wp_timezone() );
    }

    public function facts(): array {
        $fact = [
            'type'         => DataItem::TYPE_STRING,
            'value_type'   => Type::string(),
            'options'      => null,
            'conditional'  => true,
            'merge_tag'    => true,
            'block'        => false,
            'display'      => null,
            'timestamp'    => null,
            'help'         => null,
            'search'       => null,
            'meta'         => null,
            'meta_blocked' => null,
        ];
        return [
            'scheduled_at' => [ 'label' => __( 'Scheduled for', 'yaymatik-automation-for-woocommerce' ) ] + $fact,
            'started_at'   => [ 'label' => __( 'Started at', 'yaymatik-automation-for-woocommerce' ) ] + $fact,
        ];
    }

    public function sample_facts(): array {
        $now = self::text( time() );
        return [
            'scheduled_at' => $now,
            'started_at'   => $now,
        ];
    }

    public function test_pick(): ?string {
        return '';
    }

    /**
     * A tick now.
     *
     * @param int $id
     */
    public function test_args( int $id ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- nothing is picked.
        return [
            'tick' => time(),
            'at'   => time(),
        ];
    }

    public function listen( callable $emit ): void {} // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- `IntervalJob` starts the runs, nothing hooks this trigger.

    /**
     * Never empty: the Dispatcher takes an empty context for a subject that is gone.
     *
     * @param array $args
     */
    public function context( array $args ): ?array {
        return [ 'tick' => (int) ( $args['tick'] ?? 0 ) ];
    }

    /**
     * The tick and when the run started, as store-time text, and the tick itself for `as_of()`.
     *
     * @param array $args
     */
    public function refs( array $args ): ?array {
        $tick = (int) ( $args['tick'] ?? 0 );
        return $tick > 0 ? [
            'scheduled_at' => self::text( $tick ),
            'started_at'   => self::text( (int) ( $args['at'] ?? $tick ) ),
            'tick'         => $tick,
        ] : null;
    }

    /**
     * @param array $refs
     */
    public function as_of( array $refs ): ?int {
        $tick = (int) ( $refs['tick'] ?? 0 );
        return $tick > 0 ? $tick : null;
    }

    /**
     * @param array $args
     */
    public function subject( array $args ): string {
        return 'interval:' . (int) ( $args['tick'] ?? 0 );
    }

    /**
     * @param int $time
     */
    private static function text( int $time ): string {
        return wp_date( 'Y-m-d H:i', $time );
    }
}
