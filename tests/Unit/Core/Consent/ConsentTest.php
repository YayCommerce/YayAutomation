<?php
namespace YayMatik\Tests\Unit\Core\Consent;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Workflow\Core\Consent\Consent;

/** An unsubscribe stops the address's cart runs only once it is stored. */
final class ConsentTest extends TestCase {

    /** @var FakeWpdb */
    private $db;

    protected function setUp(): void {
        $this->db                         = new FakeWpdb();
        $GLOBALS['wpdb']                  = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress here.
        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '14' ];
    }

    protected function tearDown(): void {
        $GLOBALS['wpdb'] = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the bootstrap's empty one.
        unset( $GLOBALS['yaymatik_test_options'] );
    }

    public function test_a_failed_write_reports_false_and_touches_no_cart(): void {
        $this->db->results = [ false ];
        $this->assertFalse( Consent::unsubscribe( 'ann@x.test', 'link' ) );
        $this->assertCount( 1, $this->db->calls, 'only the write' );

        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '13' ];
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

    public function test_only_an_unsubscribe_holds_a_delivery_back(): void {
        $this->assertSame( 'The customer unsubscribed from these emails.', Consent::delivery_block( 'unsubscribed' ) );
        $this->assertNull( Consent::delivery_block( null ) );
        $this->assertNull( Consent::delivery_block( 'subscribed' ) );
    }
}
