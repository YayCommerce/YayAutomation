<?php
namespace YayMatik\Tests\Unit\Core\Runtime;

use PHPUnit\Framework\TestCase;
use YayMatik\Workflow\Core\Runtime\Schedule;

/** The ticks of an Interval workflow: a wall-clock grid in the store zone, and every N days from the day it was turned on. */
final class ScheduleTest extends TestCase {

    private const OLD = '2026-01-01 00:00';

    private static function zone( string $zone ): \DateTimeZone {
        return new \DateTimeZone( $zone );
    }

    private static function ts( string $local, string $zone ): int {
        return ( new \DateTimeImmutable( $local, self::zone( $zone ) ) )->getTimestamp();
    }

    private static function local( ?int $time, string $zone ): string {
        return null === $time ? 'none' : ( new \DateTimeImmutable( '@' . $time ) )->setTimezone( self::zone( $zone ) )->format( 'D Y-m-d H:i T' );
    }

    /**
     * @param string $unit
     * @param int    $every
     * @param string $zone
     * @param string $since   Local time.
     * @param string $time    'H:i' for days.
     * @param int[]  $weekdays
     */
    private static function schedule( string $unit, int $every, string $zone = 'UTC', string $since = self::OLD, string $time = '09:00', array $weekdays = [] ): Schedule {
        list( $hour, $minute ) = array_map( 'intval', explode( ':', $time ) );
        return new Schedule( $unit, $every, $hour, $minute, $weekdays, self::ts( $since, $zone ), self::zone( $zone ) );
    }

    /**
     * Every tick on one local date, ascending.
     *
     * @param Schedule $schedule
     * @param string   $date
     * @param string   $zone
     * @return string[] 'H:i'.
     */
    private static function day( Schedule $schedule, string $date, string $zone ): array {
        $ticks = [];
        $time  = self::ts( $date . ' 00:00', $zone ) - 2 * 86400;
        $time  = $schedule->next( $time );
        while ( null !== $time ) {
            $local = ( new \DateTimeImmutable( '@' . $time ) )->setTimezone( self::zone( $zone ) );
            if ( $local->format( 'Y-m-d' ) > $date ) {
                break;
            }
            if ( $local->format( 'Y-m-d' ) === $date ) {
                $ticks[] = $local->format( 'H:i' );
            }
            $time = $schedule->next( $time );
        }
        return $ticks;
    }

    /**
     * The local dates of a zone's DST changes in a year, read from the zone's own transitions.
     *
     * @param string $zone
     * @param int    $year
     * @return array `spring` and `fall`: `date` (the day holding the change), `before` (the wall-clock time the change happens at, in the old offset).
     */
    private static function changes( string $zone, int $year = 2026 ): array {
        $transitions = self::zone( $zone )->getTransitions( self::ts( "{$year}-01-01 00:00", 'UTC' ), self::ts( "{$year}-12-31 23:59", 'UTC' ) );
        $found       = [];
        $count       = count( $transitions );
        for ( $i = 1; $i < $count; $i++ ) {
            $change           = $transitions[ $i ]['offset'] > $transitions[ $i - 1 ]['offset'] ? 'spring' : 'fall';
            $found[ $change ] = [
                'date'   => gmdate( 'Y-m-d', $transitions[ $i ]['ts'] + $transitions[ $i ]['offset'] ),
                'before' => gmdate( 'H:i', $transitions[ $i ]['ts'] + $transitions[ $i - 1 ]['offset'] ),
            ];
        }
        return $found;
    }

    public function test_every_15_minutes_is_on_the_quarter_hour(): void {
        $s = self::schedule( Schedule::MINUTES, 15 );
        $this->assertSame( 'Mon 2026-11-09 10:15 UTC', self::local( $s->next( self::ts( '2026-11-09 10:07', 'UTC' ) ), 'UTC' ) );
        $this->assertSame( 'Mon 2026-11-09 10:30 UTC', self::local( $s->next( self::ts( '2026-11-09 10:15', 'UTC' ) ), 'UTC' ), 'strictly after' );
        $this->assertSame( 'Mon 2026-11-09 10:15 UTC', self::local( $s->latest( self::ts( '2026-11-09 10:15', 'UTC' ) ), 'UTC' ), 'at or before' );
        $this->assertSame( 'Mon 2026-11-09 10:00 UTC', self::local( $s->latest( self::ts( '2026-11-09 10:14', 'UTC' ) ), 'UTC' ) );
        $this->assertSame( 'Tue 2026-11-10 00:00 UTC', self::local( $s->next( self::ts( '2026-11-09 23:50', 'UTC' ) ), 'UTC' ) );
    }

    public function test_20_and_30_minutes_and_the_hours_divide_the_day(): void {
        $this->assertCount( 72, self::day( self::schedule( Schedule::MINUTES, 20 ), '2026-11-09', 'UTC' ) );
        $this->assertCount( 48, self::day( self::schedule( Schedule::MINUTES, 30 ), '2026-11-09', 'UTC' ) );
        foreach ( [
            1  => 24,
            2  => 12,
            3  => 8,
            4  => 6,
            6  => 4,
            8  => 3,
            12 => 2,
        ] as $every => $count ) {
            $this->assertCount( $count, self::day( self::schedule( Schedule::HOURS, $every ), '2026-11-09', 'UTC' ), "every {$every} hours" );
        }
        $this->assertSame( [ '00:00', '06:00', '12:00', '18:00' ], self::day( self::schedule( Schedule::HOURS, 6 ), '2026-11-09', 'UTC' ) );
    }

    public function test_a_grid_is_local_not_utc(): void {
        $s = self::schedule( Schedule::HOURS, 6, 'Asia/Ho_Chi_Minh' );
        $this->assertSame( [ '00:00', '06:00', '12:00', '18:00' ], self::day( $s, '2026-11-09', 'Asia/Ho_Chi_Minh' ) );
        $this->assertSame( 'Mon 2026-11-09 18:00 +07', self::local( $s->next( self::ts( '2026-11-09 17:00', 'Asia/Ho_Chi_Minh' ) ), 'Asia/Ho_Chi_Minh' ) );
    }

    public function test_a_30_minute_offset_keeps_local_times(): void {
        $s = self::schedule( Schedule::MINUTES, 30, 'Asia/Kolkata' );
        $this->assertSame( 'Mon 2026-11-09 10:00 IST', self::local( $s->next( self::ts( '2026-11-09 09:45', 'Asia/Kolkata' ) ), 'Asia/Kolkata' ) );
        $this->assertSame( '04:30', gmdate( 'H:i', (int) $s->next( self::ts( '2026-11-09 09:45', 'Asia/Kolkata' ) ) ), 'ten o\'clock IST is 04:30 UTC' );
    }

    public function test_daily_and_every_n_days_at_a_time(): void {
        $daily = self::schedule( Schedule::DAYS, 1 );
        $this->assertSame( 'Tue 2026-11-10 09:00 UTC', self::local( $daily->next( self::ts( '2026-11-09 09:00', 'UTC' ) ), 'UTC' ) );
        $this->assertSame( 'Mon 2026-11-09 09:00 UTC', self::local( $daily->latest( self::ts( '2026-11-09 23:00', 'UTC' ) ), 'UTC' ) );
        $third = self::schedule( Schedule::DAYS, 3, 'UTC', '2026-11-09 10:00' );
        $this->assertSame( 'Thu 2026-11-12 09:00 UTC', self::local( $third->next( self::ts( '2026-11-09 10:00', 'UTC' ) ), 'UTC' ), 'the first scheduled day after 09:00 has passed is 3 days on' );
        $this->assertSame( 'Sun 2026-11-15 09:00 UTC', self::local( $third->next( self::ts( '2026-11-12 09:00', 'UTC' ) ), 'UTC' ) );
        $this->assertSame( 'Thu 2026-11-12 09:00 UTC', self::local( $third->latest( self::ts( '2026-11-14 12:00', 'UTC' ) ), 'UTC' ) );
    }

    public function test_every_n_days_counts_across_a_month_end(): void {
        $week = self::schedule( Schedule::DAYS, 7, 'UTC', '2026-01-25 10:00' );
        $this->assertSame( 'Sun 2026-02-01 09:00 UTC', self::local( $week->next( self::ts( '2026-01-25 10:00', 'UTC' ) ), 'UTC' ) );
        $this->assertSame( 'Sun 2026-02-08 09:00 UTC', self::local( $week->next( self::ts( '2026-02-01 09:00', 'UTC' ) ), 'UTC' ) );
    }

    public function test_weekdays_drop_ticks_and_never_move_them(): void {
        $weekdays = self::schedule( Schedule::DAYS, 1, 'UTC', self::OLD, '09:00', [ 1, 2, 3, 4, 5 ] );
        $this->assertSame( 'Mon 2026-11-16 09:00 UTC', self::local( $weekdays->next( self::ts( '2026-11-13 10:00', 'UTC' ) ), 'UTC' ) );
        $this->assertSame( 'Fri 2026-11-13 09:00 UTC', self::local( $weekdays->latest( self::ts( '2026-11-15 12:00', 'UTC' ) ), 'UTC' ) );
        $monday = self::schedule( Schedule::HOURS, 12, 'UTC', self::OLD, '09:00', [ 1 ] );
        $this->assertSame( [ '00:00', '12:00' ], self::day( $monday, '2026-11-09', 'UTC' ) );
        $this->assertSame( [], self::day( $monday, '2026-11-10', 'UTC' ) );
        $this->assertSame( 'Mon 2026-11-16 00:00 UTC', self::local( $monday->next( self::ts( '2026-11-09 12:00', 'UTC' ) ), 'UTC' ) );
    }

    public function test_the_first_tick_is_after_the_time_it_was_turned_on(): void {
        $this->assertSame( 'Tue 2026-11-10 09:00 UTC', self::local( self::schedule( Schedule::DAYS, 1, 'UTC', '2026-11-09 10:00' )->next( 0 ), 'UTC' ) );
        $this->assertSame( 'Mon 2026-11-09 09:00 UTC', self::local( self::schedule( Schedule::DAYS, 1, 'UTC', '2026-11-09 08:00' )->next( 0 ), 'UTC' ) );
        $six = self::schedule( Schedule::HOURS, 6, 'UTC', '2026-11-09 07:10' );
        $this->assertSame( 'Mon 2026-11-09 12:00 UTC', self::local( $six->next( 0 ), 'UTC' ) );
        $this->assertNull( $six->latest( self::ts( '2026-11-09 11:59', 'UTC' ) ), 'before the first tick' );
        $this->assertNull( self::schedule( Schedule::DAYS, 1, 'UTC', '2026-11-09 10:00' )->latest( self::ts( '2026-11-09 23:00', 'UTC' ) ), 'today\'s 09:00 is before it was turned on' );
        $this->assertSame( 'Mon 2026-11-09 12:00 UTC', self::local( $six->latest( self::ts( '2026-11-09 12:00', 'UTC' ) ), 'UTC' ) );
    }

    public function test_spring_forward_in_new_york(): void {
        $zone   = 'America/New_York';
        $change = self::changes( $zone )['spring'];
        $this->assertSame( '02:00', $change['before'], 'the change is at 02:00' );
        $day = $change['date'];
        $this->assertCount( 92, self::day( self::schedule( Schedule::MINUTES, 15, $zone ), $day, $zone ) );
        $this->assertNotContains( '02:00', self::day( self::schedule( Schedule::MINUTES, 15, $zone ), $day, $zone ) );
        $this->assertSame( [ '00:00', '06:00', '12:00', '18:00' ], self::day( self::schedule( Schedule::HOURS, 6, $zone ), $day, $zone ) );
        $hourly = self::day( self::schedule( Schedule::HOURS, 1, $zone ), $day, $zone );
        $this->assertCount( 23, $hourly );
        $this->assertNotContains( '02:00', $hourly );
        $this->assertSame( [ '03:30' ], self::day( self::schedule( Schedule::DAYS, 1, $zone, self::OLD, '02:30' ), $day, $zone ), 'a daily time in the gap moves forward' );
    }

    public function test_fall_back_in_new_york(): void {
        $zone   = 'America/New_York';
        $change = self::changes( $zone )['fall'];
        $this->assertSame( '02:00', $change['before'], 'the change is at 02:00 daylight time' );
        $day = $change['date'];
        $this->assertCount( 96, self::day( self::schedule( Schedule::MINUTES, 15, $zone ), $day, $zone ), 'the repeated hour has one set' );
        $this->assertCount( 24, self::day( self::schedule( Schedule::HOURS, 1, $zone ), $day, $zone ) );
        $this->assertSame( [ '00:00', '06:00', '12:00', '18:00' ], self::day( self::schedule( Schedule::HOURS, 6, $zone ), $day, $zone ) );
        $s    = self::schedule( Schedule::DAYS, 1, $zone, self::OLD, '01:30' );
        $tick = $s->next( self::ts( $day . ' 00:00', $zone ) );
        $this->assertSame( 'EDT', ( new \DateTimeImmutable( '@' . $tick ) )->setTimezone( self::zone( $zone ) )->format( 'T' ), 'a daily time that occurs twice takes the first' );
        $this->assertSame( $tick, self::ts( $day . ' 01:30', $zone ) );
    }

    public function test_a_change_at_midnight_in_santiago(): void {
        $zone    = 'America/Santiago';
        $changes = self::changes( $zone );
        $this->assertSame( '00:00', $changes['spring']['before'], 'the spring change is at local midnight' );
        $this->assertSame( '00:00', $changes['fall']['before'], 'the fall change is at local midnight' );

        $spring = $changes['spring']['date'];
        $this->assertSame( [ '06:00', '12:00', '18:00' ], self::day( self::schedule( Schedule::HOURS, 6, $zone ), $spring, $zone ), 'the missing 00:00 is dropped' );
        $hourly = self::day( self::schedule( Schedule::HOURS, 1, $zone ), $spring, $zone );
        $this->assertCount( 23, $hourly );
        $this->assertNotContains( '00:00', $hourly );

        $fall = $changes['fall']['date'];
        $this->assertCount( 24, self::day( self::schedule( Schedule::HOURS, 1, $zone ), $fall, $zone ), 'the repeated 23:00 is one tick' );
        $this->assertSame( [ '00:00', '06:00', '12:00', '18:00' ], self::day( self::schedule( Schedule::HOURS, 6, $zone ), $fall, $zone ) );
    }

    public function test_a_tick_is_always_after_its_time_and_found_again_by_latest(): void {
        $cases = [
            [ 'America/New_York', Schedule::MINUTES, 20 ],
            [ 'America/New_York', Schedule::HOURS, 4 ],
            [ 'America/Santiago', Schedule::HOURS, 3 ],
            [ 'America/Santiago', Schedule::MINUTES, 15 ],
            [ 'Asia/Kolkata', Schedule::HOURS, 8 ],
            [ 'America/New_York', Schedule::DAYS, 2 ],
        ];
        foreach ( $cases as list( $zone, $unit, $every ) ) {
            $s   = self::schedule( $unit, $every, $zone, '2026-01-01 00:00', '02:30' );
            $end = self::ts( '2026-03-12 00:00', $zone );
            for ( $time = self::ts( '2026-03-06 00:00', $zone ); $time < $end; $time += 1741 ) {
                $next = $s->next( $time );
                $this->assertGreaterThan( $time, $next, "{$zone} {$unit} {$every}" );
                $this->assertSame( $next, $s->next( $next - 1 ) );
                $this->assertSame( $next, $s->latest( $next ) );
                $this->assertGreaterThan( $s->latest( $next - 1 ), $next );
            }
        }
    }
}
