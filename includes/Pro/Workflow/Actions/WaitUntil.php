<?php
namespace YayMatik\Pro\Workflow\Actions;

use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Data\Type;
use YayMatik\Workflow\Core\Runtime\TimeOfDay;
use YayMatik\Workflow\Core\Steps\Action;
use YayMatik\Workflow\Core\Steps\Field;
use YayMatik\Workflow\Core\Steps\StepResult;
use YayMatik\Workflow\Triggers\Interval;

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
            Field::multiselect( 'weekdays', __( 'Days', 'yaymatik-automation-for-woocommerce' ), [ Interval::class, 'weekdays' ] )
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

    public function has_effects(): bool {
        return false;
    }

    public function run( Scope $scope, array $config ): StepResult {
        $until = $this->next( $config, time() );
        return StepResult::wait( $until, [ 'until' => self::shown( $until ) ] );
    }

    /**
     * The shifted time itself when its time and weekday are chosen ones, else the next chosen one; never before now.
     *
     * @param array $config
     * @param int   $shifted
     * @param int   $now
     * @param array $output
     */
    public function moved_wait( array $config, int $shifted, int $now, array $output ): array {
        // TimeOfDay::next() takes the first time after its start, so one second earlier lets the shifted time itself count.
        $until = $this->next( $config, max( $shifted, $now ) - 1 );
        return [
            'until'  => $until,
            'output' => [ 'until' => self::shown( $until ) ] + $output,
        ];
    }

    /**
     * The first chosen time after `$after`.
     *
     * @param array $config
     * @param int   $after
     */
    private function next( array $config, int $after ): int {
        list( $hour, $minute ) = array_map( 'intval', explode( ':', $config['time'] ) );
        return TimeOfDay::next( $after, $hour, $minute, array_map( 'intval', $config['weekdays'] ), wp_timezone() );
    }

    /**
     * The `until` output: store time `Y-m-d H:i`.
     *
     * @param int $until
     */
    private static function shown( int $until ): string {
        return ( new \DateTimeImmutable( '@' . $until ) )->setTimezone( wp_timezone() )->format( 'Y-m-d H:i' );
    }
}
