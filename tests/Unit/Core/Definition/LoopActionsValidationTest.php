<?php
namespace YayMatik\Tests\Unit\Core\Definition;

use PHPUnit\Framework\TestCase;
use YayMatik\Workflow\Core\Definition\GraphSchema;
use YayMatik\Workflow\Core\Definition\Messages;
use YayMatik\Workflow\Core\Definition\Validator;

/** Order and customer steps inside a For each over Get orders / Get customers: offered and valid there, unchanged outside. */
final class LoopActionsValidationTest extends TestCase {

    /**
     * The graph: trigger → Get data `go` → For each `fe` over it → body `body`; after the loop `after`.
     *
     * @param string   $trigger  Trigger block.
     * @param string   $get      Get data block.
     * @param string[] $body     Step id => [ block, config ] inside the loop.
     * @param array    $after    [ block, config ] after it.
     */
    private static function graph( string $trigger, string $get, array $body, array $after ): array {
        $list  = [
            'get_orders'    => 'orders',
            'get_customers' => 'customers',
            'get_products'  => 'products',
        ][ $get ];
        $nodes = [
            self::node( 't', 'trigger', $trigger, [] ),
            self::node( 'go', 'action', $get, [] ),
            self::node( 'fe', 'action', 'for_each', [ 'source' => "steps.go.$list" ] ),
        ];
        $edges = [ self::edge( 't', 'go' ), self::edge( 'go', 'fe' ) ];
        $prev  = null;
        foreach ( $body as $id => $step ) {
            $nodes[] = self::node( $id, $step[2] ?? 'action', $step[0], $step[1], 'fe' );
            $edges[] = null === $prev ? self::edge( 'fe', $id, 'body' ) : self::edge( $prev, $id );
            $prev    = $id;
        }
        $nodes[] = self::node( 'after', 'action', $after[0], $after[1] );
        $edges[] = self::edge( 'fe', 'after', 'done' );
        $graph   = GraphSchema::prepare(
            [
                'nodes' => $nodes,
                'edges' => $edges,
            ]
        );
        self::assertIsArray( $graph, is_wp_error( $graph ) ? $graph->get_error_message() : '' );
        return $graph;
    }

    /**
     * Issues of one step.
     *
     * @param array  $graph
     * @param string $id
     */
    private static function issues( array $graph, string $id ): array {
        return array_values(
            array_filter(
                Validator::errors(
                    [
                        'name'  => 'Loop',
                        'graph' => $graph,
                    ]
                ),
                fn( array $issue ) => ( $issue['nodeId'] ?? '' ) === $id
            )
        );
    }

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

    private static function note(): array {
        return [
            'add_order_note',
            [ 'note' => 'Checked' ],
        ];
    }

    /**
     * Cases shared with `validation.test.ts`: the same graphs give the same issues and variables in PHP and in the editor.
     *
     * @return array[]
     */
    public static function shared_cases(): array {
        $cases = json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/fixtures/loop-availability.json' ), true )['cases']; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local fixture.
        return array_combine( array_column( $cases, 'name' ), array_map( fn( array $shared ) => [ $shared ], $cases ) );
    }

    /**
     * @dataProvider shared_cases
     * @param array $shared
     */
    public function test_shared_cases( array $shared ): void {
        $graph = GraphSchema::prepare( $shared['graph'] );
        $this->assertIsArray( $graph, is_wp_error( $graph ) ? $graph->get_error_message() : '' );
        foreach ( $shared['expect'] as $id => $expected ) {
            $found = array_map( fn( array $issue ) => [ $issue['code'], $issue['message'] ], self::issues( $graph, $id ) );
            $want  = array_map( fn( array $issue ) => [ $issue['code'], Messages::get( $issue['message'], ...$issue['args'] ) ], $expected );
            $this->assertSame( $want, $found, $id );
        }
        foreach ( $shared['variables'] ?? [] as $id => $expected ) {
            $keys = array_column( Validator::variables( $graph, $id ), 'key' );
            foreach ( $expected['has'] ?? [] as $key ) {
                $this->assertContains( $key, $keys, "$id has $key" );
            }
            foreach ( $expected['hasNot'] ?? [] as $key ) {
                $this->assertNotContains( $key, $keys, "$id has no $key" );
            }
        }
    }

    public function test_order_actions_are_valid_in_a_body_over_orders_under_a_trigger_with_no_order(): void {
        $graph = self::graph(
            'interval',
            'get_orders',
            [
                'n' => self::note(),
                's' => [ 'change_order_status', [ 'status' => 'completed' ] ],
            ],
            self::note()
        );

        $this->assertSame( [], self::issues( $graph, 'n' ) );
        $this->assertSame( [], self::issues( $graph, 's' ) );
    }

    public function test_the_same_step_after_the_loop_says_where_the_data_could_come_from(): void {
        $graph  = self::graph( 'interval', 'get_orders', [ 'n' => self::note() ], self::note() );
        $issues = self::issues( $graph, 'after' );

        $this->assertCount( 1, $issues );
        $this->assertSame( 'missing_data', $issues[0]['code'] );
        $this->assertSame( Messages::get( 'missingDataIn', 'Order', 'Get orders' ), $issues[0]['message'] );
    }

    public function test_a_loop_over_products_gives_no_order(): void {
        $graph  = self::graph( 'interval', 'get_products', [ 'n' => self::note() ], self::note() );
        $issues = self::issues( $graph, 'n' );

        $this->assertSame( 'missing_data', $issues[0]['code'] );
    }

    public function test_customer_data_is_given_by_orders_and_customers_loops(): void {
        $mail   = [
            'send_email',
            [
                'to'      => '{{ customer.email }}',
                'subject' => 'Hi',
                'message' => 'Hi {{ customer.first_name }}',
            ],
        ];
        $orders = self::graph( 'interval', 'get_orders', [ 'm' => $mail ], $mail );
        $people = self::graph( 'interval', 'get_customers', [ 'm' => $mail ], $mail );

        $this->assertSame( [], self::issues( $orders, 'm' ) );
        $this->assertSame( [], self::issues( $people, 'm' ) );
        $this->assertSame( Messages::get( 'missingDataIn', 'Customer', 'Get orders, Get customers' ), self::issues( $people, 'after' )[0]['message'] );
    }

    public function test_a_loop_over_customers_does_not_give_an_order(): void {
        $graph = self::graph( 'interval', 'get_customers', [ 'n' => self::note() ], self::note() );

        $this->assertSame( 'missing_data', self::issues( $graph, 'n' )[0]['code'] );
    }

    public function test_the_triggers_own_data_is_still_valid_after_the_loop_and_in_it(): void {
        $graph = self::graph( 'order_created', 'get_orders', [ 'n' => self::note() ], self::note() );

        $this->assertSame( [], self::issues( $graph, 'n' ) );
        $this->assertSame( [], self::issues( $graph, 'after' ) );
    }

    public function test_a_tag_written_with_the_trigger_prefix_reads_the_trigger_only(): void {
        $note  = [
            'add_order_note',
            [ 'note' => '{{ trigger.order.number }} and {{ order.number }}' ],
        ];
        $graph = self::graph( 'interval', 'get_orders', [ 'n' => $note ], self::note() );
        $under = self::issues( $graph, 'n' );

        $this->assertSame( 'missing_data', $under[0]['code'], 'an Interval trigger gives no order, loop or not' );
        $this->assertSame( [ 'missing_data' ], array_column( $under, 'code' ) );

        $graph = self::graph( 'order_created', 'get_orders', [ 'n' => $note ], self::note() );
        $this->assertSame( [], self::issues( $graph, 'n' ), 'with an order trigger both are valid inside the loop' );
    }

    public function test_variables_inside_the_body_list_the_items_data_once(): void {
        $graph = self::graph( 'interval', 'get_orders', [ 'n' => self::note() ], self::note() );
        $in    = array_column( Validator::variables( $graph, 'n' ), 'key' );
        $out   = array_column( Validator::variables( $graph, 'after' ), 'key' );

        $this->assertContains( 'order.total', $in );
        $this->assertContains( 'customer.email', $in );
        $this->assertSame( 1, count( array_keys( $in, 'order.total', true ) ) );
        $this->assertNotContains( 'order.total', $out );
        $this->assertNotContains( 'customer.email', $out );
    }

    public function test_a_for_each_over_the_orders_items_is_valid_inside_a_loop_over_orders_only(): void {
        $nodes = [
            self::node( 't', 'trigger', 'interval', [] ),
            self::node( 'go', 'action', 'get_orders', [] ),
            self::node( 'fe', 'action', 'for_each', [ 'source' => 'steps.go.orders' ] ),
            self::node( 'in', 'action', 'for_each', [ 'source' => 'order.items' ], 'fe' ),
            self::node( 'out', 'action', 'for_each', [ 'source' => 'order.items' ] ),
        ];
        $edges = [ self::edge( 't', 'go' ), self::edge( 'go', 'fe' ), self::edge( 'fe', 'in', 'body' ), self::edge( 'fe', 'out', 'done' ) ];
        $graph = GraphSchema::prepare(
            [
                'nodes' => $nodes,
                'edges' => $edges,
            ]
        );

        $this->assertSame( [], self::issues( $graph, 'in' ) );
        $this->assertSame( Messages::get( 'missingDataIn', 'Order', 'Get orders' ), self::issues( $graph, 'out' )[0]['message'] );
    }

    public function test_a_rule_on_the_order_is_valid_in_the_body(): void {
        $rules = [
            'match' => 'all',
            'rules' => [
                [
                    'field'     => 'order.total',
                    'operator'  => 'greater_than',
                    'value'     => '5',
                    'valueType' => 'value',
                ],
            ],
        ];
        $graph = self::graph( 'interval', 'get_orders', [ 'c' => [ 'condition', $rules, 'condition' ] ], self::note() );

        $this->assertSame( [], self::issues( $graph, 'c' ) );
    }
}
