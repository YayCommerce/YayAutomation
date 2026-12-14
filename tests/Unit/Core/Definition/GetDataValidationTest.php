<?php
namespace YayMatik\Tests\Unit\Core\Definition;

use PHPUnit\Framework\TestCase;
use YayMatik\Workflow\Core\Definition\GraphSchema;
use YayMatik\Workflow\Core\Definition\Messages;
use YayMatik\Workflow\Core\Definition\Validator;

require_once dirname( __DIR__, 3 ) . '/Support/woocommerce-stubs.php';

/** Get data steps and the For each that reads their list: where a list may be read, what filters may name, what no text can insert. */
final class GetDataValidationTest extends TestCase {

    private static function node( string $id, string $kind, string $block, array $config, ?string $container = null ): array {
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
        ] + ( $container ? [ 'parentId' => $container ] : [] );
    }

    private static function edge( string $source, string $target, ?string $handle = null ): array {
        return [
            'id'     => "$source-$target",
            'source' => $source,
            'target' => $target,
        ] + ( $handle ? [ 'sourceHandle' => $handle ] : [] );
    }

    /**
     * Trigger → [Get orders] → For each over `$source` → body: note. `$order` puts Get orders after the loop instead.
     *
     * @param string $source
     * @param array  $get
     * @param bool   $before
     */
    private static function graph( string $source, array $get = [], bool $before = true ): array {
        $nodes = [
            self::node( 't', 'trigger', 'order_status_changed', [] ),
            self::node( 'get', 'action', 'get_orders', $get ),
            self::node( 'fe', 'action', 'for_each', [ 'source' => $source ] ),
            self::node( 'note', 'action', 'add_order_note', [ 'note' => 'x' ], 'fe' ),
        ];
        $edges = $before
            ? [ self::edge( 't', 'get' ), self::edge( 'get', 'fe' ), self::edge( 'fe', 'note', 'body' ) ]
            : [ self::edge( 't', 'fe' ), self::edge( 'fe', 'note', 'body' ), self::edge( 'fe', 'get', 'done' ) ];
        $graph = GraphSchema::prepare(
            [
                'nodes' => $nodes,
                'edges' => $edges,
            ]
        );
        self::assertIsArray( $graph, is_wp_error( $graph ) ? $graph->get_error_message() : '' );
        return $graph;
    }

    /**
     * @param array  $graph
     * @param string $node
     * @return string[] Messages of the issues on a node.
     */
    private static function issues( array $graph, string $node ): array {
        $all = Validator::errors(
            [
                'name'  => 'Get',
                'graph' => $graph,
            ]
        );
        return array_values( array_map( fn( array $issue ) => $issue['message'], array_filter( $all, fn( array $issue ) => ( $issue['nodeId'] ?? '' ) === $node ) ) );
    }

    private static function rule( string $field, string $operator, string $value ): array {
        return [
            'match' => 'all',
            'rules' => [
                [
                    'field'     => $field,
                    'operator'  => $operator,
                    'value'     => $value,
                    'valueType' => 'value',
                ],
            ],
        ];
    }

    public function test_for_each_reads_a_get_data_list_from_a_step_above_it(): void {
        $this->assertSame( [], self::issues( self::graph( 'steps.get.orders' ), 'fe' ) );
    }

    public function test_for_each_refuses_a_list_from_a_step_that_is_not_above_it_or_that_does_not_exist(): void {
        $below = self::graph( 'steps.get.orders', [], false );
        $this->assertSame( [ Messages::get( 'forEachList' ) ], self::issues( $below, 'fe' ) );
        $this->assertSame( [ Messages::get( 'forEachList' ) ], self::issues( self::graph( 'steps.nope.orders' ), 'fe' ) );
        $this->assertSame( [ Messages::get( 'forEachList' ) ], self::issues( self::graph( 'steps.get.customers' ), 'fe' ), 'the list is of the step that gave it' );
    }

    public function test_for_each_refuses_a_list_made_inside_a_finished_loop(): void {
        $graph = GraphSchema::prepare(
            [
                'nodes' => [
                    self::node( 't', 'trigger', 'order_status_changed', [] ),
                    self::node( 'a', 'action', 'for_each', [ 'source' => 'order.items' ] ),
                    self::node( 'get', 'action', 'get_orders', [], 'a' ),
                    self::node( 'b', 'action', 'for_each', [ 'source' => 'steps.get.orders' ] ),
                    self::node( 'note', 'action', 'add_order_note', [ 'note' => 'x' ], 'b' ),
                ],
                'edges' => [ self::edge( 't', 'a' ), self::edge( 'a', 'get', 'body' ), self::edge( 'a', 'b', 'done' ), self::edge( 'b', 'note', 'body' ) ],
            ]
        );
        $this->assertIsArray( $graph );
        $this->assertSame( [ Messages::get( 'forEachList' ) ], self::issues( $graph, 'b' ) );
    }

    public function test_the_one_point_oh_sources_are_unchanged(): void {
        $this->assertSame( [], self::issues( self::graph( 'order.items' ), 'fe' ) );
        $this->assertNotSame( [], self::issues( self::graph( 'steps.get.count' ), 'fe' ), 'a path that is no list is refused as before' );
    }

    public function test_filters_may_name_the_entitys_fields_that_declare_a_query(): void {
        $this->assertSame( [], self::issues( self::graph( 'steps.get.orders', self::rule( 'order.total', 'greater_than', '10' ) ), 'get' ) );
    }

    public function test_filters_refuse_a_field_with_no_query_declaration_or_of_another_entity(): void {
        $this->assertNotSame( [], self::issues( self::graph( 'steps.get.orders', self::rule( 'order.items_count', 'greater_than', '1' ) ), 'get' ) );
        $this->assertNotSame( [], self::issues( self::graph( 'steps.get.orders', self::rule( 'customer.email', 'contains', '@' ) ), 'get' ) );
    }

    public function test_the_free_customer_offers_no_custom_field_filter(): void {
        if ( ! YAYMATIK_TEST_LITE ) {
            $this->markTestSkipped( 'Pro adds customer.meta.' );
        }
        $source = \YayMatik\Workflow\Core\Data\FieldSource::entity( 'customer' );
        $this->assertNull( $source->field( 'customer.meta' ) );
        $this->assertNotNull( $source->field( 'customer.email' ) );
    }

    public function test_the_list_is_not_offered_as_a_variable_but_the_count_is(): void {
        $keys = array_column( Validator::variables( self::graph( 'steps.get.orders' ), 'note' ), 'key' );

        $this->assertContains( 'steps.get.count', $keys );
        $this->assertNotContains( 'steps.get.orders', $keys );
    }

    public function test_a_list_tag_typed_by_hand_is_accepted_and_renders_empty(): void {
        $graph                                       = self::graph( 'steps.get.orders' );
        $graph['nodes'][3]['data']['config']['note'] = '{{ steps.get.orders }}';

        $this->assertSame( [], self::issues( $graph, 'note' ) );
    }
}
