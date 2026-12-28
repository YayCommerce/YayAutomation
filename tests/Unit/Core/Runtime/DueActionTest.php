<?php
namespace YayMatik\Tests\Unit\Core\Runtime;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeClock;
use YayMatik\Tests\Support\FakeCouponWriter;
use YayMatik\Tests\Support\FakeDueItems;
use YayMatik\Tests\Support\FakeGraphSource;
use YayMatik\Tests\Support\FakeListContainer;
use YayMatik\Tests\Support\FakeQueue;
use YayMatik\Tests\Support\FakeRunRepository;
use YayMatik\Tests\Support\FakeStep;
use YayMatik\Tests\Support\FakeWorkflows;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Workflow\Actions\GenerateCoupon;
use YayMatik\Workflow\Actions\SetVariable;
use YayMatik\Workflow\Actions\Wait;
use YayMatik\Workflow\Core\Data\Ref;
use YayMatik\Workflow\Core\Data\RefResolver;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Runtime\Dispatcher;
use YayMatik\Workflow\Core\Runtime\DueFollow;
use YayMatik\Workflow\Core\Runtime\Replay;
use YayMatik\Workflow\Core\Runtime\Executor;
use YayMatik\Workflow\Core\Runtime\Cancellation;
use YayMatik\Workflow\Core\Runtime\DueTiming;
use YayMatik\Workflow\Core\Runtime\Worker;
use YayMatik\Workflow\Core\Steps\StepResult;
use YayMatik\Workflow\Core\Storage\RunStepStore;
use YayMatik\Workflow\Core\Storage\RunStore;
use YayMatik\Workflow\Core\Storage\TriggerClaimStore;
use YayMatik\Workflow\Extension\Health\StepIndex;

/** In a due run, each action with effects asks `find` first, on its own row: gone or moved ends the run before it acts. */
final class DueActionTest extends TestCase {

    /** Sunday 2027-03-07 08:00 in Berlin (CET). */
    private const NOW = 1804402800;

    /** @var FakeDueItems */
    private $plugin;

    /** @var array Step id => step. */
    private $steps = [];

    /** @var FakeCouponWriter */
    private $coupons;

    /** @var array[] `trigger.due_date` and `trigger.points` as each `mail` saw them. */
    private $mailed = [];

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

    protected function setUp(): void {
        $GLOBALS['yaymatik_test_options'] = [
            'timezone_string'     => 'Europe/Berlin',
            'yaymatik_db_version' => '21',
        ];
        $GLOBALS['wpdb']                  = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress here.
        self::reset_index();
        $this->plugin             = new FakeDueItems();
        $this->plugin->items['1'] = [ 'due' => '2027-03-10' ];
        $this->coupons            = new FakeCouponWriter();
        $this->mailed             = [];
        $this->steps              = [
            FakeDueItems::TRIGGER => $this->plugin->trigger(),
            'generate_coupon'     => new GenerateCoupon( $this->coupons, fn() => self::NOW, new \DateTimeZone( 'UTC' ) ),
            'wait'                => new Wait(),
            'set_variable'        => new SetVariable(),
            'list_of'             => new FakeListContainer(),
            'mail'                => new FakeStep(
                'mail',
                function ( Scope $scope ): StepResult {
                    $this->mailed[] = [ $scope->get( 'trigger.due_date' ), $scope->get( 'trigger.points' ) ];
                    return StepResult::ok();
                }
            ),
        ];
        $this->clock              = new FakeClock();
        $this->clock->now         = self::NOW;
        $this->runs               = new FakeRunRepository();
        $this->runs->now          = '2027-03-07 07:00:00';
        $this->queue              = new FakeQueue();
        $this->workflows          = new FakeWorkflows();
        $this->graphs             = new FakeGraphSource();
    }

    protected function tearDown(): void {
        unset( $GLOBALS['yaymatik_test_options'] );
        $GLOBALS['wpdb'] = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the bootstrap's empty one.
        self::reset_index();
    }

    private static function reset_index(): void {
        $stored = new \ReflectionProperty( StepIndex::class, 'stored' );
        $stored->setAccessible( true );
        $stored->setValue( null, null );
    }

    /**
     * Workflow 9, live as version 3, before 3 days: the trigger `t` then the nodes, chained in order unless `$edges` is given.
     * Nodes: id => [ block, config, parent? ].
     *
     * @param array      $nodes
     * @param array|null $edges [ source, target, handle? ].
     */
    private function workflow( array $nodes, ?array $edges = null ): void {
        $graph = [
            'nodes' => [
                [
                    'id'   => 't',
                    'kind' => 'trigger',
                    'data' => [
                        'block'  => FakeDueItems::TRIGGER,
                        'config' => [],
                        'due'    => [
                            'when' => 'before',
                            'days' => 3,
                        ],
                    ],
                ],
            ],
            'edges' => [],
        ];
        $above = 't';
        foreach ( $nodes as $id => $node ) {
            $graph['nodes'][] = [
                'id'   => $id,
                'kind' => 'action',
                'data' => [
                    'block'  => $node[0],
                    'config' => $node[1],
                ],
            ] + ( isset( $node[2] ) ? [ 'parentId' => $node[2] ] : [] );
            if ( null === $edges ) {
                $graph['edges'][] = [
                    'source'       => $above,
                    'target'       => $id,
                    'sourceHandle' => null,
                ];
            }
            $above = $id;
        }
        foreach ( (array) $edges as $edge ) {
            $graph['edges'][] = [
                'source'       => $edge[0],
                'target'       => $edge[1],
                'sourceHandle' => $edge[2] ?? null,
            ];
        }
        $this->workflows->workflows[9] = [
            'id'          => '9',
            'status'      => 'active',
            'activatedAt' => '2027-03-01T10:00:00+00:00',
            'graph'       => $graph,
        ];
        $this->workflows->versions[9]  = 3;
        $this->graphs->graphs[3]       = $graph;
    }

    private static function wait(): array {
        return [
            'wait',
            [
                'delay' => [
                    'value' => 1,
                    'unit'  => 'hours',
                ],
            ],
        ];
    }

    private static function coupon(): array {
        return [
            'generate_coupon',
            [
                'code_prefix'       => 'YM',
                'limit_to_customer' => false,
            ],
        ];
    }

    /** The run today's sweep starts for item 1. */
    private function sweep_run(): int {
        $dispatcher = new Dispatcher( $this->runs, $this->queue, $this->workflows, function () {}, fn() => null, fn() => [] );
        $item       = [
            'id'   => '1',
            'due'  => '2027-03-10',
            'day'  => '2027-03-10',
            'at'   => null,
            'args' => $this->steps[ FakeDueItems::TRIGGER ]->args(
                [
                    'user_id' => 5,
                    'points'  => 100,
                ]
            ),
        ];
        $dispatcher->due( $this->steps[ FakeDueItems::TRIGGER ], [ $item ], '2027-03-10', '2027-03-07', false, self::NOW, new DueFollow( $this->runs, $this->graphs, $this->queue, $this->clock, fn( string $step ) => $this->steps[ $step ] ?? null ) );
        $dispatcher->flush();
        return 1;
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
     * The wait is over.
     *
     * @param int $id
     */
    private function wake( int $id ): void {
        $until            = (string) $this->runs->find_run( $id )['wait_until'];
        $this->clock->now = (int) strtotime( $until . ' UTC' );
        $this->runs->now  = $until;
    }

    /**
     * `step_id` => status.
     *
     * @param int $id
     */
    private function rows( int $id ): array {
        return array_column( $this->runs->steps( $id ), 'status', 'step_id' );
    }

    public function test_a_gone_item_cancels_the_coupon_before_it_is_made_and_the_email_after_it(): void {
        $this->workflow(
            [
                'w' => self::wait(),
                'c' => self::coupon(),
                'm' => [ 'mail', [] ],
            ]
        );
        $id = $this->sweep_run();
        $this->assertSame( RunStore::STATUS_WAITING, $this->work( $id ) );
        unset( $this->plugin->items['1'] );
        $this->wake( $id );

        $this->assertSame( RunStore::STATUS_CANCELLED, $this->work( $id ) );
        $this->assertSame( 'Reward expiry is no longer due.', $this->runs->find_run( $id )['error'] );
        $this->assertSame(
            [
                'w' => RunStepStore::STATUS_COMPLETED,
                'c' => RunStepStore::STATUS_CANCELLED,
            ],
            $this->rows( $id )
        );
        $this->assertSame( [], $this->coupons->created );
        $this->assertSame( [], $this->mailed );
        $this->assertCount( 1, $this->runs->claims, 'a run with step rows keeps its claim' );
    }

    public function test_a_moved_item_holds_the_action_until_its_new_date(): void {
        $this->workflow(
            [
                'w' => self::wait(),
                'm' => [ 'mail', [] ],
            ]
        );
        $id = $this->sweep_run();
        $this->work( $id );
        $this->plugin->items['1']['due'] = '2027-03-12';
        $this->wake( $id );
        $woke = $this->clock->now;

        $this->assertSame( RunStore::STATUS_WAITING, $this->work( $id ) );
        $run = $this->runs->find_run( $id );
        $this->assertSame( gmdate( 'Y-m-d H:i:s', $woke + 2 * DAY_IN_SECONDS ), $run['wait_until'], 'two days later, same wall-clock time (no clock change)' );
        $this->assertSame( [ [ $id, $woke + 2 * DAY_IN_SECONDS ] ], $this->queue->reschedules );
        $row = $this->runs->step( $id, 'm', 0 );
        $this->assertSame( RunStepStore::STATUS_WAITING, $row['status'] );
        $this->assertSame(
            [
                'row'  => (int) $row['id'],
                'hold' => true,
            ],
            $run['position']['retry']
        );
        $this->assertSame( [ '9|' . TriggerClaimStore::due_key( FakeDueItems::TRIGGER, '1', '2027-03-12' ) ], array_keys( $this->runs->claims ) );
        $this->assertSame( '2027-03-12', $this->runs->links[ $id ][2] );
        $this->assertSame( '2027-03-12', $run['scope']['trigger']['due_date'] );
        $this->assertSame( [], $this->mailed );

        $this->wake( $id );
        $this->assertSame( RunStore::STATUS_COMPLETED, $this->work( $id ) );
        $this->assertSame( [ '2027-03-12' ], array_column( $this->mailed, 0 ), 'sent once, with the new date' );
        $this->assertSame( 1, (int) $this->runs->step( $id, 'm', 0 )['attempt'], 'the hold spent no try' );
    }

    /**
     * Workflow `w` (Wait) then `m` (mail, Retries 3) then `$more`; the run waits on `w`, its item moves to `$day`, and it wakes.
     *
     * @param string $day
     * @param array  $more
     */
    private function moved_after_the_wait( string $day, array $more = [] ): int {
        $this->workflow(
            [
                'w' => self::wait(),
                'm' => [ 'mail', [] ],
            ] + $more
        );
        foreach ( $this->graphs->graphs[3]['nodes'] as $i => $node ) {
            if ( 'm' === $node['id'] ) {
                $this->graphs->graphs[3]['nodes'][ $i ]['data']['retries'] = 3;
            }
        }
        $id = $this->sweep_run();
        $this->work( $id );
        $this->plugin->items['1']['due'] = $day;
        $this->wake( $id );
        return $id;
    }

    public function test_an_earlier_date_still_ahead_moves_before_the_action_and_the_steps_after_keep_it(): void {
        $id = $this->moved_after_the_wait( '2027-03-09', [ 'n' => [ 'mail', [] ] ] );

        $this->assertSame( RunStore::STATUS_COMPLETED, $this->work( $id ) );
        $this->assertSame( [ '2027-03-09', '2027-03-09' ], array_column( $this->mailed, 0 ) );
        $this->assertSame( '2027-03-09', $this->runs->find_run( $id )['scope']['trigger']['due_date'], 'the last save kept the move' );
        $this->assertSame( '2027-03-09', $this->runs->links[ $id ][2] );
        $this->assertSame( [ '9|' . TriggerClaimStore::due_key( FakeDueItems::TRIGGER, '1', '2027-03-09' ) ], array_keys( $this->runs->claims ) );
        $this->assertSame( [], $this->queue->reschedules, 'a running run is never rescheduled' );
    }

    public function test_a_hold_moved_again_holds_by_the_new_days(): void {
        $id = $this->moved_after_the_wait( '2027-03-12' );
        $this->work( $id );
        $this->plugin->items['1']['due'] = '2027-03-15';
        $this->wake( $id );
        $woke = $this->clock->now;

        $this->assertSame( RunStore::STATUS_WAITING, $this->work( $id ) );
        $this->assertSame( gmdate( 'Y-m-d H:i:s', $woke + 3 * DAY_IN_SECONDS ), $this->runs->find_run( $id )['wait_until'] );
        $this->assertSame( [ '9|' . TriggerClaimStore::due_key( FakeDueItems::TRIGGER, '1', '2027-03-15' ) ], array_keys( $this->runs->claims ) );
        $this->assertSame( 1, (int) $this->runs->step( $id, 'm', 0 )['attempt'] );
        $this->assertSame( [], $this->mailed );
    }

    public function test_a_hold_with_no_queue_fails_the_run_without_acting(): void {
        $id                     = $this->moved_after_the_wait( '2027-03-12' );
        $this->queue->available = false;

        $this->assertSame( RunStore::STATUS_FAILED, $this->work( $id ) );
        $this->assertSame( 'This run can\'t wait: Action Scheduler is not available.', $this->runs->find_run( $id )['error'] );
        $this->assertSame( RunStepStore::STATUS_FAILED, $this->rows( $id )['m'] );
        $this->assertSame( [], $this->mailed );
        $this->assertSame( [ '9|' . TriggerClaimStore::due_key( FakeDueItems::TRIGGER, '1', '2027-03-10' ) ], array_keys( $this->runs->claims ), 'nothing moved' );
    }

    public function test_a_workflow_turned_off_while_the_check_holds_cancels_the_run_and_keeps_its_claim(): void {
        $id        = $this->moved_after_the_wait( '2027-03-12' );
        $workflows = $this->workflows;
        $plugin    = $this->plugin;
        // Active while the slice starts the step, off by the time the hold is saved.
        $plugin->find = function ( string $item_id ) use ( $plugin, $workflows ) {
            $workflows->workflows[9]['status'] = 'inactive';
            $plugin->find                      = null;
            return $plugin->find( $item_id );
        };

        $this->assertSame( RunStore::STATUS_CANCELLED, $this->work( $id ) );
        $this->assertSame( Cancellation::turned_off(), $this->runs->find_run( $id )['error'] );
        $this->assertSame( RunStepStore::STATUS_CANCELLED, $this->rows( $id )['m'] );
        $this->assertSame( [], $this->queue->reschedules );
        $this->assertCount( 1, $this->runs->claims, 'a run with step rows keeps its claim' );
        $this->assertSame( [], $this->mailed );
    }

    public function test_a_failed_hold_keeps_the_old_date_and_checks_again_on_its_next_try(): void {
        $id                     = $this->moved_after_the_wait( '2027-03-12' );
        $woke                   = $this->clock->now;
        $this->runs->move_fails = 1;

        $this->assertSame( RunStore::STATUS_WAITING, $this->work( $id ) );
        $run = $this->runs->find_run( $id );
        $this->assertSame( gmdate( 'Y-m-d H:i:s', $woke + Executor::UNAVAILABLE_BACKOFF[0] ), $run['wait_until'] );
        $this->assertArrayNotHasKey( 'hold', $run['position']['retry'] );
        $this->assertSame( '2027-03-10', $run['scope']['trigger']['due_date'], 'the old date, in the saved scope too' );
        $this->assertSame( 'Couldn’t check Reward expiry: Its new date couldn’t be saved.', $this->runs->step( $id, 'm', 0 )['error'] );
        $this->assertSame( [ '9|' . TriggerClaimStore::due_key( FakeDueItems::TRIGGER, '1', '2027-03-10' ) ], array_keys( $this->runs->claims ) );

        $this->wake( $id );
        $this->assertSame( RunStore::STATUS_WAITING, $this->work( $id ) );
        $this->assertTrue( $this->runs->find_run( $id )['position']['retry']['hold'] );
        $this->assertSame( [], $this->mailed );
    }

    public function test_a_crash_before_the_hold_is_saved_never_acts_on_the_old_date(): void {
        $id = $this->moved_after_the_wait( '2027-03-12' );
        // The process died inside the check: the action's row is still `running`, the run on its old date.
        $this->runs->start_step( $id, 'm', 0, [] );

        $this->assertSame( RunStore::STATUS_FAILED, $this->work( $id ) );
        $this->assertSame( 'Interrupted.', $this->runs->step( $id, 'm', 0 )['error'] );
        $this->assertSame( [], $this->mailed );

        $this->assertNull( ( new Replay( $this->runs, $this->graphs, $this->queue, $this->workflows ) )->run( $this->runs->find_run( $id ) ) );
        $this->assertSame( RunStore::STATUS_WAITING, $this->work( $id ) );
        $this->assertTrue( $this->runs->find_run( $id )['position']['retry']['hold'] );
        $this->assertSame( [], $this->mailed );
    }

    public function test_a_date_moved_far_later_ends_row_and_run_and_keeps_the_claim(): void {
        $id = $this->moved_after_the_wait( '2027-04-20' );

        $this->assertSame( RunStore::STATUS_CANCELLED, $this->work( $id ) );
        $this->assertSame( 'Reward expiry moved to 2027-04-20.', $this->runs->find_run( $id )['error'] );
        $this->assertSame( RunStepStore::STATUS_CANCELLED, $this->rows( $id )['m'] );
        $this->assertSame( [ '9|' . TriggerClaimStore::due_key( FakeDueItems::TRIGGER, '1', '2027-03-10' ) ], array_keys( $this->runs->claims ) );
        $this->assertSame( [], $this->mailed );
    }

    public function test_an_email_after_a_wait_reads_the_facts_of_now(): void {
        $this->workflow(
            [
                'w' => self::wait(),
                'm' => [ 'mail', [] ],
            ]
        );
        $id = $this->sweep_run();
        $this->work( $id );
        $this->plugin->items['1']['points'] = 300;
        $this->wake( $id );

        $this->assertSame( RunStore::STATUS_COMPLETED, $this->work( $id ) );
        $this->assertSame( [ [ '2027-03-10', 300 ] ], $this->mailed );
    }

    public function test_steps_without_effects_ask_nothing_and_one_slice_asks_once(): void {
        $this->workflow(
            [
                'v'  => [
                    'set_variable',
                    [
                        'name'  => 'note',
                        'value' => 'x',
                    ],
                ],
                'w'  => self::wait(),
                'c'  => self::coupon(),
                'm'  => [ 'mail', [] ],
                'm2' => [ 'mail', [] ],
            ]
        );
        $id = $this->sweep_run();
        $this->work( $id );
        $this->assertSame( [ '1' ], $this->plugin->finds, 'only the start check' );

        $this->wake( $id );
        $this->assertSame( RunStore::STATUS_COMPLETED, $this->work( $id ) );
        $this->assertSame( [ '1', '1' ], $this->plugin->finds, 'one more for the new slice, for three actions' );
        $this->assertCount( 1, $this->coupons->created );
        $this->assertCount( 2, $this->mailed );
    }

    public function test_a_find_that_fails_waits_on_the_actions_row_then_the_retry_acts(): void {
        $this->workflow(
            [
                'w' => self::wait(),
                'c' => self::coupon(),
            ]
        );
        $id = $this->sweep_run();
        $this->work( $id );
        $this->wake( $id );
        $this->plugin->find_throws = new \RuntimeException( 'API down' );

        $now = $this->clock->now;
        $this->assertSame( RunStore::STATUS_WAITING, $this->work( $id ) );
        $run = $this->runs->find_run( $id );
        $this->assertSame( RunStepStore::STATUS_WAITING, $this->rows( $id )['c'] );
        $this->assertSame( gmdate( 'Y-m-d H:i:s', $now + 120 ), $run['wait_until'] );
        $this->assertSame( 'Couldn’t check Reward expiry: API down', $this->runs->step( $id, 'c', 0 )['error'] );
        $this->assertSame( [], $this->coupons->created );

        $this->plugin->find_throws = null;
        $this->wake( $id );
        $this->assertSame( RunStore::STATUS_COMPLETED, $this->work( $id ) );
        $this->assertCount( 1, $this->coupons->created );
    }

    public function test_a_find_that_keeps_failing_fails_the_run_without_acting(): void {
        $this->workflow(
            [
                'w' => self::wait(),
                'c' => self::coupon(),
            ]
        );
        $id = $this->sweep_run();
        $this->work( $id );
        $this->plugin->find_throws = new \RuntimeException( 'API down' );
        for ( $i = 0; $i < 4; $i++ ) {
            $this->wake( $id );
            $this->work( $id );
        }

        $this->assertSame( RunStore::STATUS_FAILED, $this->runs->find_run( $id )['status'] );
        $this->assertSame( [], $this->coupons->created );
    }

    public function test_an_action_inside_a_for_each_body_is_checked_on_its_pass(): void {
        $this->workflow(
            [
                'l' => [
                    'list_of',
                    [
                        'type' => 'customer',
                        'ids'  => [ 'user:7', 'user:8' ],
                    ],
                ],
                'w' => [ 'wait', self::wait()[1], 'l' ],
                'm' => [ 'mail', [], 'l' ],
            ],
            [ [ 't', 'l' ], [ 'l', 'w', 'body' ], [ 'w', 'm' ] ]
        );
        $id = $this->sweep_run();
        $this->work( $id );
        $this->wake( $id );
        $this->assertSame( RunStore::STATUS_WAITING, $this->work( $id ), 'first pass mailed, second waits' );
        $this->assertCount( 1, $this->mailed );

        unset( $this->plugin->items['1'] );
        $this->wake( $id );
        $this->assertSame( RunStore::STATUS_CANCELLED, $this->work( $id ) );
        $this->assertCount( 1, $this->mailed );
        $this->assertSame( RunStepStore::STATUS_CANCELLED, $this->runs->step( $id, 'm', 2 )['status'] );
    }

    public function test_a_test_run_asks_nothing(): void {
        $this->workflow( [ 'c' => self::coupon() ] );
        $id = $this->runs->create_run(
            [
                'workflow_id' => 9,
                'version_id'  => 3,
                'trigger_id'  => FakeDueItems::TRIGGER,
                'mode'        => RunStore::MODE_TEST,
                'scope'       => [
                    'trigger' => [
                        DueTiming::ITEM => '1',
                        'customer'      => ( new Ref( 'customer', 'user:5' ) )->to_json(),
                    ],
                ],
            ]
        );
        $this->work( $id );

        $this->assertSame( [], $this->plugin->finds );
    }

    public function test_with_the_plugin_off_each_action_with_effects_is_skipped(): void {
        update_option(
            StepIndex::OPTION,
            [
                'steps'   => [
                    FakeDueItems::TRIGGER => [
                        'module' => 'acme',
                        'plugin' => 'Acme Rewards',
                        'kind'   => 'trigger',
                        'label'  => 'Reward expires',
                        'facts'  => [ 'due_date' => 'Reward expiry' ],
                    ],
                ],
                'plugins' => [ 'acme' => 'Acme Rewards' ],
            ]
        );
        $this->workflow(
            [
                'w' => self::wait(),
                'c' => self::coupon(),
                'm' => [ 'mail', [] ],
            ]
        );
        $id = $this->sweep_run();
        $this->work( $id );
        unset( $this->steps[ FakeDueItems::TRIGGER ] );
        $this->wake( $id );

        $this->assertSame( RunStore::STATUS_COMPLETED, $this->work( $id ) );
        $this->assertSame( RunStepStore::STATUS_SKIPPED, $this->rows( $id )['c'] );
        $this->assertSame( 'Can’t check Reward expiry: Acme Rewards isn’t active.', $this->runs->step( $id, 'c', 0 )['error'] );
        $this->assertSame( [], $this->coupons->created );
        $this->assertSame( [], $this->mailed );
    }

    public function test_a_run_of_another_trigger_never_asks(): void {
        $this->workflow( [ 'c' => self::coupon() ] );
        $id = $this->runs->create_run(
            [
                'workflow_id' => 9,
                'version_id'  => 3,
                'trigger_id'  => 'order_created',
                'scope'       => [ 'trigger' => [ 'customer' => ( new Ref( 'customer', 'user:5' ) )->to_json() ] ],
            ]
        );

        $this->assertSame( RunStore::STATUS_COMPLETED, $this->work( $id ) );
        $this->assertSame( [], $this->plugin->finds );
        $this->assertCount( 1, $this->coupons->created );
    }
}
