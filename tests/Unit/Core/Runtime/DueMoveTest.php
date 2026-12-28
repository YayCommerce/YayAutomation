<?php
namespace YayMatik\Tests\Unit\Core\Runtime;

use PHPUnit\Framework\TestCase;
use YayMatik\Workflow\Actions\Wait;
use YayMatik\Workflow\Core\Runtime\DueMove;

/** A moved due date: the run's state, store days, far moves and a wait shifted by days at the same wall-clock time. */
final class DueMoveTest extends TestCase {

    protected function tearDown(): void {
        unset( $GLOBALS['yaymatik_test_options'] );
    }

    /**
     * @param string $zone
     */
    private static function zone( string $zone ): void {
        $GLOBALS['yaymatik_test_options'] = [ 'timezone_string' => $zone ];
    }

    /**
     * @param string $at Store time.
     */
    private static function store( string $at ): int {
        return ( new \DateTimeImmutable( $at, wp_timezone() ) )->getTimestamp();
    }

    public function test_a_run_state_from_its_status_and_position(): void {
        $this->assertSame( DueMove::WAIT, DueMove::state( [ 'status' => 'waiting' ] ) );
        $this->assertSame(
            DueMove::HOLD,
            DueMove::state(
                [
                    'status'   => 'waiting',
                    'position' => [
                        'retry' => [
                            'row'  => 4,
                            'hold' => true,
                        ],
                    ],
                ]
            )
        );
        $this->assertSame(
            DueMove::BACKOFF,
            DueMove::state(
                [
                    'status'   => 'waiting',
                    'position' => [ 'retry' => [ 'row' => 4 ] ],
                ]
            )
        );
        $this->assertSame(
            DueMove::BACKOFF,
            DueMove::state(
                [
                    'status'   => 'waiting',
                    'position' => [ 'check' => 1 ],
                ]
            )
        );
        $this->assertSame( DueMove::BUSY, DueMove::state( [ 'status' => 'queued' ] ) );
        $this->assertSame( DueMove::BUSY, DueMove::state( [ 'status' => 'running' ] ) );
        $this->assertSame( DueMove::ENDED, DueMove::state( [ 'status' => 'cancelled' ] ) );
    }

    public function test_days_count_store_days_across_clock_changes_and_years(): void {
        $this->assertSame( 2, DueMove::days( '2027-03-27', '2027-03-29' ) );
        $this->assertSame( -2, DueMove::days( '2027-03-29', '2027-03-27' ) );
        $this->assertSame( 3, DueMove::days( '2027-12-30', '2028-01-02' ) );
        $this->assertSame( 0, DueMove::days( '2027-03-10', '2027-03-10' ) );
    }

    public function test_a_shifted_wait_keeps_its_wall_clock_time_and_seconds_across_clock_changes(): void {
        foreach ( [
            'Europe/Berlin'    => [ '2027-03-25', '2027-03-30' ],
            'America/New_York' => [ '2027-03-12', '2027-03-17' ],
        ] as $zone => $days ) {
            self::zone( $zone );
            $until = self::store( $days[0] . ' 08:00:30' );

            $this->assertSame( self::store( $days[1] . ' 08:00:30' ), DueMove::shifted( $until, 5 ), $zone );
            $this->assertSame( $until, DueMove::shifted( DueMove::shifted( $until, 5 ), -5 ), $zone . ' back' );
            $this->assertNotSame( 5 * DAY_IN_SECONDS, DueMove::shifted( $until, 5 ) - $until, $zone . ' is a 23-hour day' );
        }
    }

    public function test_a_shifted_wait_in_a_clock_gap_moves_forward(): void {
        self::zone( 'Europe/Berlin' );

        $this->assertSame( self::store( '2027-03-28 03:30' ), DueMove::shifted( self::store( '2027-03-27 02:30' ), 1 ) );
    }

    public function test_a_shifted_wait_stops_at_9999_12_31(): void {
        self::zone( 'UTC' );

        $this->assertSame( self::store( '9999-12-31 08:00' ), DueMove::shifted( self::store( '9999-12-30 08:00' ), 5 ) );
    }

    public function test_far_starts_at_28_days_with_a_fire_day_still_to_come(): void {
        $after  = [
            'when' => 'after',
            'days' => 3,
        ];
        $before = [
            'when' => 'before',
            'days' => 3,
        ];

        $this->assertFalse( DueMove::far( 27, $after, '2027-04-06', '2027-03-10' ) );
        $this->assertTrue( DueMove::far( 28, $after, '2027-04-07', '2027-03-10' ) );
        $this->assertFalse( DueMove::far( 28, $before, '2027-03-13', '2027-03-10' ), 'fire day today' );
        $this->assertTrue( DueMove::far( 28, $before, '2027-03-14', '2027-03-10' ), 'fire day tomorrow' );
        $this->assertFalse( DueMove::far( -28, $after, '2027-02-10', '2027-03-10' ) );
        foreach ( [ $before, $after ] as $timing ) {
            $this->assertTrue( DueMove::far( DueMove::days( '2027-03-10', '9999-12-31' ), $timing, '9999-12-31', '2027-03-10' ), $timing['when'] );
        }
    }

    public function test_a_moved_plain_wait_goes_to_its_shifted_time_and_never_before_now(): void {
        $wait = new Wait();

        $this->assertSame(
            [
                'until'  => 2000,
                'output' => [ 'a' => 1 ],
            ],
            $wait->moved_wait( [], 2000, 1000, [ 'a' => 1 ] )
        );
        $this->assertSame( 1000, $wait->moved_wait( [], 500, 1000, [] )['until'], 'earlier and past: now' );
    }
}
