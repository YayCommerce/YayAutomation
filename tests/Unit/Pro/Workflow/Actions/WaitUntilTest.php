<?php
namespace YayMatik\Tests\Unit\Pro\Workflow\Actions;

use PHPUnit\Framework\TestCase;
use YayMatik\Pro\Workflow\Actions\WaitUntil;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Triggers\Interval;

/** Wait until: the next chosen time on a chosen day, in the store's time zone. */
final class WaitUntilTest extends TestCase {

    public function test_run_waits_and_outputs_the_store_time(): void {
        $step   = new WaitUntil();
        $result = $step->run(
            new Scope(),
            $step->sanitize(
                [
                    'time'     => '09:17',
                    'weekdays' => [ '1', '9' ],
                ]
            )
        );
        $this->assertTrue( $result->is_wait() );
        $this->assertGreaterThan( time(), $result->until() );
        $this->assertSame( 'Mon 09:17', ( new \DateTimeImmutable( '@' . $result->until() ) )->setTimezone( wp_timezone() )->format( 'D H:i' ) );
        $this->assertSame( ( new \DateTimeImmutable( '@' . $result->until() ) )->setTimezone( wp_timezone() )->format( 'Y-m-d H:i' ), $result->outputs()['until'] );
    }

    public function test_the_weekdays(): void {
        $this->assertSame( [ '1', '2', '3', '4', '5', '6', '7' ], array_map( 'strval', array_keys( Interval::weekdays() ) ) );
    }

    /**
     * @dataProvider bad_times
     * @param array $config
     */
    public function test_a_bad_time_is_an_issue( array $config ): void {
        $step  = new WaitUntil();
        $error = $step->validate( $step->sanitize( $config ) );
        $this->assertInstanceOf( \WP_Error::class, $error );
        $this->assertSame( 'Enter a time, e.g. 9:15 am.', $error->get_error_message() );
        $this->assertSame( 'time', $error->get_error_data()['field'] );
    }

    public function bad_times(): array {
        return [
            'no time'              => [ [] ],
            'blank'                => [ [ 'time' => '' ] ],
            'the old hour setting' => [ [ 'hour' => '9' ] ],
            'no leading zero'      => [ [ 'time' => '9:15' ] ],
            'past the day'         => [ [ 'time' => '24:00' ] ],
            'minute 60'            => [ [ 'time' => '09:60' ] ],
            'seconds'              => [ [ 'time' => '09:15:00' ] ],
        ];
    }

    public function test_any_minute_passes(): void {
        $step = new WaitUntil();
        foreach ( [ '00:00', '11:10', '09:07', '23:59' ] as $time ) {
            $this->assertTrue( $step->validate( $step->sanitize( [ 'time' => $time ] ) ), $time );
        }
    }

    /**
     * @param string $at Store time.
     */
    private static function store( string $at ): int {
        return ( new \DateTimeImmutable( $at, wp_timezone() ) )->getTimestamp();
    }

    public function test_a_moved_wait_keeps_a_chosen_time_on_a_chosen_day(): void {
        $step  = new WaitUntil();
        $moved = $step->moved_wait(
            $step->sanitize(
                [
                    'time'     => '09:17',
                    'weekdays' => [ '1', '2', '3', '4', '5', '6', '7' ],
                ]
            ),
            self::store( '2027-03-12 09:17' ),
            self::store( '2027-03-08 10:00' ),
            [
                'until' => '2027-03-10 09:17',
                'x'     => 1,
            ]
        );

        $this->assertSame( self::store( '2027-03-12 09:17' ), $moved['until'] );
        $this->assertSame(
            [
                'until' => '2027-03-12 09:17',
                'x'     => 1,
            ],
            $moved['output'],
            'until rewritten, the rest kept'
        );
    }

    public function test_a_moved_wait_on_a_day_not_chosen_goes_to_the_next_chosen_one(): void {
        $step = new WaitUntil();
        // 2027-03-13 is a Saturday; Monday is chosen.
        $moved = $step->moved_wait(
            $step->sanitize(
                [
                    'time'     => '09:17',
                    'weekdays' => [ '1' ],
                ]
            ),
            self::store( '2027-03-13 09:17' ),
            self::store( '2027-03-08 10:00' ),
            []
        );

        $this->assertSame( self::store( '2027-03-15 09:17' ), $moved['until'] );
        $this->assertSame( '2027-03-15 09:17', $moved['output']['until'] );
    }

    public function test_a_moved_wait_never_goes_before_now(): void {
        $step  = new WaitUntil();
        $moved = $step->moved_wait(
            $step->sanitize(
                [
                    'time'     => '09:17',
                    'weekdays' => [ '1', '2', '3', '4', '5', '6', '7' ],
                ]
            ),
            self::store( '2027-03-06 09:17' ),
            self::store( '2027-03-08 10:00' ),
            []
        );

        $this->assertSame( self::store( '2027-03-09 09:17' ), $moved['until'] );
    }
}
