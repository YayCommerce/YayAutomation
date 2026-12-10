<?php
namespace YayMatik\Tests\Unit\Core\Definition;

use PHPUnit\Framework\TestCase;
use YayMatik\Workflow\Core\Definition\GraphSchema;
use YayMatik\Workflow\Core\Definition\Messages;
use YayMatik\Workflow\Core\Definition\Validator;

/** Rules and merge tags on `loop.item`, `loop.index` and `steps.<id>.value`, inside a For each and outside it. */
final class LoopFieldsTest extends TestCase {

    /**
     * Trigger → For each (order items) → body: set variable `sv` → condition `c`; after the loop: condition `after`.
     *
     * @param array  $rule       The condition's one rule.
     * @param string $where      `c` (in the body) or `after`.
     * @param string $value_type The set variable's type.
     */
    private static function issues( array $rule, string $where = 'c', string $value_type = 'number' ): array {
        $rules = [
            'match' => 'all',
            'rules' => [ $rule + [ 'valueType' => 'value' ] ],
        ];
        $nodes = [
            self::node( 't', 'trigger', 'order_status_changed', [] ),
            self::node( 'fe', 'action', 'for_each', [ 'source' => 'order.items' ] ),
            self::node(
                'sv',
                'action',
                'set_variable',
                [
                    'name'  => 'Amount',
                    'type'  => $value_type,
                    'value' => 'text' === $value_type ? '{{ loop.item.name }}' : '{{ loop.item.quantity }}',
                ],
                'fe'
            ),
            self::node( 'c', 'condition', 'condition', 'c' === $where ? $rules : self::any_rule(), 'fe' ),
            self::node( 'after', 'condition', 'condition', 'after' === $where ? $rules : self::any_rule() ),
            self::node( 'note', 'action', 'add_order_note', [ 'note' => 'Done' ] ),
        ];
        $edges = [
            self::edge( 't', 'fe' ),
            self::edge( 'fe', 'sv', 'body' ),
            self::edge( 'sv', 'c' ),
            self::edge( 'fe', 'after', 'done' ),
            self::edge( 'after', 'note', 'then' ),
        ];
        $graph = GraphSchema::prepare(
            [
                'nodes' => $nodes,
                'edges' => $edges,
            ]
        );
        self::assertIsArray( $graph, is_wp_error( $graph ) ? $graph->get_error_message() : '' );
        return array_values(
            array_filter(
                Validator::errors(
                    [
                        'name'  => 'Loop',
                        'graph' => $graph,
                    ]
                ),
                fn( array $issue ) => ( $issue['nodeId'] ?? '' ) === $where
            )
        );
    }

    private static function any_rule(): array {
        return [
            'match' => 'all',
            'rules' => [
                [
                    'field'     => 'order.total',
                    'operator'  => 'greater_than',
                    'value'     => '0',
                    'valueType' => 'value',
                ],
            ],
        ];
    }

    /**
     * @param string      $id
     * @param string      $kind
     * @param string      $block
     * @param array       $config
     * @param string|null $container
     */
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

    /**
     * @param string      $source
     * @param string      $target
     * @param string|null $handle
     */
    private static function edge( string $source, string $target, ?string $handle = null ): array {
        return [
            'id'     => "$source-$target",
            'source' => $source,
            'target' => $target,
        ] + ( $handle ? [ 'sourceHandle' => $handle ] : [] );
    }

    /**
     * @param string $field
     * @param string $operator
     * @param string $value
     */
    private static function rule( string $field, string $operator, string $value ): array {
        return [
            'field'    => $field,
            'operator' => $operator,
            'value'    => $value,
        ];
    }

    public function test_rules_on_the_loop_item_and_its_number_are_valid_in_the_body(): void {
        $this->assertSame( [], self::issues( self::rule( 'loop.item.quantity', 'greater_than', '1' ) ) );
        $this->assertSame( [], self::issues( self::rule( 'loop.index', 'equal', '2' ) ) );
        $this->assertSame( [], self::issues( self::rule( 'loop.item.name', 'contains', 'Hat' ) ) );
    }

    public function test_a_rule_on_a_body_steps_value_is_valid_by_its_type(): void {
        $this->assertSame( [], self::issues( self::rule( 'steps.sv.value', 'greater_than', '1' ), 'c', 'number' ) );
        $this->assertSame( [], self::issues( self::rule( 'steps.sv.value', 'greater_than', '9.5' ), 'c', 'money' ) );
        $this->assertSame( [], self::issues( self::rule( 'steps.sv.value', 'contains', 'Hat' ), 'c', 'text' ) );
        $this->assertSame( Messages::get( 'ruleComparison' ), self::issues( self::rule( 'steps.sv.value', 'contains', 'Hat' ), 'c', 'number' )[0]['message'] );
        $this->assertSame( Messages::get( 'ruleNumber' ), self::issues( self::rule( 'steps.sv.value', 'greater_than', 'many' ), 'c', 'money' )[0]['message'] );
    }

    public function test_after_the_loop_a_body_steps_value_is_readable_and_the_item_isnt(): void {
        $this->assertSame( [], self::issues( self::rule( 'steps.sv.value', 'greater_than', '1' ), 'after' ) );
        $this->assertSame( [], self::issues( self::rule( 'steps.fe.count', 'greater_than', '1' ), 'after' ) );
        $this->assertSame( Messages::get( 'ruleVariable' ), self::issues( self::rule( 'loop.item.quantity', 'greater_than', '1' ), 'after' )[0]['message'] );
        $this->assertSame( Messages::get( 'ruleVariable' ), self::issues( self::rule( 'loop.index', 'equal', '1' ), 'after' )[0]['message'] );
    }

    public function test_a_step_output_not_above_isnt_a_rule_variable(): void {
        $this->assertSame( Messages::get( 'ruleVariable' ), self::issues( self::rule( 'steps.note.type', 'equal', 'private' ) )[0]['message'] );
        $this->assertSame( Messages::get( 'ruleVariable' ), self::issues( self::rule( 'steps.fe.count', 'greater_than', '1' ) )[0]['message'], 'the loop it is in has no count yet' );
    }

    public function test_a_loop_tag_outside_a_body_says_where_it_works(): void {
        $graph  = GraphSchema::prepare(
            [
                'nodes' => [
                    self::node( 't', 'trigger', 'order_status_changed', [] ),
                    self::node( 'note', 'action', 'add_order_note', [ 'note' => '{{ loop.item.name }}' ] ),
                ],
                'edges' => [ self::edge( 't', 'note' ) ],
            ]
        );
        $issues = Validator::errors(
            [
                'name'  => 'Loop',
                'graph' => $graph,
            ]
        );
        $this->assertSame( 'missing_data', $issues[0]['code'] );
        $this->assertSame( Messages::get( 'loopOutside', '{{ loop.item.name }}' ), $issues[0]['message'] );
    }

    public function test_an_unknown_item_field_is_an_unknown_variable_in_the_body(): void {
        $this->assertSame( Messages::get( 'ruleVariable' ), self::issues( self::rule( 'loop.item.nope', 'equal', '1' ) )[0]['message'] );
    }
}
