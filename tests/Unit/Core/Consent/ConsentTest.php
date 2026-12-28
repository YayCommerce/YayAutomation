<?php
namespace YayMatik\Tests\Unit\Core\Consent;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Workflow\Core\Consent\Consent;
use YayMatik\Workflow\Core\Storage\Settings;

/** An unsubscribe stops the address's cart runs only once it is stored; what holds a delivery or a cart reminder back. */
final class ConsentTest extends TestCase {

    /** @var FakeWpdb */
    private $db;

    protected function setUp(): void {
        $this->db                         = new FakeWpdb();
        $GLOBALS['wpdb']                  = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress here.
        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '19' ];
    }

    protected function tearDown(): void {
        $GLOBALS['wpdb'] = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the bootstrap's empty one.
        unset( $GLOBALS['yaymatik_test_options'] );
    }

    public function test_a_failed_write_reports_false_and_touches_no_cart(): void {
        $this->db->results = [ false ];
        $this->assertFalse( Consent::unsubscribe( 'ann@x.test', 'link' ) );
        $this->assertCount( 1, $this->db->calls, 'only the write' );

        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '18' ];
        $this->db->calls                  = [];
        $this->assertFalse( Consent::unsubscribe( 'ann@x.test', 'link' ) );
        $this->assertSame( [], $this->db->calls );
    }

    public function test_a_stored_unsubscribe_looks_up_the_addresss_carts(): void {
        $this->db->results = [ 1, [] ];
        $this->assertTrue( Consent::unsubscribe( 'Ann@x.test', 'link' ) );
        $this->assertStringContainsString( "'ann@x.test'", $this->db->calls[1][1] );
        $this->assertStringContainsString( 'wp_yaymatik_carts', $this->db->calls[1][1] );
    }

    public function test_without_opt_in_only_an_unsubscribe_holds_a_delivery_back(): void {
        $this->assertSame( 'The customer unsubscribed from these emails.', Consent::delivery_block( 'unsubscribed', false ) );
        $this->assertNull( Consent::delivery_block( null, false ) );
        $this->assertNull( Consent::delivery_block( 'subscribed', false ) );
    }

    public function test_with_opt_in_only_a_stored_opt_in_lets_a_delivery_go(): void {
        $this->assertSame( 'The customer unsubscribed from these emails.', Consent::delivery_block( 'unsubscribed', true ) );
        $this->assertSame( 'The customer hasn’t opted in to marketing emails.', Consent::delivery_block( null, true ) );
        $this->assertNull( Consent::delivery_block( 'subscribed', true ) );
    }

    /**
     * @dataProvider cart_blocks
     * @param bool        $opt_in
     * @param array|false $row    The stored row, or a failed read.
     * @param string|null $reason
     */
    public function test_a_cart_reminder_is_held_back_by_an_unsubscribe_and_with_opt_in_by_no_opt_in( bool $opt_in, $row, ?string $reason ): void {
        $GLOBALS['yaymatik_test_options']['yaymatik_settings'] = [ 'marketing_opt_in' => $opt_in ];
        $this->reset_settings();
        $this->db->results = [ $row ];
        try {
            $this->assertSame( $reason, Consent::marketing_block( 'ann@x.test' ) );
        } finally {
            unset( $GLOBALS['yaymatik_test_options']['yaymatik_settings'] );
            $this->reset_settings();
        }
    }

    public function cart_blocks(): array {
        $unsubscribed = 'The shopper unsubscribed from these emails.';
        $no_opt_in    = 'The shopper hasn’t opted in to marketing emails.';
        return [
            'off, unsubscribed' => [ false, [ [ 'status' => 'unsubscribed' ] ], $unsubscribed ],
            'off, no record'    => [ false, [], null ],
            'on, unsubscribed'  => [ true, [ [ 'status' => 'unsubscribed' ] ], $unsubscribed ],
            'on, no record'     => [ true, [], $no_opt_in ],
            'on, opted in'      => [ true, [ [ 'status' => 'subscribed' ] ], null ],
        ];
    }

    public function consent_cases(): array {
        return [
            'off, no record'    => [ false, null, true ],
            'off, opted in'     => [ false, 'subscribed', true ],
            'off, unsubscribed' => [ false, 'unsubscribed', false ],
            'on, no record'     => [ true, null, false ],
            'on, opted in'      => [ true, 'subscribed', true ],
            'on, unsubscribed'  => [ true, 'unsubscribed', false ],
        ];
    }

    /**
     * One rule: conditions, email delivery and cart reminders agree.
     *
     * @dataProvider consent_cases
     * @param bool        $opt_in
     * @param string|null $status
     * @param bool        $accepts
     */
    public function test_delivery_and_cart_blocks_agree_with_accepts_marketing( bool $opt_in, ?string $status, bool $accepts ): void {
        $this->assertSame( $accepts, Consent::accepts_marketing( $status, $opt_in ) );
        $this->assertSame( $accepts, is_null( Consent::delivery_block( $status, $opt_in ) ) );

        $GLOBALS['yaymatik_test_options']['yaymatik_settings'] = [ 'marketing_opt_in' => $opt_in ];
        $this->reset_settings();
        $this->db->results = [ null === $status ? [] : [ [ 'status' => $status ] ] ];
        try {
            $this->assertSame( $accepts, is_null( Consent::marketing_block( 'ann@x.test' ) ) );
        } finally {
            unset( $GLOBALS['yaymatik_test_options']['yaymatik_settings'] );
            $this->reset_settings();
        }
    }

    private function reset_settings(): void {
        $built = new \ReflectionProperty( Settings::class, 'all' );
        $built->setAccessible( true );
        $built->setValue( null, null );
    }
}
