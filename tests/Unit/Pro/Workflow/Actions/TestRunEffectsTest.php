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
use YayMatik\Tests\Support\LoopRuns;
use YayMatik\Workflow\Core\Data\Ref;
use YayMatik\Workflow\Core\Storage\RunStepStore;
use YayMatik\Workflow\Core\Storage\RunStore;

require_once dirname( __DIR__, 4 ) . '/Support/woocommerce-stubs.php';
require_once dirname( __DIR__, 4 ) . '/Support/fake-wc.php';

/** Pro actions with effects change and send nothing in a test run. */
final class TestRunEffectsTest extends TestCase {

    use LoopRuns;

    protected function setUp(): void {
        $this->set_up_runs();
        FakeMailer::$current            = new FakeMailer();
        FakeMailer::$current->emails    = [ 'WC_Email_Customer_Invoice' => new FakeWcEmail( 'customer_invoice', 'Order details' ) ];
        $GLOBALS['yaymatik_test_roles'] = new \WP_Roles(
            [
                'customer'  => [
                    'name'         => 'Customer',
                    'capabilities' => [ 'read' => true ],
                ],
                'wholesale' => [
                    'name'         => 'Wholesale customer',
                    'capabilities' => [ 'read' => true ],
                ],
            ]
        );
        $GLOBALS['yaymatik_test_users'] = [ 7 => new FakeUser( 7, [ 'customer' ] ) ];
        $this->orders[5]                = new FakeOrder(
            [
                'id'            => 5,
                'customer_id'   => 7,
                'billing_email' => 'ann@x.com',
            ]
        );
        $this->steps                   += [
            'resend'        => new ResendWcEmail(),
            'order_meta'    => new UpdateOrderMeta(),
            'customer_meta' => new UpdateCustomerMeta(),
            'role'          => new ChangeCustomerRole(),
        ];
    }

    protected function tearDown(): void {
        FakeMailer::$current = null;
        unset( $GLOBALS['yaymatik_test_roles'], $GLOBALS['yaymatik_test_users'] );
    }

    /**
     * A claimed run on order 5 whose customer is user 7.
     *
     * @param string $mode
     */
    private function run_of( string $mode ): int {
        $id                              = $this->new_run();
        $this->runs->runs[ $id ]['mode'] = $mode;
        $this->runs->runs[ $id ]['scope']['trigger']['customer'] = ( new Ref( 'customer', 'order:5' ) )->to_json();
        return $id;
    }

    /**
     * Runs `$block` alone in a test run; returns its row.
     *
     * @param string $block
     * @param array  $config
     */
    private function tested( string $block, array $config ): array {
        $this->graph( [ 'act' => [ $block, $config ] ], [ [ 't', 'act' ] ] );
        $id = $this->run_of( RunStore::MODE_TEST );
        $this->assertSame( 'completed', $this->slice( $id ) );
        $row = $this->row( $id, 'act' );
        $this->assertSame( [ 'completed', 'effect' ], [ $row['status'], $row['output'][ RunStepStore::TEST_MARK ] ?? null ] );
        return $row;
    }

    public function test_resend_woocommerce_email_sends_nothing(): void {
        $this->tested( 'resend', [ 'email' => 'customer_invoice' ] );

        $this->assertSame( [], FakeMailer::$current->emails['WC_Email_Customer_Invoice']->triggered );
    }

    public function test_update_order_meta_writes_nothing(): void {
        $this->tested(
            'order_meta',
            [
                'key'   => 'gift',
                'value' => 'yes',
            ]
        );

        $this->assertSame( [], $this->orders[5]->meta );
        $this->assertSame( 0, $this->orders[5]->saves );
    }

    public function test_update_customer_meta_writes_nothing(): void {
        $this->tested(
            'customer_meta',
            [
                'key'   => 'vip',
                'value' => 'yes',
            ]
        );

        $this->assertSame( [], $GLOBALS['yaymatik_test_users'][7]->meta );
    }

    public function test_change_customer_role_changes_nothing(): void {
        $this->tested(
            'role',
            [
                'mode' => 'add',
                'role' => 'wholesale',
            ]
        );

        $this->assertSame( [ 'customer' ], $GLOBALS['yaymatik_test_users'][7]->roles );
    }

    public function test_a_guest_skips_as_in_a_live_run(): void {
        $this->orders[5] = new FakeOrder(
            [
                'id'            => 5,
                'customer_id'   => 0,
                'billing_email' => 'ann@x.com',
            ]
        );
        $this->graph(
            [
                'act' => [
                    'role',
                    [
                        'mode' => 'add',
                        'role' => 'wholesale',
                    ],
                ],
            ],
            [ [ 't', 'act' ] ]
        );
        $id = $this->run_of( RunStore::MODE_TEST );
        $this->slice( $id );
        $row = $this->row( $id, 'act' );

        $this->assertSame( [ 'skipped', 'Guest: this customer has no account.' ], [ $row['status'], $row['error'] ] );
        $this->assertArrayNotHasKey( RunStepStore::TEST_MARK, (array) $row['output'] );
    }

    public function test_the_same_role_change_happens_in_a_live_run(): void {
        $this->graph(
            [
                'act' => [
                    'role',
                    [
                        'mode' => 'add',
                        'role' => 'wholesale',
                    ],
                ],
            ],
            [ [ 't', 'act' ] ]
        );
        $id = $this->run_of( RunStore::MODE_LIVE );

        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame( 'completed', $this->row( $id, 'act' )['status'], (string) $this->row( $id, 'act' )['error'] );
        $this->assertSame( [ 'customer', 'wholesale' ], $GLOBALS['yaymatik_test_users'][7]->roles );
    }
}
