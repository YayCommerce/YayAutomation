<?php
namespace YayMatik\Workflow\Core\Runtime;

defined( 'ABSPATH' ) || exit;

/** The next time of day on a chosen weekday, in a zone. */
final class TimeOfDay {

    /**
     * The first `hour:minute` later than `$now` on a chosen ISO weekday (any day when none), in `$zone`.
     * Stepped by calendar day, so a DST change keeps the wall-clock time; a time in a DST gap moves forward, a time that occurs twice takes the first.
     *
     * @param int           $now
     * @param int           $hour
     * @param int           $minute
     * @param int[]         $days
     * @param \DateTimeZone $zone
     */
    public static function next( int $now, int $hour, int $minute, array $days, \DateTimeZone $zone ): int {
        $today = ( new \DateTimeImmutable( '@' . $now ) )->setTimezone( $zone );
        // Today and the next 7 days hold every weekday, today's time included.
        for ( $offset = 0; $offset <= 7; $offset++ ) {
            $date = $today->modify( "+{$offset} days" )->format( 'Y-m-d' );
            $at   = WallClock::at( $zone, $date, $hour, $minute );
            if ( $at > $now && ( ! $days || in_array( (int) ( new \DateTimeImmutable( '@' . $at ) )->setTimezone( $zone )->format( 'N' ), $days, true ) ) ) {
                return $at;
            }
        }
        return $now;
    }
}
