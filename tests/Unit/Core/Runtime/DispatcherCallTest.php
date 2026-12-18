<?php
namespace YayMatik\Tests\Unit\Core\Runtime;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeQueue;
use YayMatik\Tests\Support\FakeRunRepository;
use YayMatik\Tests\Support\FakeWorkflows;
use YayMatik\Workflow\Core\Runtime\CallResult;
use YayMatik\Workflow\Core\Runtime\Dispatcher;
use YayMatik\Workflow\Triggers\CalledBy;

require_once dirname( __DIR__, 3 ) . '/Support/woocommerce-stubs.php';

/** `Dispatcher::call()`: one child run per calling step, and every reason a call is refused. */
final class DispatcherCallTest extends TestCase {

    private const TARGET = 2;

    /** @var FakeRunRepository */
    private $runs;

    /** @var FakeWorkflows */
    private $workflows;

    /** @var FakeQueue */
    private $queue;

    /** @var Dispatcher */
    private $dispatcher;

    /** @var int The calling run, of workflow 1, depth 0. */
    private $caller;

    protected function setUp(): void {
        $this->runs                    = new FakeRunRepository();
        $this->workflows               = new FakeWorkflows();
        $this->queue                   = new FakeQueue();
        $this->dispatcher              = new Dispatcher( $this->runs, $this->queue, $this->workflows, function (): void {}, fn() => null, fn() => [ new CalledBy() ] );
        $this->workflows->workflows[1] = [
            'id'     => '1',
            'status' => 'active',
            'graph'  => self::graph( 'order_paid', [] ),
        ];
        $this->workflows->versions[1]  = 11;
        $this->add_target(
            [
                [
                    'label' => 'Percent',
                    'type'  => 'number',
                ],
                [
                    'label' => 'Reason',
                    'type'  => 'text',
                ],
            ]
        );
        $this->caller = $this->runs->create_run(
            [
                'workflow_id' => 1,
                'version_id'  => 11,
            ]
        );
    }

    private static function graph( string $block, array $config ): array {
        return [
            'nodes' => [
                [
                    'id'   => 't',
                    'kind' => 'trigger',
                    'data' => [
                        'block'  => $block,
                        'config' => $config,
                    ],
                ],
            ],
            'edges' => [],
        ];
    }

    private function add_target( array $inputs, int $id = self::TARGET ): void {
        $this->workflows->workflows[ $id ] = [
            'id'     => (string) $id,
            'status' => 'active',
            'graph'  => self::graph( CalledBy::ID, ( new CalledBy() )->sanitize( [ 'inputs' => $inputs ] ) ),
        ];
        $this->workflows->versions[ $id ]  = 20 + $id;
    }

    /**
     * @param string   $key
     * @param array    $inputs
     * @param bool     $reopened
     * @param int      $target
     * @param int|null $caller
     */
    private function call( string $key = '5.1000', array $inputs = [], bool $reopened = false, int $target = self::TARGET, ?int $caller = null ): CallResult {
        $inputs = [] !== $inputs ? $inputs : [
            'percent' => [ 'text' => '10' ],
            'reason'  => [ 'text' => 'Late' ],
        ];
        return $this->dispatcher->call( $target, $inputs, $caller ?? $this->caller, $key, $reopened );
    }

    public function test_a_call_starts_one_queued_child_with_the_typed_inputs(): void {
        $result = $this->call();

        $this->assertSame( 2, $result->run_id() );
        $child = $this->runs->runs[2];
        $this->assertSame( 'call:5.1000', $child['subject'] );
        $this->assertSame( self::TARGET, $child['workflow_id'] );
        $this->assertSame( 22, $child['version_id'] );
        $this->assertSame( CalledBy::ID, $child['trigger_id'] );
        $this->assertSame(
            [
                'percent' => 10,
                'reason'  => 'Late',
            ],
            $child['scope']['trigger']
        );
        $this->assertSame( [ $this->caller, 1, $this->caller, 'queued' ], [ $child['parent_run_id'], $child['depth'], $child['root_run_id'], $child['status'] ] );
        $this->assertSame( [ [ 2, null ] ], $this->queue->jobs );
    }

    /** @return array[] */
    public function refusals(): array {
        return [
            'off'                      => [
                function ( self $t ) {
                            $t->workflows->workflows[ self::TARGET ]['status'] = 'inactive';
                },
                'The called workflow is off.',
            ],
            'deleted'                  => [
                function ( self $t ) {
                                    $t->workflows->workflows[ self::TARGET ] = null;
                },
                'The called workflow was deleted.',
            ],
            'not a Called by workflow' => [
                function ( self $t ) {
                                    $t->workflows->workflows[ self::TARGET ]['graph'] = self::graph( 'order_paid', [] );
                },
                'The called workflow doesn’t start with “Called by workflow” any more.',
            ],
            'no queue'                 => [
                function ( self $t ) {
                                    $t->queue->available = false;
                },
                'Calling a workflow needs Action Scheduler, which WooCommerce includes.',
            ],
            'no saved version'         => [
                function ( self $t ) {
                                    $t->workflows->versions[ self::TARGET ] = 0;
                },
                'The workflow has no saved version.',
            ],
        ];
    }

    /**
     * @dataProvider refusals
     * @param callable $change
     * @param string   $message
     */
    public function test_a_refused_call_is_skipped_with_its_reason_and_starts_nothing( callable $change, string $message ): void {
        $change( $this );
        $result = $this->call();

        $this->assertSame( 0, $result->run_id() );
        $this->assertFalse( $result->is_failed() );
        $this->assertSame( $message, $result->reason() );
        $this->assertCount( 1, $this->runs->runs, 'only the calling run' );
    }

    public function test_a_call_over_the_run_limit_is_refused_and_counted(): void {
        $this->workflows->workflows[ self::TARGET ]['settings'] = [
            'runLimit' => [
                'perHour' => 1,
                'perDay'  => null,
            ],
        ];
        $this->assertSame( 2, $this->call( '1.1' )->run_id() );
        $result = $this->call( '2.1' );

        $this->assertSame( 'The workflow is over its run limit.', $result->reason() );
        $this->assertSame( [ self::TARGET, 1 ], [ $this->runs->refused_starts[0][0], $this->runs->refused_starts[0][2] ] );
    }

    public function test_a_target_whose_inputs_are_broken_is_skipped_with_its_own_message(): void {
        $this->workflows->workflows[ self::TARGET ]['graph']['nodes'][0]['data']['config']['inputs'][0]['default'] = 'ten';

        $this->assertSame( 'The called workflow’s inputs need fixing before it can be called.', $this->call()->reason() );
    }

    public function test_a_target_that_needs_pro_is_refused_on_a_free_site(): void {
        if ( ! YAYMATIK_TEST_LITE ) {
            $this->markTestSkipped( 'The Pro suite has every step.' );
        }
        $this->workflows->workflows[ self::TARGET ]['graph']['nodes'][] = [
            'id'   => 'w',
            'kind' => 'action',
            'data' => [
                'block'  => 'wait_until',
                'config' => [],
            ],
        ];
        $this->assertSame( 'The called workflow needs YayMatik Pro.', $this->call()->reason() );
    }

    public function test_an_empty_step_key_fails_and_starts_nothing(): void {
        $result = $this->call( '', [], true );

        $this->assertTrue( $result->is_failed() );
        $this->assertArrayNotHasKey( 2, $this->runs->runs );
    }

    public function test_a_missing_calling_run_is_skipped(): void {
        $this->assertSame( 'The calling run is gone.', $this->call( '5.1', [], false, self::TARGET, 99 )->reason() );
    }

    public function test_a_wrong_type_fails_and_an_empty_required_input_skips(): void {
        $failed = $this->call( '5.1', [ 'percent' => [ 'text' => 'ten' ] ] );
        $this->assertTrue( $failed->is_failed() );
        $this->assertSame( 'Input “Percent”: “ten” isn’t a number here.', $failed->reason() );

        $this->add_target(
            [
                [
                    'label'    => 'Phone',
                    'required' => true,
                ],
            ]
        );
        $skipped = $this->call( '5.2', [ 'phone' => [ 'text' => '' ] ] );
        $this->assertFalse( $skipped->is_failed() );
        $this->assertSame( 'Input “Phone” is empty.', $skipped->reason() );
        $this->assertCount( 1, $this->runs->runs, 'only the calling run' );
    }

    public function test_depth_five_is_the_last_level(): void {
        $parent = $this->caller;
        for ( $level = 1; $level <= 5; $level++ ) {
            $this->add_target( [], 10 + $level );
            $result = $this->call( "{$level}.1", [ 'x' => [ 'text' => 'y' ] ], false, 10 + $level, $parent );
            $this->assertGreaterThan( 0, $result->run_id(), "level {$level}" );
            $parent = $result->run_id();
        }
        $this->add_target( [], 16 );
        $result = $this->call( '6.1', [], false, 16, $parent );
        $this->assertSame( 'Workflows started each other more than 5 levels deep.', $result->reason() );
    }

    public function test_a_workflow_never_calls_itself_or_one_above_it(): void {
        $this->workflows->workflows[1]['graph'] = self::graph( CalledBy::ID, [ 'inputs' => [] ] );
        $this->assertSame( 'The workflow is already running in this chain of runs.', $this->call( '1.1', [], false, 1 )->reason() );

        $child = $this->call( '2.1' )->run_id();
        $back  = $this->call( '3.1', [], false, 1, $child );
        $this->assertSame( 'The workflow is already running in this chain of runs.', $back->reason() );
    }

    public function test_a_hundred_and_one_calls_from_one_run_do_not_turn_the_target_off(): void {
        for ( $item = 1; $item <= 101; $item++ ) {
            $this->assertGreaterThan( 0, $this->call( "{$item}.1000" )->run_id(), "call {$item}" );
        }
        $this->assertSame( [], $this->workflows->deactivated );
        $this->assertCount( 102, $this->runs->runs );
    }

    public function test_a_reopened_call_finds_its_child_and_starts_none(): void {
        $first = $this->call()->run_id();
        $again = $this->call( '5.1000', [], true );

        $this->assertSame( $first, $again->run_id() );
        $this->assertCount( 2, $this->runs->runs );
        $this->assertCount( 1, $this->queue->jobs );
    }

    public function test_the_lookup_comes_before_the_checks(): void {
        $first = $this->call()->run_id();
        $this->workflows->workflows[ self::TARGET ]['status'] = 'inactive';

        $this->assertSame( $first, $this->call( '5.1000', [], true )->run_id() );
        $this->assertSame( 0, $this->call( '5.2000', [], true )->run_id(), 'another call is refused' );
    }

    public function test_a_failed_enqueue_leaves_the_child_queued(): void {
        $this->queue->succeeds = false;
        $result                = $this->call();

        $this->assertSame( 2, $result->run_id() );
        $this->assertSame( 'queued', $this->runs->runs[2]['status'] );
    }

    public function test_a_calls_count_toward_the_chained_limits(): void {
        $this->call( '1.1' );
        $this->call( '2.1' );
        $counts = $this->runs->recent_counts( self::TARGET, 60 );

        $this->assertSame( 2, $counts['chained'] );
        $this->assertSame( [ 'call:' => 2 ], $counts['subjects'] );
    }

    public function test_two_hundred_calls_make_one_subject_row(): void {
        for ( $i = 1; $i <= 200; $i++ ) {
            $this->runs->create_run(
                [
                    'workflow_id' => self::TARGET,
                    'version_id'  => 22,
                    'subject'     => "call:{$i}.1000",
                    'depth'       => 1,
                ]
            );
        }
        $counts = $this->runs->recent_counts( self::TARGET, 60 );

        $this->assertSame( 200, $counts['chained'] );
        $this->assertSame( [ 'call:' => 200 ], $counts['subjects'] );
    }
}
