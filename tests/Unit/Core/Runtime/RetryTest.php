<?php
namespace YayMatik\Tests\Unit\Core\Runtime;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeClock;
use YayMatik\Tests\Support\FakeGraphSource;
use YayMatik\Tests\Support\FakeQueue;
use YayMatik\Tests\Support\FakeRunRepository;
use YayMatik\Tests\Support\FakeStep;
use YayMatik\Tests\Support\FakeWorkflows;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Data\RefResolver;
use YayMatik\Workflow\Core\Runtime\Executor;
use YayMatik\Workflow\Core\Steps\Step;
use YayMatik\Workflow\Core\Steps\StepResult;

require_once dirname( __DIR__, 3 ) . '/Support/woocommerce-stubs.php';

/** A step that fails for a passing reason is tried again on the same row: backoff, marker, crashes and cancels. */
final class RetryTest extends TestCase {

    private const VERSION = 3;

    /** @var FakeRunRepository */
    private $runs;

    /** @var FakeQueue */
    private $queue;

    /** @var FakeClock */
    private $clock;

    /** @var FakeWorkflows */
    private $workflows;

    /** @var FakeGraphSource */
    private $graphs;

    /** @var Step[] */
    private $steps = [];

    /** @var string[] The key each try of the step saw. */
    private $keys = [];

    /** @var int Tries that did their work (a mail sent). */
    private $sent = 0;

    protected function setUp(): void {
        $this->runs                    = new FakeRunRepository();
        $this->queue                   = new FakeQueue();
        $this->clock                   = new FakeClock();
        $this->workflows               = new FakeWorkflows();
        $this->graphs                  = new FakeGraphSource();
        $this->workflows->workflows[9] = [
            'id'     => '9',
            'status' => 'active',
            'graph'  => [],
        ];
        $this->steps                   = [ 'act' => new FakeStep( 'act' ) ];
    }

    /**
     * A step that fails (retryable) on the first `$fails` tries, then sends.
     *
     * @param int    $fails
     * @param string $on_error
     */
    private function flaky( int $fails, string $on_error = Step::ON_ERROR_STOP ): FakeStep {
        $tries           = 0;
        $step            = new FakeStep(
            'flaky',
            function ( Scope $scope ) use ( &$tries, $fails ) {
                $this->keys[] = $scope->step_key();
                if ( ++$tries <= $fails ) {
                    return StepResult::failed( 'Timed out.', true );
                }
                ++$this->sent;
                return StepResult::ok( [ 'to' => 'a@x.com' ] );
            },
            $on_error
        );
        $step->retryable = true;
        return $step;
    }

    /**
     * Trigger → `a` (flaky, with retries) → `b`.
     *
     * @param int $retries
     */
    private function graph( int $retries ): void {
        $this->graphs->graphs[ self::VERSION ] = [
            'nodes' => [
                [
                    'id'   => 't',
                    'kind' => 'trigger',
                    'data' => [
                        'block'  => 'order_created',
                        'config' => [],
                    ],
                ],
                [
                    'id'   => 'a',
                    'kind' => 'action',
                    'data' => [
                        'block'   => 'flaky',
                        'config'  => [],
                        'retries' => $retries,
                    ],
                ],
                [
                    'id'   => 'b',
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
                [
                    'source'       => 'a',
                    'target'       => 'b',
                    'sourceHandle' => null,
                ],
            ],
        ];
    }

    private function new_run(): int {
        $id = $this->runs->create_run(
            [
                'workflow_id' => 9,
                'version_id'  => self::VERSION,
            ]
        );
        $this->runs->claim_run( $id, [ 'queued' ] );
        return $id;
    }

    private function slice( int $id ): string {
        $this->runs->claim_run( $id, [ 'queued', 'waiting', 'running' ] );
        $executor = new Executor(
            $this->runs,
            $this->graphs,
            $this->queue,
            $this->workflows,
            $this->clock,
            fn( string $block ) => $this->steps[ $block ] ?? null,
            fn() => new RefResolver( [] )
        );
        return $executor->run( $this->runs->find_run( $id ) );
    }

    /**
     * The time comes for the wait the run is in.
     *
     * @param int $id
     */
    private function wake( int $id ): void {
        $until            = (int) strtotime( $this->runs->find_run( $id )['wait_until'] . ' UTC' );
        $this->clock->now = $until;
        $this->runs->now  = gmdate( 'Y-m-d H:i:s', $until );
    }

    private function row( int $id, string $step_id ): array {
        return $this->runs->step( $id, $step_id, 0 );
    }

    public function test_a_retryable_failure_waits_on_the_same_row_and_the_next_try_succeeds(): void {
        $this->steps['flaky'] = $this->flaky( 1 );
        $this->graph( 2 );
        $id = $this->new_run();

        $this->assertSame( 'waiting', $this->slice( $id ) );
        $run = $this->runs->find_run( $id );
        $row = $this->row( $id, 'a' );
        $this->assertSame( gmdate( 'Y-m-d H:i:s', $this->clock->now + 60 ), $run['wait_until'] );
        $this->assertSame( [ [ $id, $this->clock->now + 60 ] ], $this->queue->jobs );
        $this->assertSame( [ 'row' => $row['id'] ], $run['position']['retry'] );
        $this->assertSame( [ 'waiting', 1, 'Timed out.' ], [ $row['status'], $row['attempt'], $row['error'] ] );

        $this->wake( $id );
        $this->assertSame( 'completed', $this->slice( $id ) );
        $again = $this->row( $id, 'a' );
        $this->assertSame( $row['id'], $again['id'], 'the same row' );
        $this->assertSame( [ 'completed', 2, null ], [ $again['status'], $again['attempt'], $again['error'] ] );
        $this->assertSame( 2, count( $this->keys ) );
        $this->assertSame( $this->keys[0], $this->keys[1], 'the same key' );
        $this->assertArrayNotHasKey( 'retry', $this->runs->find_run( $id )['position'] );
        $this->assertSame( 1, $this->steps['act']->runs, 'the run went on' );
    }

    public function test_the_marker_is_gone_from_the_saved_position_before_the_step_runs_again(): void {
        $seen                 = null;
        $step                 = new FakeStep(
            'flaky',
            function () use ( &$seen ) {
                static $tries = 0;
                if ( 1 === ++$tries ) {
                    return StepResult::failed( 'Timed out.', true );
                }
                $seen = $this->runs->find_run( 1 )['position'];
                return StepResult::ok( [ 'to' => 'a@x.com' ] );
            }
        );
        $step->retryable      = true;
        $this->steps['flaky'] = $step;
        $this->graph( 1 );
        $id = $this->new_run();
        $this->slice( $id );
        $this->wake( $id );
        $this->slice( $id );

        $this->assertIsArray( $seen );
        $this->assertArrayNotHasKey( 'retry', $seen );
        $this->assertSame( [ 'a' ], $seen['queue'], 'saved at the step that is about to run' );
    }

    public function test_the_backoff_is_1_5_15_minutes_1_3_hours(): void {
        $this->steps['flaky'] = $this->flaky( 9 );
        $this->graph( 5 );
        $id    = $this->new_run();
        $waits = [];
        for ( $i = 0; $i < 5; $i++ ) {
            $this->assertSame( 'waiting', $this->slice( $id ) );
            $waits[] = strtotime( $this->runs->find_run( $id )['wait_until'] . ' UTC' ) - $this->clock->now;
            $this->wake( $id );
        }
        $this->assertSame( [ 60, 300, 900, 3600, 10800 ], $waits );
        $this->assertSame( 'failed', $this->slice( $id ), 'the sixth failure is the last' );
        $this->assertSame( 6, $this->row( $id, 'a' )['attempt'] );
    }

    /** The graph's step `a` becomes one this site can't run: Pro is gone since the first try. */
    private function lose_pro(): void {
        $missing = \YayMatik\Workflow\Core\Definition\ProCatalog::missing();
        if ( ! $missing['steps'] ) {
            $this->markTestSkipped( 'Pro is here: nothing needs it.' );
        }
        $this->graphs->graphs[ self::VERSION ]['nodes'][1]['data']['block'] = $missing['steps'][0];
    }

    public function test_a_retry_wake_without_pro_cancels_the_run_and_the_step_does_not_run(): void {
        $this->steps['flaky'] = $this->flaky( 1 );
        $this->graph( 2 );
        $id = $this->new_run();
        $this->assertSame( 'waiting', $this->slice( $id ) );
        $this->lose_pro();
        $this->wake( $id );

        $this->assertSame( 'cancelled', $this->slice( $id ) );
        $this->assertSame( 'Needs YayMatik Pro.', $this->runs->find_run( $id )['error'] );
        $this->assertSame( 1, count( $this->keys ), 'the step ran once, on its first try' );
        $this->assertSame( 1, $this->row( $id, 'a' )['attempt'], 'the row was not reopened' );
    }

    public function test_a_replayed_row_without_pro_cancels_the_run_and_the_step_does_not_run(): void {
        $this->steps['flaky'] = $this->flaky( 9 );
        $this->graph( 0 );
        $id = $this->new_run();
        $this->assertSame( 'failed', $this->slice( $id ) );
        $this->assertTrue(
            $this->runs->requeue_run(
                $id,
                [
                    'retry' => [
                        'row'    => $this->row( $id, 'a' )['id'],
                        'replay' => true,
                    ],
                ]
            )
        );
        $this->lose_pro();

        $this->assertSame( 'cancelled', $this->slice( $id ) );
        $this->assertSame( 'Needs YayMatik Pro.', $this->runs->find_run( $id )['error'] );
        $this->assertSame( 1, count( $this->keys ), 'the step did not run again' );
    }

    public function test_the_last_failure_follows_on_error_stop(): void {
        $this->steps['flaky'] = $this->flaky( 9 );
        $this->graph( 1 );
        $id = $this->new_run();
        $this->slice( $id );
        $this->wake( $id );

        $this->assertSame( 'failed', $this->slice( $id ) );
        $run = $this->runs->find_run( $id );
        $this->assertSame( 'Timed out.', $run['error'] );
        $this->assertSame( [ 'failed', 2 ], [ $this->row( $id, 'a' )['status'], $this->row( $id, 'a' )['attempt'] ] );
        $this->assertNull( $this->runs->step( $id, 'b', 0 ) );
    }

    public function test_the_last_failure_follows_on_error_continue(): void {
        $this->steps['flaky'] = $this->flaky( 9, Step::ON_ERROR_CONTINUE );
        $this->graph( 1 );
        $id = $this->new_run();
        $this->slice( $id );
        $this->wake( $id );

        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame( 'failed', $this->row( $id, 'a' )['status'] );
        $this->assertSame( 'completed', $this->row( $id, 'b' )['status'] );
    }

    public function test_a_failure_that_is_not_marked_or_a_step_that_cant_retry_fails_at_once(): void {
        $plain                = new FakeStep( 'flaky', fn() => StepResult::failed( 'Timed out.' ) );
        $plain->retryable     = true;
        $this->steps['flaky'] = $plain;
        $this->graph( 3 );
        $this->assertSame( 'failed', $this->slice( $this->new_run() ), 'not marked as passing' );

        $this->setUp();
        $step                 = new FakeStep( 'flaky', fn() => StepResult::failed( 'Timed out.', true ) );
        $this->steps['flaky'] = $step;
        $this->graph( 3 );
        $this->assertSame( 'failed', $this->slice( $this->new_run() ), 'a step that is not retryable' );

        $this->setUp();
        $this->steps['flaky'] = $this->flaky( 9 );
        $this->graph( 0 );
        $this->assertSame( 'failed', $this->slice( $this->new_run() ), 'no retries set' );
    }

    public function test_without_a_queue_the_failure_is_final(): void {
        $this->queue->available = false;
        $this->steps['flaky']   = $this->flaky( 9 );
        $this->graph( 3 );

        $this->assertSame( 'failed', $this->slice( $this->new_run() ) );
    }

    public function test_a_crash_during_the_second_try_reads_as_interrupted_and_never_runs_again(): void {
        $snapshot             = null;
        $step                 = new FakeStep(
            'flaky',
            function ( Scope $scope ) use ( &$snapshot ) {
                static $tries = 0;
                $this->keys[] = $scope->step_key();
                if ( 1 === ++$tries ) {
                    return StepResult::failed( 'Timed out.', true );
                }
                // The mail goes out, and the process dies before the step is recorded: what the tables hold now is what a crash leaves.
                ++$this->sent;
                $snapshot = [ $this->runs->runs, $this->runs->steps ];
                return StepResult::ok( [ 'to' => 'a@x.com' ] );
            }
        );
        $step->retryable      = true;
        $this->steps['flaky'] = $step;
        $this->graph( 2 );
        $id = $this->new_run();
        $this->slice( $id );
        $this->wake( $id );
        $this->slice( $id );
        $this->assertSame( 1, $this->sent );

        list( $this->runs->runs, $this->runs->steps ) = $snapshot;
        $this->assertSame( 'running', $this->row( $id, 'a' )['status'] );
        $this->assertArrayNotHasKey( 'retry', $this->runs->find_run( $id )['position'] );
        $this->assertSame( 'failed', $this->slice( $id ), 'recovery' );
        $this->assertSame( 1, $this->sent, 'no second mail' );
        $this->assertSame( 'Interrupted.', $this->runs->find_run( $id )['error'] );
        $this->assertSame( 2, count( $this->keys ), 'the step did not run a third time' );
    }

    public function test_the_step_sees_what_its_row_held_on_a_second_try_and_the_mark_stays_on_the_finished_row(): void {
        $seen                 = [];
        $step                 = new FakeStep(
            'flaky',
            function ( Scope $scope ) use ( &$seen ) {
                $seen[] = $scope->reopened();
                if ( 1 === count( $seen ) ) {
                    // The hook path: the mail was accepted, and the try still fails.
                    $row_id                                 = array_key_last( $this->runs->steps );
                    $this->runs->steps[ $row_id ]['output'] = [ 'delivery' => [ 'status' => 'sent' ] ];
                    return StepResult::failed( 'Timed out.', true );
                }
                return StepResult::ok( [ 'to' => 'a@x.com' ] );
            }
        );
        $step->retryable      = true;
        $this->steps['flaky'] = $step;
        $this->graph( 1 );
        $id = $this->new_run();
        $this->slice( $id );
        $this->wake( $id );
        $this->slice( $id );

        $this->assertSame( [ null, [ 'delivery' => [ 'status' => 'sent' ] ] ], $seen );
        $this->assertSame(
            [
                'to'       => 'a@x.com',
                'delivery' => [ 'status' => 'sent' ],
            ],
            $this->row( $id, 'a' )['output']
        );
    }

    public function test_a_failed_mark_of_an_earlier_try_is_not_kept(): void {
        $tries                = 0;
        $step                 = new FakeStep(
            'flaky',
            function () use ( &$tries ) {
                if ( 1 === ++$tries ) {
                    $row_id                                 = array_key_last( $this->runs->steps );
                    $this->runs->steps[ $row_id ]['output'] = [ 'delivery' => [ 'status' => 'failed' ] ];
                    return StepResult::failed( 'Timed out.', true );
                }
                return StepResult::ok( [ 'to' => 'a@x.com' ] );
            }
        );
        $step->retryable      = true;
        $this->steps['flaky'] = $step;
        $this->graph( 1 );
        $id = $this->new_run();
        $this->slice( $id );
        $this->wake( $id );
        $this->slice( $id );

        $this->assertSame( [ 'to' => 'a@x.com' ], $this->row( $id, 'a' )['output'] );
    }

    public function test_interrupted_keeps_the_mark_the_row_held(): void {
        $this->steps['flaky'] = $this->flaky( 0 );
        $this->graph( 1 );
        $id = $this->new_run();
        $this->runs->claim_run( $id, [ 'queued' ] );
        $row                                 = $this->runs->start_step( $id, 'a', 0, [] );
        $this->runs->steps[ $row ]['output'] = [ 'delivery' => [ 'status' => 'sent' ] ];

        $this->assertSame( 'failed', $this->slice( $id ) );
        $this->assertSame( [ 'failed', 'Interrupted.', [ 'delivery' => [ 'status' => 'sent' ] ] ], [ $this->row( $id, 'a' )['status'], $this->row( $id, 'a' )['error'], $this->row( $id, 'a' )['output'] ] );
    }

    public function test_a_crash_before_the_run_is_saved_waiting_is_interrupted_not_retried(): void {
        $this->steps['flaky'] = $this->flaky( 9 );
        $this->graph( 2 );
        $id = $this->new_run();
        // The step ran and returned its failure, and the process died before anything was saved: a running row, no marker.
        $this->runs->start_step( $id, 'a', 0, [] );
        $this->assertSame( 'failed', $this->slice( $id ) );
        $this->assertSame( 'Interrupted.', $this->runs->find_run( $id )['error'] );
        $this->assertSame( 0, count( $this->keys ) );
    }

    public function test_a_crash_after_the_run_is_saved_waiting_still_retries(): void {
        $this->steps['flaky'] = $this->flaky( 0 );
        $this->graph( 2 );
        $id  = $this->new_run();
        $row = $this->runs->start_step( $id, 'a', 0, [] );
        $this->runs->save_run(
            $id,
            [
                'status'     => 'waiting',
                'wait_until' => gmdate( 'Y-m-d H:i:s', $this->clock->now + 60 ),
                'position'   => [
                    'queue'      => [ 'a', 'b' ],
                    'frames'     => [],
                    'iterations' => 0,
                    'retry'      => [ 'row' => $row ],
                ],
            ]
        );
        // The row is still `running`: the crash came before its update.
        $this->wake( $id );

        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame( 2, $this->row( $id, 'a' )['attempt'] );
    }

    public function test_a_deactivate_between_the_run_write_and_the_row_write_leaves_run_and_row_cancelled(): void {
        $this->runs           = new class() extends FakeRunRepository {
            public function save_run( int $id, array $fields ): bool {
                $saved = parent::save_run( $id, $fields );
                if ( 'waiting' === ( $fields['status'] ?? '' ) ) {
                    // `Cancellation` between this write and the row's: the run and its open rows end cancelled.
                    $this->runs[ $id ]['status'] = 'cancelled';
                    $this->close_steps( $id, 'cancelled', 'The workflow was deactivated.' );
                }
                return $saved;
            }
        };
        $this->steps['flaky'] = $this->flaky( 9 );
        $this->graph( 2 );
        $id = $this->new_run();

        $this->assertSame( 'cancelled', $this->slice( $id ) );
        $this->assertSame( 'cancelled', $this->runs->find_run( $id )['status'] );
        $this->assertSame( 'cancelled', $this->row( $id, 'a' )['status'] );
        $this->assertSame( [], $this->queue->jobs, 'no job for a cancelled run' );
    }

    public function test_a_failed_row_write_still_queues_the_next_try_and_the_marker_makes_it_retry(): void {
        $this->runs           = new class() extends FakeRunRepository {
            public function wait_step( int $id, string $error ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- the interface's signature.
                return false;
            }
        };
        $this->steps['flaky'] = $this->flaky( 1 );
        $this->graph( 2 );
        $id = $this->new_run();

        $this->assertSame( 'waiting', $this->slice( $id ), 'the run is still waiting, so the write failed rather than a cancel got in' );
        $this->assertSame( [ [ $id, $this->clock->now + 60 ] ], $this->queue->jobs, 'one job' );
        $this->assertSame( 'running', $this->row( $id, 'a' )['status'], 'the row still says running' );

        $this->wake( $id );
        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame( 2, $this->row( $id, 'a' )['attempt'], 'the marker made the wake-up a retry, not "Interrupted"' );
    }

    public function test_turned_off_while_the_step_ran_cancels_instead_of_waiting(): void {
        $step                 = new FakeStep(
            'flaky',
            function () {
                $this->workflows->workflows[9]['status'] = 'inactive';
                return StepResult::failed( 'Timed out.', true );
            }
        );
        $step->retryable      = true;
        $this->steps['flaky'] = $step;
        $this->graph( 2 );
        $id = $this->new_run();

        $this->assertSame( 'cancelled', $this->slice( $id ) );
        $this->assertSame( 'cancelled', $this->row( $id, 'a' )['status'] );
        $this->assertSame( [], $this->queue->jobs );
    }

    public function test_a_marker_for_another_row_is_dropped(): void {
        $this->steps['flaky'] = $this->flaky( 0 );
        $this->graph( 2 );
        $id = $this->new_run();
        $this->runs->save_run(
            $id,
            [
                'position' => [
                    'queue'      => [ 'a', 'b' ],
                    'frames'     => [],
                    'iterations' => 0,
                    'retry'      => [ 'row' => 99 ],
                ],
            ]
        );

        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame( 1, $this->row( $id, 'a' )['attempt'] );
        $this->assertArrayNotHasKey( 'retry', $this->runs->find_run( $id )['position'] );
    }
}
