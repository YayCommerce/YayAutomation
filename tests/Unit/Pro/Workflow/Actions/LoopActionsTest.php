<?php
namespace YayMatik\Tests\Unit\Pro\Workflow\Actions;

use PHPUnit\Framework\TestCase;
use YayMatik\Pro\Workflow\Actions\ChangeCustomerRole;
use YayMatik\Pro\Workflow\Actions\ResendWcEmail;
use YayMatik\Pro\Workflow\Actions\UpdateCustomerMeta;
use YayMatik\Pro\Workflow\Actions\UpdateOrderMeta;
use YayMatik\Tests\Support\FakeMailer;
use YayMatik\Tests\Support\FakeOrder;
use YayMatik\Tests\Support\FakeUser;
use YayMatik\Tests\Support\FakeWcEmail;
use YayMatik\Workflow\Core\Data\Ref;
use YayMatik\Workflow\Core\Data\RefResolver;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Steps\Step;
use YayMatik\Workflow\Core\Steps\StepResult;

require_once dirname( __DIR__, 4 ) . '/Support/woocommerce-stubs.php';
require_once dirname( __DIR__, 4 ) . '/Support/fake-wc.php';

/** The Pro order and customer actions act on the loop's item, not the trigger's order. */
final class LoopActionsTest extends TestCase {

    /** @var FakeOrder[] Order id => order: 12 is the trigger's, 21 an account's, 22 a guest's. */
    private $orders = [];

    protected function setUp(): void {
        foreach ( [
            12 => 5,
            21 => 7,
            22 => 0,
        ] as $id => $user ) {
            $this->orders[ $id ] = new FakeOrder(
                [
                    'id'            => $id,
                    'order_number'  => (string) ( 1000 + $id ),
                    'customer_id'   => $user,
                    'billing_email' => "o$id@x.com",
                ]
            );
        }
        $GLOBALS['yaymatik_test_users'] = [ 7 => new FakeUser( 7, [ 'customer' ], [] ) ];
        FakeMailer::$current            = new FakeMailer();
        FakeMailer::$current->emails    = [ 'WC_Email_Customer_Completed_Order' => new FakeWcEmail( 'customer_completed_order', 'Completed order' ) ];
    }

    protected function tearDown(): void {
        unset( $GLOBALS['yaymatik_test_users'] );
    }

    /**
     * The scope of a run on order 12, inside the body of a loop over order `$item`.
     *
     * @param int $item
     */
    private function in_loop( int $item ): Scope {
        $scope = new Scope(
            [
                'trigger' => [
                    'order'    => new Ref( 'order', 12 ),
                    'customer' => new Ref( 'customer', 'order:12' ),
                ],
            ],
            new RefResolver(
                [
                    'order'    => fn( string $id ) => $this->orders[ (int) $id ],
                    'customer' => fn( string $id ) => $this->orders[ (int) substr( $id, 6 ) ],
                ]
            )
        );
        $scope->set_loop( [ new Ref( 'order', $item ) ], 1 );
        return $scope;
    }

    /**
     * @param Step  $step
     * @param array $raw
     * @param Scope $scope
     */
    private function run_step( Step $step, array $raw, Scope $scope ): StepResult {
        return $step->run( $scope, $step->sanitize( $raw ) );
    }

    public function test_update_order_meta_writes_to_the_items_order(): void {
        $this->run_step(
            new UpdateOrderMeta(),
            [
                'key'   => '_vip',
                'value' => 'n{{ order.number }}',
            ],
            $this->in_loop( 21 )
        );
        $this->run_step(
            new UpdateOrderMeta(),
            [
                'key'   => '_vip',
                'value' => 'n{{ order.number }}',
            ],
            $this->in_loop( 22 )
        );

        $this->assertSame( [ '_vip' => 'n1021' ], $this->orders[21]->meta );
        $this->assertSame( [ '_vip' => 'n1022' ], $this->orders[22]->meta );
        $this->assertSame( [], $this->orders[12]->meta );
    }

    public function test_resend_email_goes_to_the_items_order(): void {
        $this->run_step( new ResendWcEmail(), [ 'email' => 'customer_completed_order' ], $this->in_loop( 21 ) );

        $this->assertSame( [ 21 ], FakeMailer::$current->emails['WC_Email_Customer_Completed_Order']->triggered );
    }

    public function test_update_customer_meta_acts_on_the_items_account_and_skips_a_guest_item(): void {
        $done = $this->run_step(
            new UpdateCustomerMeta(),
            [
                'key'   => 'vip',
                'value' => 'yes',
            ],
            $this->in_loop( 21 )
        );
        $skip = $this->run_step(
            new UpdateCustomerMeta(),
            [
                'key'   => 'vip',
                'value' => 'yes',
            ],
            $this->in_loop( 22 )
        );

        $this->assertTrue( $done->is_ok() );
        $this->assertSame( [ 'vip' => 'yes' ], $GLOBALS['yaymatik_test_users'][7]->meta );
        $this->assertTrue( $skip->is_skipped(), 'a guest order has no account, whatever the trigger\'s customer is' );
    }

    public function test_change_customer_role_acts_on_the_items_account_and_skips_a_guest_item(): void {
        $done = $this->run_step(
            new ChangeCustomerRole(),
            [
                'mode' => 'add',
                'role' => 'subscriber',
            ],
            $this->in_loop( 21 )
        );
        $skip = $this->run_step(
            new ChangeCustomerRole(),
            [
                'mode' => 'add',
                'role' => 'subscriber',
            ],
            $this->in_loop( 22 )
        );

        $this->assertTrue( $done->is_ok() || $done->is_failed(), 'the account was found' );
        $this->assertSame( 'Guest: this customer has no account.', $skip->message() );
    }
}
