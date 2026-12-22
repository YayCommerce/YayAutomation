<?php
namespace YayMatik\Tests\Unit\Pro\Workflow\Actions;

use PHPUnit\Framework\TestCase;
use YayMatik\Pro\Workflow\Actions\ChangeCustomerRole;
use YayMatik\Workflow\Core\Definition\GraphSchema;
use YayMatik\Workflow\Core\Definition\Messages;
use YayMatik\Workflow\Core\Definition\Validator;

/** An account-only action in a For each over Get customers warns that guests are skipped, unless the rules leave them out. */
final class GuestsSkippedTest extends TestCase {

    /**
     * @param string      $id
     * @param string      $kind
     * @param string      $block
     * @param array       $config
     * @param string|null $parent_id
     */
    private static function node( string $id, string $kind, string $block, array $config = [], ?string $parent_id = null ): array {
        $node = [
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
        return null === $parent_id ? $node : $node + [ 'parentId' => $parent_id ];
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
        ] + ( null === $handle ? [] : [ 'sourceHandle' => $handle ] );
    }

    /**
     * @param string $match_mode
     * @param array  $rules
     */
    private static function warnings( string $match_mode, array $rules ): array {
        $graph = GraphSchema::prepare(
            [
                'nodes' => [
                    self::node( 't', 'trigger', 'manual' ),
                    self::node(
                        'get',
                        'action',
                        'get_customers',
                        [
                            'match' => $match_mode,
                            'rules' => $rules,
                        ]
                    ),
                    self::node( 'each', 'action', 'for_each', [ 'source' => 'steps.get.customers' ] ),
                    self::node(
                        'role',
                        'action',
                        ChangeCustomerRole::ID,
                        [
                            'mode' => 'add',
                            'role' => 'customer',
                        ],
                        'each'
                    ),
                ],
                'edges' => [ self::edge( 't', 'get' ), self::edge( 'get', 'each' ), self::edge( 'each', 'role', 'body' ) ],
            ]
        );
        return Validator::warnings( $graph, fn() => null );
    }

    /**
     * @param string $field
     * @param string $operator
     */
    private static function rule( string $field, string $operator ): array {
        return [
            'field'     => $field,
            'operator'  => $operator,
            'value'     => '',
            'valueType' => 'value',
        ];
    }

    public function test_guests_in_the_list_warn_on_the_account_only_step(): void {
        $this->assertSame(
            [
                [
                    'code'    => 'guests_skipped',
                    'nodeId'  => 'role',
                    'message' => Messages::get( 'guestsSkipped' ),
                ],
            ],
            self::warnings( 'all', [ self::rule( 'customer.email', 'is_not_empty' ) ] )
        );
    }

    public function test_has_an_account_in_every_match_leaves_guests_out(): void {
        $this->assertSame( [], self::warnings( 'all', [ self::rule( 'customer.email', 'is_not_empty' ), self::rule( 'customer.has_account', 'is_true' ) ] ) );
        $this->assertSame( [], self::warnings( 'any', [ self::rule( 'customer.is_guest', 'is_false' ) ] ) );
        $this->assertCount( 1, self::warnings( 'any', [ self::rule( 'customer.email', 'is_not_empty' ), self::rule( 'customer.has_account', 'is_true' ) ] ) );
    }
}
