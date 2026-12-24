<?php
namespace YayMatik\Tests\Unit\Actions;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Workflow\Actions\UnsubscribeCustomer;
use YayMatik\Workflow\Core\Consent\ConsentUnavailable;
use YayMatik\Workflow\Core\Data\Ref;
use YayMatik\Workflow\Core\Data\RefResolver;
use YayMatik\Workflow\Core\Data\Scope;

require_once dirname( __DIR__, 2 ) . '/Support/woocommerce-stubs.php';

/** Unsubscribe customer: the billing email's unsubscribe, its cart runs stopped; never a write in a test run. */
final class UnsubscribeCustomerTest extends TestCase {

    /** @var FakeWpdb */
    private $db;

    protected function setUp(): void {
        $this->db                         = new FakeWpdb();
        $GLOBALS['wpdb']                  = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the store reads the global.
        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '19' ];
    }

    protected function tearDown(): void {
        $GLOBALS['wpdb'] = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the bootstrap's empty one.
        unset( $GLOBALS['yaymatik_test_options'] );
    }

    /**
     * A scope whose trigger's customer has this billing email.
     *
     * @param string $email
     */
    private static function scope( string $email ): Scope {
        $customer = new \WC_Order( [ 'billing_email' => $email ] );
        return new Scope( [ 'trigger' => [ 'customer' => new Ref( 'customer', 'order:7' ) ] ], new RefResolver( [ 'customer' => fn() => $customer ] ) );
    }

    /** The SQL of every call. */
    private function sql(): array {
        return array_values( array_filter( array_column( $this->db->calls, 1 ), 'is_string' ) );
    }

    public function test_it_unsubscribes_the_billing_email_and_says_whether_it_changed(): void {
        // Status, the upsert, the address's carts (none).
        $this->db->results = [ null, 1, [] ];
        $result            = ( new UnsubscribeCustomer() )->run( self::scope( 'Ann@X.test' ), [] );
        $this->assertTrue( $result->is_ok() );
        $this->assertSame( [ 'changed' => true ], $result->outputs() );
        $this->assertStringStartsWith( "INSERT INTO `wp_yaymatik_unsubscribes` (email, channel, status, source, created_at, updated_at) VALUES ('ann@x.test', 'email', 'unsubscribed', 'workflow',", $this->sql()[1] );

        $this->db->calls   = [];
        $this->db->results = [ [ [ 'status' => 'subscribed' ] ], 2, [] ];
        $this->assertSame( [ 'changed' => true ], ( new UnsubscribeCustomer() )->run( self::scope( 'ann@x.test' ), [] )->outputs(), 'over an opt-in' );

        $this->db->results = [ [ [ 'status' => 'unsubscribed' ] ], 0, [] ];
        $this->assertSame( [ 'changed' => false ], ( new UnsubscribeCustomer() )->run( self::scope( 'ann@x.test' ), [] )->outputs(), 'already unsubscribed' );
    }

    public function test_it_cancels_the_addresss_waiting_cart_runs(): void {
        $this->db->results = [ null, 1, [ [ 'id' => '4' ] ], [ '31' ], 1, 1 ];
        ( new UnsubscribeCustomer() )->run( self::scope( 'ann@x.test' ), [] );

        $sql = $this->sql();
        $this->assertStringContainsString( "subject IN ('cart:4')", $sql[3] );
        $this->assertMatchesRegularExpression( "/^UPDATE `wp_yaymatik_runs` SET status = 'cancelled', error = 'The shopper unsubscribed from these emails.'.* WHERE id IN \\(31\\)/", $sql[4] );
    }

    public function test_no_email_skips_and_writes_nothing(): void {
        $result = ( new UnsubscribeCustomer() )->run( self::scope( '' ), [] );
        $this->assertTrue( $result->is_skipped() );
        $this->assertSame( 'The customer has no email address.', $result->message() );
        $this->assertSame( [], $this->db->calls );
    }

    public function test_an_email_too_long_to_store_skips_and_writes_nothing(): void {
        $result = ( new UnsubscribeCustomer() )->run( self::scope( 'ann@' . implode( '.', array_fill( 0, 4, str_repeat( 'b', 50 ) ) ) . '.test' ), [] );
        $this->assertTrue( $result->is_skipped() );
        $this->assertSame( 'This customer’s email is too long to store an unsubscribe for.', $result->message() );
        $this->assertSame( [], $this->db->calls );
    }

    public function test_not_ready_or_a_failed_write_is_unavailable_and_a_failed_read_throws(): void {
        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '18' ];
        $result                           = ( new UnsubscribeCustomer() )->run( self::scope( 'ann@x.test' ), [] );
        $this->assertTrue( $result->is_failed() && $result->is_unavailable() );
        $this->assertSame( 'Couldn’t check the customer’s email consent.', $result->message() );
        $this->assertSame( [], $this->db->calls );

        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '19' ];
        $this->db->results                = [ null, false ];
        $this->assertTrue( ( new UnsubscribeCustomer() )->run( self::scope( 'ann@x.test' ), [] )->is_unavailable(), 'the write failed' );

        $this->db->results = [ false ];
        $this->expectException( ConsentUnavailable::class );
        ( new UnsubscribeCustomer() )->run( self::scope( 'ann@x.test' ), [] );
    }

    public function test_a_test_run_writes_nothing(): void {
        $action = new UnsubscribeCustomer();
        $this->assertTrue( $action->has_effects() );
        $this->assertSame( [ 'changed' => true ], $action->test( self::scope( 'ann@x.test' ), [] )->outputs() );
        $this->assertSame( [], $this->db->calls );
    }

    public function test_in_a_for_each_over_customers_it_unsubscribes_the_loop_item(): void {
        $people = [
            'user:3' => new \WC_Order( [ 'billing_email' => 'trigger@x.test' ] ),
            'user:5' => new \WC_Order( [ 'billing_email' => 'item@x.test' ] ),
        ];
        $scope  = new Scope( [ 'trigger' => [ 'customer' => new Ref( 'customer', 'user:3' ) ] ], new RefResolver( [ 'customer' => fn( $id ) => $people[ $id ] ?? null ] ) );
        $scope->set_loop( [ new Ref( 'customer', 'user:5' ) ], 1 );
        $this->db->results = [ null, 1, [] ];
        ( new UnsubscribeCustomer() )->run( $scope, [] );

        $this->assertStringContainsString( "VALUES ('item@x.test', 'email', 'unsubscribed', 'workflow',", $this->sql()[1] );
    }

    public function test_it_needs_the_customer_and_has_no_settings(): void {
        $action = new UnsubscribeCustomer();
        $this->assertSame( [ 'customer' ], $action->requires() );
        $this->assertSame( [], $action->fields() );
        $this->assertSame( 'customer', $action->category() );
    }
}
