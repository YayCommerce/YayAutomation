<?php
namespace YayMatik\Tests\Unit\Core\Data;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeOrder;
use YayMatik\Workflow\Core\Data\DataRegistry;
use YayMatik\Workflow\Core\Data\GoneEntity;
use YayMatik\Workflow\Core\Data\Ref;
use YayMatik\Workflow\Core\Data\RefResolver;
use YayMatik\Workflow\Core\Data\Scope;

require_once dirname( __DIR__, 3 ) . '/Support/woocommerce-stubs.php';

/** What a loop's item provides to its body, and how a Scope reads data items inside loops. */
final class LoopProvidesTest extends TestCase {

    /** @var FakeOrder[] */
    private $orders = [];

    protected function setUp(): void {
        foreach ( [
            5  => 'trigger',
            11 => 'ann',
            12 => 'bao',
        ] as $id => $name ) {
            $this->orders[ $id ] = new FakeOrder(
                [
                    'id'            => $id,
                    'total'         => 10.0 + $id,
                    'billing_email' => "$name@x.com",
                ]
            );
        }
    }

    private function scope( array $trigger = [ 'order' => 5 ] ): Scope {
        $refs = [];
        foreach ( $trigger as $item => $id ) {
            $refs[ $item ] = 'order' === $item ? new Ref( 'order', $id ) : new Ref( 'customer', "order:$id" );
        }
        return new Scope(
            [ 'trigger' => $refs ],
            new RefResolver(
                [
                    'order'    => fn( string $id ) => $this->orders[ (int) $id ] ?? null,
                    'customer' => fn( string $id ) => $this->orders[ (int) substr( $id, 6 ) ] ?? null,
                ]
            )
        );
    }

    public function test_an_item_provides_itself_when_it_is_a_data_item_and_the_data_items_it_points_at(): void {
        $this->assertSame(
            [
                'order'    => '',
                'customer' => 'customer',
            ],
            DataRegistry::loop_provides( 'order' )
        );
        $this->assertSame( [ 'customer' => '' ], DataRegistry::loop_provides( 'customer' ) );
    }

    public function test_items_read_only_through_a_list_provide_nothing(): void {
        foreach ( [ 'coupon', 'order_item', 'cart_item', 'unknown' ] as $type ) {
            $this->assertSame( [], DataRegistry::loop_provides( $type ), $type );
        }
    }

    public function test_a_product_list_gives_each_product_to_the_body(): void {
        $this->assertSame( [ 'product' => '' ], DataRegistry::loop_provides( 'product' ) );
    }

    public function test_the_catalog_sends_what_each_entity_provides(): void {
        $client = array_column( array_merge( DataRegistry::to_client(), DataRegistry::entities_to_client() ), 'provides', 'id' );

        $this->assertSame( [ 'order', 'customer' ], $client['order'] );
        $this->assertSame( [ 'customer' ], $client['customer'] );
        $this->assertSame( [ 'product' ], $client['product'] );
        $this->assertSame( [], $client['order_item'] );
    }

    public function test_outside_a_loop_a_data_item_is_the_triggers(): void {
        $scope = $this->scope();
        $this->assertSame( 15.0, $scope->get( 'order.total' ) );
        $scope->set_loop( [ new Ref( 'order', 11 ) ], 1 );
        $scope->set_loop( [], 0 );
        $this->assertSame( 15.0, $scope->get( 'order.total' ), 'a finished loop leaves nothing behind' );
        $this->assertSame( [], $scope->loop_provides() );
    }

    public function test_inside_a_loop_over_orders_order_and_customer_are_the_items(): void {
        $scope = $this->scope(
            [
                'order'    => 5,
                'customer' => 5,
            ]
        );
        $scope->set_loop( [ new Ref( 'order', 11 ) ], 1 );

        $this->assertSame( 21.0, $scope->get( 'order.total' ) );
        $this->assertSame( 'ann@x.com', $scope->get( 'customer.email' ) );
        $this->assertSame( 'ann@x.com', $scope->text( 'customer.email', false ) );
        $this->assertSame( $this->orders[11], $scope->entity( 'order' ) );
        $this->assertSame( $this->orders[11], $scope->entity( 'customer' ) );
        $this->assertSame( [ 'order', 'customer' ], $scope->loop_provides() );
    }

    public function test_the_triggers_data_stays_reachable_with_its_prefix(): void {
        $scope = $this->scope(
            [
                'order'    => 5,
                'customer' => 5,
            ]
        );
        $scope->set_loop( [ new Ref( 'order', 11 ) ], 1 );

        $this->assertSame( 15.0, $scope->get( 'trigger.order.total' ) );
        $this->assertSame( 'trigger@x.com', $scope->get( 'trigger.customer.email' ) );
        $this->assertSame( $this->orders[5], $scope->entity( 'trigger.order' ) );
    }

    public function test_a_loop_whose_items_provide_nothing_leaves_the_triggers_data(): void {
        $scope = $this->scope();
        $scope->set_loop( [ new Ref( 'order_item', 101 ) ], 1 );

        $this->assertSame( 15.0, $scope->get( 'order.total' ) );
        $this->assertSame( [], $scope->loop_provides() );
    }

    public function test_with_no_trigger_order_a_loop_over_orders_still_gives_one(): void {
        $scope = $this->scope( [] );
        $this->assertNull( $scope->get( 'order.total' ) );

        $scope->set_loop( [ new Ref( 'order', 12 ) ], 1 );
        $this->assertSame( 22.0, $scope->get( 'order.total' ) );
    }

    public function test_the_nearest_loop_that_provides_a_data_item_wins(): void {
        $scope = $this->scope( [ 'order' => 5 ] );
        // Outer: order 11. Inner: an order item, which provides nothing: `order` stays the outer item.
        $scope->set_loop( [ new Ref( 'order', 11 ), new Ref( 'order_item', 101 ) ], 2 );
        $this->assertSame( 21.0, $scope->get( 'order.total' ) );

        // Inner: order 12 shadows the outer one.
        $scope->set_loop( [ new Ref( 'order', 11 ), new Ref( 'order', 12 ) ], 2 );
        $this->assertSame( 22.0, $scope->get( 'order.total' ) );
        $this->assertSame( 'bao@x.com', $scope->get( 'customer.email' ) );
    }

    public function test_loop_item_and_index_stay_the_innermost(): void {
        $scope = $this->scope();
        $scope->set_loop( [ new Ref( 'order', 11 ), new Ref( 'order', 12 ) ], 3 );

        $this->assertSame( 3, $scope->get( 'loop.index' ) );
        $this->assertSame( 22.0, $scope->get( 'loop.item.total' ) );
    }

    public function test_a_gone_item_throws_where_the_step_reads_it(): void {
        $scope = $this->scope();
        $scope->set_loop( [ new Ref( 'order', 99 ) ], 1 );

        $this->expectException( GoneEntity::class );
        $scope->entity( 'order' );
    }

    public function test_a_gone_items_customer_is_gone_too(): void {
        $scope = $this->scope();
        $scope->set_loop( [ new Ref( 'order', 99 ) ], 1 );

        $this->expectException( GoneEntity::class );
        $scope->get( 'customer.email' );
    }

    public function test_steps_run_and_site_roots_are_never_shadowed(): void {
        $scope = $this->scope();
        $scope->set_step_outputs( 'order', [ 'x' => 'kept' ] );
        $scope->set_loop( [ new Ref( 'order', 11 ) ], 1 );

        $this->assertSame( 'kept', $scope->get( 'steps.order.x' ) );
    }
}
