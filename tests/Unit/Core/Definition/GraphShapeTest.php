<?php
namespace YayMatik\Tests\Unit\Core\Definition;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeContainer;
use YayMatik\Workflow\Core\Definition\GraphSchema;
use YayMatik\Workflow\Core\Definition\Validator;
use YayMatik\Workflow\Core\Steps\StepRegistry;

require_once dirname( __DIR__, 3 ) . '/Support/woocommerce-stubs.php';

/** Graph shape checks on save: each malformed graph's 400 and message; a valid graph's normalized form. */
final class GraphShapeTest extends TestCase {

    private const BAD_GRAPH = 'Invalid workflow graph.';
    private const BAD_ID    = 'Invalid or duplicate step id.';
    private const BAD_KIND  = 'Unknown step type.';
    private const TRIGGERS  = 'A workflow needs exactly one trigger.';
    private const BAD_EDGE  = 'Invalid connection between steps.';
    private const BAD_BOX   = 'Invalid step container.';

    /**
     * @param string      $id
     * @param string      $kind
     * @param string|null $block  Step id.
     * @param array       $config
     */
    private static function node( string $id, string $kind, ?string $block, array $config = [] ): array {
        return [
            'id'       => $id,
            'kind'     => $kind,
            'position' => [
                'x' => 0,
                'y' => 0,
            ],
            'data'     => [
                'block'  => $block,
                'config' => $config,
            ],
        ];
    }

    /**
     * @param string      $id
     * @param string      $source
     * @param string      $target
     * @param string|null $handle Branch.
     */
    private static function edge( string $id, string $source, string $target, ?string $handle = null ): array {
        return array_filter(
            [
                'id'           => $id,
                'source'       => $source,
                'target'       => $target,
                'sourceHandle' => $handle,
            ],
            fn( $value ) => null !== $value
        );
    }

    /** Trigger → condition → (then) action a, (otherwise) action b. */
    private static function valid(): array {
        return [
            'nodes' => [
                self::node( 't', 'trigger', 'order_created' ),
                self::node( 'c', 'condition', 'condition' ),
                self::node( 'a', 'action', 'add_order_note', [ 'note' => 'Hi' ] ),
                self::node( 'b', 'action', null ),
            ],
            'edges' => [
                self::edge( 'e1', 't', 'c' ),
                self::edge( 'e2', 'c', 'a', 'then' ),
                self::edge( 'e3', 'c', 'b', 'otherwise' ),
            ],
        ];
    }

    /**
     * The valid graph with one value replaced.
     *
     * @param array $path  Keys down to the value, e.g. [ 'nodes', 3, 'id' ].
     * @param mixed $value
     */
    private static function with( array $path, $value ): array {
        $graph = self::valid();
        $ref   = &$graph;
        foreach ( $path as $key ) {
            $ref = &$ref[ $key ];
        }
        $ref = $value;
        return $graph;
    }

    /**
     * The valid graph with one more node or edge.
     *
     * @param string $key   'nodes' or 'edges'.
     * @param mixed  $entry Node or edge.
     */
    private static function plus( string $key, $entry ): array {
        $graph           = self::valid();
        $graph[ $key ][] = $entry;
        return $graph;
    }

    public function malformed(): array {
        return [
            'not an array'             => [ 'graph', self::BAD_GRAPH ],
            'no edges key'             => [ [ 'nodes' => [] ], self::BAD_GRAPH ],
            'nodes not a list'         => [
                [
                    'nodes' => 'x',
                    'edges' => [],
                ],
                self::BAD_GRAPH,
            ],
            'duplicate id'             => [ self::with( [ 'nodes', 3, 'id' ], 'a' ), self::BAD_ID ],
            'bad id characters'        => [ self::with( [ 'nodes', 3, 'id' ], 'b b' ), self::BAD_ID ],
            'node not an array'        => [ self::plus( 'nodes', 'x' ), self::BAD_ID ],
            'unknown kind'             => [ self::with( [ 'nodes', 3, 'kind' ], 'loop' ), self::BAD_KIND, 'b' ],
            'unknown step'             => [ self::with( [ 'nodes', 2, 'data', 'block' ], 'nope' ), self::BAD_KIND, 'a' ],
            'step of another kind'     => [ self::with( [ 'nodes', 2, 'data', 'block' ], 'condition' ), self::BAD_KIND, 'a' ],
            'condition unchosen'       => [ self::with( [ 'nodes', 1, 'data', 'block' ], null ), self::BAD_KIND, 'c' ],
            'two triggers'             => [ self::plus( 'nodes', self::node( 't2', 'trigger', null ) ), self::TRIGGERS ],
            'no trigger'               => [ self::with( [ 'nodes', 0, 'kind' ], 'action' ), self::BAD_KIND, 't' ],
            'no trigger at all'        => [
                [
                    'nodes' => array_slice( self::valid()['nodes'], 1 ),
                    'edges' => [],
                ],
                self::TRIGGERS,
            ],
            'wrong branch handle'      => [ self::with( [ 'edges', 1, 'sourceHandle' ], 'yes' ), self::BAD_EDGE ],
            'condition no handle'      => [ self::with( [ 'edges', 1 ], self::edge( 'e2', 'c', 'a' ) ), self::BAD_EDGE ],
            'action with a handle'     => [ self::with( [ 'edges', 0, 'sourceHandle' ], 'then' ), self::BAD_EDGE ],
            'two parents'              => [ self::plus( 'edges', self::edge( 'e4', 't', 'a' ) ), self::BAD_EDGE ],
            'two children, one handle' => [ self::with( [ 'edges', 2, 'sourceHandle' ], 'then' ), self::BAD_EDGE ],
            'edge into the trigger'    => [ self::plus( 'edges', self::edge( 'e4', 'a', 't' ) ), self::BAD_EDGE ],
            'edge to itself'           => [ self::plus( 'edges', self::edge( 'e4', 'a', 'a' ) ), self::BAD_EDGE ],
            'edge to unknown step'     => [ self::plus( 'edges', self::edge( 'e4', 'a', 'zz' ) ), self::BAD_EDGE ],
            'duplicate edge id'        => [ self::with( [ 'edges', 2, 'id' ], 'e1' ), self::BAD_EDGE ],
            'edge not an array'        => [ self::plus( 'edges', 'x' ), self::BAD_EDGE ],
        ];
    }

    /**
     * @dataProvider malformed
     *
     * @param mixed       $graph
     * @param string      $message Exact message.
     * @param string|null $node_id Node the error names.
     */
    public function test_malformed_graph_is_a_400( $graph, string $message, ?string $node_id = null ): void {
        $result = Validator::prepare_changes( [ 'graph' => $graph ] );

        $this->assertInstanceOf( \WP_Error::class, $result );
        $this->assertSame( 'yaymatik_invalid_workflow', $result->get_error_code() );
        $this->assertSame( $message, $result->get_error_message() );
        $expected = [ 'status' => 400 ];
        if ( null !== $node_id ) {
            $expected['nodeId'] = $node_id;
        }
        $this->assertSame( $expected, $result->get_error_data() );
    }

    public function test_valid_graph_is_normalized(): void {
        $graph                               = self::valid();
        $graph['nodes'][0]['position']       = [
            'x' => '12',
            'y' => 'junk',
        ];
        $graph['nodes'][0]['extra']          = 'dropped';
        $graph['edges'][0]['animated']       = true;
        $graph['nodes'][2]['data']['config'] = [
            'note' => " Hi\r\nthere ",
            'type' => 'customer',
        ];

        $prepared = Validator::prepare_changes( [ 'graph' => $graph ] )['graph'];

        // schemaVersion always first.
        $this->assertSame( [ 'schemaVersion', 'nodes', 'edges' ], array_keys( $prepared ) );
        $this->assertSame( 2, $prepared['schemaVersion'] );
        $this->assertSame( [ 'id', 'kind', 'position', 'data' ], array_keys( $prepared['nodes'][0] ) );
        $this->assertSame(
            [
                'x' => 12.0,
                'y' => 0.0,
            ],
            $prepared['nodes'][0]['position']
        );
        $this->assertSame(
            [
                'type' => 'customer',
                'note' => "Hi\nthere",
            ],
            $prepared['nodes'][2]['data']['config']
        );
        $this->assertSame(
            [
                'block'  => null,
                'config' => [],
            ],
            $prepared['nodes'][3]['data']
        );
        $this->assertSame(
            [
                [
                    'id'     => 'e1',
                    'source' => 't',
                    'target' => 'c',
                ],
                [
                    'id'           => 'e2',
                    'source'       => 'c',
                    'target'       => 'a',
                    'sourceHandle' => 'then',
                ],
                [
                    'id'           => 'e3',
                    'source'       => 'c',
                    'target'       => 'b',
                    'sourceHandle' => 'otherwise',
                ],
            ],
            $prepared['edges']
        );
    }

    public function test_same_graph_ignores_what_normalizing_drops(): void {
        $noisy                         = self::valid();
        $noisy['nodes'][0]['selected'] = true;
        $other                         = self::with( [ 'nodes', 2, 'data', 'config', 'note' ], 'Bye' );

        $this->assertTrue( GraphSchema::same( self::valid(), $noisy ) );
        $this->assertFalse( GraphSchema::same( self::valid(), $other ) );
        $this->assertTrue( GraphSchema::same( null, null ) );
        $this->assertFalse( GraphSchema::same( self::valid(), null ) );
    }

    public function test_same_graph_ignores_positions(): void {
        $moved = self::with(
            [ 'nodes', 2, 'position' ],
            [
                'x' => 120,
                'y' => 340,
            ]
        );

        $this->assertTrue( GraphSchema::same( self::valid(), $moved ) );
    }

    public function test_logic_and_layout_round_trip(): void {
        $graph  = GraphSchema::prepare(
            self::with(
                [ 'nodes', 2, 'position' ],
                [
                    'x' => 120,
                    'y' => 340.5,
                ]
            )
        );
        $logic  = GraphSchema::logic( $graph );
        $layout = GraphSchema::layout( $graph );

        $this->assertArrayNotHasKey( 'position', $logic['nodes'][0] );
        $this->assertSame( $graph['edges'], $logic['edges'] );
        $this->assertSame(
            [
                'x' => 120.0,
                'y' => 340.5,
            ],
            $layout['a']
        );
        $this->assertSame( $graph, GraphSchema::prepare( GraphSchema::with_layout( $logic, $layout ) ) );
        $this->assertSame( $layout, GraphSchema::layout( GraphSchema::with_layout( $logic, json_decode( wp_json_encode( $layout ), true ) ) ) );
    }

    public function test_a_step_missing_from_the_layout_sits_at_0_0(): void {
        $logic = GraphSchema::logic( GraphSchema::prepare( self::valid() ) );

        $this->assertSame(
            [
                'x' => 0.0,
                'y' => 0.0,
            ],
            GraphSchema::with_layout( $logic, [] )['nodes'][1]['position']
        );
    }

    public function test_graph_helpers(): void {
        $graph = self::valid();

        $this->assertSame( 't', GraphSchema::trigger( $graph['nodes'] )['id'] );
        $this->assertNull( GraphSchema::trigger( array_slice( $graph['nodes'], 1 ) ) );
        $this->assertSame(
            [
                'c' => 't',
                'a' => 'c',
                'b' => 'c',
            ],
            GraphSchema::parents( $graph['edges'] )
        );
        $this->assertSame( [ 't', 'c', 'a', 'b' ], array_keys( GraphSchema::by_id( $graph['nodes'] ) ) );
        $this->assertSame( 'add_order_note', GraphSchema::by_id( $graph['nodes'] )['a']['data']['block'] );
    }

    public function test_new_workflow_without_graph_is_one_unchosen_trigger(): void {
        $new = Validator::prepare_new( [] );

        $this->assertSame( 'New workflow', $new['name'] );
        $this->assertSame( [ 'trigger' ], array_column( $new['graph']['nodes'], 'id' ) );
        $this->assertNull( $new['graph']['nodes'][0]['data']['block'] );
        $this->assertSame( [], $new['graph']['edges'] );
    }

    public function test_missing_schema_version_reads_as_1(): void {
        $this->assertSame( 1, GraphSchema::version( self::valid() ) );
        $this->assertSame( 1, GraphSchema::version( [ 'schemaVersion' => 1 ] ) );
        $this->assertNull( GraphSchema::version( [ 'schemaVersion' => '1' ] ) );
        $this->assertNull( GraphSchema::version( [ 'schemaVersion' => 0 ] ) );
    }

    public function test_an_old_graph_without_version_equals_the_same_graph_saved_today(): void {
        $saved = Validator::prepare_changes( [ 'graph' => self::valid() ] )['graph'];

        $this->assertArrayNotHasKey( 'schemaVersion', self::valid() );
        $this->assertTrue( GraphSchema::same( self::valid(), $saved ), 'no false "Draft changes"' );
        $this->assertSame( $saved, GraphSchema::prepare( $saved ), 'preparing twice changes nothing' );
    }

    public function test_a_version_1_graph_saves_as_version_2_and_reads_unchanged(): void {
        $v1                  = self::valid();
        $v1['schemaVersion'] = 1;

        $saved = GraphSchema::prepare( $v1 );

        $this->assertSame( 2, $saved['schemaVersion'] );
        $this->assertSame( [ 'id', 'kind', 'position', 'data' ], array_keys( $saved['nodes'][0] ), 'no parentId outside a container' );
        $this->assertSame( [ 'then', 'otherwise' ], array_column( array_slice( $saved['edges'], 1 ), 'sourceHandle' ) );
        $this->assertTrue( GraphSchema::same( $v1, $saved ), 'a 1.0 graph doesn\'t read as edited' );
    }

    public function test_a_newer_schema_version_is_a_400(): void {
        $graph                  = self::valid();
        $graph['schemaVersion'] = 3;
        $result                 = Validator::prepare_changes( [ 'graph' => $graph ] );

        $this->assertInstanceOf( \WP_Error::class, $result );
        $this->assertSame( [ 'status' => 400 ], $result->get_error_data() );
        $this->assertSame( 'This workflow was saved by a newer version of YayMatik. Update the plugin to edit it.', $result->get_error_message() );

        $graph['schemaVersion'] = 'one';
        $this->assertSame( 'Invalid workflow graph.', Validator::prepare_changes( [ 'graph' => $graph ] )->get_error_message() );
    }

    /**
     * Runs the check with the fake container registered as `fake_container`.
     *
     * @param callable $check
     * @return mixed What the check returns.
     */
    private static function with_container( callable $check ) {
        $steps = new \ReflectionProperty( StepRegistry::class, 'steps' );
        $steps->setAccessible( true );
        $before = StepRegistry::all();
        $steps->setValue( null, $before + [ 'fake_container' => new FakeContainer() ] );
        try {
            return $check();
        } finally {
            $steps->setValue( null, $before );
        }
    }

    /** Trigger → loop; loop (body) → a → b inside it; loop (done) → c after it. */
    private static function looped(): array {
        $a             = self::node( 'a', 'action', 'add_order_note', [ 'note' => 'Hi' ] );
        $a['parentId'] = 'loop';
        $b             = self::node( 'b', 'action', null );
        $b['parentId'] = 'loop';
        return [
            'nodes' => [
                self::node( 't', 'trigger', 'order_created' ),
                self::node( 'loop', 'action', 'fake_container' ),
                $a,
                $b,
                self::node( 'c', 'action', null ),
            ],
            'edges' => [
                self::edge( 'e1', 't', 'loop' ),
                self::edge( 'e2', 'loop', 'a', 'body' ),
                self::edge( 'e3', 'a', 'b' ),
                self::edge( 'e4', 'loop', 'c', 'done' ),
            ],
        ];
    }

    public function test_steps_in_a_container_keep_their_parent(): void {
        $prepared = self::with_container( fn() => GraphSchema::prepare( self::looped() ) );

        $this->assertIsArray( $prepared );
        $nodes = GraphSchema::by_id( $prepared['nodes'] );
        $this->assertSame( [ 'id', 'kind', 'parentId', 'position', 'data' ], array_keys( $nodes['a'] ) );
        $this->assertSame( [ 'loop', 'loop' ], [ $nodes['a']['parentId'], $nodes['b']['parentId'] ] );
        $this->assertArrayNotHasKey( 'parentId', $nodes['c'] );
        $this->assertSame( [ null, 'body', null, 'done' ], array_map( fn( $edge ) => $edge['sourceHandle'] ?? null, $prepared['edges'] ) );
    }

    /**
     * The looped graph with one value set, or removed when `$value` is null.
     *
     * @param array $path  Keys down to the value.
     * @param mixed $value
     */
    private static function looped_with( array $path, $value ): array {
        $graph = self::looped();
        $last  = array_pop( $path );
        $ref   = &$graph;
        foreach ( $path as $key ) {
            $ref = &$ref[ $key ];
        }
        if ( null === $value ) {
            unset( $ref[ $last ] );
        } else {
            $ref[ $last ] = $value;
        }
        return $graph;
    }

    public function bad_containers(): array {
        return [
            'body step without parent'   => [ self::looped_with( [ 'nodes', 2, 'parentId' ], null ), self::BAD_EDGE ],
            'step after body, no parent' => [ self::looped_with( [ 'nodes', 3, 'parentId' ], null ), self::BAD_EDGE ],
            'done step inside'           => [ self::looped_with( [ 'nodes', 4, 'parentId' ], 'loop' ), self::BAD_EDGE ],
            'parent not a container'     => [ self::looped_with( [ 'nodes', 4, 'parentId' ], 'a' ), self::BAD_BOX, 'c' ],
            'parent unknown'             => [ self::looped_with( [ 'nodes', 4, 'parentId' ], 'zz' ), self::BAD_BOX, 'c' ],
            'parent itself'              => [ self::looped_with( [ 'nodes', 1, 'parentId' ], 'loop' ), self::BAD_BOX, 'loop' ],
            'trigger with a parent'      => [ self::looped_with( [ 'nodes', 0, 'parentId' ], 'loop' ), self::BAD_BOX, 't' ],
            'parent not a string'        => [ self::looped_with( [ 'nodes', 4, 'parentId' ], 5 ), self::BAD_BOX, 'c' ],
            'containers in each other'   => [ self::looped_with( [ 'nodes', 1, 'parentId' ], 'loop2' ), self::BAD_BOX, 'loop' ],
            'container without a handle' => [ self::looped_with( [ 'edges', 3, 'sourceHandle' ], null ), self::BAD_EDGE ],
            'container handle unknown'   => [ self::looped_with( [ 'edges', 3, 'sourceHandle' ], 'later' ), self::BAD_EDGE ],
            'body handle on an action'   => [ self::looped_with( [ 'edges', 2, 'sourceHandle' ], 'body' ), self::BAD_EDGE ],
        ];
    }

    /**
     * @dataProvider bad_containers
     *
     * @param array       $graph
     * @param string      $message
     * @param string|null $node_id
     */
    public function test_a_malformed_container_is_a_400( array $graph, string $message, ?string $node_id = null ): void {
        if ( 'loop2' === ( $graph['nodes'][1]['parentId'] ?? '' ) ) {
            $other             = self::node( 'loop2', 'action', 'fake_container' );
            $other['parentId'] = 'loop';
            $graph['nodes'][]  = $other;
        }
        $result = self::with_container( fn() => GraphSchema::prepare( $graph ) );

        $this->assertInstanceOf( \WP_Error::class, $result );
        $this->assertSame( $message, $result->get_error_message() );
        $this->assertSame( $node_id, $result->get_error_data()['nodeId'] ?? null );
    }

    public function test_a_kept_container_this_site_cant_read_keeps_its_steps(): void {
        $graph                              = self::looped();
        $graph['nodes'][1]['data']['block'] = 'gone_loop';

        $prepared = GraphSchema::prepare( $graph, [ $graph['nodes'][1] ] );

        $this->assertIsArray( $prepared );
        $this->assertSame( 'loop', GraphSchema::by_id( $prepared['nodes'] )['a']['parentId'] );
    }

    public function test_a_kept_step_this_site_cant_read_keeps_its_handles(): void {
        $kept  = self::node( 'x', 'action', 'gone_split', [ 'weights' => [ 50, 50 ] ] );
        $graph = [
            'nodes' => [
                self::node( 't', 'trigger', 'order_created' ),
                $kept,
                self::node( 'a', 'action', null ),
            ],
            'edges' => [
                self::edge( 'e1', 't', 'x' ),
                self::edge( 'e2', 'x', 'a', 'variant_a' ),
            ],
        ];

        $prepared = GraphSchema::prepare( $graph, [ $kept ] );
        $this->assertIsArray( $prepared );
        $this->assertSame( 'variant_a', $prepared['edges'][1]['sourceHandle'] );

        $graph['edges'][1]['sourceHandle'] = 'not an id';
        $this->assertSame( self::BAD_EDGE, GraphSchema::prepare( $graph, [ $kept ] )->get_error_message() );
    }

    public function test_no_step_follows_a_step_that_ends_the_run(): void {
        $graph = [
            'nodes' => [
                self::node( 't', 'trigger', 'order_created' ),
                self::node( 's', 'action', 'stop' ),
                self::node( 'a', 'action', 'add_order_note', [ 'note' => 'Hi' ] ),
            ],
            'edges' => [ self::edge( 'e1', 't', 's' ) ],
        ];
        $this->assertIsArray( GraphSchema::prepare( $graph ) );

        $graph['edges'][] = self::edge( 'e2', 's', 'a' );
        $result           = GraphSchema::prepare( $graph );
        $this->assertInstanceOf( \WP_Error::class, $result );
        $this->assertSame( self::BAD_EDGE, $result->get_error_message() );
    }
}
