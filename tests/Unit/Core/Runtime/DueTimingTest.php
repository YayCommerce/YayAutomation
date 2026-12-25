<?php
namespace YayMatik\Tests\Unit\Core\Runtime;

use PHPUnit\Framework\TestCase;
use YayMatik\Workflow\Core\Runtime\DueTiming;

/** Store days of a due-date trigger, across month ends and clock changes. */
final class DueTimingTest extends TestCase {

    protected function tearDown(): void {
        unset( $GLOBALS['yaymatik_test_options'] );
    }

    /**
     * @param string $zone
     */
    private static function zone( string $zone ): void {
        $GLOBALS['yaymatik_test_options'] = [ 'timezone_string' => $zone ];
    }

    public function test_a_timing_needs_when_and_whole_days_except_on(): void {
        $node = fn( array $due ) => [ 'data' => [ 'due' => $due ] ];

        $this->assertSame(
            [
                'when' => 'on',
                'days' => 0,
            ],
            DueTiming::of( $node( [ 'when' => 'on' ] ) )
        );
        $this->assertSame(
            [
                'when' => 'before',
                'days' => 3,
            ],
            DueTiming::of(
                $node(
                    [
                        'when' => 'before',
                        'days' => 3,
                    ]
                )
            )
        );
        foreach ( [
            [],
            [ 'when' => 'before' ],
            [
                'when' => 'after',
                'days' => 0,
            ],
            [
                'when' => 'after',
                'days' => 366,
            ],
            [
                'when' => 'soon',
                'days' => 3,
            ],
        ] as $due ) {
            $this->assertNull( DueTiming::of( $node( $due ) ), wp_json_encode( $due ) );
        }
        $this->assertNull( DueTiming::of( null ) );
    }

    public function test_fire_and_due_days_mirror_across_month_and_year_ends(): void {
        $before = [
            'when' => 'before',
            'days' => 3,
        ];
        $after  = [
            'when' => 'after',
            'days' => 2,
        ];
        $this->assertSame( '2027-02-26', DueTiming::fire_day( $before, '2027-03-01' ) );
        $this->assertSame( '2027-03-01', DueTiming::due_day( $before, '2027-02-26' ) );
        $this->assertSame( '2028-01-01', DueTiming::fire_day( $after, '2027-12-30' ) );
        $this->assertSame( '2027-12-30', DueTiming::due_day( $after, '2028-01-01' ) );
        $this->assertSame(
            '2027-03-10',
            DueTiming::fire_day(
                [
                    'when' => 'on',
                    'days' => 0,
                ],
                '2027-03-10'
            )
        );
    }

    public function test_the_claim_outlives_the_later_day_by_two(): void {
        $this->assertSame( '2027-03-12', DueTiming::expires( '2027-03-10', '2027-03-07' ) );
        $this->assertSame( '2027-03-14', DueTiming::expires( '2027-03-10', '2027-03-12' ) );
    }

    public function test_a_date_is_ahead_until_its_day_ends_and_a_time_until_it_passes(): void {
        $now = (int) strtotime( '2027-03-10 12:00:00 UTC' );

        $this->assertTrue( DueTiming::ahead( 'on', [ 'day' => '2027-03-10' ], '2027-03-10', $now ) );
        $this->assertFalse( DueTiming::ahead( 'before', [ 'day' => '2027-03-09' ], '2027-03-10', $now ) );
        $this->assertFalse(
            DueTiming::ahead(
                'on',
                [
                    'day' => '2027-03-10',
                    'at'  => $now - 60,
                ],
                '2027-03-10',
                $now
            )
        );
        $this->assertTrue(
            DueTiming::ahead(
                'on',
                [
                    'day' => '2027-03-10',
                    'at'  => $now + 60,
                ],
                '2027-03-10',
                $now
            )
        );
        $this->assertTrue( DueTiming::ahead( 'after', [ 'day' => '2027-03-01' ], '2027-03-10', $now ) );
    }

    public function test_the_sweep_is_at_eight_store_time_on_clock_change_days(): void {
        self::zone( 'Europe/Berlin' );
        $this->assertSame( strtotime( '2027-03-27 07:00:00 UTC' ), DueTiming::sweep_time( '2027-03-27' ) );
        $this->assertSame( strtotime( '2027-03-28 06:00:00 UTC' ), DueTiming::sweep_time( '2027-03-28' ), 'summer time from 02:00' );
        $this->assertSame( '2027-03-28', DueTiming::today( (int) strtotime( '2027-03-27 23:30:00 UTC' ) ) );

        self::zone( 'America/New_York' );
        $this->assertSame( strtotime( '2027-03-14 12:00:00 UTC' ), DueTiming::sweep_time( '2027-03-14' ) );
        $this->assertSame( strtotime( '2027-11-07 13:00:00 UTC' ), DueTiming::sweep_time( '2027-11-07' ) );
        $this->assertSame( '2027-11-06', DueTiming::today( (int) strtotime( '2027-11-07 03:30:00 UTC' ) ) );
    }

    public function test_no_day_goes_past_9999_12_31(): void {
        $this->assertSame( '9999-12-31', DueTiming::shift( '9999-12-31', 3 ) );
        $this->assertSame( '9999-12-28', DueTiming::shift( '9999-12-31', -3 ) );
        $this->assertSame(
            '9999-12-31',
            DueTiming::fire_day(
                [
                    'when' => 'after',
                    'days' => 3,
                ],
                '9999-12-31'
            )
        );
        $this->assertSame( '9999-12-31', DueTiming::expires( '9999-12-31', '9999-12-28' ) );
    }

    public function test_a_date_claim_hashes_its_day_and_expires_as_before(): void {
        $this->assertSame(
            [ 'due:018817463456ec33774221e406e54359d01aa9c4556985931f67ec6ff46366e1', '2027-03-12' ],
            DueTiming::claim( 'date', 'acme_reward_expires', '1', '2027-03-10', '2027-03-07' )
        );
        $this->assertSame(
            [ 'due:018817463456ec33774221e406e54359d01aa9c4556985931f67ec6ff46366e1', '2027-03-14' ],
            DueTiming::claim( 'datetime', 'acme_reward_expires', '1', '2027-03-10', '2027-03-12' )
        );
    }

    public function test_a_yearly_claim_hashes_its_year_and_expires_on_2_january_two_years_on(): void {
        $key = 'due:187345823716086b211ade3314648e34a5cc08345c4636ac399fa3df23fd440b';
        foreach ( [ '2027-03-07', '2027-03-10', '2027-12-30', '2028-03-09' ] as $fire ) {
            $this->assertSame( [ $key, '2029-01-02' ], DueTiming::claim( 'yearly', 'acme_reward_expires', '1', '2027-03-10', $fire ), $fire );
        }
        $this->assertSame( [ $key, '2029-01-02' ], DueTiming::claim( 'yearly', 'acme_reward_expires', '1', '2027-11-20', '2027-11-17' ), 'one key for the year' );
        $this->assertSame( '9999-12-31', DueTiming::claim( 'yearly', 'acme_reward_expires', '1', '9998-03-10', '9998-03-07' )[1] );
        $this->assertSame( '9999-12-31', DueTiming::claim( 'yearly', 'acme_reward_expires', '1', '9999-03-10', '9999-03-07' )[1] );
        $this->assertSame( '9999-01-02', DueTiming::claim( 'yearly', 'acme_reward_expires', '1', '9997-03-10', '9997-03-07' )[1] );
    }
}
