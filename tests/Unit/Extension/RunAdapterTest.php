<?php
namespace YayMatik\Tests\Unit\Extension;

use PHPUnit\Framework\TestCase;
use YayMatik\Extension\CartView;
use YayMatik\Workflow\Core\Cart\SavedCart;
use YayMatik\Workflow\Core\Data\Ref;
use YayMatik\Workflow\Core\Data\RefResolver;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\DataItems\CartData;
use YayMatik\Tests\Support\FakeOrder;
use YayMatik\Workflow\DataItems\CustomerData;
use YayMatik\Workflow\DataItems\OrderData;
use YayMatik\Workflow\Extension\Run\RunAdapter;

require_once dirname( __DIR__, 2 ) . '/Support/woocommerce-stubs.php';

/** What `Step` reads: facts, the cart as a view, a module's own data item. */
final class RunAdapterTest extends TestCase {

    public function test_facts_and_the_cart(): void {
        $cart = new SavedCart(
            [
                'id'       => 9,
                'user_id'  => 0,
                'email'    => 'cart@example.test',
                'currency' => 'EUR',
                'total'    => '10',
                'items'    => '[]',
            ]
        );
        $step = new RunAdapter(
            new Scope(
                [
                    'trigger' => [
                        'cart'   => new Ref( 'cart', 9 ),
                        'points' => 42,
                    ],
                ],
                new RefResolver( [ 'cart' => fn() => $cart ] ),
                [ CartData::ID => new CartData() ]
            )
        );

        $this->assertSame( 42, $step->get( 'trigger.points' ) );
        $this->assertInstanceOf( CartView::class, $step->cart() );
        $this->assertSame( 'cart@example.test', $step->cart()->email() );
        $this->assertNull( $step->item( 'cart' ), 'core items have their own getters' );
        $this->assertNull( ( new RunAdapter( new Scope( [], null, [] ) ) )->cart() );
    }

    public function test_a_guest_by_email_has_an_email_and_no_user(): void {
        $step = new RunAdapter(
            new Scope(
                [ 'trigger' => [ 'customer' => new Ref( 'customer', 'guest@example.test' ) ] ],
                new RefResolver( RefResolver::default_loaders() ),
                [ CustomerData::ID => new CustomerData() ]
            )
        );

        $this->assertSame( 'guest@example.test', $step->customer_email() );
        $this->assertNull( $step->user() );
        $this->assertSame( '', $step->get( 'trigger.customer.first_name' ) );
    }

    public function test_inside_a_loop_over_orders_the_step_reads_the_items_order_and_customer(): void {
        $orders = [
            5  => new FakeOrder(
                [
                    'id'            => 5,
                    'billing_email' => 'trigger@x.com',
                ]
            ),
            12 => new FakeOrder(
                [
                    'id'            => 12,
                    'billing_email' => 'bao@x.com',
                ]
            ),
        ];
        $scope  = new Scope(
            [
                'trigger' => [
                    'order'    => new Ref( 'order', 5 ),
                    'customer' => new Ref( 'customer', 'order:5' ),
                    'user_id'  => 77,
                ],
            ],
            new RefResolver(
                [
                    'order'    => fn( string $id ) => $orders[ (int) $id ] ?? null,
                    'customer' => fn( string $id ) => $orders[ (int) substr( $id, 6 ) ] ?? null,
                ]
            ),
            [
                OrderData::ID    => new OrderData(),
                CustomerData::ID => new CustomerData(),
            ]
        );
        $step   = new RunAdapter( $scope );
        $scope->set_loop( [ new Ref( 'order', 12 ) ], 1 );

        $this->assertSame( $orders[12], $step->order() );
        $this->assertSame( 'bao@x.com', $step->customer_email() );
        $this->assertNull( $step->user(), 'a guest order in a loop is not the trigger’s user' );

        $scope->set_loop( [], 0 );
        $this->assertSame( $orders[5], $step->order() );
        $this->assertSame( 'trigger@x.com', $step->customer_email() );
    }
}
