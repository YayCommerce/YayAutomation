<?php
namespace YayMatik\Tests\Unit\Core\Runtime;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeStep;
use YayMatik\Tests\Support\LoopRuns;
use YayMatik\Workflow\Core\Runtime\Replay;
use YayMatik\Workflow\Core\Steps\Step;
use YayMatik\Workflow\Core\Steps\StepResult;
use YayMatik\Workflow\Core\Storage\Settings;
use YayMatik\Workflow\Core\Runtime\GraphSource;

require_once dirname( __DIR__, 3 ) . '/Support/woocommerce-stubs.php';

/** `yaymatik_run_failed` fires once for each run that ends failed, from every place a run can fail. */
final class RunFailureTest extends TestCase {

    use LoopRuns;

    /** @var array[] [ run id, count ] per firing. */
    private $fired = [];

    /** @var bool Whether `work` fails. */
    private $breaks = true;

    protected function setUp(): void {
        $this->set_up_runs();
        $this->fired                     = [];
        $this->steps['work']             = new FakeStep(
            'work',
            fn() => $this->breaks ? StepResult::failed( 'Work broke.' ) : StepResult::ok( [ 'to' => 'a@x.com' ] )
        );
        $this->steps['soft']             = new FakeStep( 'soft', fn() => StepResult::failed( 'Soft.' ), Step::ON_ERROR_CONTINUE );
        $this->steps['flaky']            = new FakeStep( 'flaky', fn() => StepResult::failed( 'Timed out.', true ) );
        $this->steps['flaky']->retryable = true;
        add_action(
            'yaymatik_run_failed',
            function ( $run_id, $count ) {
                $this->fired[] = [ $run_id, $count ];
            }
        );
    }

    protected function tearDown(): void {
        unset( $GLOBALS['yaymatik_test_filters']['yaymatik_run_failed'], $GLOBALS['yaymatik_test_options'] );
        $built = new \ReflectionProperty( Settings::class, 'all' );
        $built->setAccessible( true );
        $built->setValue( null, null );
    }

    /**
     * Trigger → `$step` → done.
     *
     * @param string $step
     * @param array  $data Extra node data.
     */
    private function plain( string $step, array $data = [] ): void {
        $this->graph(
            [
                'a'    => [ $step, [] ],
                'done' => [ 'act', [] ],
            ],
            [ [ 't', 'a' ], [ 'a', 'done' ] ]
        );
        if ( $data ) {
            $graph = $this->graphs->graphs[3];
            foreach ( $graph['nodes'] as $i => $node ) {
                if ( 'a' === $node['id'] ) {
                    $graph['nodes'][ $i ]['data'] += $data;
                }
            }
            $this->graphs->graphs[3] = $graph;
        }
    }

    public function test_a_failed_step_announces_its_run_once(): void {
        $this->plain( 'work' );
        $id = $this->new_run();

        $this->assertSame( 'failed', $this->slice( $id ) );

        $this->assertCount( 1, $this->fired );
        $this->assertSame( $id, $this->fired[0][0] );
    }

    public function test_a_replay_that_fails_again_announces_again_with_another_count(): void {
        $this->plain( 'work' );
        $id = $this->new_run();
        $this->slice( $id );
        ( new Replay( $this->runs, $this->graphs, $this->queue, $this->workflows ) )->run( $this->runs->find_run( $id ) );
        $this->slice( $id );

        $this->assertCount( 2, $this->fired );
        $this->assertNotSame( $this->fired[0][1], $this->fired[1][1], 'a collector that drops equal events keeps both' );
    }

    public function test_a_retry_wait_and_a_continued_failure_announce_nothing(): void {
        $this->plain( 'flaky', [ 'retries' => 1 ] );
        $id = $this->new_run();
        $this->assertSame( 'waiting', $this->slice( $id ) );

        $this->plain( 'soft' );
        $other = $this->new_run();
        $this->assertSame( 'completed', $this->slice( $other ) );

        $this->assertSame( [], $this->fired );
    }

    public function test_the_last_failed_try_announces(): void {
        $this->plain( 'flaky', [ 'retries' => 1 ] );
        $id = $this->new_run();
        $this->slice( $id );
        $this->wake( $id );

        $this->assertSame( 'failed', $this->slice( $id ) );
        $this->assertCount( 1, $this->fired );
    }

    public function test_a_throw_out_of_the_slice_announces(): void {
        $this->plain( 'work' );
        $id           = $this->new_run();
        $this->graphs = new class() implements GraphSource {
            public function graph( int $version_id ): ?array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- the interface's signature.
                throw new \RuntimeException( 'The graph is unreadable.' );
            }
        };

        $this->assertSame( 'failed', $this->slice( $id ) );

        $this->assertSame( [ [ $id, $this->fired[0][1] ] ], $this->fired );
        $this->assertSame( 'The graph is unreadable.', $this->runs->find_run( $id )['error'] );
    }

    public function test_a_throw_while_closing_the_steps_still_fails_the_run_and_announces(): void {
        $this->runs = new class() extends \YayMatik\Tests\Support\FakeRunRepository {
            public function close_steps( int $run_id, string $status, string $error ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- the interface's signature.
                throw new \RuntimeException( 'The steps could not be closed.' );
            }
        };
        $this->plain( 'work' );
        $id = $this->new_run();
        try {
            $this->slice( $id );
        } catch ( \RuntimeException $e ) {
            $this->assertSame( 'The steps could not be closed.', $e->getMessage() );
        }

        $this->assertSame( 'failed', $this->runs->find_run( $id )['status'] );
        $this->assertCount( 1, $this->fired );
    }

    public function test_a_run_cancelled_meanwhile_is_not_failed_and_announces_nothing(): void {
        $this->plain( 'work' );
        $id = $this->new_run();
        $this->runs->save_run( $id, [ 'status' => 'cancelled' ] );

        $this->assertFalse( $this->runs->fail_run( $id, [ 'error' => 'Late.' ] ) );
        $this->assertSame( [], $this->fired );
        $this->assertSame( 'cancelled', $this->runs->find_run( $id )['status'] );
    }

    public function test_a_run_that_is_failed_already_announces_nothing_more(): void {
        $this->plain( 'work' );
        $id = $this->new_run();
        $this->slice( $id );

        $this->assertFalse( $this->runs->fail_run( $id, [ 'error' => 'Again.' ] ) );
        $this->assertCount( 1, $this->fired );
        $this->assertSame( 'Work broke.', $this->runs->find_run( $id )['error'] );
    }
}
