<?php
namespace YayMatik\Tests\Unit\Core\Runtime;

use PHPUnit\Framework\TestCase;
use YayMatik\Workflow\Core\Runtime\TimeOfDay;
use YayMatik\Workflow\Core\Runtime\WallClock;

/** The next time of day on a chosen weekday, in the store's time zone (the cases Wait until had). */
final class TimeOfDayTest extends TestCase {

    /**
     * Unix time of a wall-clock time in a zone.
     *
     * @param string $local e.g. "2026-11-09 08:30".
     * @param string $zone
     */
    private static function local_time( string $local, string $zone ): int {
        return ( new \DateTimeImmutable( $local, new \DateTimeZone( $zone ) ) )->getTimestamp();
    }

    /**
     * The local wall-clock time of a Unix time.
     *
     * @param int    $time
     * @param string $zone
     */
    private static function local( int $time, string $zone ): string {
        return ( new \DateTimeImmutable( '@' . $time ) )->setTimezone( new \DateTimeZone( $zone ) )->format( 'D Y-m-d H:i T' );
    }

    /**
     * @dataProvider cases
     * @param string $now
     * @param string $time
     * @param int[]  $days
     * @param string $zone
     * @param string $expected
     */
    public function test_next_time( string $now, string $time, array $days, string $zone, string $expected ): void {
        list( $hour, $minute ) = array_map( 'intval', explode( ':', $time ) );
        $next                  = TimeOfDay::next( self::local_time( $now, $zone ), $hour, $minute, $days, new \DateTimeZone( $zone ) );
        $this->assertSame( $expected, self::local( $next, $zone ) );
    }

    public function cases(): array {
        // 2026-11-09 is a Monday.
        $hcm = 'Asia/Ho_Chi_Minh';
        $ny  = 'America/New_York';
        return [
            'later today'                    => [ '2026-11-09 08:30', '09:00', [], $hcm, 'Mon 2026-11-09 09:00 +07' ],
            'passed today'                   => [ '2026-11-09 09:30', '09:00', [], $hcm, 'Tue 2026-11-10 09:00 +07' ],
            'exactly now is passed'          => [ '2026-11-09 09:00', '09:00', [], $hcm, 'Tue 2026-11-10 09:00 +07' ],
            'minutes later today'            => [ '2026-11-09 09:00', '09:15', [], $hcm, 'Mon 2026-11-09 09:15 +07' ],
            'minutes passed today'           => [ '2026-11-09 09:20', '09:15', [], $hcm, 'Tue 2026-11-10 09:15 +07' ],
            'an odd minute later today'      => [ '2026-11-09 11:09', '11:10', [], $hcm, 'Mon 2026-11-09 11:10 +07' ],
            'an odd minute just passed'      => [ '2026-11-09 11:10', '11:10', [], $hcm, 'Tue 2026-11-10 11:10 +07' ],
            'a chosen weekday'               => [ '2026-11-09 08:00', '09:00', [ 3 ], $hcm, 'Wed 2026-11-11 09:00 +07' ],
            'weekdays only, on Friday'       => [ '2026-11-13 10:00', '09:45', [ 1, 2, 3, 4, 5 ], $hcm, 'Mon 2026-11-16 09:45 +07' ],
            'week wrap, same day'            => [ '2026-11-09 10:00', '09:00', [ 1 ], $hcm, 'Mon 2026-11-16 09:00 +07' ],
            'midnight'                       => [ '2026-11-09 23:59', '00:00', [], $hcm, 'Tue 2026-11-10 00:00 +07' ],
            'the last minute of the day'     => [ '2026-11-09 23:30', '23:59', [], $hcm, 'Mon 2026-11-09 23:59 +07' ],
            'spring forward'                 => [ '2026-03-07 12:00', '09:00', [], $ny, 'Sun 2026-03-08 09:00 EDT' ],
            'in the spring gap'              => [ '2026-03-07 12:00', '02:00', [ 7 ], $ny, 'Sun 2026-03-08 03:00 EDT' ],
            'minutes in the spring gap'      => [ '2026-03-07 12:00', '02:37', [ 7 ], $ny, 'Sun 2026-03-08 03:37 EDT' ],
            'fall back'                      => [ '2026-10-31 12:00', '09:00', [], $ny, 'Sun 2026-11-01 09:00 EST' ],
            'the hour that repeats'          => [ '2026-10-31 12:00', '01:00', [ 7 ], $ny, 'Sun 2026-11-01 01:00 EDT' ],
            'minutes in the repeated hour'   => [ '2026-10-31 12:00', '01:07', [ 7 ], $ny, 'Sun 2026-11-01 01:07 EDT' ],
            'past the first, before the end' => [ '2026-11-01 01:50 EDT', '01:13', [ 7 ], $ny, 'Sun 2026-11-08 01:13 EST' ],
            'a negative offset'              => [ '2026-11-09 20:00', '09:30', [ 2 ], 'America/Los_Angeles', 'Tue 2026-11-10 09:30 PST' ],
        ];
    }

    public function test_a_day_changing_in_utc_but_not_locally_counts_locally(): void {
        // 23:30 in Los Angeles is already Tuesday in UTC; Monday 23:30 local is passed 09:00, so Tuesday 09:00 local.
        $zone = 'America/Los_Angeles';
        $next = TimeOfDay::next( self::local_time( '2026-11-09 23:30', $zone ), 9, 0, [ 1 ], new \DateTimeZone( $zone ) );
        $this->assertSame( 'Mon 2026-11-16 09:00 PST', self::local( $next, $zone ) );
    }

    public function test_a_wall_clock_time_in_a_gap_does_not_exist_and_moves_forward(): void {
        $zone = new \DateTimeZone( 'America/New_York' );
        $this->assertFalse( WallClock::exists( $zone, '2026-03-08', 2, 30 ) );
        $this->assertTrue( WallClock::exists( $zone, '2026-03-08', 3, 30 ) );
        $this->assertSame( WallClock::at( $zone, '2026-03-08', 3, 30 ), WallClock::at( $zone, '2026-03-08', 2, 30 ) );
        $this->assertTrue( WallClock::exists( $zone, '2026-11-01', 1, 30 ), 'a repeated time exists' );
    }
}
