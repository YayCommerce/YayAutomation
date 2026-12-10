<?php
namespace YayMatik\Tests\Unit\Core\Data;

use PHPUnit\Framework\TestCase;
use YayMatik\Workflow\Core\Cart\CartLine;
use YayMatik\Workflow\Core\Cart\SavedCart;
use YayMatik\Workflow\Core\Data\ListSources;
use YayMatik\Workflow\Core\Data\Ref;
use YayMatik\Workflow\Core\Data\RefList;
use YayMatik\Workflow\Core\Data\RefResolver;
use YayMatik\Workflow\Core\Data\Scope;

require_once dirname( __DIR__, 3 ) . '/Support/woocommerce-stubs.php';

/** The lists For each reads, and how a list in hand pages. */
final class ListSourcesTest extends TestCase {

    public function test_the_lists_are_the_list_of_entity_fields(): void {
        $this->assertSame(
            [
                'order.items'     => [
                    'label' => 'Order items',
                    'item'  => 'order_item',
                ],
                'cart.line_items' => [
                    'label' => 'Cart items',
                    'item'  => 'cart_item',
                ],
            ],
            ListSources::paths()
        );
    }

    /**
     * @param int[] $ids
     * @return Ref[]
     */
    private static function refs( array $ids ): array {
        return array_map( fn( int $id ) => new Ref( 'order_item', $id ), $ids );
    }

    /**
     * @param array $page
     * @return string[]
     */
    private static function ids( array $page ): array {
        return array_map( fn( Ref $ref ) => $ref->id(), $page['items'] );
    }

    public function test_a_ref_list_pages_by_size_in_its_own_order(): void {
        $list = new RefList( self::refs( [ 30, 10, 20, 50, 40 ] ) );

        $first = $list->page( null, 2 );
        $this->assertSame( [ '30', '10' ], self::ids( $first ) );
        $this->assertSame( '1|order_item:10', $first['cursor'] );
        $second = $list->page( $first['cursor'], 2 );
        $this->assertSame( [ '20', '50' ], self::ids( $second ) );
        $last = $list->page( $second['cursor'], 2 );
        $this->assertSame( [ [ '40' ], null ], [ self::ids( $last ), $last['cursor'] ] );
    }

    public function test_the_next_page_starts_after_the_last_item_read_in_the_list_as_it_is_now(): void {
        $cursor = ( new RefList( self::refs( [ 1, 2, 3, 4, 5, 6 ] ) ) )->page( null, 3 )['cursor'];

        $this->assertSame( [ '4', '5', '6' ], self::ids( ( new RefList( self::refs( [ 1, 3, 4, 5, 6 ] ) ) )->page( $cursor, 3 ) ), 'an earlier item removed: none skipped' );
        $this->assertSame( [ '4', '5', '6' ], self::ids( ( new RefList( self::refs( [ 1, 9, 2, 3, 4, 5, 6 ] ) ) )->page( $cursor, 3 ) ), 'an item added before: none twice' );
        $this->assertSame( [ '4', '5', '6' ], self::ids( ( new RefList( self::refs( [ 1, 2, 4, 5, 6 ] ) ) )->page( $cursor, 3 ) ), 'the last item read removed: from its position' );
    }

    public function test_cart_lines_page_the_same_way(): void {
        $line   = fn( string $key ) => [
            'key'        => $key,
            'product_id' => 1,
        ];
        $cart   = fn( array $keys ) => new SavedCart(
            [
                'id'    => 4,
                'items' => (string) wp_json_encode( array_map( $line, $keys ) ),
            ]
        );
        $keys   = fn( array $page ) => array_map( fn( Ref $ref ) => $ref->id(), $page['items'] );
        $cursor = ( new RefList( CartLine::refs( $cart( [ 'a', 'b', 'c', 'd' ] ) ) ) )->page( null, 2 )['cursor'];

        $this->assertSame( [ '4:c', '4:d' ], $keys( ( new RefList( CartLine::refs( $cart( [ 'b', 'c', 'd' ] ) ) ) )->page( $cursor, 2 ) ) );
        $this->assertSame( [ '4:c', '4:d' ], $keys( ( new RefList( CartLine::refs( $cart( [ 'x', 'a', 'b', 'c', 'd' ] ) ) ) )->page( $cursor, 2 ) ) );
        $this->assertSame( [ '4:c', '4:d' ], $keys( ( new RefList( CartLine::refs( $cart( [ 'a', 'c', 'd' ] ) ) ) )->page( $cursor, 2 ) ) );
    }

    public function test_a_path_reads_the_order_items_and_any_other_path_has_no_list(): void {
        $order = new \WC_Order(
            [
                'line_items' => [
                    new \WC_Order_Item_Product( [ 'id' => 7 ] ),
                    new \WC_Order_Item_Product( [ 'id' => 3 ] ),
                ],
            ]
        );
        $scope = new Scope( [ 'trigger' => [ 'order' => new Ref( 'order', 5 ) ] ], new RefResolver( [ 'order' => fn() => $order ] ) );

        $page  = ListSources::from( $scope, 'order.items' )->page( null, 50 );
        $this->assertSame( [ 'order_item:7', 'order_item:3' ], array_map( fn( Ref $ref ) => $ref->key(), $page['items'] ) );
        $this->assertNull( ListSources::from( $scope, 'order.total' ) );
        $this->assertNull( ListSources::from( $scope, 'cart.line_items' ), 'no cart in this run' );
    }
}
