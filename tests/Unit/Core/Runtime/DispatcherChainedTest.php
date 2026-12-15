<?php
namespace YayMatik\Tests\Unit\Core\Runtime;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeGraphSource;
use YayMatik\Tests\Support\FakeOrder;
use YayMatik\Tests\Support\FakeQueue;
use YayMatik\Tests\Support\FakeRunRepository;
use YayMatik\Tests\Support\FakeWorkflows;
use YayMatik\Workflow\Core\Runtime\Dispatcher;
use YayMatik\Workflow\Triggers\OrderStatusChanged;

require_once dirname( __DIR__, 3 ) . '/Support/woocommerce-stubs.php';

/** Runs started by other runs: their own limits, which refuse a start and never turn a workflow off. */
final class DispatcherChainedTest extends TestCase {

    private const ROOT = 1;

    /** @var FakeRunRepository */
    private $runs;

    /** @var FakeWorkflows */
    private $workflows;

    /** @var OrderStatusChanged */
    private $trigger;

    /** @var Dispatcher */
    private $dispatcher;

    protected function setUp(): void {
        $this->runs      = new FakeRunRepository();
        $this->workflows = new FakeWorkflows();
        $this->trigger   = new OrderStatusChanged();
        $graph           = [
            'nodes' => [
                [
                    'id'   => 't',
                    'kind' => 'trigger',
                    'data' => [
                        'block'  => OrderStatusChanged::ID,
                        'config' => $this->trigger->sanitize( [] ),
                    ],
                ],
            ],
            'edges' => [],
        ];

        $this->workflows->workflows[1] = [
            'id'     => '1',
            'name'   => 'Listener',
            'status' => 'active',
            'graph'  => $graph,
        ];
        $this->workflows->versions[1]  = 11;
        $this->runs->create_run(
            [
                'workflow_id' => 9,
                'version_id'  => 19,
                'subject'     => 'interval:1',
            ]
        );
        $this->dispatcher = new Dispatcher( $this->runs, new FakeQueue(), $this->workflows, function (): void {}, fn() => $this->runs->runs[ self::ROOT ], fn() => [] );
        FakeOrder::$found = [];
    }

    protected function tearDown(): void {
        FakeOrder::$found = [];
    }

    private function order( int $id ): array {
        FakeOrder::$found[ $id ] = new FakeOrder(
            [
                'id'   => $id,
                'type' => 'shop_order',
            ]
        );
        return [
            'order_id' => $id,
            'from'     => 'pending',
            'to'       => 'processing',
        ];
    }

    /**
     * Starts of the listener by the root run, one per order.
     *
     * @param int $count
     */
    private function start( int $count ): array {
        $ids = [];
        for ( $i = 1; $i <= $count; $i++ ) {
            $ids[] = $this->dispatcher->start_run( $this->workflows->workflows[1], $this->trigger, $this->order( 1000 + $i ), $this->runs->runs[ self::ROOT ] );
        }
        return $ids;
    }

    public function test_a_loop_of_1100_chained_runs_starts_them_all_and_turns_nothing_off(): void {
        $ids = $this->start( 1100 );

        $this->assertNotContains( 0, $ids );
        $this->assertSame( [], $this->workflows->deactivated );
        $this->assertSame( 2, $this->runs->count_queries, 'recent counts once, the root run’s tree once' );
    }

    public function test_events_of_a_loop_are_all_collected_and_flushed(): void {
        for ( $i = 1; $i <= 1200; $i++ ) {
            $this->dispatcher->collect( $this->trigger, $this->order( 1000 + $i ) );
        }
        $this->dispatcher->flush();

        $this->assertCount( 1201, $this->runs->runs );
        $this->assertSame( [], $this->workflows->deactivated );
        $this->assertSame( 2, $this->runs->count_queries );
        $this->assertNull( $this->runs->runs[ self::ROOT ]['error'] );
    }

    public function test_direct_runs_still_pause_the_workflow_at_the_ceiling(): void {
        $this->runs->recent[1] = [ 'direct' => Dispatcher::CEILING ];

        $this->assertSame( 0, $this->dispatcher->start_run( $this->workflows->workflows[1], $this->trigger, $this->order( 1001 ) ) );
        $this->assertSame( [ 1 ], $this->workflows->deactivated );
    }

    public function test_chained_runs_do_not_count_toward_the_ceiling(): void {
        $this->runs->recent[1] = [ 'chained' => Dispatcher::CEILING * 2 ];

        $this->assertGreaterThan( 0, $this->dispatcher->start_run( $this->workflows->workflows[1], $this->trigger, $this->order( 1001 ) ) );
        $this->assertSame( [], $this->workflows->deactivated );
    }

    public function test_a_start_over_the_chained_ceiling_is_refused_and_noted_once_on_the_root_run(): void {
        $this->runs->recent[1]                    = [ 'chained' => Dispatcher::CHAINED_CEILING ];
        $this->runs->runs[ self::ROOT ]['status'] = 'completed';

        $ids = $this->start( 3 );
        $this->dispatcher->flush();

        $this->assertSame( [ 0, 0, 0 ], $ids );
        $this->assertSame( [], $this->workflows->deactivated );
        $this->assertSame( 'completed', $this->runs->runs[ self::ROOT ]['status'] );
        $this->assertSame( '3 runs of “Listener” were not started: chained run limit.', $this->runs->runs[ self::ROOT ]['error'] );
        $this->assertCount( 1, $this->runs->runs );
    }

    public function test_starts_in_this_request_count_toward_the_chained_ceiling(): void {
        $this->runs->recent[1] = [ 'chained' => Dispatcher::CHAINED_CEILING - 1 ];

        $ids = $this->start( 3 );

        $this->assertSame( [ true, false, false ], array_map( 'boolval', $ids ) );
        $this->assertSame( [], $this->workflows->deactivated );
    }

    public function test_a_direct_start_is_not_refused_by_the_chained_ceiling(): void {
        $this->runs->recent[1] = [ 'chained' => Dispatcher::CHAINED_CEILING ];

        $this->assertGreaterThan( 0, $this->dispatcher->start_run( $this->workflows->workflows[1], $this->trigger, $this->order( 1001 ) ) );
    }

    public function test_a_root_run_with_a_full_tree_refuses_further_starts_and_turns_nothing_off(): void {
        $this->runs->tree[ self::ROOT ] = Dispatcher::TREE_LIMIT;

        $ids = $this->start( 2 );
        $this->dispatcher->flush();

        $this->assertSame( [ 0, 0 ], $ids );
        $this->assertSame( [], $this->workflows->deactivated );
        $this->assertStringContainsString( '2 runs of “Listener”', $this->runs->runs[ self::ROOT ]['error'] );
    }

    public function test_a_note_is_added_to_the_error_a_root_run_already_has(): void {
        $this->runs->runs[ self::ROOT ]['error'] = 'Stopped at 500 items, the limit per run (Settings).';
        $this->runs->tree[ self::ROOT ]          = Dispatcher::TREE_LIMIT;

        $this->start( 1 );
        $this->dispatcher->flush();

        $this->assertSame( "Stopped at 500 items, the limit per run (Settings).\n1 runs of “Listener” were not started: chained run limit.", $this->runs->runs[ self::ROOT ]['error'] );
    }
}
