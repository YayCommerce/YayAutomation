<?php
namespace YayMatik\Workflow\Core\Runtime;

defined( 'ABSPATH' ) || exit;

/** A wall-clock time on a date in a zone, as a Unix time. */
final class WallClock {

    /**
     * Parsed from the date, not setTime(): setTime() keeps the day's offset, so a repeated time would read as the second one.
     * A time in a DST gap moves forward; one that occurs twice is the first.
     *
     * @param \DateTimeZone $zone
     * @param string        $date 'Y-m-d'.
     * @param int           $hour
     * @param int           $minute
     */
    public static function at( \DateTimeZone $zone, string $date, int $hour, int $minute ): int {
        return ( new \DateTimeImmutable( $date . sprintf( ' %02d:%02d', $hour, $minute ), $zone ) )->getTimestamp();
    }

    /**
     * False for a time in a DST gap: `at()` moved it.
     *
     * @param \DateTimeZone $zone
     * @param string        $date
     * @param int           $hour
     * @param int           $minute
     */
    public static function exists( \DateTimeZone $zone, string $date, int $hour, int $minute ): bool {
        $at = ( new \DateTimeImmutable( '@' . self::at( $zone, $date, $hour, $minute ) ) )->setTimezone( $zone );
        return $at->format( 'Y-m-d H:i' ) === $date . sprintf( ' %02d:%02d', $hour, $minute );
    }
}
