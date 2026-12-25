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
use YayMatik\Workflow\Core\Runtime\Dispatcher;
use YayMatik\Workflow\Core\Runtime\DueChangeJob;
use YayMatik\Workflow\Core\Runtime\DueFollow;
use YayMatik\Workflow\Core\Runtime\DueTiming;
use YayMatik\Workflow\Core\Runtime\Executor;
use YayMatik\Workflow\Core\Runtime\GraphSource;
use YayMatik\Workflow\Core\Runtime\Worker;
use YayMatik\Workflow\Core\Storage\RunStepStore;
use YayMatik\Workflow\Core\Storage\RunStore;
use YayMatik\Workflow\Core\Storage\TriggerClaimStore;

/** A waiting due run follows its item: from a reported change (the job) or the sweep; a busy run is looked at again, a gone item ends. */
final class DueFollowTest extends TestCase {

    /** 2027-03-07 07:00 UTC, 08:00 in Berlin: the sweep of items due 2027-03-10, "3 days before". */
    private const NOW = 1804402800;

    /** @var FakeDueItems */
    private $plugin;

    /** @var array */
    private $steps;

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

    protected function setUp(): void {
        $GLOBALS['yaymatik_test_options'] = [
            'timezone_string'     => 'Europe/Berlin',
            'yaymatik_db_version' => '21',
        ];
        $GLOBALS['wpdb']                  = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress here.
        $this->plugin                     = new FakeDueItems();
        $this->plugin->items['1']         = [ 'due' => '2027-03-10' ];
        $this->steps                      = [
            FakeDueItems::TRIGGER => $this->plugin->trigger(),
            'wait'                => new Wait(),
            'act'                 => new FakeStep( 'act' ),
        ];
        $this->clock                      = new FakeClock();
        $this->clock->now                 = self::NOW;
        $this->runs                       = new FakeRunRepository();
        $this->runs->now                  = '2027-03-07 07:00:00';
        $this->queue                      = new FakeQueue();
        $this->queue->dedupe              = true;
        $this->workflows                  = new FakeWorkflows();
        $this->graphs                     = new FakeGraphSource();
        $this->workflow( 'before', 3 );
    }

    protected function tearDown(): void {
        unset( $GLOBALS['yaymatik_test_options'] );
        $GLOBALS['wpdb'] = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the bootstrap's empty one.
    }

    /**
     * Workflow 9, live as version 3: the trigger, a 1-day Wait `w`, then `a`.
     *
     * @param string $when
     * @param int    $days
     */
    private function workflow( string $when, int $days ): void {
        $graph                         = [
            'nodes' => [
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
                [
                    'id'   => 'w',
                    'kind' => 'action',
                    'data' => [
                        'block'  => 'wait',
                        'config' => [
                            'delay' => [
                                'value' => 1,
                                'unit'  => 'days',
                            ],
                        ],
                    ],
                ],
                [
                    'id'   => 'a',
                    'kind' => 'action',
                    'data' => [
                        'block'  => 'act',
                        'config' => [],
                    ],
                ],
            ],
            'edges' => [
                [
                    'source'       => 't',
                    'target'       => 'w',
                    'sourceHandle' => null,
                ],
                [
                    'source'       => 'w',
                    'target'       => 'a',
                    'sourceHandle' => null,
                ],
            ],
        ];
        $this->workflows->workflows[9] = [
            'id'          => '9',
            'status'      => 'active',
            'activatedAt' => '2027-03-01T10:00:00+00:00',
            'graph'       => $graph,
        ];
        $this->workflows->versions[9]  = 3;
        $this->graphs->graphs[3]       = $graph;
    }

    private function follow(): DueFollow {
        return new DueFollow( $this->runs, $this->graphs, $this->queue, $this->clock, fn( string $step ) => $this->steps[ $step ] ?? null );
    }

    /**
     * The run today's sweep starts for item `$item_id` due on `$day`, waiting on its 1-day Wait until 2027-03-08 08:00 Berlin.
     *
     * @param string $day
     * @param string $item_id
     */
    private function waiting_run( string $day = '2027-03-10', string $item_id = '1' ): int {
        $this->plugin->items[ $item_id ]['due'] = $day;
        $item                                   = [
            'id'   => $item_id,
            'due'  => $day,
            'day'  => $day,
            'at'   => null,
            'args' => $this->steps[ FakeDueItems::TRIGGER ]->args( [ 'user_id' => 5 ] ),
        ];
        $dispatcher                             = new Dispatcher( $this->runs, $this->queue, $this->workflows, function () {}, fn() => null, fn() => [] );
        $dispatcher->due( $this->steps[ FakeDueItems::TRIGGER ], [ $item ], $day, '2027-03-07', false, self::NOW, $this->follow() );
        $dispatcher->flush();
        $id     = max( array_keys( $this->runs->runs ) );
        $worker = new Worker(
            $this->runs,
            $this->graphs,
            $this->queue,
            $this->workflows,
            fn() => $this->clock,
            fn( string $step ) => $this->steps[ $step ] ?? null,
            fn() => new RefResolver( [ 'customer' => fn() => new \stdClass() ] )
        );
        $this->assertSame( RunStore::STATUS_WAITING, $worker->run( $id ) );
        // The Wait counts from the real time(): the test pins it to the fake clock.
        $this->runs->runs[ $id ]['wait_until'] = gmdate( 'Y-m-d H:i:s', self::NOW + DAY_IN_SECONDS );
        $this->queue->jobs                     = [];
        return $id;
    }

    /**
     * @param string[] $ids
     * @param int      $find_tries
     * @param int      $busy_tries
     */
    private function job( array $ids = [ '1' ], int $find_tries = 0, int $busy_tries = 0 ): void {
        $runs = $this->runs;
        $job  = new DueChangeJob(
            $runs,
            $this->follow(),
            $this->clock,
            fn( string $step ) => $this->steps[ $step ] ?? null,
            function ( int $at, string $hook, array $args ) {
                $this->jobs[] = [ $at, $hook, $args ];
            },
            function ( array $run_ids, string $reason ) use ( $runs ): int {
                foreach ( $run_ids as $id ) {
                    $runs->save_run(
                        $id,
                        [
                            'status' => RunStore::STATUS_CANCELLED,
                            'error'  => $reason,
                        ]
                    );
                    $runs->close_steps( $id, RunStepStore::STATUS_CANCELLED, $reason );
                }
                return count( $run_ids );
            }
        );
        $job->run( FakeDueItems::TRIGGER, $ids, $find_tries, $busy_tries );
    }

    /**
     * @param string $day
     */
    private static function key( string $day = '2027-03-10' ): string {
        return '9|' . TriggerClaimStore::due_key( FakeDueItems::TRIGGER, '1', $day );
    }

    /**
     * @param int $id
     */
    private function run_of( int $id ): array {
        return $this->runs->find_run( $id );
    }

    public function test_a_later_date_moves_the_wait_by_its_days_at_the_same_time(): void {
        $id                              = $this->waiting_run();
        $this->plugin->items['1']['due'] = '2027-03-12';

        $this->job();

        $run = $this->run_of( $id );
        $this->assertSame( RunStore::STATUS_WAITING, $run['status'] );
        $this->assertSame( gmdate( 'Y-m-d H:i:s', self::NOW + 3 * DAY_IN_SECONDS ), $run['wait_until'] );
        $this->assertSame( [ [ $id, self::NOW + 3 * DAY_IN_SECONDS ] ], $this->queue->reschedules );
        $this->assertSame( '2027-03-12', $run['scope']['trigger']['due_date'] );
        $this->assertSame( [ self::key( '2027-03-12' ) ], array_keys( $this->runs->claims ) );
        $this->assertSame( '2027-03-12', $this->runs->links[ $id ][2] );
        $this->assertSame( [], $this->jobs );
    }

    public function test_an_earlier_date_still_ahead_moves_the_wait_back_and_never_before_now(): void {
        $id                              = $this->waiting_run();
        $this->plugin->items['1']['due'] = '2027-03-09';
        $this->job();
        $this->assertSame( gmdate( 'Y-m-d H:i:s', self::NOW ), $this->run_of( $id )['wait_until'], 'one day back is now' );

        $this->plugin->items['1']['due'] = '2027-03-08';
        $this->job();
        $this->assertSame( gmdate( 'Y-m-d H:i:s', self::NOW ), $this->run_of( $id )['wait_until'], 'already past: now' );
        $this->assertSame( '2027-03-08', $this->run_of( $id )['scope']['trigger']['due_date'] );
    }

    public function test_an_earlier_date_already_past_ends_the_run_keeping_its_claim(): void {
        $id                              = $this->waiting_run();
        $this->plugin->items['1']['due'] = '2027-03-06';

        $this->job();

        $this->assertSame( RunStore::STATUS_CANCELLED, $this->run_of( $id )['status'] );
        $this->assertSame( 'Reward expiry moved to a day already past.', $this->run_of( $id )['error'] );
        $this->assertSame( [ self::key() ], array_keys( $this->runs->claims ) );
        $this->assertSame( [], $this->queue->reschedules );
    }

    /** @return array[] */
    public function far_dates(): array {
        return [
            'far later'          => [ 'before', '2027-03-10', '2027-04-20' ],
            '9999-12-31, before' => [ 'before', '2027-03-10', '9999-12-31' ],
            '9999-12-31, after'  => [ 'after', '2027-03-04', '9999-12-31' ],
        ];
    }

    /**
     * @dataProvider far_dates
     * @param string $when
     * @param string $day
     * @param string $to
     */
    public function test_a_date_moved_far_ends_the_run_for_its_sweep_to_start_again( string $when, string $day, string $to ): void {
        $this->workflow( $when, 3 );
        $id                              = $this->waiting_run( $day );
        $this->plugin->items['1']['due'] = $to;

        $this->job();

        $this->assertSame( RunStore::STATUS_CANCELLED, $this->run_of( $id )['status'] );
        $this->assertSame( "Reward expiry moved to {$to}.", $this->run_of( $id )['error'] );
        $this->assertSame( [ self::key( $day ) ], array_keys( $this->runs->claims ), 'a run with step rows keeps its claim' );
        $this->assertSame( RunStepStore::STATUS_CANCELLED, $this->runs->step( $id, 'w', 0 )['status'] );
    }

    public function test_a_hold_moves_by_the_new_days_and_its_row_stays(): void {
        $id                                  = $this->waiting_run();
        $row                                 = (int) $this->runs->step( $id, 'w', 0 )['id'];
        $this->runs->runs[ $id ]['position'] = [
            'retry' => [
                'row'  => $row,
                'hold' => true,
            ],
        ] + (array) $this->runs->runs[ $id ]['position'];
        $output                              = $this->runs->step( $id, 'w', 0 )['output'];
        $this->plugin->items['1']['due']     = '2027-03-15';

        $this->job();

        $this->assertSame( gmdate( 'Y-m-d H:i:s', self::NOW + 6 * DAY_IN_SECONDS ), $this->run_of( $id )['wait_until'] );
        $this->assertTrue( $this->run_of( $id )['position']['retry']['hold'] );
        $this->assertSame( $output, $this->runs->step( $id, 'w', 0 )['output'] );
    }

    public function test_a_run_in_a_backoff_is_left_to_its_next_check(): void {
        $id                                  = $this->waiting_run();
        $this->runs->runs[ $id ]['position'] = [ 'check' => 1 ] + (array) $this->runs->runs[ $id ]['position'];
        $this->plugin->items['1']['due']     = '2027-03-12';

        $this->job();

        $this->assertSame( '2027-03-10', $this->run_of( $id )['scope']['trigger']['due_date'] );
        $this->assertSame( [], $this->queue->reschedules );
        $this->assertSame( [], $this->jobs );
    }

    public function test_a_gone_item_ends_its_waiting_runs_at_once_keeping_their_claim(): void {
        $id = $this->waiting_run();
        unset( $this->plugin->items['1'] );

        $this->job();

        $this->assertSame( RunStore::STATUS_CANCELLED, $this->run_of( $id )['status'] );
        $this->assertSame( 'Reward expiry is no longer due.', $this->run_of( $id )['error'] );
        $this->assertSame( [ self::key() ], array_keys( $this->runs->claims ) );
    }

    public function test_a_busy_run_is_looked_at_again_after_a_minute_five_times(): void {
        $id                                = $this->waiting_run();
        $this->runs->runs[ $id ]['status'] = RunStore::STATUS_RUNNING;
        $this->plugin->items['1']['due']   = '2027-03-12';

        $this->job();
        $this->assertSame( [ [ self::NOW + 60, DueChangeJob::HOOK, [ FakeDueItems::TRIGGER, [ '1' ], 0, 1 ] ] ], $this->jobs );

        $this->jobs = [];
        $this->job( [ '1' ], 0, 5 );
        $this->assertSame( [], $this->jobs, 'dropped after the fifth look' );

        $this->runs->runs[ $id ]['status'] = RunStore::STATUS_WAITING;
        $this->job( [ '1' ], 0, 4 );
        $this->assertSame( '2027-03-12', $this->run_of( $id )['scope']['trigger']['due_date'], 'a run that went back into its Wait is moved' );
    }

    public function test_an_item_no_run_follows_is_never_read(): void {
        $this->job( [ '1', '2' ] );

        $this->assertSame( [], $this->plugin->finds );
        $this->assertSame( 1, $this->runs->live_lookups, 'one query for the job' );
    }

    public function test_a_find_that_fails_comes_back_after_2_5_and_15_minutes_then_is_dropped(): void {
        $this->waiting_run();
        $this->plugin->find_throws = new \RuntimeException( 'API down' );

        foreach ( Executor::UNAVAILABLE_BACKOFF as $tries => $delay ) {
            $this->jobs = [];
            $this->job( [ '1' ], $tries );
            $this->assertSame( [ [ self::NOW + $delay, DueChangeJob::HOOK, [ FakeDueItems::TRIGGER, [ '1' ], $tries + 1, 0 ] ] ], $this->jobs );
        }
        $this->jobs = [];
        $this->job( [ '1' ], 3 );
        $this->assertSame( [], $this->jobs );
    }

    public function test_a_run_that_left_its_wait_before_the_lock_is_looked_at_again(): void {
        $id                              = $this->waiting_run();
        $this->plugin->items['1']['due'] = '2027-03-12';
        $runs                            = $this->runs;
        $plugin                          = $this->plugin;
        $plugin->find                    = function ( string $item_id ) use ( $plugin, $runs, $id ) {
            $runs->runs[ $id ]['status'] = RunStore::STATUS_RUNNING;
            $plugin->find                = null;
            return $plugin->find( $item_id );
        };

        $this->job();

        $this->assertSame( '2027-03-10', $this->run_of( $id )['scope']['trigger']['due_date'] );
        $this->assertSame( DueChangeJob::HOOK, $this->jobs[0][1] );
        $this->assertSame( 1, $this->jobs[0][2][3], 'as a busy run' );
    }

    public function test_a_run_moved_by_the_sweep_before_the_lock_reads_same_and_ends_nothing(): void {
        $id                              = $this->waiting_run();
        $this->plugin->items['1']['due'] = '2027-03-12';
        $this->job();
        $reschedules = $this->queue->reschedules;

        $this->job();

        $this->assertSame( $reschedules, $this->queue->reschedules, 'two jobs for one item: one move' );
        $this->assertSame( RunStore::STATUS_WAITING, $this->run_of( $id )['status'] );
    }

    public function test_a_run_gone_into_a_backoff_before_the_lock_is_left(): void {
        $id                              = $this->waiting_run();
        $this->plugin->items['1']['due'] = '2027-03-12';
        $runs                            = $this->runs;
        $plugin                          = $this->plugin;
        $plugin->find                    = function ( string $item_id ) use ( $plugin, $runs, $id ) {
            $runs->runs[ $id ]['position'] = [ 'check' => 1 ] + (array) $runs->runs[ $id ]['position'];
            $plugin->find                  = null;
            return $plugin->find( $item_id );
        };

        $this->job();

        $this->assertSame( '2027-03-10', $this->run_of( $id )['scope']['trigger']['due_date'] );
        $this->assertSame( [], $this->jobs );
    }

    public function test_a_date_this_workflow_already_handled_ends_the_run_keeping_its_key(): void {
        $id = $this->waiting_run();
        $this->runs->claim_subject( 9, TriggerClaimStore::due_key( FakeDueItems::TRIGGER, '1', '2027-03-12' ) );
        $this->plugin->items['1']['due'] = '2027-03-12';

        $this->job();

        $this->assertSame( 'Reward expiry moved to a date this workflow already handled.', $this->run_of( $id )['error'] );
        $this->assertEqualsCanonicalizing( [ self::key(), self::key( '2027-03-12' ) ], array_keys( $this->runs->claims ) );
    }

    public function test_a_failed_move_comes_back_on_the_find_backoff(): void {
        $id                              = $this->waiting_run();
        $this->plugin->items['1']['due'] = '2027-03-12';
        $this->runs->move_fails          = 1;

        $this->job();

        $this->assertSame( '2027-03-10', $this->run_of( $id )['scope']['trigger']['due_date'] );
        $this->assertSame( [ [ self::NOW + Executor::UNAVAILABLE_BACKOFF[0], DueChangeJob::HOOK, [ FakeDueItems::TRIGGER, [ '1' ], 1, 0 ] ] ], $this->jobs );
    }

    public function test_a_throw_while_one_item_moves_puts_it_on_the_backoff_and_the_rest_still_run(): void {
        $this->waiting_run();
        $this->waiting_run( '2027-03-10', '2' );
        $this->plugin->items['1']['due'] = '2027-03-12';
        $this->plugin->items['2']['due'] = '2027-03-12';
        $graphs                          = $this->graphs;
        $this->graphs                    = new class( $graphs ) implements GraphSource {
            /** @var FakeGraphSource */
            private $from;

            /** @var int */
            private $reads = 0;

            /**
             * @param FakeGraphSource $from
             */
            public function __construct( FakeGraphSource $from ) {
                $this->from = $from;
            }

            public function graph( int $version_id ): ?array {
                if ( 1 === ++$this->reads ) {
                    throw new \RuntimeException( 'graph broke' );
                }
                return $this->from->graph( $version_id );
            }
        };

        $this->job( [ '1', '2' ] );

        $this->assertSame( [ [ self::NOW + Executor::UNAVAILABLE_BACKOFF[0], DueChangeJob::HOOK, [ FakeDueItems::TRIGGER, [ '1' ], 1, 0 ] ] ], $this->jobs );
        $this->assertSame( '2027-03-12', $this->run_of( 2 )['scope']['trigger']['due_date'] );
    }

    public function test_an_item_with_a_busy_run_and_a_failed_move_is_queued_once_on_the_backoff(): void {
        $first                                = $this->waiting_run();
        $this->runs->runs[ $first ]['status'] = RunStore::STATUS_FAILED;
        $this->runs->claims                   = [];
        $busy                                 = $this->waiting_run();
        $this->runs->runs[ $first ]['status'] = RunStore::STATUS_WAITING;
        $this->runs->runs[ $busy ]['status']  = RunStore::STATUS_RUNNING;
        $this->plugin->items['1']['due']      = '2027-03-12';
        $this->runs->move_fails               = 1;

        $this->job();

        $this->assertSame( [ [ self::NOW + Executor::UNAVAILABLE_BACKOFF[0], DueChangeJob::HOOK, [ FakeDueItems::TRIGGER, [ '1' ], 1, 0 ] ] ], $this->jobs );
    }

    public function test_out_of_time_the_rest_goes_to_a_new_job(): void {
        $this->waiting_run();
        $this->waiting_run( '2027-03-10', '2' );
        $this->plugin->items['1']['due'] = '2027-03-12';
        $this->plugin->items['2']['due'] = '2027-03-12';
        $this->clock->tick               = 10.0;
        $this->plugin->finds             = [];

        $this->job( [ '1', '2' ] );

        $this->assertSame( [ [ self::NOW, DueChangeJob::HOOK, [ FakeDueItems::TRIGGER, [ '2' ], 0, 0 ] ] ], $this->jobs );
        $this->assertSame( [ '1' ], $this->plugin->finds );
    }

    public function test_two_live_runs_of_one_item_both_move_and_the_second_on_a_held_key_ends_keeping_its_own(): void {
        $first                                = $this->waiting_run();
        $this->runs->runs[ $first ]['status'] = RunStore::STATUS_FAILED;
        $this->runs->claims                   = [];
        $second                               = $this->waiting_run();
        $this->runs->runs[ $first ]['status'] = RunStore::STATUS_WAITING;
        $this->plugin->items['1']['due']      = '2027-03-12';

        $this->job();

        $ended = array_values( array_filter( [ $first, $second ], fn( int $id ) => RunStore::STATUS_CANCELLED === $this->run_of( $id )['status'] ) );
        $this->assertCount( 1, $ended, 'one moves, the other reaches a held key' );
        $this->assertSame( 'Reward expiry moved to a date this workflow already handled.', $this->run_of( $ended[0] )['error'] );
        $this->assertContains( self::key( '2027-03-12' ), array_keys( $this->runs->claims ) );
    }

    /**
     * Today's sweep at `$run_day` 08:00 Berlin, over item 1 due on `$day`; the Dispatcher's counts.
     *
     * @param string $day
     * @param string $run_day
     */
    private function sweep( string $day, string $run_day ): ?array {
        $this->clock->now = DueTiming::sweep_time( $run_day );
        $item             = [
            'id'   => '1',
            'due'  => $day,
            'day'  => $day,
            'at'   => null,
            'args' => $this->steps[ FakeDueItems::TRIGGER ]->args( [ 'user_id' => 5 ] ),
        ];
        $dispatcher       = new Dispatcher( $this->runs, $this->queue, $this->workflows, function () {}, fn() => null, fn() => [] );
        $counts           = $dispatcher->due( $this->steps[ FakeDueItems::TRIGGER ], [ $item ], $day, $run_day, false, $this->clock->now, $this->follow() );
        $dispatcher->flush();
        return $counts;
    }

    public function test_the_sweep_moves_a_waiting_run_to_the_date_it_lists_and_starts_none(): void {
        $id                              = $this->waiting_run();
        $this->plugin->items['1']['due'] = '2027-03-12';
        $this->runs->live_lookups        = 0;

        $this->assertSame(
            [
                'started' => 0,
                'refused' => 0,
            ],
            $this->sweep( '2027-03-12', '2027-03-09' ),
            'moved, not started'
        );
        $this->assertCount( 1, $this->runs->runs );
        $this->assertSame( gmdate( 'Y-m-d H:i:s', self::NOW + 3 * DAY_IN_SECONDS ), $this->run_of( $id )['wait_until'] );
        $this->assertSame( [ self::key( '2027-03-12' ) ], array_keys( $this->runs->claims ) );
        $this->assertSame( 1, $this->runs->live_lookups, 'one lookup for the page' );
    }

    public function test_the_sweep_leaves_a_run_on_the_same_date_or_busy_and_claims_nothing(): void {
        $id = $this->waiting_run();
        $this->assertSame( 0, $this->sweep( '2027-03-10', '2027-03-07' )['started'] );

        $this->runs->runs[ $id ]['status'] = RunStore::STATUS_RUNNING;
        $this->assertSame( 0, array_sum( $this->sweep( '2027-03-12', '2027-03-09' ) ) );
        $this->assertSame( [ self::key() ], array_keys( $this->runs->claims ) );
        $this->assertCount( 1, $this->runs->runs );
    }

    public function test_the_sweep_ends_a_run_moved_far_and_starts_the_new_date_in_the_same_pass(): void {
        $id                              = $this->waiting_run();
        $this->plugin->items['1']['due'] = '2027-04-20';

        $counts = $this->sweep( '2027-04-20', '2027-04-17' );

        $this->assertSame( 1, $counts['started'] );
        $this->assertSame( 'Reward expiry moved to 2027-04-20.', $this->run_of( $id )['error'] );
        $this->assertCount( 2, $this->runs->runs );
        $this->assertEqualsCanonicalizing( [ self::key(), self::key( '2027-04-20' ) ], array_keys( $this->runs->claims ) );
    }

    public function test_the_sweep_starts_nothing_when_the_far_run_woke_first(): void {
        $id   = $this->waiting_run();
        $runs = new class() extends FakeRunRepository {
            public function move_due( int $run_id, string $expect, callable $build ): array {
                $this->runs[ $run_id ]['status'] = RunStore::STATUS_QUEUED;
                return parent::move_due( $run_id, $expect, $build );
            }
        };
        foreach ( [ 'runs', 'steps', 'claims', 'expires', 'links', 'now' ] as $field ) {
            $runs->$field = $this->runs->$field;
        }
        $this->runs = $runs;

        $this->assertSame( 0, array_sum( $this->sweep( '2027-04-20', '2027-04-17' ) ) );
        $this->assertSame( [ self::key() ], array_keys( $this->runs->claims ) );
        $this->assertSame( RunStore::STATUS_QUEUED, $this->run_of( $id )['status'] );
    }

    public function test_the_sweep_ends_a_run_moved_onto_a_held_key_and_starts_none(): void {
        $id = $this->waiting_run();
        $this->runs->claim_subject( 9, TriggerClaimStore::due_key( FakeDueItems::TRIGGER, '1', '2027-03-12' ) );

        $this->assertSame( 0, array_sum( $this->sweep( '2027-03-12', '2027-03-09' ) ) );
        $this->assertSame( 'Reward expiry moved to a date this workflow already handled.', $this->run_of( $id )['error'] );
        $this->assertCount( 1, $this->runs->runs );
    }

    public function test_the_sweep_claims_and_starts_nothing_after_a_failed_move_or_lookup(): void {
        $this->waiting_run();
        $this->runs->move_fails = 1;
        $this->assertSame( 0, array_sum( $this->sweep( '2027-03-12', '2027-03-09' ) ) );

        $this->runs->live_fails = true;
        $this->runs->claims     = [];
        $this->assertNull( $this->sweep( '2027-03-12', '2027-03-09' ) );
        $this->assertSame( [], $this->runs->claims );
        $this->assertCount( 1, $this->runs->runs );
    }
}
