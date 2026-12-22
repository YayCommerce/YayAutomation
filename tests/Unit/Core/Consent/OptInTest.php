<?php
namespace YayMatik\Tests\Unit\Core\Consent;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeOrder;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Workflow\Core\Consent\OptIn;
use YayMatik\Workflow\Core\Storage\Settings;

require_once dirname( __DIR__, 3 ) . '/Support/woocommerce-stubs.php';

/** The checkout tick: who it subscribes, what it never lifts, what the order keeps, and that it never fails an order. */
final class OptInTest extends TestCase {

    /** @var FakeWpdb */
    private $db;

    /** @var string */
    private $log;

    /** @var string */
    private $old_log;

    protected function setUp(): void {
        $this->db                         = new FakeWpdb();
        $GLOBALS['wpdb']                  = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress here.
        $GLOBALS['yaymatik_test_options'] = [
            'yaymatik_db_version' => '14',
            'yaymatik_settings'   => [ 'marketing_opt_in' => true ],
        ];
        $GLOBALS['yaymatik_test_users']   = [
            7 => (object) [
                'ID'         => 7,
                'user_email' => 'Acct@Example.test',
            ],
        ];
        $this->reset_settings();
        $this->log     = (string) tempnam( sys_get_temp_dir(), 'optin' );
        $this->old_log = (string) ini_set( 'error_log', $this->log ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- reads what Logger writes.
    }

    protected function tearDown(): void {
        ini_set( 'error_log', $this->old_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- put back.
        unlink( $this->log ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- a temp file, no WordPress here.
        $GLOBALS['wpdb'] = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the bootstrap's empty one.
        unset( $GLOBALS['yaymatik_test_options'], $GLOBALS['yaymatik_test_users'], $GLOBALS['yaymatik_test_user_id'], $_POST['yaymatik_marketing_opt_in'] );
        $this->reset_settings();
        foreach ( [ 'created', 'placing' ] as $name ) {
            $memo = new \ReflectionProperty( OptIn::class, $name );
            $memo->setAccessible( true );
            $memo->setValue( null, [] );
        }
    }

    private function reset_settings(): void {
        $built = new \ReflectionProperty( Settings::class, 'all' );
        $built->setAccessible( true );
        $built->setValue( null, null );
    }

    /**
     * The block checkout placing the order: its draft goes through the request hook first.
     *
     * @param \WC_Order $order
     */
    private static function place( \WC_Order $order ): void {
        $order->data['status'] = 'checkout-draft';
        OptIn::block_request( $order );
        $order->data['status'] = 'pending';
        OptIn::block_order( $order );
    }

    /**
     * @param int    $customer
     * @param string $billing
     */
    private function order( int $customer, string $billing ): FakeOrder {
        return new FakeOrder(
            [
                'id'            => 5,
                'customer_id'   => $customer,
                'billing_email' => $billing,
            ]
        );
    }

    /** [ address, lifts ] of each write. */
    private function writes(): array {
        $writes = [];
        foreach ( $this->db->calls as $call ) {
            if ( 'query' === $call[0] && preg_match( "/VALUES \\('([^']+)', 'email', 'subscribed', 'checkout'/", $call[1], $found ) ) {
                $writes[] = [ $found[1], false === strpos( $call[1], 'status = status' ) ];
            }
        }
        return $writes;
    }

    private function logged(): string {
        return (string) file_get_contents( $this->log ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a temp file.
    }

    public function test_an_account_lifts_its_own_address(): void {
        $GLOBALS['yaymatik_test_user_id'] = 7;
        OptIn::record( $this->order( 7, 'acct@example.test' ), true );

        $this->assertSame( [ [ 'acct@example.test', true ] ], $this->writes() );
    }

    public function test_a_billing_email_other_than_the_accounts_never_lifts(): void {
        $GLOBALS['yaymatik_test_user_id'] = 7;
        OptIn::record( $this->order( 7, 'Other@example.test' ), true );

        $this->assertSame( [ [ 'acct@example.test', true ], [ 'other@example.test', false ] ], $this->writes() );
    }

    public function test_a_guest_never_lifts(): void {
        OptIn::record( $this->order( 0, 'guest@example.test' ), true );

        $this->assertSame( [ [ 'guest@example.test', false ] ], $this->writes() );
    }

    public function test_an_account_this_checkout_created_never_lifts_its_address(): void {
        $GLOBALS['yaymatik_test_user_id'] = 7;
        OptIn::created_customer( 7 );
        OptIn::record( $this->order( 7, 'acct@example.test' ), true );

        $this->assertSame( [ [ 'acct@example.test', false ] ], $this->writes(), 'anyone can open an account with another person’s address' );
    }

    public function test_an_order_for_an_account_placed_by_someone_else_is_a_guest_write(): void {
        $GLOBALS['yaymatik_test_user_id'] = 1;
        OptIn::record( $this->order( 7, 'acct@example.test' ), true );

        $this->assertSame( [ [ 'acct@example.test', false ] ], $this->writes(), 'only the logged-in account lifts its own' );
    }

    public function test_not_ticked_changes_nothing(): void {
        $GLOBALS['yaymatik_test_user_id'] = 7;
        OptIn::record( $this->order( 7, 'acct@example.test' ), false );

        $this->assertSame( [], $this->db->calls );
    }

    public function test_while_another_load_installs_nothing_is_written_and_it_is_logged(): void {
        $GLOBALS['yaymatik_test_options']['yaymatik_db_version'] = '13';
        OptIn::record( $this->order( 0, 'guest@example.test' ), true );

        $this->assertSame( [], $this->db->calls );
        $this->assertStringContainsString( 'Could not save the marketing opt-in of order 5.', $this->logged() );
    }

    public function test_the_classic_checkout_saves_the_block_fields_key_and_values(): void {
        $_POST['yaymatik_marketing_opt_in'] = '1';
        $ticked                             = $this->order( 0, 'guest@example.test' );
        OptIn::classic_order( $ticked );
        unset( $_POST['yaymatik_marketing_opt_in'] );
        $unticked = $this->order( 0, 'other@example.test' );
        OptIn::classic_order( $unticked );

        $this->assertSame( [ '_wc_other/yaymatik/marketing-opt-in' => '1' ], $ticked->meta );
        $this->assertSame( [ '_wc_other/yaymatik/marketing-opt-in' => '0' ], $unticked->meta );
        $this->assertSame( [ [ 'guest@example.test', false ] ], $this->writes() );
    }

    public function test_the_block_checkout_reads_its_own_field(): void {
        $ticked                                                = $this->order( 0, 'guest@example.test' );
        $ticked->meta['_wc_other/yaymatik/marketing-opt-in']   = '1';
        $unticked                                              = $this->order( 0, 'other@example.test' );
        $unticked->meta['_wc_other/yaymatik/marketing-opt-in'] = '0';

        self::place( $ticked );
        self::place( $unticked );

        $this->assertSame( [ [ 'guest@example.test', false ] ], $this->writes() );
    }

    public function test_paying_an_existing_order_never_replays_its_tick(): void {
        $GLOBALS['yaymatik_test_user_id']                  = 7;
        $order                                             = $this->order( 7, 'acct@example.test' );
        $order->meta['_wc_other/yaymatik/marketing-opt-in'] = '1';

        OptIn::block_request( $order );
        OptIn::block_order( $order );

        $this->assertSame( [], $this->db->calls, 'a pending order is paid, not placed' );
    }

    public function test_with_the_mode_off_the_checkout_records_nothing(): void {
        $GLOBALS['yaymatik_test_options']['yaymatik_settings'] = [ 'marketing_opt_in' => false ];
        $this->reset_settings();
        $_POST['yaymatik_marketing_opt_in'] = '1';
        $order                              = $this->order( 0, 'guest@example.test' );

        OptIn::classic_order( $order );

        $this->assertSame( [], $order->meta );
        $this->assertSame( [], $this->db->calls );
    }

    public function test_a_failure_is_logged_and_never_fails_the_order(): void {
        $order = new class( [ 'id' => 5 ] ) extends \WC_Order {
            public function get_meta() {
                return '1';
            }

            public function get_billing_email() {
                throw new \RuntimeException( 'boom' );
            }
        };

        self::place( $order );

        $this->assertStringContainsString( 'Could not record the marketing opt-in: boom', $this->logged() );
    }

    public function test_the_order_screen_shows_the_tick_read_only_and_drops_woocommerces_input(): void {
        $ticked = $this->order( 0, 'a@example.test' );
        $ticked->meta['_wc_other/yaymatik/marketing-opt-in'] = '1';
        $before = $this->order( 0, 'b@example.test' );

        ob_start();
        OptIn::order_line( $ticked );
        OptIn::order_line( $before );
        $html = (string) ob_get_clean();

        $this->assertSame( '<p class="form-field form-field-wide yaymatik-opt-in">Marketing emails: opted in at checkout</p>', $html, 'an order from before the mode has no line' );
        $this->assertSame(
            [ 'first_name' => [] ],
            OptIn::admin_fields(
                [
                    'first_name'                => [],
                    'yaymatik/marketing-opt-in' => [ 'type' => 'checkbox' ],
                ]
            )
        );
    }
}
