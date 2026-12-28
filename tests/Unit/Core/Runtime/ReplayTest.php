<?php
namespace YayMatik\Tests\Unit\Core\Runtime;

use PHPUnit\Framework\TestCase;
use YayMatik\Pro\Workflow\Triggers\CustomerInactive;
use YayMatik\Tests\Support\FakeContainer;
use YayMatik\Tests\Support\FakeOrder;
use YayMatik\Tests\Support\FakeStep;
use YayMatik\Tests\Support\LoopRuns;
use YayMatik\Workflow\Core\Data\Ref;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Runtime\Cancellation;
use YayMatik\Workflow\Core\Runtime\Replay;
use YayMatik\Workflow\Core\Runtime\Worker;
use YayMatik\Workflow\Core\Steps\Step;
use YayMatik\Workflow\Core\Steps\StepResult;
use YayMatik\Workflow\Core\Storage\Settings;

require_once dirname( __DIR__, 3 ) . '/Support/woocommerce-stubs.php';

/** A failed run goes on from the step that failed: its row is reopened, the steps before it are not run again. */
final class ReplayTest extends TestCase {

    use LoopRuns;

    /** @var int Times the `work` step ran. */
    private $worked = 0;

    /** @var string[] Item names `work` ran for, with the mark its row held. */
    private $marks = [];

    /** @var bool Whether `work` fails. */
    private $breaks = true;

    protected function setUp(): void {
        $this->set_up_runs();
        $this->steps['work'] = new FakeStep(
            'work',
            function ( Scope $scope ): StepResult {
                ++$this->worked;
                $this->marks[] = $scope->reopened();
                $item          = (string) $scope->get( 'loop.item.name' );
                if ( $this->breaks && ( '' === $item || 'B' === $item ) ) {
                    return StepResult::failed( 'Work broke.' );
                }
                return StepResult::ok( [ 'to' => $item ] );
            }
        );
        $this->steps['soft'] = new FakeStep(
            'soft',
            fn() => StepResult::failed( 'Soft failure.' ),
            Step::ON_ERROR_CONTINUE
        );
    }

    protected function tearDown(): void {
        FakeOrder::$found = [];
        unset( $GLOBALS['yaymatik_test_options'] );
        $built = new \ReflectionProperty( Settings::class, 'all' );
        $built->setAccessible( true );
        $built->setValue( null, null );
    }

    private function replay(): Replay {
        return new Replay( $this->runs, $this->graphs, $this->queue, $this->workflows );
    }

    /** Trigger → work → done. */
    private function plain(): void {
        $this->graph(
            [
                'work' => [ 'work', [] ],
                'done' => [ 'act', [] ],
            ],
            [ [ 't', 'work' ], [ 'work', 'done' ] ]
        );
    }

    /** Trigger → loop over three items → body `work`; after it: done. */
    private function loop(): void {
        $this->order_items( [ 'A', 'B', 'C' ] );
        $this->graph(
            [
                'loop' => [ 'for_each', [ 'source' => 'order.items' ] ],
                'work' => [ 'work', [], 'loop' ],
                'done' => [ 'act', [] ],
            ],
            [ [ 't', 'loop' ], [ 'loop', 'work', 'body' ], [ 'loop', 'done', 'done' ] ]
        );
    }

    public function test_a_failed_step_runs_again_on_its_own_row_and_the_run_goes_on(): void {
        $this->plain();
        $id = $this->new_run();
        $this->assertSame( 'failed', $this->slice( $id ) );
        $row = $this->row( $id, 'work' );

        $this->assertNull( $this->replay()->run( $this->runs->find_run( $id ) ) );
        $run = $this->runs->find_run( $id );
        $this->assertSame( 'queued', $run['status'] );
        $this->assertNull( $run['error'] );
        $this->assertNull( $run['finished_at'] );
        $this->assertSame(
            [
                'row'    => $row['id'],
                'replay' => true,
            ],
            $run['position']['retry']
        );
        $this->assertSame( [ [ $id, null ] ], $this->queue->jobs );

        $this->breaks = false;
        $this->assertSame( 'completed', $this->slice( $id ) );
        $again = $this->row( $id, 'work' );
        $this->assertSame( [ $row['id'], 'completed', 1, null ], [ $again['id'], $again['status'], $again['attempt'], $again['error'] ] );
        $this->assertSame( 2, $this->worked );
        $this->assertArrayNotHasKey( 'retry', $this->runs->find_run( $id )['position'] );
        $this->assertSame( 1, $this->steps['act']->runs );
    }

    public function test_a_replay_and_a_retry_work_while_the_workflow_is_at_its_run_limit(): void {
        $this->workflows->workflows[9]['settings'] = [
            'runLimit' => [
                'perHour' => 1,
                'perDay'  => 1,
            ],
        ];
        $this->plain();
        $id = $this->new_run();
        $this->assertSame( 'failed', $this->slice( $id ) );

        $this->assertNull( $this->replay()->run( $this->runs->find_run( $id ) ) );
        $this->breaks = false;
        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame( [], $this->runs->started_queries, 'neither counts a start' );
        $this->assertSame( [], $this->runs->refused_starts );
    }

    public function customer_since(): array {
        return [
            'ordered since' => [ 20, 'cancelled', 'The customer placed order #20.', 0 ],
            'no new order'  => [ 0, 'completed', null, 1 ],
        ];
    }

    /**
     * A replay is woken: a customer who ordered since ends a Customer inactive run, one who didn't lets it go on.
     *
     * @dataProvider customer_since
     * @param int         $newer
     * @param string      $status
     * @param string|null $error
     * @param int         $acts
     */
    public function test_a_replayed_inactive_run_checks_for_a_newer_order( int $newer, string $status, ?string $error, int $acts ): void {
        if ( ! class_exists( CustomerInactive::class ) ) {
            $this->markTestSkipped( 'A Pro trigger.' );
        }
        FakeOrder::$found[12]               = new FakeOrder(
            [
                'id'   => 12,
                'type' => 'shop_order',
            ]
        );
        FakeOrder::$found[20]               = new FakeOrder(
            [
                'id'           => 20,
                'type'         => 'shop_order',
                'order_number' => '20',
            ]
        );
        $this->steps['customer_inactive'] = new CustomerInactive( fn() => $newer );
        $this->plain();
        $this->graphs->graphs[3]['nodes'][0]['data']['config'] = [ 'stop_on_order' => true ];
        $id = $this->runs->create_run(
            [
                'workflow_id' => 9,
                'version_id'  => 3,
                'trigger_id'  => 'customer_inactive',
                'subject'     => 'order:12',
                'scope'       => [ 'trigger' => [ 'order' => ( new Ref( 'order', 5 ) )->to_json() ] ],
            ]
        );
        $this->runs->claim_run( $id, [ 'queued' ] );
        $this->assertSame( 'failed', $this->slice( $id ), 'a fresh run is not checked against newer orders' );

        $this->assertNull( $this->replay()->run( $this->runs->find_run( $id ) ) );
        $this->breaks = false;
        $this->assertSame( $status, $this->slice( $id ) );
        $this->assertSame( $error, $this->runs->find_run( $id )['error'] );
        $this->assertSame( $acts, $this->steps['act']->runs );
    }

    public function test_a_second_click_starts_nothing_more(): void {
        $this->plain();
        $id = $this->new_run();
        $this->slice( $id );
        $run = $this->runs->find_run( $id );

        $this->assertNull( $this->replay()->run( $run ) );
        $this->assertSame( 'The run is not failed any more.', $this->replay()->run( $run ) );
        $this->assertCount( 1, $this->queue->jobs );
    }

    public function test_it_is_refused_with_a_reason_and_changes_nothing(): void {
        $this->plain();
        $id = $this->new_run();
        $this->slice( $id );
        $run = $this->runs->find_run( $id );

        $this->workflows->workflows[9]['status'] = 'inactive';
        $this->assertSame( 'Turn the workflow on to run this again.', $this->replay()->run( $run ) );
        $this->workflows->workflows[9]['status'] = 'active';

        $gone = $this->workflows->workflows[9];
        unset( $this->workflows->workflows[9] );
        $this->assertSame( 'The workflow was deleted.', $this->replay()->run( $run ) );
        $this->workflows->workflows[9] = $gone;

        $graph = $this->graphs->graphs[3];
        unset( $this->graphs->graphs[3] );
        $this->assertSame( 'The workflow version this run started on no longer exists.', $this->replay()->run( $run ) );
        $this->graphs->graphs[3] = $graph;

        $this->queue->available = false;
        $this->assertSame( 'Action Scheduler is not available.', $this->replay()->run( $run ) );
        $this->queue->available = true;

        $this->assertSame( 'failed', $this->runs->find_run( $id )['status'], 'still failed, still replayable' );
        $this->assertSame( [], $this->queue->jobs );
        $done           = $this->runs->find_run( $id );
        $done['status'] = 'completed';
        $this->assertSame( 'Only a failed run can be run again.', $this->replay()->blocked( $done ) );
        $this->assertNull( $this->replay()->blocked( $run ) );
        $erased                    = $run;
        $erased['scope']['erased'] = true;
        $this->assertSame( 'A customer’s personal data was erased from this run, so it can’t run again.', $this->replay()->blocked( $erased ) );
    }

    public function test_a_failed_test_run_is_never_replayed_even_with_the_workflow_on(): void {
        $this->plain();
        $id = $this->new_run();
        $this->slice( $id );
        $this->runs->runs[ $id ]['mode'] = 'test';
        $run                             = $this->runs->find_run( $id );

        $this->assertSame( 'active', $this->workflows->workflows[9]['status'] );
        $this->assertSame( 'Start a new test run.', $this->replay()->blocked( $run ) );
        $this->assertSame( 'Start a new test run.', $this->replay()->run( $run ) );
        $this->assertSame( 'failed', $this->runs->find_run( $id )['status'] );
        $this->assertSame( [], $this->queue->jobs );
    }

    public function test_a_run_that_needs_pro_on_this_site_is_refused(): void {
        $missing = \YayMatik\Workflow\Core\Definition\ProCatalog::missing();
        if ( ! $missing['steps'] ) {
            $this->markTestSkipped( 'Pro is here: nothing needs it.' );
        }
        $this->graph( [ 'work' => [ $missing['steps'][0], [] ] ], [ [ 't', 'work' ] ] );
        $id  = $this->new_run();
        $run = [ 'status' => 'failed' ] + $this->runs->find_run( $id );
        $this->assertSame( 'Needs YayMatik Pro.', $this->replay()->blocked( $run ) );
    }

    public function test_a_run_with_no_saved_queue_restarts_at_the_row_with_the_runs_error_not_a_continued_one(): void {
        $this->loop();
        $this->steps['body_soft'] = $this->steps['soft'];
        $this->graph(
            [
                'loop' => [ 'for_each', [ 'source' => 'order.items' ] ],
                'soft' => [ 'soft', [], 'loop' ],
                'done' => [ 'act', [] ],
            ],
            [ [ 't', 'loop' ], [ 'loop', 'soft', 'body' ], [ 'loop', 'done', 'done' ] ]
        );
        $id = $this->new_run();
        $this->slice( $id );
        $loop = $this->row( $id, 'loop' );
        $soft = $this->row( $id, 'soft' );
        $this->assertGreaterThan( $loop['id'], $soft['id'], 'the body row was written after the loop row' );
        $this->runs->runs[ $id ]['status']          = 'failed';
        $this->runs->runs[ $id ]['position']        = null;
        $this->runs->runs[ $id ]['error']           = 'The loop broke.';
        $this->runs->steps[ $loop['id'] ]['status'] = 'failed';
        $this->runs->steps[ $loop['id'] ]['error']  = 'The loop broke.';

        $this->assertNull( $this->replay()->run( $this->runs->find_run( $id ) ) );

        $this->assertSame(
            [
                'row'    => $loop['id'],
                'replay' => true,
            ],
            $this->runs->find_run( $id )['position']['retry']
        );
    }

    public function test_a_run_saved_by_1_0_with_only_its_queue_goes_on_from_its_failed_step(): void {
        $this->plain();
        $id = $this->new_run();
        $this->slice( $id );
        $this->runs->runs[ $id ]['position'] = [ 'queue' => [ 'work', 'done' ] ];

        $this->assertNull( $this->replay()->run( $this->runs->find_run( $id ) ) );
        $this->breaks = false;
        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame( 'completed', $this->row( $id, 'work' )['status'] );
    }

    public function test_an_interrupted_step_runs_again_with_the_mark_its_row_held(): void {
        $this->plain();
        $id = $this->new_run();
        // The step went out and the process died: the row is `running` with its mark, the run `failed` by recovery.
        $row                                 = $this->runs->start_step( $id, 'work', 0, [] );
        $this->runs->steps[ $row ]['output'] = [ 'delivery' => [ 'status' => 'sent' ] ];
        $this->assertSame( 'failed', $this->slice( $id ) );
        $this->assertSame( 'Interrupted.', $this->runs->find_run( $id )['error'] );
        $this->assertSame( [ 'delivery' => [ 'status' => 'sent' ] ], $this->row( $id, 'work' )['output'], 'the mark stays' );

        $this->assertNull( $this->replay()->run( $this->runs->find_run( $id ) ) );
        $this->breaks = false;
        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame( [ [ 'delivery' => [ 'status' => 'sent' ] ] ], $this->marks, 'the step sees what its row held' );
    }

    public function test_a_run_with_no_saved_position_goes_on_from_the_last_failed_step_with_the_runs_error(): void {
        $this->graph(
            [
                'soft' => [ 'soft', [] ],
                'work' => [ 'work', [] ],
                'done' => [ 'act', [] ],
            ],
            [ [ 't', 'soft' ], [ 'soft', 'work' ], [ 'work', 'done' ] ]
        );
        $id = $this->new_run();
        $this->assertSame( 'failed', $this->slice( $id ) );
        $work                                = $this->row( $id, 'work' );
        $this->runs->runs[ $id ]['position'] = null;

        $this->assertNull( $this->replay()->run( $this->runs->find_run( $id ) ) );
        $this->assertSame(
            [
                'row'    => $work['id'],
                'replay' => true,
            ],
            $this->runs->find_run( $id )['position']['retry'],
            'not the soft failure'
        );
        $this->breaks = false;
        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame( 'failed', $this->row( $id, 'soft' )['status'], 'the soft step was not run again' );
        $this->assertSame( 'completed', $this->row( $id, 'work' )['status'] );
    }

    public function test_a_failure_the_run_went_past_is_never_named(): void {
        $this->graph(
            [
                'soft' => [ 'soft', [] ],
                'work' => [ 'work', [] ],
            ],
            [ [ 't', 'soft' ], [ 'soft', 'work' ] ]
        );
        $id = $this->new_run();
        $this->slice( $id );
        $this->runs->runs[ $id ]['position'] = null;
        $this->runs->runs[ $id ]['error']    = 'Something else.';

        $this->assertNull( $this->replay()->run( $this->runs->find_run( $id ) ) );
        $this->assertNull( $this->runs->find_run( $id )['position'], 'no row to name: a plain requeue' );
    }

    public function test_a_failure_in_item_2_goes_on_in_item_2_without_running_item_1_again(): void {
        $this->loop();
        $id = $this->new_run();
        $this->assertSame( 'failed', $this->slice( $id ) );
        $this->assertSame( 2, $this->worked, 'items A and B' );
        $loop = $this->row( $id, 'loop' );
        $this->assertSame( 'failed', $loop['status'] );

        $this->assertNull( $this->replay()->run( $this->runs->find_run( $id ) ) );
        $this->assertSame( 'running', $this->row( $id, 'loop' )['status'], 'the loop row is open again' );

        $this->breaks = false;
        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame( 4, $this->worked, 'B again, then C' );
        $this->assertSame( 'completed', $this->row( $id, 'loop' )['status'] );
        $this->assertSame( 3, $this->row( $id, 'loop' )['output']['count'] );
    }

    public function test_a_container_that_fails_on_its_next_item_asks_for_it_again(): void {
        $container                     = new FakeContainer();
        $container->on_error           = Step::ON_ERROR_STOP;
        $this->steps['fake_container'] = $container;
        $this->graph(
            [
                'loop' => [
                    'fake_container',
                    [
                        'items' => 3,
                        'fail'  => true,
                    ],
                ],
                'work' => [ 'act', [], 'loop' ],
                'done' => [ 'act', [] ],
            ],
            [ [ 't', 'loop' ], [ 'loop', 'work', 'body' ], [ 'loop', 'done', 'done' ] ]
        );
        $id = $this->new_run();
        $this->assertSame( 'failed', $this->slice( $id ) );
        $this->assertSame( [], $this->runs->find_run( $id )['position']['queue'] );

        $this->assertNull( $this->replay()->run( $this->runs->find_run( $id ) ) );
        $this->assertArrayNotHasKey( 'retry', $this->runs->find_run( $id )['position'], 'no step to start again' );
        $container->failing = false;
        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame( 'completed', $this->row( $id, 'loop' )['status'] );
    }

    public function test_a_container_that_fails_on_entry_is_entered_again(): void {
        $container                     = new FakeContainer();
        $container->on_error           = Step::ON_ERROR_STOP;
        $this->steps['fake_container'] = $container;
        $this->graph(
            [
                'loop' => [
                    'fake_container',
                    [
                        'items'      => 2,
                        'fail_entry' => true,
                    ],
                ],
                'done' => [ 'act', [] ],
            ],
            [ [ 't', 'loop' ], [ 'loop', 'done', 'done' ] ]
        );
        $id = $this->new_run();
        $this->assertSame( 'failed', $this->slice( $id ) );
        $row = $this->row( $id, 'loop' );

        $this->assertNull( $this->replay()->run( $this->runs->find_run( $id ) ) );
        $this->assertSame(
            [
                'row'    => $row['id'],
                'replay' => true,
            ],
            $this->runs->find_run( $id )['position']['retry']
        );
        $container->failing = false;
        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame( [ $row['id'], 'completed' ], [ $this->row( $id, 'loop' )['id'], $this->row( $id, 'loop' )['status'] ], 'the same row' );
    }

    public function test_a_retry_count_starts_again_after_a_replay(): void {
        $step                 = new FakeStep( 'flaky', fn() => StepResult::failed( 'Timed out.', true ) );
        $step->retryable      = true;
        $this->steps['flaky'] = $step;
        $this->graph( [ 'work' => [ 'flaky', [] ] ], [ [ 't', 'work' ] ] );
        $this->graphs->graphs[3]['nodes'][1]['data']['retries'] = 1;
        $id = $this->new_run();
        $this->slice( $id );
        $this->runs->runs[ $id ]['wait_until'] = '2026-10-12 10:00:00';
        $this->runs->now                       = '2026-10-12 10:00:00';
        $this->clock->now                      = strtotime( '2026-10-12 10:00:00 UTC' );
        $this->assertSame( 'failed', $this->slice( $id ) );
        $this->assertSame( 2, $this->row( $id, 'work' )['attempt'] );

        $this->assertNull( $this->replay()->run( $this->runs->find_run( $id ) ) );
        $this->assertSame( 'waiting', $this->slice( $id ), 'the first failure after a replay waits again: the count is fresh' );
        $this->assertSame( 1, $this->row( $id, 'work' )['attempt'] );
    }

    public function test_the_worker_checks_a_replayed_run_that_has_no_queue_saved_before_it_goes_on(): void {
        $this->plain();
        $id = $this->new_run();
        $this->slice( $id );
        $this->runs->runs[ $id ]['position'] = null;
        $this->replay()->run( $this->runs->find_run( $id ) );

        // Turned off between the click and the job.
        $this->workflows->workflows[9]['status'] = 'inactive';
        $worker                                  = new Worker( $this->runs, $this->graphs, $this->queue, $this->workflows, fn() => $this->clock, fn( string $block ) => $this->steps[ $block ] ?? null );
        $this->assertSame( 'cancelled', $worker->run( $id ) );
        $this->assertSame( Cancellation::turned_off(), $this->runs->find_run( $id )['error'] );
    }

    public function test_a_worker_that_hits_an_exception_closes_the_open_rows_so_a_replay_can_name_them(): void {
        $this->plain();
        $id                                = $this->new_run();
        $this->runs->runs[ $id ]['status'] = 'queued';
        $this->runs->start_step( $id, 'work', 0, [] );
        $workflows = new class() extends \YayMatik\Tests\Support\FakeWorkflows {
            public function is_active( int $id ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- interface signature.
                throw new \LogicException( 'Read failed.' );
            }
        };
        $worker    = new Worker( $this->runs, $this->graphs, $this->queue, $workflows, fn() => $this->clock );

        $this->assertSame( 'failed', $worker->run( $id ) );
        $this->assertSame( [ 'failed', 'Read failed.' ], [ $this->row( $id, 'work' )['status'], $this->row( $id, 'work' )['error'] ] );
    }
}
