<?php
namespace YayMatik\Tests\Unit\Pro\Workflow\Conditions;

use PHPUnit\Framework\TestCase;
use YayMatik\Pro\Workflow\Conditions\AbSplit;
use YayMatik\Tests\Support\LoopRuns;

require_once dirname( __DIR__, 4 ) . '/Support/woocommerce-stubs.php';

/** An A/B split inside a For each body picks for each item on its own, by the item's position. */
final class AbSplitLoopTest extends TestCase {

    use LoopRuns;

    protected function setUp(): void {
        $this->set_up_runs();
        $this->steps['ab_split'] = new AbSplit();
    }

    public function test_each_item_takes_the_path_its_position_hashes_to(): void {
        $this->order_items( array_map( fn( int $n ) => "Item {$n}", range( 1, 8 ) ) );
        $config = ( new AbSplit() )->sanitize( [] );
        $this->graph(
            [
                'loop'  => [ 'for_each', [ 'source' => 'order.items' ] ],
                'split' => [ 'ab_split', $config, 'loop' ],
                'a'     => [ 'read', [], 'loop' ],
                'b'     => [ 'act', [], 'loop' ],
            ],
            [ [ 't', 'loop' ], [ 'loop', 'split', 'body' ], [ 'split', 'a', 'a' ], [ 'split', 'b', 'b' ] ]
        );
        $id = $this->new_run();

        $this->assertSame( 'completed', $this->slice( $id ) );
        $taken    = array_column( array_filter( $this->runs->steps( $id ), fn( array $row ) => 'split' === $row['step_id'] ), 'handle', 'path' );
        $expected = [];
        foreach ( range( 1, 8 ) as $n ) {
            $expected[ (string) $n ] = AbSplit::pick( $config['variants'], (string) $id, 'split', (string) $n );
        }
        $this->assertSame( $expected, $taken );
        $this->assertSame( array_keys( array_filter( $expected, fn( string $path ) => 'a' === $path ) ), array_map( 'intval', array_column( $this->seen, 2 ) ), 'path a ran for its items only' );
    }
}
