<?php
namespace YayMatik\Tests\Unit\Core\Data;

use PHPUnit\Framework\TestCase;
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

    public function test_a_ref_list_pages_by_size_in_its_own_order_with_its_position_as_cursor(): void {
        $refs = array_map( fn( int $id ) => new Ref( 'order_item', $id ), [ 30, 10, 20, 50, 40 ] );
        $list = new RefList( $refs );

        $first = $list->page( null, 2 );
        $this->assertSame( [ '30', '10' ], array_map( fn( Ref $ref ) => $ref->id(), $first['items'] ) );
        $this->assertSame( '2', $first['cursor'] );
        $second = $list->page( $first['cursor'], 2 );
        $this->assertSame( [ '20', '50' ], array_map( fn( Ref $ref ) => $ref->id(), $second['items'] ) );
        $last = $list->page( $second['cursor'], 2 );
        $this->assertSame( [ [ '40' ], null ], [ array_map( fn( Ref $ref ) => $ref->id(), $last['items'] ), $last['cursor'] ] );
        $this->assertSame( [ [], null ], [ $list->page( '5', 2 )['items'], $list->page( '5', 2 )['cursor'] ] );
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

        $page = ListSources::from( $scope, 'order.items' )->page( null, 50 );
        $this->assertSame( [ 'order_item:7', 'order_item:3' ], array_map( fn( Ref $ref ) => $ref->key(), $page['items'] ) );
        $this->assertNull( ListSources::from( $scope, 'order.total' ) );
        $this->assertNull( ListSources::from( $scope, 'cart.line_items' ), 'no cart in this run' );
    }
}
