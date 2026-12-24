<?php
namespace YayMatik\Workflow\Core\Runtime;

use YayMatik\Workflow\Core\Storage\RunStore;

defined( 'ABSPATH' ) || exit;

/** How a due run follows its item's new date: the run's state, the days moved, a far move, a wait shifted by days. */
final class DueMove {

    /** Store days later from which a moved date ends the run, so the sweep starts it fresh, instead of parking it. */
    public const FAR_DAYS = 28;

    /** `state()`: waiting on a Wait (or Wait until) step, on a hold before an action, in a retry or check backoff, queued or running, ended. */
    public const WAIT    = 'wait';
    public const HOLD    = 'hold';
    public const BACKOFF = 'backoff';
    public const BUSY    = 'busy';
    public const ENDED   = 'ended';

    /**
     * @param array $run With `position` decoded.
     */
    public static function state( array $run ): string {
        switch ( $run['status'] ?? '' ) {
            case RunStore::STATUS_WAITING:
                if ( ! empty( $run['position']['retry']['hold'] ) ) {
                    return self::HOLD;
                }
                return isset( $run['position']['retry'] ) || isset( $run['position']['check'] ) ? self::BACKOFF : self::WAIT;
            case RunStore::STATUS_QUEUED:
            case RunStore::STATUS_RUNNING:
                return self::BUSY;
            default:
                return self::ENDED;
        }
    }

    /**
     * Store days from one day to another; negative when `$to` is earlier.
     *
     * @param string $from
     * @param string $to
     */
    public static function days( string $from, string $to ): int {
        $utc = new \DateTimeZone( 'UTC' );
        return (int) ( new \DateTimeImmutable( $from, $utc ) )->diff( new \DateTimeImmutable( $to, $utc ) )->format( '%r%a' );
    }

    /**
     * A date moved this far later, with its new fire day still to come, ends the run instead of moving it.
     *
     * @param int    $days    From `days()`.
     * @param array  $timing  The run's pinned timing.
     * @param string $new_day
     * @param string $today
     */
    public static function far( int $days, array $timing, string $new_day, string $today ): bool {
        return $days >= self::FAR_DAYS && strcmp( DueTiming::fire_day( $timing, $new_day ), $today ) > 0;
    }

    /**
     * The same store wall-clock time, seconds kept, `$days` store days away; a time in a DST gap moves forward.
     *
     * @param int $until
     * @param int $days
     */
    public static function shifted( int $until, int $days ): int {
        $zone = wp_timezone();
        $at   = ( new \DateTimeImmutable( '@' . $until ) )->setTimezone( $zone );
        return WallClock::at( $zone, DueTiming::shift( $at->format( 'Y-m-d' ), $days ), (int) $at->format( 'G' ), (int) $at->format( 'i' ) ) + (int) $at->format( 's' );
    }
}
