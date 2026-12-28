<?php
namespace YayMatik\Tests\Unit\Actions;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Workflow\Actions\AddCustomerTag;
use YayMatik\Workflow\Actions\AddOrderTag;
use YayMatik\Workflow\Actions\RemoveCustomerTag;
use YayMatik\Workflow\Actions\RemoveOrderTag;
use YayMatik\Workflow\Core\Data\Ref;
use YayMatik\Workflow\Core\Data\RefResolver;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Steps\StepResult;

require_once dirname( __DIR__, 2 ) . '/Support/woocommerce-stubs.php';

/** Add and remove a tag on the customer or the order: what changed, when they won't act, and that a test run writes nothing. */
final class TagActionsTest extends TestCase {

    private const VIP = [
        'id'      => '1',
        'tag_key' => 'vip',
        'name'    => 'VIP',
    ];

    private const CONFIG = [
        'tag'  => 'vip',
        'name' => 'VIP',
    ];

    /** @var FakeWpdb */
    private $db;

    /** @var array */
    private $filters = [];

    protected function setUp(): void {
        $this->db = new FakeWpdb();
        // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the store reads the global.
        $GLOBALS['wpdb']                  = $this->db;
        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '18' ];
        $this->filters                    = $GLOBALS['yaymatik_test_filters'] ?? [];
    }

    protected function tearDown(): void {
        // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the bootstrap's empty one.
        $GLOBALS['wpdb']                  = new FakeWpdb();
        $GLOBALS['yaymatik_test_options'] = [];
        $GLOBALS['yaymatik_test_filters'] = $this->filters;
    }

    /**
     * A scope whose trigger supplies these objects.
     *
     * @param array $objects Type => object.
     */
    private static function scope( array $objects ): Scope {
        $refs    = [];
        $loaders = [];
        foreach ( $objects as $type => $object ) {
            $refs[ $type ]    = new Ref( $type, 'order' === $type ? 7 : 'order:7' );
            $loaders[ $type ] = fn() => $object;
        }
        return new Scope( [ 'trigger' => $refs ], new RefResolver( $loaders ) );
    }

    /** The SQL of every write. */
    private function writes(): array {
        return array_values( array_filter( array_column( $this->db->calls, 1 ), fn( $sql ) => is_string( $sql ) && preg_match( '/^(INSERT|DELETE|UPDATE)/', $sql ) ) );
    }

    public function test_add_order_tag_reports_a_change_once(): void {
        $scope             = self::scope( [ 'order' => new \WC_Order( [ 'id' => 7 ] ) ] );
        $this->db->results = [ self::VIP, 1, self::VIP, 0 ];

        $this->assertSame( [ 'changed' => true ], ( new AddOrderTag() )->run( $scope, self::CONFIG )->outputs() );
        $this->assertSame( [ 'changed' => false ], ( new AddOrderTag() )->run( $scope, self::CONFIG )->outputs(), 'added twice' );
        $this->assertStringContainsString( "SELECT id, 'order', 7, ''", $this->writes()[0] );
    }

    public function test_add_makes_a_missing_tag_from_the_stored_key_and_name(): void {
        $this->db->results = [ null, null, 1, self::VIP, 1 ];
        ( new AddOrderTag() )->run( self::scope( [ 'order' => new \WC_Order( [ 'id' => 7 ] ) ] ), self::CONFIG );

        $this->assertStringContainsString( "VALUES ('vip', 'vip', 'VIP',", $this->writes()[0] );
    }

    public function test_remove_order_tag_reports_whether_a_link_went(): void {
        $scope             = self::scope( [ 'order' => new \WC_Order( [ 'id' => 7 ] ) ] );
        $this->db->results = [ self::VIP, 1, self::VIP, 0, null ];

        $this->assertTrue( ( new RemoveOrderTag() )->run( $scope, self::CONFIG )->outputs()['changed'] );
        $this->assertFalse( ( new RemoveOrderTag() )->run( $scope, self::CONFIG )->outputs()['changed'], 'not on the order' );
        $this->assertFalse( ( new RemoveOrderTag() )->run( $scope, self::CONFIG )->outputs()['changed'], 'the tag is gone' );
    }

    public function test_customer_actions_write_the_guests_email_and_fire_once(): void {
        $fired                            = [];
        $GLOBALS['yaymatik_test_filters'] = [
            'yaymatik_customer_tag_added' => [
                function ( array $event ) use ( &$fired ) {
                    $fired[] = $event;
                },
            ],
        ];
        $scope                            = self::scope( [ 'customer' => new \WC_Order( [ 'billing_email' => 'G@x.test' ] ) ] );
        $this->db->results                = [ self::VIP, 1, self::VIP, 1 ];

        $this->assertTrue( ( new AddCustomerTag() )->run( $scope, self::CONFIG )->outputs()['changed'] );
        $this->assertTrue( ( new RemoveCustomerTag() )->run( $scope, self::CONFIG )->outputs()['changed'] );
        $this->assertCount( 1, $fired );
        $this->assertSame( 'g@x.test', $fired[0]['email'] );
        $this->assertStringContainsString( "SELECT id, 'customer', 0, 'g@x.test'", $this->writes()[0] );
        $this->assertStringContainsString( "( 'g@x.test' <> '' AND object_id = 0 AND email = 'g@x.test' )", $this->writes()[1] );
    }

    public function test_they_wont_act_without_someone_to_tag(): void {
        $no_email = self::scope( [ 'customer' => new \WC_Order( [ 'billing_email' => '' ] ) ] );
        $long     = self::scope( [ 'customer' => new \WC_Order( [ 'billing_email' => 'a@' . str_repeat( 'b', 63 ) . '.' . str_repeat( 'c', 63 ) . '.' . str_repeat( 'd', 56 ) . '.test' ] ) ] );

        $this->assertSame( 'This customer has no account or email.', ( new AddCustomerTag() )->run( $no_email, self::CONFIG )->message() );
        $this->assertSame( 'This customer’s email is too long to store a tag for.', ( new RemoveCustomerTag() )->run( $long, self::CONFIG )->message() );
        $this->assertSame( 'There is no order to tag.', ( new AddOrderTag() )->run( new Scope( [], new RefResolver( [] ) ), self::CONFIG )->message() );
        $this->assertTrue( ( new AddOrderTag() )->run( new Scope( [], new RefResolver( [] ) ), self::CONFIG )->is_skipped() );
        $this->assertSame( [], $this->db->calls );
    }

    public function test_a_test_run_makes_no_tag_and_no_link(): void {
        foreach ( [
            [ new AddCustomerTag(), [ 'customer' => new \WC_Order( [ 'billing_email' => 'g@x.test' ] ) ] ],
            [ new RemoveCustomerTag(), [ 'customer' => new \WC_Order( [ 'billing_email' => 'g@x.test' ] ) ] ],
            [ new AddOrderTag(), [ 'order' => new \WC_Order( [ 'id' => 7 ] ) ] ],
            [ new RemoveOrderTag(), [ 'order' => new \WC_Order( [ 'id' => 7 ] ) ] ],
        ] as list( $action, $objects ) ) {
            $this->assertTrue( $action->has_effects() );
            $this->assertSame( [ 'changed' => true ], $action->test( self::scope( $objects ), self::CONFIG )->outputs(), $action->id() );
        }
        $this->assertSame( [], $this->db->calls, 'no read and no write' );
    }

    public function test_in_a_for_each_they_act_on_the_loop_item(): void {
        $orders = [
            7 => new \WC_Order( [ 'id' => 7 ] ),
            9 => new \WC_Order( [ 'id' => 9 ] ),
        ];
        $scope  = new Scope( [ 'trigger' => [ 'order' => new Ref( 'order', 7 ) ] ], new RefResolver( [ 'order' => fn( $id ) => $orders[ (int) $id ] ?? null ] ) );
        $scope->set_loop( [ new Ref( 'order', 9 ) ], 1 );
        $this->db->results = [ self::VIP, 1 ];
        ( new AddOrderTag() )->run( $scope, self::CONFIG );

        $this->assertStringContainsString( "SELECT id, 'order', 9, ''", $this->writes()[0] );
    }

    public function test_before_the_tables_are_installed_they_fail_and_may_be_retried(): void {
        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '17' ];
        $result                           = ( new AddOrderTag() )->run( self::scope( [ 'order' => new \WC_Order( [ 'id' => 7 ] ) ] ), self::CONFIG );

        $this->assertTrue( $result->is_failed() );
        $this->assertTrue( $result->retry() );
        $this->assertTrue( ( new AddOrderTag() )->retryable() );
        $this->assertSame( 'Tags are being set up. Try again in a minute.', $result->message() );
        $this->assertSame( [], $this->db->calls );
    }

    public function test_a_database_error_fails_with_retry(): void {
        $this->db->results = [ self::VIP, false ];
        $result            = ( new AddOrderTag() )->run( self::scope( [ 'order' => new \WC_Order( [ 'id' => 7 ] ) ] ), self::CONFIG );

        $this->assertTrue( $result->is_failed() );
        $this->assertTrue( $result->retry() );
    }

    public function test_config_needs_a_key_php_made_and_a_name_of_up_to_100(): void {
        $action  = new AddCustomerTag();
        $message = fn( array $config ) => ( fn( $result ) => true === $result ? null : $result->get_error_message() )( $action->validate( $action->sanitize( $config ) ) );

        $this->assertSame( 'Add customer tag needs a tag.', $message( [] ) );
        $this->assertSame( 'Choose a tag.', $message( [ 'tag' => 'VIP' ] ) );
        $this->assertSame( 'Choose a tag.', $message( [ 'tag' => '{{ customer.email }}' ] ), 'no merge tags' );
        $this->assertSame(
            'A tag name can have up to 100 characters.',
            $message(
                [
                    'tag'  => 'vip',
                    'name' => str_repeat( 'x', 101 ),
                ]
            )
        );
        $this->assertNull( $message( self::CONFIG ) );
    }

    public function test_each_needs_its_own_data_item(): void {
        $this->assertSame( [ 'customer' ], ( new AddCustomerTag() )->requires() );
        $this->assertSame( [ 'customer' ], ( new RemoveCustomerTag() )->requires() );
        $this->assertSame( [ 'order' ], ( new AddOrderTag() )->requires() );
        $this->assertSame( [ 'order' ], ( new RemoveOrderTag() )->requires() );
        $this->assertSame( 'customer', ( new AddCustomerTag() )->category() );
        $this->assertSame( 'order', ( new RemoveOrderTag() )->category() );
    }
}
