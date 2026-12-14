<?php
namespace YayMatik\Tests\Unit\Core\Runtime;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeClock;
use YayMatik\Tests\Support\FakeWorkflows;
use YayMatik\Workflow\Core\Runtime\IntervalJob;
use YayMatik\Workflow\Triggers\Interval;

require_once dirname( __DIR__, 3 ) . '/Support/action-scheduler-stubs.php';
require_once dirname( __DIR__, 3 ) . '/Support/woocommerce-stubs.php';

/** The one pending action per active Interval workflow, kept right by changes and by the hourly repair. */
final class IntervalJobTest extends TestCase {

    // 2026-10-12 10:00 UTC, the FakeClock's now.
    private const TODAY_9  = 1791795600;
    private const TOMORROW = 1791882000;

    /** @var FakeWorkflows */
    private $workflows;

    /** @var IntervalJob */
    private $job;

    protected function setUp(): void {
        $GLOBALS['yay_test_as']        = [];
        $GLOBALS['yay_test_as_throws'] = false;
        $this->workflows               = new FakeWorkflows();
        $this->job                     = new IntervalJob( $this->workflows, new FakeClock() );
    }

    private function add( int $id, string $status = 'active', string $block = Interval::ID, array $config = [] ): void {
        $config = ( new Interval() )->sanitize( $config + [ 'time' => '09:00' ] );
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
        $GLOBALS['yay_test_as'][0]['status'] = 'in-progress';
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

        ( new IntervalJob( $failing, new FakeClock() ) )->reconcile();

        ini_set( 'error_log', (string) $log );
        $this->assertSame( [ [ [ 4 ], self::TOMORROW ] ], self::pending() );
    }
}
