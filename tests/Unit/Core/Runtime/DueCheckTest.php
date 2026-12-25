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
use YayMatik\Workflow\Core\Data\RefResolver;
use YayMatik\Workflow\Core\Runtime\Dispatcher;
use YayMatik\Workflow\Core\Runtime\DueCheck;
use YayMatik\Workflow\Core\Runtime\DueFollow;
use YayMatik\Workflow\Core\Runtime\DueTiming;
use YayMatik\Workflow\Core\Runtime\Replay;
use YayMatik\Workflow\Core\Runtime\RunPresenter;
use YayMatik\Workflow\Core\Runtime\Worker;
use YayMatik\Workflow\Core\Storage\DueRunStore;
use YayMatik\Workflow\Core\Storage\RunStepStore;
use YayMatik\Workflow\Core\Storage\RunStore;
use YayMatik\Workflow\Core\Storage\TriggerClaimStore;

/** A due run's start: `find` says whether its item is still due, and the run goes on, follows the new date, waits or ends. */
final class DueCheckTest extends TestCase {

    /** Sunday 2027-03-07 08:00 in Berlin (CET). */
    private const NOW = 1804402800;

    /** @var FakeDueItems */
    private $plugin;

    /** @var array Step id => step. */
    private $steps = [];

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

    /** @var Dispatcher */
    private $dispatcher;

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
            'act'                 => new FakeStep( 'act' ),
        ];
        $this->clock                      = new FakeClock();
        $this->clock->now                 = self::NOW;
        $this->runs                       = new FakeRunRepository();
        $this->runs->now                  = '2027-03-07 07:00:00';
        $this->queue                      = new FakeQueue();
        $this->workflows                  = new FakeWorkflows();
        $this->graphs                     = new FakeGraphSource();
        $this->workflow(
            [
                'when' => 'before',
                'days' => 3,
            ]
        );
        $this->dispatcher = new Dispatcher( $this->runs, $this->queue, $this->workflows, function () {}, fn() => null, fn() => [] );
    }

    protected function tearDown(): void {
        unset( $GLOBALS['yaymatik_test_options'] );
        $GLOBALS['wpdb'] = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the bootstrap's empty one.
    }

    /**
     * Workflow 9, live as version 3: the trigger with `$due`, then `act`.
     *
     * @param array $due
     */
    private function workflow( array $due ): void {
        $graph                         = [
            'nodes' => [
                [
                    'id'   => 't',
                    'kind' => 'trigger',
                    'data' => [
                        'block'  => FakeDueItems::TRIGGER,
                        'config' => [],
                        'due'    => $due,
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

    /**
     * The run the sweep starts for item 1 due on `$day`, fired today or, catching up, yesterday.
     *
     * @param string $day
     * @param bool   $catch_up
     */
    private function sweep_run( string $day = '2027-03-10', bool $catch_up = false ): int {
        $this->plugin->items['1']['due'] = $day;
        $item                            = [
            'id'   => '1',
            'due'  => $day,
            'day'  => $day,
            'at'   => null,
            'args' => $this->steps[ FakeDueItems::TRIGGER ]->args(
                [
                    'user_id' => 5,
                    'points'  => 100,
                ]
            ),
        ];
        $this->dispatcher->due( $this->steps[ FakeDueItems::TRIGGER ], [ $item ], $day, '2027-03-07', $catch_up, self::NOW, $this->follow() );
        $this->dispatcher->flush();
        $this->assertCount( 1, $this->runs->runs );
        return 1;
    }

    private function follow(): DueFollow {
        return new DueFollow( $this->runs, $this->graphs, $this->queue, $this->clock, fn( string $step ) => $this->steps[ $step ] ?? null );
    }

    /**
     * @param int $id
     */
    private function work( int $id ): ?string {
        $worker = new Worker(
            $this->runs,
            $this->graphs,
            $this->queue,
            $this->workflows,
            fn() => $this->clock,
            fn( string $step ) => $this->steps[ $step ] ?? null,
            fn() => new RefResolver( [ 'customer' => fn() => new \stdClass() ] )
        );
        return $worker->run( $id );
    }

    /**
     * @param string $day
     */
    private static function key( string $day = '2027-03-10' ): string {
        return '9|' . TriggerClaimStore::due_key( FakeDueItems::TRIGGER, '1', $day );
    }

    /**
     * The wait is over.
     *
     * @param int $id
     */
    private function wake( int $id ): void {
        $until            = (string) $this->runs->find_run( $id )['wait_until'];
        $this->clock->now = (int) strtotime( $until . ' UTC' );
        $this->runs->now  = $until;
    }

    public function test_the_same_date_goes_on_with_the_facts_read_now(): void {
        $id                                 = $this->sweep_run();
        $this->plugin->items['1']['points'] = 250;

        $this->assertSame( RunStore::STATUS_COMPLETED, $this->work( $id ) );
        $this->assertSame( [ '1' ], $this->plugin->finds );
        $this->assertSame( 250, $this->runs->find_run( $id )['scope']['trigger']['points'] );
        $this->assertSame( [ 'a' ], array_column( $this->runs->steps( $id ), 'step_id' ) );
        $this->assertArrayHasKey( self::key(), $this->runs->claims );
    }

    public function test_a_gone_item_ends_the_run_and_frees_its_claim(): void {
        $id = $this->sweep_run();
        unset( $this->plugin->items['1'] );

        $this->assertSame( RunStore::STATUS_CANCELLED, $this->work( $id ) );
        $this->assertSame( 'Reward expiry is no longer due.', $this->runs->find_run( $id )['error'] );
        $this->assertSame( [], $this->runs->claims );
        $this->assertSame( [], $this->runs->steps( $id ) );
    }

    public function test_a_later_date_whose_day_is_still_to_come_is_left_to_its_sweep(): void {
        $id                              = $this->sweep_run();
        $this->plugin->items['1']['due'] = '2027-03-20';

        $this->assertSame( RunStore::STATUS_CANCELLED, $this->work( $id ) );
        $this->assertSame( 'Reward expiry moved to 2027-03-20.', $this->runs->find_run( $id )['error'] );
        $this->assertSame( [], $this->runs->claims );
    }

    public function test_an_earlier_date_still_ahead_moves_the_claim_and_goes_on(): void {
        $id                              = $this->sweep_run();
        $this->plugin->items['1']['due'] = '2027-03-09';

        $this->assertSame( RunStore::STATUS_COMPLETED, $this->work( $id ) );
        $this->assertSame( [ self::key( '2027-03-09' ) ], array_keys( $this->runs->claims ) );
        $this->assertSame( '2027-03-11', $this->runs->expires[ self::key( '2027-03-09' ) ] );
        $trigger = $this->runs->find_run( $id )['scope']['trigger'];
        $this->assertSame( '2027-03-09', $trigger['due_date'] );
        $this->assertSame( substr( self::key( '2027-03-09' ), 2 ), $trigger[ DueTiming::CLAIM_KEY ] );
    }

    public function test_a_late_run_whose_later_date_fires_today_follows_it(): void {
        $id                              = $this->sweep_run( '2027-03-09', true );
        $this->plugin->items['1']['due'] = '2027-03-10';

        $this->assertSame( RunStore::STATUS_COMPLETED, $this->work( $id ) );
        $this->assertSame( [ self::key() ], array_keys( $this->runs->claims ) );
    }

    public function test_a_date_moved_into_the_past_ends_the_run(): void {
        $id                              = $this->sweep_run();
        $this->plugin->items['1']['due'] = '2027-03-06';

        $this->assertSame( RunStore::STATUS_CANCELLED, $this->work( $id ) );
        $this->assertSame( 'Reward expiry moved to a day already past.', $this->runs->find_run( $id )['error'] );
        $this->assertSame( [], $this->runs->claims );
    }

    public function test_a_run_that_starts_after_its_unmoved_date_ends_and_frees_its_claim(): void {
        $id               = $this->sweep_run();
        $this->clock->now = self::NOW + 5 * DAY_IN_SECONDS;

        $this->assertSame( RunStore::STATUS_CANCELLED, $this->work( $id ) );
        $this->assertSame( 'Reward expiry is already past.', $this->runs->find_run( $id )['error'] );
        $this->assertSame( [], $this->runs->steps( $id ), 'nothing acted' );
        $this->assertSame( [], $this->runs->claims );
    }

    public function test_an_after_run_that_starts_late_still_goes_on(): void {
        $this->workflow(
            [
                'when' => 'after',
                'days' => 1,
            ]
        );
        $this->plugin->items['1']['due'] = '2027-03-06';
        $item                            = [
            'id'   => '1',
            'due'  => '2027-03-06',
            'day'  => '2027-03-06',
            'at'   => null,
            'args' => $this->steps[ FakeDueItems::TRIGGER ]->args( [ 'user_id' => 5 ] ),
        ];
        $this->dispatcher->due( $this->steps[ FakeDueItems::TRIGGER ], [ $item ], '2027-03-06', '2027-03-07', false, self::NOW, $this->follow() );
        $this->dispatcher->flush();
        $this->clock->now = self::NOW + 5 * DAY_IN_SECONDS;

        $this->assertSame( RunStore::STATUS_COMPLETED, $this->work( 1 ) );
    }

    public function test_a_new_date_this_workflow_already_handled_ends_the_run(): void {
        $id = $this->sweep_run();
        $this->runs->claim_subject( 9, TriggerClaimStore::due_key( FakeDueItems::TRIGGER, '1', '2027-03-09' ) );
        $this->plugin->items['1']['due'] = '2027-03-09';

        $this->assertSame( RunStore::STATUS_CANCELLED, $this->work( $id ) );
        $this->assertSame( 'Reward expiry moved to a date this workflow already handled.', $this->runs->find_run( $id )['error'] );
        $this->assertSame( [ self::key( '2027-03-09' ) ], array_keys( $this->runs->claims ) );
    }

    /**
     * Recovered after a crash: `a` ran, the queue wasn't saved, and a second action `b` follows it.
     *
     * @param int $id
     */
    private function first_step_ran( int $id ): void {
        $graph                   = $this->graphs->graphs[3];
        $graph['nodes'][]        = [
            'id'   => 'b',
            'kind' => 'action',
            'data' => [
                'block'  => 'act',
                'config' => [],
            ],
        ];
        $graph['edges'][]        = [
            'source'       => 'a',
            'target'       => 'b',
            'sourceHandle' => null,
        ];
        $this->graphs->graphs[3] = $graph;
        $this->runs->finish_step( $this->runs->start_step( $id, 'a', 0, [] ), RunStepStore::STATUS_COMPLETED );
    }

    public function test_a_run_with_step_rows_goes_on_and_its_next_action_check_moves_it(): void {
        $id = $this->sweep_run();
        $this->first_step_ran( $id );
        $this->plugin->items['1']['due'] = '2027-03-09';

        $this->assertSame( RunStore::STATUS_COMPLETED, $this->work( $id ) );
        $this->assertSame( [ self::key( '2027-03-09' ) ], array_keys( $this->runs->claims ) );
        $this->assertSame( '2027-03-09', $this->runs->links[ $id ][2] );
        $this->assertSame( '2027-03-09', $this->runs->find_run( $id )['scope']['trigger']['due_date'] );
        $this->assertSame( [ 'a', 'b' ], array_column( $this->runs->steps( $id ), 'step_id' ) );
    }

    public function test_a_moved_run_with_step_rows_is_held_and_the_sweep_starts_no_second_run(): void {
        $id = $this->sweep_run();
        $this->first_step_ran( $id );
        $this->plugin->items['1']['due'] = '2027-03-20';

        $this->assertSame( RunStore::STATUS_WAITING, $this->work( $id ) );
        $this->assertSame( gmdate( 'Y-m-d H:i:s', self::NOW + 10 * DAY_IN_SECONDS ), $this->runs->find_run( $id )['wait_until'] );
        $this->assertSame( [ 'b' ], $this->runs->find_run( $id )['position']['queue'], 'held on its first slice, the queue starts at the held step' );
        $this->assertSame( [ self::key( '2027-03-20' ) ], array_keys( $this->runs->claims ) );
        $this->assertSame( '2027-03-20', $this->runs->links[ $id ][2] );

        $item = [
            'id'   => '1',
            'due'  => '2027-03-10',
            'day'  => '2027-03-10',
            'at'   => null,
            'args' => [ 'user_id' => 5 ],
        ];
        $this->dispatcher->due( $this->steps[ FakeDueItems::TRIGGER ], [ $item ], '2027-03-10', '2027-03-07', false, self::NOW, $this->follow() );
        $this->assertCount( 1, $this->runs->runs, 'the old date starts none: the live run is found' );

        $item['due'] = '2027-03-20';
        $item['day'] = '2027-03-20';
        $this->dispatcher->due( $this->steps[ FakeDueItems::TRIGGER ], [ $item ], '2027-03-20', '2027-03-17', false, self::NOW + 10 * 86400, $this->follow() );
        $this->assertCount( 1, $this->runs->runs, 'the held run has the new date' );
    }

    /**
     * @dataProvider before_and_after
     * @param string $when
     * @param string $day
     */
    public function test_a_date_moved_to_the_last_day_before_an_action_ends_row_and_run_keeping_the_claim( string $when, string $day ): void {
        $this->workflow(
            [
                'when' => $when,
                'days' => 3,
            ]
        );
        $id = $this->sweep_run( $day );
        $this->first_step_ran( $id );
        $this->plugin->items['1']['due'] = '9999-12-31';

        $this->assertSame( RunStore::STATUS_CANCELLED, $this->work( $id ) );
        $this->assertSame( 'Reward expiry moved to 9999-12-31.', $this->runs->find_run( $id )['error'] );
        $this->assertSame( [ self::key( $day ) ], array_keys( $this->runs->claims ) );
        $this->assertSame( RunStepStore::STATUS_CANCELLED, $this->runs->step( $id, 'b', 0 )['status'] );
    }

    public function test_an_earlier_date_already_past_before_an_action_ends_row_and_run(): void {
        $id = $this->sweep_run();
        $this->first_step_ran( $id );
        $this->plugin->items['1']['due'] = '2027-03-06';

        $this->assertSame( RunStore::STATUS_CANCELLED, $this->work( $id ) );
        $this->assertSame( 'Reward expiry moved to a day already past.', $this->runs->find_run( $id )['error'] );
        $this->assertSame( RunStepStore::STATUS_CANCELLED, $this->runs->step( $id, 'b', 0 )['status'] );
        $this->assertSame( [ self::key() ], array_keys( $this->runs->claims ) );
    }

    public function test_a_date_this_workflow_already_handled_ends_row_and_run_keeping_both_keys(): void {
        $id = $this->sweep_run();
        $this->first_step_ran( $id );
        $this->runs->claim_subject( 9, TriggerClaimStore::due_key( FakeDueItems::TRIGGER, '1', '2027-03-09' ) );
        $this->plugin->items['1']['due'] = '2027-03-09';

        $this->assertSame( RunStore::STATUS_CANCELLED, $this->work( $id ) );
        $this->assertSame( 'Reward expiry moved to a date this workflow already handled.', $this->runs->find_run( $id )['error'] );
        $this->assertSame( RunStepStore::STATUS_CANCELLED, $this->runs->step( $id, 'b', 0 )['status'] );
        $this->assertEqualsCanonicalizing( [ self::key(), self::key( '2027-03-09' ) ], array_keys( $this->runs->claims ) );
    }

    public function test_a_run_ended_by_something_else_before_the_move_locks_it_acts_on_nothing(): void {
        $id = $this->sweep_run();
        $this->first_step_ran( $id );
        $this->plugin->items['1']['due'] = '2027-03-09';
        $runs                            = $this->runs;
        $plugin                          = $this->plugin;
        $plugin->find                    = function ( string $item_id ) use ( $plugin, $runs, $id ) {
            $runs->runs[ $id ]['status'] = RunStore::STATUS_CANCELLED;
            $plugin->find                = null;
            return $plugin->find( $item_id );
        };

        $this->assertSame( RunStore::STATUS_CANCELLED, $this->work( $id ) );
        $this->assertSame( 0, $this->steps['act']->runs, 'b never ran' );
        $this->assertSame( RunStepStore::STATUS_CANCELLED, $this->runs->step( $id, 'b', 0 )['status'], 'the row it started is closed, never run' );
        $this->assertSame( [ self::key() ], array_keys( $this->runs->claims ) );
    }

    public function test_a_gone_item_ends_a_run_with_step_rows_keeping_its_claim(): void {
        $id = $this->sweep_run();
        $this->first_step_ran( $id );
        unset( $this->plugin->items['1'] );

        $this->assertSame( RunStore::STATUS_CANCELLED, $this->work( $id ) );
        $this->assertSame( 'Reward expiry is no longer due.', $this->runs->find_run( $id )['error'] );
        $this->assertSame( [ self::key() ], array_keys( $this->runs->claims ) );
    }

    public function test_a_find_that_fails_waits_2_5_and_15_minutes_then_fails_the_run(): void {
        $id                        = $this->sweep_run();
        $this->plugin->find_throws = new \RuntimeException( 'API down' );

        foreach ( [
            1 => 120,
            2 => 300,
            3 => 900,
        ] as $check => $delay ) {
            $now = $this->clock->now;
            $this->assertSame( RunStore::STATUS_WAITING, $this->work( $id ) );
            $run = $this->runs->find_run( $id );
            $this->assertSame( [ 'check' => $check ], $run['position'] );
            $this->assertSame( 'Couldn’t check Reward expiry: API down', $run['error'] );
            $this->assertSame( [ $id, $now + $delay ], end( $this->queue->jobs ) );
            $this->wake( $id );
        }
        $detail = RunPresenter::detail( $this->runs->find_run( $id ), [], $this->graphs->graph( 3 ), fn() => [] );
        $this->assertSame( 'waiting', $detail['status'] );
        $this->assertSame( [], $detail['steps'], 'a start check wait has no step to show' );

        $this->assertSame( RunStore::STATUS_FAILED, $this->work( $id ) );
        $this->assertSame( [], $this->runs->steps( $id ), 'nothing acted' );
        $this->assertSame( [ self::key() ], array_keys( $this->runs->claims ), 'a failed run keeps its claim, as one replayed needs it' );
    }

    public function test_a_find_that_comes_back_goes_on_from_the_start(): void {
        $id                        = $this->sweep_run();
        $this->plugin->find_throws = new \RuntimeException( 'API down' );
        $this->work( $id );
        $this->plugin->find_throws = null;
        $this->wake( $id );

        $this->assertSame( RunStore::STATUS_COMPLETED, $this->work( $id ) );
        $this->assertSame( [ 'a' ], array_column( $this->runs->steps( $id ), 'step_id' ) );
    }

    public function test_a_replays_marker_outlives_a_start_check_wait(): void {
        $id     = $this->sweep_run();
        $marker = [
            'row'    => 7,
            'replay' => true,
        ];
        $this->runs->save_run( $id, [ 'position' => [ 'retry' => $marker ] ] );
        $this->plugin->find_throws = new \RuntimeException( 'API down' );
        $this->work( $id );
        $this->assertSame(
            [
                'check' => 1,
                'retry' => $marker,
            ],
            $this->runs->find_run( $id )['position']
        );

        $this->plugin->find_throws = null;
        $this->wake( $id );
        $run   = $this->runs->find_run( $id );
        $check = new DueCheck( $this->runs, $this->graphs, $this->queue, $this->clock, fn( string $step ) => $this->steps[ $step ] ?? null );
        $this->assertNull( $check->start( $run ) );
        $this->assertSame( [ 'retry' => $marker ], $this->runs->find_run( $id )['position'] );
        $this->assertNull( $this->runs->find_run( $id )['error'] );
    }

    public function test_a_failed_move_keeps_the_old_claim_and_waits(): void {
        $id                              = $this->sweep_run();
        $this->plugin->items['1']['due'] = '2027-03-09';
        $this->runs->move_fails          = 1;

        $this->assertSame( RunStore::STATUS_WAITING, $this->work( $id ) );
        $this->assertSame( [ self::key() ], array_keys( $this->runs->claims ) );
        $this->assertSame( '2027-03-10', $this->runs->find_run( $id )['scope']['trigger']['due_date'] );

        $this->wake( $id );
        $this->assertSame( RunStore::STATUS_COMPLETED, $this->work( $id ) );
        $this->assertSame( [ self::key( '2027-03-09' ) ], array_keys( $this->runs->claims ) );
    }

    public function test_a_failed_move_leaves_the_runs_scope_in_memory_on_the_old_date(): void {
        $id                              = $this->sweep_run();
        $this->plugin->items['1']['due'] = '2027-03-09';
        $this->runs->move_fails          = 1;
        $run                             = $this->runs->find_run( $id );
        $run['status']                   = RunStore::STATUS_RUNNING;
        $check                           = new DueCheck( $this->runs, $this->graphs, $this->queue, $this->clock, fn( string $step ) => $this->steps[ $step ] ?? null );

        $this->assertSame( RunStore::STATUS_WAITING, $check->start( $run ) );
        $this->assertSame( '2027-03-10', $run['scope']['trigger']['due_date'] );
        $this->assertSame( substr( self::key(), 2 ), $run['scope']['trigger'][ DueTiming::CLAIM_KEY ] );
        $this->assertArrayNotHasKey( DueCheck::READ, $run );
        $this->assertSame( [ 'check' => 1 ], $this->runs->find_run( $id )['position'] );
    }

    /** @return array[] */
    public function before_and_after(): array {
        return [
            'before' => [ 'before', '2027-03-10' ],
            'after'  => [ 'after', '2027-03-04' ],
        ];
    }

    /**
     * @dataProvider before_and_after
     * @param string $when
     * @param string $day
     */
    public function test_a_date_moved_to_the_last_day_ends_the_run_and_frees_its_claim( string $when, string $day ): void {
        $this->workflow(
            [
                'when' => $when,
                'days' => 3,
            ]
        );
        $id                              = $this->sweep_run( $day );
        $this->plugin->items['1']['due'] = '9999-12-31';

        $this->assertSame( RunStore::STATUS_CANCELLED, $this->work( $id ) );
        $this->assertSame( 'Reward expiry moved to 9999-12-31.', $this->runs->find_run( $id )['error'] );
        $this->assertSame( [], $this->runs->claims );
    }

    public function test_a_moved_run_is_linked_to_its_new_day_and_one_with_no_link_gets_one(): void {
        $id                              = $this->sweep_run();
        $this->runs->links               = [];
        $this->plugin->items['1']['due'] = '2027-03-09';

        $this->work( $id );
        $this->assertSame( [ 9, DueRunStore::hash( FakeDueItems::TRIGGER, '1' ), '2027-03-09' ], $this->runs->links[ $id ] );

        $this->runs->links  = [];
        $id                 = $this->runs->create_run( [ 'scope' => $this->runs->find_run( $id )['scope'] ] + $this->runs->find_run( $id ) );
        $this->runs->claims = [];
        $this->work( $id );
        $this->assertSame( [ 9, DueRunStore::hash( FakeDueItems::TRIGGER, '1' ), '2027-03-09' ], $this->runs->links[ $id ] ?? null, 'the same date writes a missing link' );
    }

    public function test_a_scope_save_that_fails_after_the_new_claim_puts_both_back(): void {
        $id                              = $this->sweep_run();
        $this->plugin->items['1']['due'] = '2027-03-09';
        $runs                            = new class() extends FakeRunRepository {
            public function save_run( int $id, array $fields ): bool {
                return isset( $fields['scope'] ) ? false : parent::save_run( $id, $fields );
            }
        };
        $runs->runs                      = $this->runs->runs;
        $runs->claims                    = $this->runs->claims;
        $runs->now                       = $this->runs->now;
        $this->runs                      = $runs;

        $this->assertSame( RunStore::STATUS_WAITING, $this->work( $id ) );
        $this->assertSame( [ self::key() ], array_keys( $this->runs->claims ) );
    }

    public function test_a_test_run_and_a_plugin_turned_off_ask_nothing(): void {
        $id = $this->runs->create_run(
            [
                'workflow_id' => 9,
                'version_id'  => 3,
                'trigger_id'  => FakeDueItems::TRIGGER,
                'mode'        => RunStore::MODE_TEST,
                'scope'       => [ 'trigger' => [ DueTiming::ITEM => '1' ] ],
            ]
        );
        $this->work( $id );
        $this->assertSame( [], $this->plugin->finds );

        $id = $this->sweep_run_after( $id );
        unset( $this->steps[ FakeDueItems::TRIGGER ] );
        $this->work( $id );
        $this->assertSame( [], $this->plugin->finds );
    }

    /**
     * A sweep run beside the runs already there.
     *
     * @param int $last
     */
    private function sweep_run_after( int $last ): int {
        $item = [
            'id'   => '1',
            'due'  => '2027-03-10',
            'day'  => '2027-03-10',
            'at'   => null,
            'args' => [ 'user_id' => 5 ],
        ];
        $this->dispatcher->due( $this->steps[ FakeDueItems::TRIGGER ], [ $item ], '2027-03-10', '2027-03-07', false, self::NOW, $this->follow() );
        $this->dispatcher->flush();
        return $last + 1;
    }

    public function test_turning_off_before_the_start_frees_the_claim_only_without_step_rows(): void {
        $id = $this->sweep_run();
        $this->workflows->deactivate( 9 );
        $this->work( $id );
        $this->assertSame( [], $this->runs->claims );

        $this->workflows->workflows[9]['status'] = 'active';
        $this->plugin->items['1']['due']         = '2027-03-10';
        $id                                      = $this->sweep_run_after( $id );
        $this->runs->start_step( $id, 'a', 0, [] );
        $this->workflows->deactivate( 9 );
        $this->work( $id );
        $this->assertSame( [ self::key() ], array_keys( $this->runs->claims ) );
    }

    public function test_a_replay_starts_the_check_waits_over(): void {
        $id                        = $this->sweep_run();
        $this->plugin->find_throws = new \RuntimeException( 'API down' );
        for ( $i = 0; $i < 4; $i++ ) {
            $this->work( $id );
            if ( RunStore::STATUS_WAITING === $this->runs->find_run( $id )['status'] ) {
                $this->wake( $id );
            }
        }
        $this->assertSame( RunStore::STATUS_FAILED, $this->runs->find_run( $id )['status'] );
        $this->plugin->find_throws = null;

        $this->assertNull( ( new Replay( $this->runs, $this->graphs, $this->queue, $this->workflows ) )->run( $this->runs->find_run( $id ) ) );
        $this->assertNull( $this->runs->find_run( $id )['position'] );
        $this->assertSame( RunStore::STATUS_COMPLETED, $this->work( $id ) );
    }
}
