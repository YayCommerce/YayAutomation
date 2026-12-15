<?php
namespace YayMatik\Tests\Support;

use YayMatik\Workflow\Actions\ForEachItem;
use YayMatik\Workflow\Core\Data\Ref;
use YayMatik\Workflow\Core\Data\RefResolver;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Runtime\Executor;
use YayMatik\Workflow\Core\Steps\Step;
use YayMatik\Workflow\Core\Steps\StepResult;

/** Runs of a For each over a fake order's items, through the real Executor on fakes. Load woocommerce-stubs.php first. */
trait LoopRuns {

    /** @var FakeRunRepository */
    private $runs;

    /** @var FakeGraphSource */
    private $graphs;

    /** @var FakeQueue */
    private $queue;

    /** @var FakeClock */
    private $clock;

    /** @var FakeWorkflows Workflow 9, active. */
    private $workflows;

    /** @var Step[] Step type id => step. */
    private $steps = [];

    /** @var \WC_Order_Item_Product[] Item id => the order item the resolver finds; unset one to delete it. */
    private $items = [];

    /** @var (\WC_Order|false)[] Order id => an order a loop over orders finds besides the trigger's order 5; `false` = gone; an id not listed is the trigger's order. */
    private $orders = [];

    /** @var array Values the body's `read` step saw, one list per pass. */
    private $seen = [];

    private function set_up_runs(): void {
        $this->runs                    = new FakeRunRepository();
        $this->graphs                  = new FakeGraphSource();
        $this->queue                   = new FakeQueue();
        $this->clock                   = new FakeClock();
        $this->workflows               = new FakeWorkflows();
        $this->workflows->workflows[9] = [
            'id'     => '9',
            'status' => 'active',
            'graph'  => [],
        ];
        $this->items                   = [];
        $this->orders                  = [];
        $this->seen                    = [];
        $this->steps                   = [
            'for_each' => new ForEachItem(),
            'act'      => new FakeStep( 'act' ),
            'read'     => new FakeStep(
                'read',
                function ( Scope $scope ): StepResult {
                    $this->seen[] = [ $scope->get( 'loop.index' ), $scope->get( 'loop.item.name' ), $scope->get( 'run.path' ) ];
                    return StepResult::ok( [ 'to' => (string) $scope->get( 'loop.item.name' ) ] );
                }
            ),
        ];
    }

    /**
     * Order items named after `$names`, ids from 101.
     *
     * @param string[] $names
     */
    private function order_items( array $names ): void {
        foreach ( array_values( $names ) as $i => $name ) {
            $id                 = 101 + $i;
            $this->items[ $id ] = new \WC_Order_Item_Product(
                [
                    'id'       => $id,
                    'name'     => $name,
                    'quantity' => 1,
                    'total'    => 10.0,
                ]
            );
        }
    }

    /**
     * A graph from a trigger `t` down. Nodes: id => [ block, config, parent? ]. Edges: [ source, target, handle? ].
     *
     * @param array $nodes
     * @param array $edges
     */
    private function graph( array $nodes, array $edges ): void {
        $graph = [
            'nodes' => [
                [
                    'id'   => 't',
                    'kind' => 'trigger',
                    'data' => [
                        'block'  => 'order_created',
                        'config' => [],
                    ],
                ],
            ],
            'edges' => [],
        ];
        foreach ( $nodes as $id => $node ) {
            $graph['nodes'][] = [
                'id'   => $id,
                'kind' => 'action',
                'data' => [
                    'block'  => $node[0],
                    'config' => $node[1],
                ],
            ] + ( isset( $node[2] ) ? [ 'parentId' => $node[2] ] : [] );
        }
        foreach ( $edges as $edge ) {
            $graph['edges'][] = [
                'source'       => $edge[0],
                'target'       => $edge[1],
                'sourceHandle' => $edge[2] ?? null,
            ];
        }
        $this->graphs->graphs[3] = $graph;
    }

    /** A claimed run on order 5, whose items are `$this->items`. */
    private function new_run(): int {
        $id = $this->runs->create_run(
            [
                'workflow_id' => 9,
                'version_id'  => 3,
                'scope'       => [ 'trigger' => [ 'order' => ( new Ref( 'order', 5 ) )->to_json() ] ],
            ]
        );
        $this->runs->claim_run( $id, [ 'queued' ] );
        return $id;
    }

    /**
     * Claims and runs a slice, as the Worker does; a new resolver each time, as each slice reads fresh data.
     *
     * @param int $id
     */
    private function slice( int $id ): string {
        $this->runs->claim_run( $id, [ 'queued', 'waiting', 'running' ] );
        $order    = new FakeOrder(
            [
                'id'         => 5,
                'total'      => 20.0,
                'line_items' => $this->items,
            ]
        );
        $items    = $this->items;
        $executor = new Executor(
            $this->runs,
            $this->graphs,
            $this->queue,
            $this->workflows,
            $this->clock,
            fn( string $block ) => $this->steps[ $block ] ?? null,
            fn() => new RefResolver(
                [
                    'order'      => fn( string $id ) => array_key_exists( (int) $id, $this->orders ) ? ( false === $this->orders[ (int) $id ] ? null : $this->orders[ (int) $id ] ) : $order,
                    'customer'   => fn( string $id ) => $this->orders[ (int) substr( $id, strlen( 'order:' ) ) ] ?? null,
                    'order_item' => fn( string $item ) => $items[ (int) $item ] ?? null,
                ]
            )
        );
        return $executor->run( $this->runs->find_run( $id ) );
    }

    /**
     * `step@iteration` => status, in the order they ran.
     *
     * @param int $id
     */
    private function rows( int $id ): array {
        $rows = [];
        foreach ( $this->runs->steps( $id ) as $row ) {
            $rows[ $row['step_id'] . '@' . $row['iteration'] ] = $row['status'];
        }
        return $rows;
    }

    /**
     * The row of a step, the last one when it repeats.
     *
     * @param int    $id
     * @param string $step_id
     */
    private function row( int $id, string $step_id ): array {
        $rows = array_values( array_filter( $this->runs->steps( $id ), fn( array $row ) => $row['step_id'] === $step_id ) );
        return (array) end( $rows );
    }

    /**
     * The wait's time is up.
     *
     * @param int $id
     */
    private function wake( int $id ): void {
        $run              = $this->runs->find_run( $id );
        $this->clock->now = strtotime( $run['wait_until'] . ' UTC' );
        $this->runs->now  = $run['wait_until'];
    }
}
