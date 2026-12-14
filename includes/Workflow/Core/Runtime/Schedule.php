<?php
namespace YayMatik\Workflow\Core\Runtime;

defined( 'ABSPATH' ) || exit;

/** The ticks of an Interval workflow: a pure function of its settings, the time it was turned on and the store zone. */
final class Schedule {

    public const MINUTES = 'minutes';
    public const HOURS   = 'hours';
    public const DAYS    = 'days';

    /** Unit => allowed `every`. Minutes and hours divide the day, so each local day holds the same grid. */
    public const EVERY = [
        self::MINUTES => [ 15, 20, 30 ],
        self::HOURS   => [ 1, 2, 3, 4, 6, 8, 12 ],
        self::DAYS    => [ 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21, 22, 23, 24, 25, 26, 27, 28, 29, 30 ],
    ];

    /** Days stepped past a bound to find a tick: a weekday filter leaves at most 6 empty days. */
    private const SEARCH_DAYS = 9;

    private const DAY = 86400;

    /** @var string */
    private $unit;

    /** @var int */
    private $every;

    /** @var int */
    private $hour;

    /** @var int */
    private $minute;

    /** @var int[] */
    private $weekdays;

    /** @var int */
    private $since;

    /** @var \DateTimeZone */
    private $zone;

    /**
     * @param string        $unit     One of the `EVERY` keys.
     * @param int           $every    One of `EVERY[ $unit ]`.
     * @param int           $hour     Time of day for days.
     * @param int           $minute
     * @param int[]         $weekdays ISO weekdays; none = any day.
     * @param int           $since    Unix time the workflow was turned on: no tick is at or before it, and it is the first day of an "every N days" schedule.
     * @param \DateTimeZone $zone
     */
    public function __construct( string $unit, int $every, int $hour, int $minute, array $weekdays, int $since, \DateTimeZone $zone ) {
        $this->unit     = $unit;
        $this->every    = $every;
        $this->hour     = $hour;
        $this->minute   = $minute;
        $this->weekdays = $weekdays;
        $this->since    = $since;
        $this->zone     = $zone;
    }

    /**
     * The first tick strictly after `$after`; null when the settings have no tick.
     *
     * @param int $after
     */
    public function next( int $after ): ?int {
        $lower = max( $after, $this->since );
        $date  = $this->date( $lower );
        if ( self::DAYS === $this->unit ) {
            $step = max( 0, intdiv( $this->days_between( $this->date( $this->since ), $date ), $this->every ) );
            for ( $k = $step; $k <= $step + self::SEARCH_DAYS; $k++ ) {
                $tick = $this->day_tick( $k );
                if ( null !== $tick && $tick > $lower ) {
                    return $tick;
                }
            }
            return null;
        }
        for ( $offset = 0; $offset <= self::SEARCH_DAYS; $offset++ ) {
            foreach ( $this->grid( $this->add_days( $date, $offset ) ) as $tick ) {
                if ( $tick > $lower ) {
                    return $tick;
                }
            }
        }
        return null;
    }

    /**
     * The last tick at or before `$at`; null when none is after the time it was turned on.
     *
     * @param int $at
     */
    public function latest( int $at ): ?int {
        $date = $this->date( $at );
        if ( self::DAYS === $this->unit ) {
            $step = intdiv( $this->days_between( $this->date( $this->since ), $date ), $this->every );
            for ( $k = $step; $k >= 0 && $k >= $step - self::SEARCH_DAYS; $k-- ) {
                $tick = $this->day_tick( $k );
                if ( null !== $tick && $tick <= $at ) {
                    return $tick > $this->since ? $tick : null;
                }
            }
            return null;
        }
        for ( $offset = 0; $offset <= self::SEARCH_DAYS; $offset++ ) {
            foreach ( array_reverse( $this->grid( $this->add_days( $date, -$offset ) ) ) as $tick ) {
                if ( $tick <= $at ) {
                    return $tick > $this->since ? $tick : null;
                }
            }
        }
        return null;
    }

    /**
     * One day of a minutes / hours grid: local midnight + k·N, ascending. A time in a DST gap is dropped; a repeated one is the first.
     *
     * @param string $date 'Y-m-d'.
     * @return int[]
     */
    private function grid( string $date ): array {
        if ( ! $this->on_weekday( $date ) ) {
            return [];
        }
        $step  = self::MINUTES === $this->unit ? $this->every : $this->every * 60;
        $ticks = [];
        for ( $at = 0; $at < 1440; $at += $step ) {
            $hour   = intdiv( $at, 60 );
            $minute = $at % 60;
            if ( WallClock::exists( $this->zone, $date, $hour, $minute ) ) {
                $ticks[] = WallClock::at( $this->zone, $date, $hour, $minute );
            }
        }
        return $ticks;
    }

    /**
     * The tick on the k-th scheduled day of an "every N days" schedule; null on a day the weekday filter drops. A time in a DST gap moves forward.
     *
     * @param int $k
     */
    private function day_tick( int $k ): ?int {
        $date = $this->add_days( $this->date( $this->since ), $k * $this->every );
        return $this->on_weekday( $date ) ? WallClock::at( $this->zone, $date, $this->hour, $this->minute ) : null;
    }

    /**
     * @param string $date
     */
    private function on_weekday( string $date ): bool {
        return ! $this->weekdays || in_array( (int) gmdate( 'N', (int) strtotime( $date . ' UTC' ) ), $this->weekdays, true );
    }

    /**
     * The store-zone date of a Unix time.
     *
     * @param int $time
     */
    private function date( int $time ): string {
        return ( new \DateTimeImmutable( '@' . $time ) )->setTimezone( $this->zone )->format( 'Y-m-d' );
    }

    /**
     * @param string $date
     * @param int    $days
     */
    private function add_days( string $date, int $days ): string {
        return gmdate( 'Y-m-d', (int) strtotime( $date . ' UTC' ) + $days * self::DAY );
    }

    /**
     * @param string $from
     * @param string $to
     */
    private function days_between( string $from, string $to ): int {
        return intdiv( (int) strtotime( $to . ' UTC' ) - (int) strtotime( $from . ' UTC' ), self::DAY );
    }
}
