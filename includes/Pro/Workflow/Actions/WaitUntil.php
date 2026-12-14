<?php
namespace YayMatik\Pro\Workflow\Actions;

use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Data\Type;
use YayMatik\Workflow\Core\Runtime\TimeOfDay;
use YayMatik\Workflow\Core\Steps\Action;
use YayMatik\Workflow\Core\Steps\Field;
use YayMatik\Workflow\Core\Steps\StepResult;

defined( 'ABSPATH' ) || exit;

/** Pauses the run until the next chosen time, in store time, on one of the chosen days. */
class WaitUntil extends Action {

    public const ID = 'wait_until';

    /** 'HH:MM', 00:00–23:59. */
    private const TIME = '/^(?:[01]\d|2[0-3]):[0-5]\d$/D';

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return __( 'Wait until', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'Pause until a time of day, on the days you choose.', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'history';
    }

    public function category(): string {
        return self::CATEGORY_FLOW;
    }

    public function requires(): array {
        return [];
    }

    public function fields(): array {
        return [
            // Blank by default: a config without a valid time stays an issue to fix, never 09:00. The editor starts new steps at 09:00.
            Field::text( 'time', __( 'Time', 'yaymatik-automation-for-woocommerce' ) )
                ->help( __( 'Runs resume when WordPress next runs its scheduled tasks, so it can be a few minutes later on a quiet store.', 'yaymatik-automation-for-woocommerce' ) ),
            Field::multiselect( 'weekdays', __( 'Days', 'yaymatik-automation-for-woocommerce' ), [ self::class, 'weekdays' ] )
                ->placeholder( __( 'Any day', 'yaymatik-automation-for-woocommerce' ) )
                ->help( __( 'Leave empty for any day.', 'yaymatik-automation-for-woocommerce' ) ),
        ];
    }

    public function summary(): string {
        /* translators: {{ config.time }}: a time, e.g. "9:15 AM", {{ config.weekdays }}: days, e.g. "Mon–Fri"; keep {{ … }} as it is. */
        return __( 'Until {{ config.time }} · {{ config.weekdays }}', 'yaymatik-automation-for-woocommerce' );
    }

    public function outputs( array $config ): array {
        return [
            'until' => [
                'label' => __( 'Waited until', 'yaymatik-automation-for-woocommerce' ),
                'type'  => Type::date(),
            ],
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
     * A time not in 'HH:MM', blank included, gets this message rather than the generic one.
     *
     * @param array $config
     */
    public function validate( array $config ) {
        if ( ! preg_match( self::TIME, $config['time'] ) ) {
            return $this->invalid( __( 'Enter a time, e.g. 9:15 am.', 'yaymatik-automation-for-woocommerce' ), 'time' );
        }
        return $this->field_error( $config ) ?? true;
    }

    public function run( Scope $scope, array $config ): StepResult {
        $zone                  = wp_timezone();
        list( $hour, $minute ) = array_map( 'intval', explode( ':', $config['time'] ) );
        $until                 = TimeOfDay::next( time(), $hour, $minute, array_map( 'intval', $config['weekdays'] ), $zone );
        return StepResult::wait( $until, [ 'until' => ( new \DateTimeImmutable( '@' . $until ) )->setTimezone( $zone )->format( 'Y-m-d H:i' ) ] );
    }

    /**
     * Kept until CP1's last commit moves the tests.
     *
     * @param int           $now
     * @param int           $hour
     * @param int           $minute
     * @param int[]         $days
     * @param \DateTimeZone $zone
     */
    public static function next_time( int $now, int $hour, int $minute, array $days, \DateTimeZone $zone ): int {
        return TimeOfDay::next( $now, $hour, $minute, $days, $zone );
    }
}
