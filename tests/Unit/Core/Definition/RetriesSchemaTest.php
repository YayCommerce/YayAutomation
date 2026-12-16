<?php
namespace YayMatik\Tests\Unit\Core\Definition;

use PHPUnit\Framework\TestCase;
use YayMatik\Workflow\Core\Definition\GraphSchema;

require_once dirname( __DIR__, 3 ) . '/Support/woocommerce-stubs.php';

/** `data.retries` beside the config: kept for steps that can retry, 0 never written, and a 1.0 graph unchanged. */
final class RetriesSchemaTest extends TestCase {

    /**
     * @param string   $block
     * @param array    $config
     * @param int|null $retries Null = not sent.
     */
    private static function graph( string $block, array $config, ?int $retries ): array {
        $data = [
            'block'  => $block,
            'config' => $config,
        ];
        if ( null !== $retries ) {
            $data['retries'] = $retries;
        }
        return [
            'nodes' => [
                [
                    'id'       => 't',
                    'kind'     => 'trigger',
                    'position' => [
                        'x' => 0,
                        'y' => 0,
                    ],
                    'data'     => [
                        'block'  => 'order_created',
                        'config' => [],
                    ],
                ],
                [
                    'id'       => 'a',
                    'kind'     => 'action',
                    'position' => [
                        'x' => 0,
                        'y' => 0,
                    ],
                    'data'     => $data,
                ],
            ],
            'edges' => [
                [
                    'id'     => 'e',
                    'source' => 't',
                    'target' => 'a',
                ],
            ],
        ];
    }

    private const MAIL = [
        'to'      => '{{ customer.email }}',
        'subject' => 'Hi',
        'message' => 'Hello',
    ];

    public function test_a_step_that_can_retry_keeps_its_count_beside_the_config(): void {
        $saved = GraphSchema::prepare( self::graph( 'send_email', self::MAIL, 3 ) );
        $this->assertSame( 3, $saved['nodes'][1]['data']['retries'] );
        $this->assertSame( [ 'block', 'config', 'retries' ], array_keys( $saved['nodes'][1]['data'] ) );
    }

    public function test_zero_and_absent_are_not_written_and_a_1_0_graph_is_the_same(): void {
        $none = GraphSchema::prepare( self::graph( 'send_email', self::MAIL, null ) );
        $zero = GraphSchema::prepare( self::graph( 'send_email', self::MAIL, 0 ) );
        $this->assertArrayNotHasKey( 'retries', $none['nodes'][1]['data'] );
        $this->assertArrayNotHasKey( 'retries', $zero['nodes'][1]['data'] );
        $this->assertTrue( GraphSchema::same( $none, $zero ), 'no draft for a graph without the key' );
    }

    public function test_a_count_makes_a_draft_and_is_clamped(): void {
        $none = GraphSchema::prepare( self::graph( 'send_email', self::MAIL, null ) );
        $two  = GraphSchema::prepare( self::graph( 'send_email', self::MAIL, 2 ) );
        $this->assertFalse( GraphSchema::same( $none, $two ) );
        $this->assertSame( 5, GraphSchema::prepare( self::graph( 'send_email', self::MAIL, 9 ) )['nodes'][1]['data']['retries'] );
        $this->assertArrayNotHasKey( 'retries', GraphSchema::prepare( self::graph( 'send_email', self::MAIL, -2 ) )['nodes'][1]['data'] );
    }

    public function test_a_step_that_cant_retry_drops_it(): void {
        $saved = GraphSchema::prepare( self::graph( 'add_order_note', [ 'note' => 'Hi' ], 3 ) );
        $this->assertArrayNotHasKey( 'retries', $saved['nodes'][1]['data'] );
    }

    public function test_a_step_of_a_plugin_that_is_off_keeps_its_count(): void {
        $graph = self::graph( 'gone_action', [ 'x' => 1 ], 4 );
        $saved = GraphSchema::prepare( $graph, [ $graph['nodes'][1] ] );
        $this->assertSame( 4, $saved['nodes'][1]['data']['retries'] );
        $this->assertSame( [ 'x' => 1 ], $saved['nodes'][1]['data']['config'] );
    }
}
