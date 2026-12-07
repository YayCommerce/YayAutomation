<?php
namespace YayMatik\Tests\Unit\Extension;

use PHPUnit\Framework\TestCase;
use YayMatik\Extension\CartView;
use YayMatik\Workflow\Core\Cart\SavedCart;
use YayMatik\Workflow\Core\Data\Ref;
use YayMatik\Workflow\Core\Data\RefResolver;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\DataItems\CartData;
use YayMatik\Workflow\DataItems\CustomerData;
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
}
