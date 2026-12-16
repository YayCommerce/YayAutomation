<?php
namespace YayMatik\Tests\Unit\Core\Runtime;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeClock;
use YayMatik\Tests\Support\FakeLock;
use YayMatik\Tests\Support\FakeQueue;
use YayMatik\Tests\Support\FakeRunRepository;
use YayMatik\Tests\Support\FakeWorkflows;
use YayMatik\Workflow\Core\Runtime\Dispatcher;
use YayMatik\Workflow\Core\Runtime\IntervalJob;
use YayMatik\Workflow\Core\Storage\RunStore;
use YayMatik\Workflow\Triggers\Interval;

require_once dirname( __DIR__, 3 ) . '/Support/action-scheduler-stubs.php';
require_once dirname( __DIR__, 3 ) . '/Support/woocommerce-stubs.php';

// phpcs:disable WordPress.PHP.IniSet.Risky, WordPress.PHP.DiscouragedPHPFunctions -- a failing scheduler logs, and the log goes nowhere.

/** The one pending action per active Interval workflow, kept right by changes and by the hourly repair. */
final class IntervalJobTest extends TestCase {

    // 2026-10-12 10:00 UTC, the FakeClock's now.
    private const TODAY_9  = 1791795600;
    private const TOMORROW = 1791882000;

    /** @var FakeWorkflows */
    private $workflows;

    /** @var IntervalJob */
    private $job;

    /** @var FakeClock */
    private $clock;

    /** @var FakeRunRepository */
    private $runs;

    /** @var FakeQueue */
    private $queue;

    /** @var FakeLock */
    private $lock;

    protected function setUp(): void {
        $GLOBALS['yay_test_as']           = [];
        $GLOBALS['yay_test_as_throws']    = false;
        $GLOBALS['yaymatik_test_options'] = [];
        $this->workflows                  = new FakeWorkflows();
        $this->clock                      = new FakeClock();
        $this->runs                       = new FakeRunRepository();
        $this->queue                      = new FakeQueue();
        $this->lock                       = new FakeLock();
        $this->job                        = $this->job_over( $this->runs );
    }

    private function job_over( FakeRunRepository $runs ): IntervalJob {
        $dispatcher = new Dispatcher( $runs, $this->queue, $this->workflows, function (): void {}, fn() => null, fn() => [] );
        return new IntervalJob( $this->workflows, $this->clock, $runs, $dispatcher, $this->lock );
    }

    private function add( int $id, string $status = 'active', string $block = Interval::ID, array $config = [] ): void {
        $config                            = ( new Interval() )->sanitize( $config + [ 'time' => '09:00' ] );
        $this->workflows->versions[ $id ]  = 10 + $id;
        $this->workflows->workflows[ $id ] = [
            'id'          => (string) $id,
            'status'      => $status,
            'activatedAt' => '2026-10-01T08:00:00Z',
            'graph'       => [
                'nodes' => [
                    [
                        'kind' => 'trigger',
                        'data' => [
                            'block'  => $block,
                            'config' => $config,
                        ],
                    ],
                ],
                'edges' => [],
            ],
        ];
    }

    /** Pending actions as [ args, time ]. */
    private static function pending(): array {
        $found = [];
        foreach ( $GLOBALS['yay_test_as'] as $job ) {
            if ( 'pending' === $job['status'] && IntervalJob::HOOK === $job['hook'] && 'yaymatik' === $job['group'] ) {
                $found[] = [ $job['args'], $job['at'] ];
            }
        }
        return $found;
    }

    public function test_an_active_interval_workflow_gets_one_action_at_its_next_tick(): void {
        $this->add( 4 );

        $this->job->sync( 4 );
        $this->job->sync( 4 );

        $this->assertSame( [ [ [ 4 ], self::TOMORROW ] ], self::pending() );
    }

    public function test_deactivate_and_delete_remove_it(): void {
        $this->add( 4 );
        $this->add( 5 );
        $this->job->sync( 4 );
        $this->job->sync( 5 );

        $this->workflows->workflows[4]['status'] = 'inactive';
        unset( $this->workflows->workflows[5] );
        $this->job->sync( 4 );
        $this->job->sync( 5 );

        $this->assertSame( [], self::pending() );
    }

    public function test_apply_moves_the_action_to_the_new_schedule(): void {
        $this->add( 4 );
        $this->job->sync( 4 );

        $this->add( 4, 'active', Interval::ID, [ 'time' => '10:30' ] );
        $this->job->sync( 4 );

        $this->assertSame( [ [ [ 4 ], self::TODAY_9 + 5400 ] ], self::pending() );
    }

    public function test_apply_to_another_trigger_removes_it(): void {
        $this->add( 4 );
        $this->job->sync( 4 );

        $this->add( 4, 'active', 'order_created' );
        $this->job->sync( 4 );

        $this->assertSame( [], self::pending() );
    }

    public function test_a_workflow_on_another_trigger_gets_none(): void {
        $this->add( 4, 'active', 'order_created' );

        $this->job->sync( 4 );

        $this->assertSame( [], self::pending() );
    }

    public function test_one_workflows_action_leaves_the_others(): void {
        $this->add( 4 );
        $this->add( 5 );
        $this->job->sync( 4 );
        $this->job->sync( 5 );

        $this->workflows->workflows[4]['status'] = 'inactive';
        $this->job->sync( 4 );

        $this->assertSame( [ [ [ 5 ], self::TOMORROW ] ], self::pending() );
    }

    public function test_reconcile_adds_missing_drops_orphans_and_extra_actions(): void {
        $this->add( 4 );
        $this->add( 5 );
        $this->add( 6, 'inactive' );
        as_schedule_single_action( self::TOMORROW, IntervalJob::HOOK, [ 5 ], 'yaymatik' );
        as_schedule_single_action( self::TOMORROW, IntervalJob::HOOK, [ 5 ], 'yaymatik' );
        as_schedule_single_action( self::TOMORROW, IntervalJob::HOOK, [ 6 ], 'yaymatik' );
        as_schedule_single_action( self::TOMORROW, IntervalJob::HOOK, [ 99 ], 'yaymatik' );

        $this->job->reconcile();

        $this->assertEqualsCanonicalizing( [ [ [ 4 ], self::TOMORROW ], [ [ 5 ], self::TOMORROW ] ], self::pending() );
    }

    public function test_reconcile_keeps_a_single_action_even_when_it_is_past_due(): void {
        $this->add( 4 );
        as_schedule_single_action( self::TODAY_9 - 3600, IntervalJob::HOOK, [ 4 ], 'yaymatik' );

        $this->job->reconcile();

        $this->assertSame( [ [ [ 4 ], self::TODAY_9 - 3600 ] ], self::pending() );
    }

    public function test_an_action_in_progress_is_not_cancelled(): void {
        $this->add( 4 );
        as_schedule_single_action( self::TODAY_9, IntervalJob::HOOK, [ 4 ], 'yaymatik' );
        $GLOBALS['yay_test_as'][0]['status']     = 'in-progress';
        $this->workflows->workflows[4]['status'] = 'inactive';

        $this->job->sync( 4 );

        $this->assertSame( 'in-progress', $GLOBALS['yay_test_as'][0]['status'] );
    }

    public function test_a_scheduler_that_fails_does_not_stop_the_change_and_reconcile_repairs_it(): void {
        $this->add( 4 );
        $GLOBALS['yay_test_as_throws'] = true;
        $log                           = ini_set( 'error_log', '/dev/null' );

        $this->job->sync( 4 );
        $this->assertSame( [], self::pending() );

        $GLOBALS['yay_test_as_throws'] = false;
        ini_set( 'error_log', (string) $log );
        $this->job->reconcile();
        $this->assertSame( [ [ [ 4 ], self::TOMORROW ] ], self::pending() );
    }

    public function test_a_read_failure_cancels_nothing(): void {
        $this->add( 4 );
        $this->job->sync( 4 );
        $failing = new class() extends FakeWorkflows {
            public function active_for_trigger( string $trigger_id ): array {
                throw new \RuntimeException( 'Database is down.' );
            }
        };
        $log     = ini_set( 'error_log', '/dev/null' );

        ( new IntervalJob( $failing, $this->clock, $this->runs, new Dispatcher( $this->runs, $this->queue, $failing, function (): void {}, fn() => null, fn() => [] ), $this->lock ) )->reconcile();

        ini_set( 'error_log', (string) $log );
        $this->assertSame( [ [ [ 4 ], self::TOMORROW ] ], self::pending() );
    }

    private function log_off(): ?string {
        $previous = ini_set( 'error_log', '/dev/null' );
        return false === $previous ? null : $previous;
    }

    public function test_a_tick_starts_one_run_for_its_tick_and_schedules_the_next(): void {
        $this->add( 4 );

        $this->job->tick( 4 );

        $this->assertCount( 1, $this->runs->runs );
        $run = $this->runs->runs[1];
        $this->assertSame( 'interval:' . self::TODAY_9, $run['subject'] );
        $this->assertSame( 'interval', $run['trigger_id'] );
        $this->assertSame( self::TODAY_9, $run['scope']['trigger']['tick'] );
        $this->assertSame( '2026-10-12 09:00', $run['scope']['trigger']['scheduled_at'] );
        $this->assertSame( '2026-10-12 10:00', $run['scope']['trigger']['started_at'] );
        $this->assertSame( [ [ 1, null ] ], $this->queue->jobs );
        $this->assertSame( [ [ [ 4 ], self::TOMORROW ] ], self::pending() );
        $this->assertSame( [], $this->lock->held );
    }

    public function test_the_same_action_twice_starts_one_run_and_counts_no_skip(): void {
        $this->add( 4 );

        $this->job->tick( 4 );
        $this->job->tick( 4 );

        $this->assertCount( 1, $this->runs->runs );
        $this->assertNull( IntervalJob::skips( $this->workflows->workflows[4] ) );
        $this->assertCount( 1, self::pending() );
    }

    public function test_a_second_tick_while_the_first_holds_the_lock_returns_without_a_run_or_a_skip(): void {
        $this->add( 4 );
        $this->lock->held['yaymatik_interval_4'] = true;

        $this->job->tick( 4 );

        $this->assertSame( [], $this->runs->runs );
        $this->assertNull( IntervalJob::skips( $this->workflows->workflows[4] ) );
        $this->assertSame( [ [ [ 4 ], self::TOMORROW ] ], self::pending() );
    }

    public function test_a_tick_over_the_run_limit_is_consumed_and_counted_as_refused_not_as_a_skipped_tick(): void {
        $this->add( 4 );
        $this->workflows->workflows[4]['settings'] = [
            'runLimit' => [
                'perHour' => 1,
                'perDay'  => null,
            ],
        ];
        $this->runs->create_run(
            [
                'workflow_id' => 4,
                'version_id'  => 14,
                'subject'     => 'interval:1',
            ]
        );
        $this->runs->runs[1]['status'] = RunStore::STATUS_COMPLETED;

        $this->job->tick( 4 );

        $this->assertCount( 1, $this->runs->runs, 'no run for the refused tick' );
        $this->assertSame( [], $this->queue->jobs );
        $this->assertNull( IntervalJob::skips( $this->workflows->workflows[4] ) );
        $this->assertSame( [ [ 4, (int) strtotime( '2026-10-01T08:00:00Z' ), 1 ] ], array_map( fn( array $note ) => array_slice( $note, 0, 3 ), $this->runs->refused_starts ) );
        $this->assertSame( [ [ [ 4 ], self::TOMORROW ] ], self::pending() );
    }

    /**
     * @dataProvider unfinished_statuses
     * @param string $status
     */
    public function test_a_tick_while_a_run_is_unfinished_counts_a_skip_and_creates_no_run( string $status ): void {
        $this->add( 4 );
        $this->runs->create_run(
            [
                'workflow_id' => 4,
                'version_id'  => 14,
                'subject'     => 'interval:1',
            ]
        );
        $this->runs->runs[1]['status'] = $status;

        $this->job->tick( 4 );

        $this->assertCount( 1, $this->runs->runs );
        $this->assertSame(
            [
                'count' => 1,
                'last'  => $this->clock->now,
            ],
            IntervalJob::skips( $this->workflows->workflows[4] )
        );
        $this->clock->now += 3600;
        $this->job->tick( 4 );
        $this->assertSame( 2, IntervalJob::skips( $this->workflows->workflows[4] )['count'] );
    }

    public function unfinished_statuses(): array {
        return [
            'queued'  => [ RunStore::STATUS_QUEUED ],
            'running' => [ RunStore::STATUS_RUNNING ],
            'waiting' => [ RunStore::STATUS_WAITING ],
        ];
    }

    public function test_a_finished_run_does_not_block_the_next_tick(): void {
        $this->add( 4 );
        $this->runs->create_run(
            [
                'workflow_id' => 4,
                'version_id'  => 14,
                'subject'     => 'interval:1',
            ]
        );
        $this->runs->runs[1]['status'] = RunStore::STATUS_COMPLETED;

        $this->job->tick( 4 );

        $this->assertCount( 2, $this->runs->runs );
    }

    public function test_a_count_from_an_earlier_activation_reads_as_zero_and_delete_removes_it(): void {
        $this->add( 4 );
        $since = (int) strtotime( '2026-10-01T08:00:00Z' );
        update_option(
            'yaymatik_interval_skips_4',
            [
                'since' => $since - 86400,
                'count' => 7,
                'last'  => 1,
            ]
        );
        $this->assertNull( IntervalJob::skips( $this->workflows->workflows[4] ) );

        $this->workflows->workflows[4]['status']      = 'inactive';
        $this->workflows->workflows[4]['activatedAt'] = null;
        update_option(
            'yaymatik_interval_skips_4',
            [
                'since' => $since,
                'count' => 3,
                'last'  => 5,
            ]
        );
        $this->assertSame( 3, IntervalJob::skips( $this->workflows->workflows[4] )['count'], 'kept after Deactivate' );

        $this->job->forget( 4 );
        $this->assertNull( IntervalJob::skips( $this->workflows->workflows[4] ) );
    }

    public function test_the_next_tick_is_scheduled_before_the_run_starts_and_survives_a_failing_start(): void {
        $this->add( 4 );
        $failing = new class() extends FakeRunRepository {
            public function create_run( array $run ): int {
                throw new \RuntimeException( 'write failed' );
            }
        };
        $log     = $this->log_off();

        $this->job_over( $failing )->tick( 4 );

        ini_set( 'error_log', (string) $log );
        $this->assertSame( [], $failing->runs );
        $this->assertSame( [ [ [ 4 ], self::TOMORROW ] ], self::pending() );
        $this->assertSame( [], $this->lock->held, 'the lock is released' );
    }

    public function test_five_missed_ticks_are_one_run_for_the_latest_and_the_next_comes_from_the_grid(): void {
        $this->add( 4 );
        $this->clock->now += 4 * 86400;

        $this->job->tick( 4 );

        $this->assertCount( 1, $this->runs->runs );
        $this->assertSame( 'interval:' . ( self::TODAY_9 + 4 * 86400 ), $this->runs->runs[1]['subject'] );
        $this->assertSame( [ [ [ 4 ], self::TOMORROW + 4 * 86400 ] ], self::pending() );
    }

    public function test_no_run_before_the_first_tick_after_activation(): void {
        $this->add( 4 );
        $this->workflows->workflows[4]['activatedAt'] = '2026-10-12T09:30:00Z';

        $this->job->tick( 4 );

        $this->assertSame( [], $this->runs->runs );
        $this->assertSame( [ [ [ 4 ], self::TOMORROW ] ], self::pending() );
    }

    public function test_a_workflow_that_is_off_or_changed_is_neither_run_nor_rescheduled(): void {
        $this->add( 4, 'inactive' );
        $this->add( 5, 'active', 'order_created' );
        $this->add( 6, 'active', Interval::ID, [ 'unit' => 'minutes' ] );
        $this->workflows->workflows[6]['graph']['nodes'][0]['data']['config']['every_minutes'] = '7';

        foreach ( [ 4, 5, 6, 99 ] as $id ) {
            $this->job->tick( $id );
        }

        $this->assertSame( [], $this->runs->runs );
        $this->assertSame( [], self::pending() );
    }

    public function test_a_workflow_that_needs_pro_while_it_is_not_here_is_not_started(): void {
        if ( ! YAYMATIK_TEST_LITE ) {
            $this->markTestSkipped( 'With YayMatik Pro nothing is missing.' );
        }
        $this->add( 4 );
        $this->workflows->workflows[4]['graph']['nodes'][] = [
            'id'   => 'w',
            'kind' => 'action',
            'data' => [
                'block'  => 'wait_until',
                'config' => [],
            ],
        ];

        $this->job->tick( 4 );

        $this->assertSame( [], $this->runs->runs );
        $this->assertCount( 1, self::pending() );
    }

    public function test_a_save_keeps_an_overdue_action_as_the_catch_up_tick(): void {
        $this->add( 4 );
        as_schedule_single_action( self::TODAY_9 - 3600, IntervalJob::HOOK, [ 4 ], 'yaymatik' );

        $this->job->sync( 4 );

        $this->assertSame( [ [ [ 4 ], self::TODAY_9 - 3600 ] ], self::pending() );
    }
}
