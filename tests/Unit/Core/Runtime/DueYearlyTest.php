<?php
namespace YayMatik\Tests\Unit\Core\Runtime;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeClock;
use YayMatik\Tests\Support\FakeDueItems;
use YayMatik\Tests\Support\FakeGraphSource;
use YayMatik\Tests\Support\FakeQueue;
use YayMatik\Tests\Support\FakeRunRepository;
use YayMatik\Tests\Support\FakeStep;
use YayMatik\Tests\Support\FakeWorkflows;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Workflow\Actions\Wait;
use YayMatik\Workflow\Core\Data\RefResolver;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Runtime\Dispatcher;
use YayMatik\Workflow\Core\Runtime\DueChangeJob;
use YayMatik\Workflow\Core\Runtime\DueFollow;
use YayMatik\Workflow\Core\Runtime\DueMove;
use YayMatik\Workflow\Core\Runtime\DueSweep;
use YayMatik\Workflow\Core\Runtime\DueTiming;
use YayMatik\Workflow\Core\Runtime\WallClock;
use YayMatik\Workflow\Core\Runtime\Worker;
use YayMatik\Workflow\Core\Steps\StepResult;
use YayMatik\Workflow\Core\Storage\RunStepStore;
use YayMatik\Workflow\Core\Storage\RunStore;
use YayMatik\Workflow\Core\Storage\TriggerClaimStore;

/** A yearly due-date trigger end to end: sweep, start check, change job and the check before an action, each in its run's own year. */
final class DueYearlyTest extends TestCase {

    /** @var FakeDueItems */
    private $plugin;

    /** @var array Step id => step. */
    private $steps = [];

    /** @var array[] `[ run id, trigger.due_date, trigger.due_years ]` per `act`. */
    private $sent = [];

    /** @var FakeClock */
    private $clock;

    /** @var FakeRunRepository */
    private $runs;

    /** @var FakeQueue */
    private $queue;

    /** @var FakeWorkflows */
    private $workflows;

    /** @var FakeGraphSource */
    private $graphs;

    /** @var array[] [ at, hook, args ] per job queued. */
    private $jobs = [];

    /** @var int The run the Worker works. */
    private $working = 0;

    /** @var int[] Workflow id => days of its Wait, 0 for none. */
    private $waits = [];

    protected function setUp(): void {
        $GLOBALS['yaymatik_test_options'] = [
            'timezone_string'     => 'Europe/Berlin',
            'yaymatik_db_version' => '21',
        ];
        $GLOBALS['wpdb']                  = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress here.
        $this->plugin                     = new FakeDueItems();
        $this->sent                       = [];
        $this->steps                      = [
            FakeDueItems::TRIGGER => $this->plugin->trigger( 'yearly' ),
            'wait'                => new Wait(),
            'act'                 => new FakeStep(
                'act',
                function ( Scope $scope ): StepResult {
                    $this->sent[] = [ $this->working, $scope->get( 'trigger.due_date' ), $scope->get( 'trigger.due_years' ) ];
                    return StepResult::ok();
                }
            ),
        ];
        $this->clock                      = new FakeClock();
        $this->runs                       = new FakeRunRepository();
        $this->queue                      = new FakeQueue();
        $this->queue->dedupe              = true;
        $this->workflows                  = new FakeWorkflows();
        $this->graphs                     = new FakeGraphSource();
        $this->jobs                       = [];
        $this->waits                      = [];
    }

    protected function tearDown(): void {
        unset( $GLOBALS['yaymatik_test_options'] );
        $GLOBALS['wpdb'] = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the bootstrap's empty one.
    }

    /**
     * An active workflow, live as version `$id`: the trigger, a Wait of `$wait` days when given, then `act`.
     *
     * @param string $when
     * @param int    $days
     * @param int    $wait
     * @param int    $id
     */
    private function workflow( string $when, int $days, int $wait = 0, int $id = 9 ): void {
        $nodes = [
            [
                'id'   => 't',
                'kind' => 'trigger',
                'data' => [
                    'block'  => FakeDueItems::TRIGGER,
                    'config' => [],
                    'due'    => [
                        'when' => $when,
                        'days' => $days,
                    ],
                ],
            ],
        ];
        if ( $wait ) {
            $nodes[] = [
                'id'   => 'w',
                'kind' => 'action',
                'data' => [
                    'block'  => 'wait',
                    'config' => [
                        'delay' => [
                            'value' => $wait,
                            'unit'  => 'days',
                        ],
                    ],
                ],
            ];
        }
        $nodes[] = [
            'id'   => 'a',
            'kind' => 'action',
            'data' => [
                'block'  => 'act',
                'config' => [],
            ],
        ];
        $edges   = [];
        $count   = count( $nodes );
        for ( $i = 1; $i < $count; $i++ ) {
            $edges[] = [
                'source'       => $nodes[ $i - 1 ]['id'],
                'target'       => $nodes[ $i ]['id'],
                'sourceHandle' => null,
            ];
        }
        $graph                             = [
            'nodes' => $nodes,
            'edges' => $edges,
        ];
        $this->workflows->workflows[ $id ] = [
            'id'          => (string) $id,
            'status'      => 'active',
            'activatedAt' => '2026-01-01T10:00:00+00:00',
            'graph'       => $graph,
        ];
        $this->workflows->versions[ $id ]  = $id;
        $this->graphs->graphs[ $id ]       = $graph;
        $this->waits[ $id ]                = $wait;
    }

    /**
     * The plugin's item `$id` now; `$year` false leaves the key out.
     *
     * @param string         $md
     * @param int|null|false $year
     * @param string         $id
     */
    private function item( string $md, $year = false, string $id = '1' ): void {
        $this->plugin->items[ $id ] = [ 'due' => $md ] + ( false === $year ? [] : [ 'year' => $year ] );
    }

    /**
     * Now is `$time` (H:i) store time on `$day`.
     *
     * @param string $day
     * @param string $time
     */
    private function now_at( string $day, string $time = '08:00' ): void {
        list( $hour, $minute ) = array_map( 'intval', explode( ':', $time ) );
        $this->clock->now      = WallClock::at( wp_timezone(), $day, $hour, $minute );
        $this->runs->now       = gmdate( 'Y-m-d H:i:s', $this->clock->now );
    }

    private function follow(): DueFollow {
        return new DueFollow( $this->runs, $this->graphs, $this->queue, $this->clock, fn( string $step ) => $this->steps[ $step ] ?? null );
    }

    /**
     * Sweeps `$run_day` at 08:00 and works each run it starts; `$catch_up`: the day before's chain didn't finish.
     *
     * @param string $run_day
     * @param bool   $catch_up
     * @param bool   $work     False leaves the runs queued.
     * @return int[] The runs it started.
     */
    private function sweep( string $run_day, bool $catch_up = false, bool $work = true ): array {
        update_option( DueSweep::SWEPT . FakeDueItems::TRIGGER, DueTiming::shift( $run_day, $catch_up ? -2 : -1 ) );
        $this->now_at( $run_day );
        $before     = array_keys( $this->runs->runs );
        $dispatcher = new Dispatcher( $this->runs, $this->queue, $this->workflows, function () {}, fn() => null, fn() => [] );
        $sweep      = new DueSweep(
            $this->workflows,
            $this->clock,
            $dispatcher,
            fn( string $id ) => $this->steps[ $id ] ?? null,
            function ( int $at, string $hook, array $args ) {
                $this->jobs[] = [ $at, $hook, $args ];
            },
            $this->follow()
        );
        $this->jobs = [];
        $sweep->sweep();
        while ( $this->jobs ) {
            $job = array_shift( $this->jobs );
            if ( DueSweep::PAGE_HOOK === $job[1] ) {
                $sweep->page( ...$job[2] );
            }
        }
        $started = array_values( array_diff( array_keys( $this->runs->runs ), $before ) );
        foreach ( $work ? $started : [] as $id ) {
            $this->work( $id );
        }
        return $started;
    }

    /**
     * Works the run; a run that waits on its Wait waits from the fake clock.
     *
     * @param int $id
     */
    private function work( int $id ): ?string {
        $worker        = new Worker(
            $this->runs,
            $this->graphs,
            $this->queue,
            $this->workflows,
            fn() => $this->clock,
            fn( string $step ) => $this->steps[ $step ] ?? null,
            fn() => new RefResolver( [ 'customer' => fn() => new \stdClass() ] )
        );
        $this->working = $id;
        $status        = $worker->run( $id );
        $run           = $this->runs->find_run( $id );
        $wait          = $this->waits[ (int) $run['workflow_id'] ] ?? 0;
        if ( RunStore::STATUS_WAITING === $status && $wait && ! isset( $run['position']['retry'] ) && ! isset( $run['position']['check'] ) && RunStepStore::STATUS_WAITING === ( $this->runs->step( $id, 'w', 0 )['status'] ?? '' ) && empty( $run['pinned'] ) ) {
            // The Wait counts from the real time(): pinned to the fake clock once.
            $this->runs->runs[ $id ]['wait_until'] = gmdate( 'Y-m-d H:i:s', $this->clock->now + $wait * DAY_IN_SECONDS );
            $this->runs->runs[ $id ]['pinned']     = true;
        }
        return $status;
    }

    /**
     * The run's wait is over: now is its `wait_until`, and it works.
     *
     * @param int $id
     */
    private function wake( int $id ): ?string {
        $until            = (string) $this->runs->find_run( $id )['wait_until'];
        $this->clock->now = (int) strtotime( $until . ' UTC' );
        $this->runs->now  = $until;
        return $this->work( $id );
    }

    /**
     * The change job for item `$id`, at 08:00 on `$day`.
     *
     * @param string $day
     * @param string $id
     */
    private function job( string $day, string $id = '1' ): void {
        $this->now_at( $day );
        $runs = $this->runs;
        ( new DueChangeJob(
            $runs,
            $this->follow(),
            $this->clock,
            fn( string $step ) => $this->steps[ $step ] ?? null,
            function ( int $at, string $hook, array $args ) {
                $this->jobs[] = [ $at, $hook, $args ];
            },
            function ( array $run_ids, string $reason ) use ( $runs ): int {
                foreach ( $run_ids as $run_id ) {
                    $runs->save_run(
                        $run_id,
                        [
                            'status' => RunStore::STATUS_CANCELLED,
                            'error'  => $reason,
                        ]
                    );
                    $runs->close_steps( $run_id, RunStepStore::STATUS_CANCELLED, $reason );
                }
                return count( $run_ids );
            }
        ) )->run( FakeDueItems::TRIGGER, [ $id ], 0, 0 );
    }

    /**
     * @param int $id
     */
    private function run_of( int $id ): array {
        return $this->runs->find_run( $id );
    }

    public function test_why_1_a_run_reads_its_own_years_occurrence_after_the_day(): void {
        $this->workflow( 'after', 5 );
        $this->item( '03-10' );

        $started = $this->sweep( '2027-03-15' );

        $this->assertCount( 1, $started );
        $this->assertSame( RunStore::STATUS_COMPLETED, $this->run_of( $started[0] )['status'] );
        $this->assertSame( [ [ $started[0], '2027-03-10', null ] ], $this->sent );
    }

    public function test_why_1_a_wait_past_its_day_still_acts(): void {
        $this->workflow( 'after', 5, 30 );
        $this->item( '03-10' );
        list( $id ) = $this->sweep( '2027-03-15' );
        $this->assertSame( RunStore::STATUS_WAITING, $this->run_of( $id )['status'] );

        $this->assertSame( RunStore::STATUS_COMPLETED, $this->wake( $id ) );
        $this->assertSame( [ [ $id, '2027-03-10', null ] ], $this->sent );
    }

    public function test_why_1_an_after_300_run_checked_the_next_year_reads_its_own_year(): void {
        $this->workflow( 'after', 300 );
        $this->item( '03-10' );

        $started = $this->sweep( '2028-01-04' );

        $this->assertCount( 1, $started );
        $this->assertSame( [ [ $started[0], '2027-03-10', null ] ], $this->sent );
    }

    public function test_why_2_an_item_edited_after_its_run_completed_starts_none_that_year(): void {
        $this->workflow( 'before', 3 );
        $this->item( '03-10' );
        $first = $this->sweep( '2027-03-07' );
        $this->assertSame( RunStore::STATUS_COMPLETED, $this->run_of( $first[0] )['status'] );

        $this->item( '03-20' );

        $this->assertSame( [], $this->sweep( '2027-03-17' ) );
        $this->assertCount( 1, $this->runs->claims, 'one claim for 2027' );
        $this->assertCount( 1, $this->sent );
    }

    public function test_why_3_last_years_waiting_run_is_not_moved_and_this_years_starts(): void {
        $this->workflow( 'on', 0, 365 );
        $this->item( '03-10' );
        list( $old ) = $this->sweep( '2027-03-10' );
        $this->assertSame( RunStore::STATUS_WAITING, $this->run_of( $old )['status'] );
        // 365 days end on 2028-03-09 (leap year): a Wait until or a held step waits past the next occurrence.
        $until                                  = '2028-03-20 07:00:00';
        $this->runs->runs[ $old ]['wait_until'] = $until;

        $started = $this->sweep( '2028-03-10' );

        $this->assertCount( 1, $started, 'one 2028 run' );
        $old_run = $this->run_of( $old );
        $this->assertSame( RunStore::STATUS_WAITING, $old_run['status'] );
        $this->assertSame( $until, $old_run['wait_until'], 'not moved' );
        $this->assertSame( '2027-03-10', $old_run['scope']['trigger']['due_date'] );
        $this->assertSame( '2027-03-10', $this->runs->links[ $old ][2] );
        $this->assertSame( '2028-03-10', $this->run_of( $started[0] )['scope']['trigger']['due_date'] );
        $this->assertSame( RunStore::STATUS_WAITING, $this->run_of( $started[0] )['status'] );
        $this->assertCount( 2, $this->runs->claims, 'one per year' );
    }

    /**
     * The claim key of item `$id` as `9|<key>`, for a year or a day.
     *
     * @param string $year_or_day
     * @param int    $workflow
     * @param string $id
     */
    private static function key( string $year_or_day, int $workflow = 9, string $id = '1' ): string {
        return $workflow . '|' . TriggerClaimStore::due_key( FakeDueItems::TRIGGER, $id, $year_or_day );
    }

    /** Workflow 9 "3 days before", Wait 1 day; item 1 on 03-10 (base year 2026) swept on 2027-03-07, waiting until 2027-03-08 08:00. */
    private function waiting_run(): int {
        $this->workflow( 'before', 3, 1 );
        $this->item( '03-10', 2026 );
        list( $id ) = $this->sweep( '2027-03-07' );
        $this->assertSame( self::gmt( '2027-03-08' ), $this->run_of( $id )['wait_until'] );
        return $id;
    }

    /**
     * Store time `Y-m-d H:i` as GMT `Y-m-d H:i:s`.
     *
     * @param string $day
     * @param int    $hour
     */
    private static function gmt( string $day, int $hour = 8 ): string {
        return gmdate( 'Y-m-d H:i:s', WallClock::at( new \DateTimeZone( 'Europe/Berlin' ), $day, $hour, 0 ) );
    }

    public function test_the_job_on_a_wait_follows_each_column_and_keeps_the_year_key(): void {
        $cases = [
            'gone'               => [ null, null, RunStore::STATUS_CANCELLED, 'Reward expiry is no longer due.', '2027-03-10', null ],
            'years below 1'      => [ '03-10', 2027, RunStore::STATUS_CANCELLED, 'Reward expiry is no longer due.', '2027-03-10', null ],
            'same'               => [ '03-10', 2026, RunStore::STATUS_WAITING, null, '2027-03-10', self::gmt( '2027-03-08' ) ],
            'earlier, ahead'     => [ '03-09', 2026, RunStore::STATUS_WAITING, null, '2027-03-09', self::gmt( '2027-03-07' ) ],
            'earlier, not ahead' => [ '03-06', 2026, RunStore::STATUS_CANCELLED, 'Reward expiry moved to a day already past.', '2027-03-10', null ],
            'later by 60'        => [ '05-09', 2026, RunStore::STATUS_WAITING, null, '2027-05-09', self::gmt( '2027-05-07' ) ],
        ];
        foreach ( $cases as $case => list( $md, $year, $status, $error, $due, $until ) ) {
            $this->setUp();
            $id = $this->waiting_run();
            if ( null === $md ) {
                unset( $this->plugin->items['1'] );
            } else {
                $this->item( $md, $year );
            }

            $this->job( '2027-03-07' );

            $run = $this->run_of( $id );
            $this->assertSame( $status, $run['status'], $case );
            $this->assertSame( $error, $run['error'], $case );
            $this->assertSame( $due, $run['scope']['trigger']['due_date'], $case );
            if ( $until ) {
                $this->assertSame( $until, $run['wait_until'], $case );
            }
            $this->assertSame( [ self::key( '2027' ) ], array_keys( $this->runs->claims ), "{$case}: the year key, kept" );
        }
    }

    public function test_the_job_on_a_hold_follows_each_column(): void {
        $cases = [
            'gone'               => [ null, RunStore::STATUS_CANCELLED, 'Reward expiry is no longer due.', null ],
            'same'               => [ '03-12', RunStore::STATUS_WAITING, null, self::gmt( '2027-03-10' ) ],
            'earlier, ahead'     => [ '03-11', RunStore::STATUS_WAITING, null, self::gmt( '2027-03-09' ) ],
            'earlier, not ahead' => [ '03-07', RunStore::STATUS_CANCELLED, 'Reward expiry moved to a day already past.', null ],
            'later'              => [ '03-20', RunStore::STATUS_WAITING, null, self::gmt( '2027-03-18' ) ],
        ];
        foreach ( $cases as $case => list( $md, $status, $error, $until ) ) {
            $this->setUp();
            $id = $this->waiting_run();
            $this->item( '03-12', 2026 );
            $this->assertSame( RunStore::STATUS_WAITING, $this->wake( $id ) );
            $this->assertTrue( $this->run_of( $id )['position']['retry']['hold'], 'held two days' );
            if ( null === $md ) {
                unset( $this->plugin->items['1'] );
            } else {
                $this->item( $md, 2026 );
            }

            $this->job( '2027-03-08' );

            $run = $this->run_of( $id );
            $this->assertSame( $status, $run['status'], $case );
            $this->assertSame( $error, $run['error'], $case );
            if ( $until ) {
                $this->assertSame( $until, $run['wait_until'], $case );
            }
            $this->assertSame( [ self::key( '2027' ) ], array_keys( $this->runs->claims ), $case );
        }
    }

    public function test_the_job_leaves_a_backoff_and_a_busy_run_to_their_check_and_ends_a_gone_backoff(): void {
        $this->workflow( 'before', 3, 1 );
        $this->item( '03-10' );
        list( $backoff )           = $this->sweep( '2027-03-07', false, false );
        $this->plugin->find_throws = new \RuntimeException( 'API down' );
        $this->assertSame( RunStore::STATUS_WAITING, $this->work( $backoff ) );
        $this->plugin->find_throws = null;
        $this->item( '05-09' );

        $this->job( '2027-03-07' );
        $this->assertSame( '2027-03-10', $this->run_of( $backoff )['scope']['trigger']['due_date'], 'left' );
        $this->assertSame( 1, $this->run_of( $backoff )['position']['check'] );

        unset( $this->plugin->items['1'] );
        $this->job( '2027-03-07' );
        $this->assertSame( RunStore::STATUS_CANCELLED, $this->run_of( $backoff )['status'] );

        $this->setUp();
        $this->workflow( 'before', 3, 1 );
        $this->item( '03-10' );
        list( $queued ) = $this->sweep( '2027-03-07', false, false );
        $this->item( '03-12' );
        $this->job( '2027-03-07' );
        $this->assertSame( RunStore::STATUS_QUEUED, $this->run_of( $queued )['status'] );
        $this->assertSame( [ [ $this->clock->now + 60, DueChangeJob::HOOK, [ FakeDueItems::TRIGGER, [ '1' ], 0, 1 ] ] ], $this->jobs, 'back after a minute' );

        $this->jobs = [];
        unset( $this->plugin->items['1'] );
        $this->job( '2027-03-07' );
        $this->assertSame( RunStore::STATUS_QUEUED, $this->run_of( $queued )['status'], 'gone: left to its check' );
        $this->assertSame( [], $this->jobs );
    }

    public function test_the_sweep_moves_a_waiting_run_of_the_same_year_by_60_days_and_starts_none(): void {
        $this->workflow( 'before', 3, 365 );
        $this->item( '03-10' );
        list( $id ) = $this->sweep( '2027-03-07' );
        $until      = $this->run_of( $id )['wait_until'];
        $this->item( '05-09' );

        $this->assertSame( [], $this->sweep( '2027-05-06' ) );

        $run = $this->run_of( $id );
        $this->assertSame( RunStore::STATUS_WAITING, $run['status'], 'moved, not ended as far' );
        $this->assertSame( gmdate( 'Y-m-d H:i:s', DueMove::shifted( (int) strtotime( $until . ' UTC' ), 60 ) ), $run['wait_until'] );
        $this->assertSame( '2027-05-09', $run['scope']['trigger']['due_date'] );
        $this->assertSame( '2027-05-09', $this->runs->links[ $id ][2] );
        $this->assertSame( [ self::key( '2027' ) ], array_keys( $this->runs->claims ) );
        $this->assertSame( '2029-01-02', $this->runs->expires[ self::key( '2027' ) ], 'the claim row as it was' );
    }

    public function test_the_sweep_leaves_a_same_date_or_busy_run_and_claims_nothing(): void {
        $this->workflow( 'before', 3, 1 );
        $this->item( '03-10' );
        list( $id ) = $this->sweep( '2027-03-07' );
        $this->assertSame( [], $this->sweep( '2027-03-07' ), 'same year, same date' );

        $this->setUp();
        $this->workflow( 'before', 3, 1 );
        $this->item( '03-10' );
        list( $id ) = $this->sweep( '2027-03-07', false, false );
        $this->item( '03-12' );
        $this->assertSame( [], $this->sweep( '2027-03-09' ), 'queued, moved' );
        $this->assertSame( RunStore::STATUS_QUEUED, $this->run_of( $id )['status'] );
        $this->assertSame( '2027-03-10', $this->run_of( $id )['scope']['trigger']['due_date'] );
        $this->assertCount( 1, $this->runs->claims );
    }

    public function test_the_start_check_without_step_rows_follows_each_column(): void {
        $cases = [
            'gone'                    => [ null, '2027-03-07', RunStore::STATUS_CANCELLED, 'Reward expiry is no longer due.', [] ],
            'same'                    => [ '03-10', '2027-03-07', RunStore::STATUS_COMPLETED, null, [ '2027-03-10' ] ],
            'same, past'              => [ '03-10', '2027-03-11', RunStore::STATUS_CANCELLED, 'Reward expiry is already past.', [] ],
            'earlier, ahead'          => [ '03-09', '2027-03-07', RunStore::STATUS_COMPLETED, null, [ '2027-03-09' ] ],
            'earlier, not ahead'      => [ '03-06', '2027-03-07', RunStore::STATUS_CANCELLED, 'Reward expiry moved to a day already past.', [] ],
            'later, fire day to come' => [ '03-20', '2027-03-07', RunStore::STATUS_CANCELLED, 'Reward expiry moved to 2027-03-20.', [] ],
            'later, fire day today'   => [ '03-11', '2027-03-08', RunStore::STATUS_COMPLETED, null, [ '2027-03-11' ] ],
        ];
        foreach ( $cases as $case => list( $md, $day, $status, $error, $sent ) ) {
            $this->setUp();
            $this->workflow( 'before', 3 );
            $this->item( '03-10' );
            list( $id ) = $this->sweep( '2027-03-07', false, false );
            if ( null === $md ) {
                unset( $this->plugin->items['1'] );
            } else {
                $this->item( $md );
            }
            $this->now_at( $day );

            $this->assertSame( $status, $this->work( $id ), $case );
            $this->assertSame( $error, $this->run_of( $id )['error'], $case );
            $this->assertSame( $sent, array_column( $this->sent, 1 ), $case );
            $this->assertSame( $error ? [] : [ self::key( '2027' ) ], array_keys( $this->runs->claims ), "{$case}: an end with no step rows gives the year key back" );
        }
    }

    public function test_a_later_date_ended_at_the_start_is_started_by_the_sweep_of_its_new_fire_day(): void {
        $this->workflow( 'before', 3 );
        $this->item( '03-10' );
        list( $id ) = $this->sweep( '2027-03-07', false, false );
        $this->item( '03-20' );
        $this->assertSame( RunStore::STATUS_CANCELLED, $this->work( $id ) );

        $started = $this->sweep( '2027-03-17' );

        $this->assertCount( 1, $started );
        $this->assertSame( [ [ $started[0], '2027-03-20', null ] ], $this->sent );
        $this->assertSame( [ self::key( '2027' ) ], array_keys( $this->runs->claims ) );
    }

    public function test_the_start_check_with_step_rows_keeps_the_claim_and_leaves_a_move_to_the_action_check(): void {
        $cases = [
            'gone'               => [ null, RunStore::STATUS_CANCELLED, 'Reward expiry is no longer due.', null ],
            'same'               => [ '03-10', RunStore::STATUS_COMPLETED, null, null ],
            'later'              => [ '03-20', RunStore::STATUS_WAITING, null, self::gmt( '2027-03-17' ) ],
            'earlier, not ahead' => [ '03-06', RunStore::STATUS_CANCELLED, 'Reward expiry moved to a day already past.', null ],
        ];
        foreach ( $cases as $case => list( $md, $status, $error, $held ) ) {
            $this->setUp();
            $this->workflow( 'before', 3 );
            $this->item( '03-10' );
            list( $id ) = $this->sweep( '2027-03-07', false, false );
            // A recovered run: a step ran before it was queued again.
            $this->runs->finish_step( $this->runs->start_step( $id, 'x', 0, [] ), RunStepStore::STATUS_COMPLETED );
            if ( null === $md ) {
                unset( $this->plugin->items['1'] );
            } else {
                $this->item( $md );
            }

            $this->assertSame( $status, $this->work( $id ), $case );
            $this->assertSame( $error, $this->run_of( $id )['error'], $case );
            $this->assertSame( [ self::key( '2027' ) ], array_keys( $this->runs->claims ), "{$case}: kept" );
            if ( $held ) {
                $this->assertSame( $held, $this->run_of( $id )['wait_until'], 'held by the check before the action' );
                $this->assertTrue( $this->run_of( $id )['position']['retry']['hold'] );
            }
        }
    }

    public function test_the_check_before_an_action_follows_each_column_and_holds_60_days(): void {
        $cases = [
            'gone'               => [ null, RunStore::STATUS_CANCELLED, 'Reward expiry is no longer due.', [] ],
            'same'               => [ '03-10', RunStore::STATUS_COMPLETED, null, [ '2027-03-10' ] ],
            'earlier, ahead'     => [ '03-09', RunStore::STATUS_COMPLETED, null, [ '2027-03-09' ] ],
            'earlier, not ahead' => [ '03-07', RunStore::STATUS_CANCELLED, 'Reward expiry moved to a day already past.', [] ],
            'later by 60'        => [ '05-09', RunStore::STATUS_WAITING, null, [] ],
        ];
        foreach ( $cases as $case => list( $md, $status, $error, $sent ) ) {
            $this->setUp();
            $id = $this->waiting_run();
            if ( null === $md ) {
                unset( $this->plugin->items['1'] );
            } else {
                $this->item( $md, 2026 );
            }

            $this->assertSame( $status, $this->wake( $id ), $case );
            $this->assertSame( $error, $this->run_of( $id )['error'], $case );
            $this->assertSame( $sent, array_column( $this->sent, 1 ), $case );
            $this->assertSame( [ self::key( '2027' ) ], array_keys( $this->runs->claims ), $case );
        }
        $this->assertSame( self::gmt( '2027-05-07' ), $this->run_of( $id )['wait_until'], 'held 60 days, not ended' );
        $this->assertTrue( $this->run_of( $id )['position']['retry']['hold'] );
        $this->assertSame( RunStore::STATUS_COMPLETED, $this->wake( $id ) );
        $this->assertSame( [ [ $id, '2027-05-09', 1 ] ], $this->sent );
    }

    public function test_the_years_fact_is_set_from_the_base_year_and_empty_without_one(): void {
        $this->workflow( 'on', 0 );
        $this->item( '03-10', 2020 );
        $this->item( '03-10', false, '2' );

        $started = $this->sweep( '2027-03-10' );

        $this->assertSame( [ [ $started[0], '2027-03-10', 7 ], [ $started[1], '2027-03-10', null ] ], $this->sent );
    }

    public function test_claims_expire_on_2_january_two_years_on_for_each_timing(): void {
        foreach ( [ [ 'before', 3, '2027-03-07' ], [ 'on', 0, '2027-03-10' ], [ 'after', 5, '2027-03-15' ] ] as list( $when, $days, $fire ) ) {
            $this->setUp();
            $this->workflow( $when, $days );
            $this->item( '03-10' );
            $this->sweep( $fire );
            $this->assertSame( [ self::key( '2027' ) => '2029-01-02' ], $this->runs->expires, $when );
        }
    }

    public function test_a_december_fire_day_claims_the_next_years_january_occurrence(): void {
        $this->workflow( 'before', 3 );
        $this->item( '01-02' );

        $started = $this->sweep( '2027-12-30' );

        $this->assertSame( [ '01-02', '01-02' ], [ $this->plugin->lists[0]['from'], $this->plugin->lists[0]['to'] ] );
        $this->assertSame( [ [ $started[0], '2028-01-02', null ] ], $this->sent );
        $this->assertSame( [ self::key( '2028' ) => '2030-01-02' ], $this->runs->expires );
    }

    public function test_the_new_year_catch_up_reads_each_day_in_its_own_year(): void {
        $this->workflow( 'after', 1, 0, 9 );
        $this->workflow( 'before', 3, 0, 10 );
        $this->workflow( 'on', 0, 0, 11 );
        $this->item( '12-30', false, '1' );
        $this->item( '01-03', false, '2' );
        $this->item( '12-31', false, '3' );

        $this->sweep( '2028-01-01', true );

        $started = [];
        foreach ( $this->runs->runs as $run ) {
            $started[] = [ (int) $run['workflow_id'], $run['scope']['trigger']['due_item'], $run['scope']['trigger']['due_date'] ];
        }
        $this->assertSame( [ [ 9, '1', '2027-12-30' ], [ 9, '3', '2027-12-31' ], [ 10, '2', '2028-01-03' ] ], $started, 'on: 2027-12-31 is past, not read for it' );
        $this->assertArrayHasKey( self::key( '2027', 9, '1' ), $this->runs->claims );
        $this->assertArrayHasKey( self::key( '2028', 10, '2' ), $this->runs->claims );
    }

    public function test_before_365_across_a_leap_day_fires_each_occurrence_once(): void {
        $this->workflow( 'before', 365 );
        $this->item( '03-10' );

        $this->assertSame( [], $this->sweep( '2027-03-10' ), 'its due day is 2028-03-09' );
        $first  = $this->sweep( '2027-03-11' );
        $second = $this->sweep( '2028-03-10' );

        $this->assertSame( [ [ $first[0], '2028-03-10', null ], [ $second[0], '2029-03-10', null ] ], $this->sent );
    }

    public function test_after_365_across_a_leap_day_outlives_its_catch_up(): void {
        $this->workflow( 'after', 365 );
        $this->item( '12-31' );

        $started = $this->sweep( '2028-12-30' );
        $this->assertSame( [ [ $started[0], '2027-12-31', null ] ], $this->sent );
        $this->assertSame( [ self::key( '2027' ) => '2029-01-02' ], $this->runs->expires );

        $this->assertSame( [], $this->sweep( '2028-12-31', true ), 'the catch-up finds the claim' );
    }

    public function test_29_february_in_a_common_year_runs_on_the_28th(): void {
        $this->workflow( 'on', 0 );
        $this->item( '02-28', false, '1' );
        $this->item( '02-29', false, '2' );

        $started = $this->sweep( '2027-02-28' );

        $this->assertSame( [ [ $started[0], '2027-02-28', null ], [ $started[1], '2027-02-28', null ] ], $this->sent, 'the start check resolves 02-29 to the same 28th' );
    }

    public function test_before_365_of_a_leap_day_fires_on_1_march(): void {
        $this->workflow( 'before', 365 );
        $this->item( '02-29' );

        $started = $this->sweep( '2027-03-01' );

        $this->assertSame( [ [ $started[0], '2028-02-29', null ] ], $this->sent );
    }

    public function test_a_date_trigger_turned_yearly_keeps_its_runs_date_key_until_it_moves(): void {
        $this->steps[ FakeDueItems::TRIGGER ] = $this->plugin->trigger();
        $this->workflow( 'before', 3, 1 );
        $this->item( '2027-03-10' );
        list( $same ) = $this->sweep( '2027-03-07' );
        $this->item( '2027-03-10', false, '2' );
        $this->assertSame( [ self::key( '2027-03-10' ) ], array_keys( $this->runs->claims ) );

        $this->steps[ FakeDueItems::TRIGGER ] = $this->plugin->trigger( 'yearly' );
        $this->item( '03-10' );
        $this->assertSame( RunStore::STATUS_COMPLETED, $this->wake( $same ) );
        $this->assertSame( [ self::key( '2027-03-10' ) ], array_keys( $this->runs->claims ), 'the same date: its date key' );

        $this->setUp();
        $this->steps[ FakeDueItems::TRIGGER ] = $this->plugin->trigger();
        $this->workflow( 'before', 3, 1 );
        $this->item( '2027-03-10' );
        list( $moved )                        = $this->sweep( '2027-03-07' );
        $this->steps[ FakeDueItems::TRIGGER ] = $this->plugin->trigger( 'yearly' );
        $this->item( '03-12' );
        $this->job( '2027-03-07' );
        $this->assertSame( '2027-03-12', $this->run_of( $moved )['scope']['trigger']['due_date'] );
        $this->assertSame( [ self::key( '2027' ) ], array_keys( $this->runs->claims ), 're-keyed to the year' );
        $this->assertSame( [], $this->sweep( '2027-03-09' ), 'the sweep matches it by year' );
    }

    public function test_a_yearly_trigger_turned_date_compares_dates_as_before(): void {
        $this->workflow( 'before', 3, 1 );
        $this->item( '03-10' );
        list( $id ) = $this->sweep( '2027-03-07' );

        $this->steps[ FakeDueItems::TRIGGER ] = $this->plugin->trigger();
        $this->item( '2027-03-10' );
        $this->job( '2027-03-07' );
        $this->assertSame( [ self::key( '2027' ) ], array_keys( $this->runs->claims ), 'same date: nothing' );

        $this->item( '2027-03-12' );
        $this->job( '2027-03-07' );
        $this->assertSame( '2027-03-12', $this->run_of( $id )['scope']['trigger']['due_date'] );
        $this->assertSame( [ self::key( '2027-03-12' ) ], array_keys( $this->runs->claims ) );
    }
}
