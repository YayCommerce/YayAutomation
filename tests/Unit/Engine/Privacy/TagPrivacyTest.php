<?php
namespace YayMatik\Tests\Unit\Engine\Privacy;

use PHPUnit\Framework\TestCase;
use YayMatik\Engine\Privacy\TagPrivacy;
use YayMatik\Tests\Support\FakeWpdb;

require_once dirname( __DIR__, 3 ) . '/Support/woocommerce-stubs.php';

/** A person's tags in WordPress's privacy tools: the account whose email it is and the address's links; order tags stay. */
final class TagPrivacyTest extends TestCase {

    /** @var FakeWpdb */
    private $db;

    protected function setUp(): void {
        $this->db = new FakeWpdb();
        // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the store reads the global.
        $GLOBALS['wpdb']                    = $this->db;
        $GLOBALS['yaymatik_test_options']   = [ 'yaymatik_db_version' => '13' ];
        $GLOBALS['yaymatik_test_users']     = [ 5 => (object) [ 'user_email' => 'Ann@x.test' ] ];
        $GLOBALS['yaymatik_test_order_ids'] = (object) [
            'orders' => [],
            'total'  => 0,
        ];
    }

    protected function tearDown(): void {
        // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the bootstrap's empty one.
        $GLOBALS['wpdb']                  = new FakeWpdb();
        $GLOBALS['yaymatik_test_options'] = [];
        unset( $GLOBALS['yaymatik_test_users'], $GLOBALS['yaymatik_test_order_ids'], $GLOBALS['yaymatik_test_order_queries'] );
    }

    /**
     * @param string $key
     */
    private static function row( string $key ): array {
        return [
            'tag_key' => $key,
            'name'    => strtoupper( $key ),
        ];
    }

    public function test_export_holds_the_accounts_and_the_addresss_tags_and_its_orders(): void {
        $GLOBALS['yaymatik_test_order_ids'] = (object) [
            'orders' => [ 31, 32 ],
            'total'  => 205,
        ];
        $this->db->results                  = [ [ self::row( 'vip' ), self::row( 'bounced' ) ], [ self::row( 'rush' ) ], [] ];
        $items                              = TagPrivacy::export( 'ann@x.test' );

        $this->assertSame( [ 'yaymatik-tags', 'yaymatik-tags' ], array_column( $items, 'group_id' ) );
        $this->assertSame( 'VIP, BOUNCED', $items[0]['data'][0]['value'] );
        $this->assertStringContainsString( "l.object_id = 5 AND l.email = ''", $this->db->calls[0][1], 'the account whose email it is' );
        $this->assertStringContainsString( "l.email = 'ann@x.test' AND l.object_id = 0", $this->db->calls[0][1], 'and the address' );
        $this->assertSame(
            [
                [
                    'name'  => 'Order #31',
                    'value' => 'RUSH',
                ],
                [
                    'name'  => 'Orders not listed',
                    'value' => 'and 203 more',
                ],
            ],
            $items[1]['data']
        );
        $this->assertSame( 200, $GLOBALS['yaymatik_test_order_queries'][0]['limit'] );
        $this->assertSame( 'ann@x.test', $GLOBALS['yaymatik_test_order_queries'][0]['billing_email'] );
    }

    public function test_an_account_found_only_by_a_billing_email_is_neither_exported_nor_erased(): void {
        // User 7's billing email is the address, its account email isn't: get_user_by() doesn't find it, so only the address counts.
        $GLOBALS['yaymatik_test_users'][7] = (object) [
            'user_email' => 'other@x.test',
            'meta'       => [ 'billing_email' => 'typed@x.test' ],
        ];
        TagPrivacy::export( 'typed@x.test' );
        $this->assertStringNotContainsString( 'object_id = 7', $this->db->calls[0][1] );

        $this->db->results = [ 0 ];
        TagPrivacy::erase( 'typed@x.test' );
        $this->assertSame( "DELETE FROM `wp_yaymatik_tag_links` WHERE object_type = 'customer' AND ( ( object_id = 0 AND email = 'typed@x.test' ) )", $this->db->last_sql() );
    }

    public function test_erase_removes_the_account_and_address_links_and_keeps_order_tags(): void {
        $GLOBALS['yaymatik_test_order_ids'] = (object) [
            'orders' => [ 31 ],
            'total'  => 1,
        ];
        $this->db->results                  = [ 3, [ self::row( 'rush' ) ] ];
        $result                             = TagPrivacy::erase( 'ann@x.test' );

        $this->assertTrue( $result['removed'] );
        $this->assertTrue( $result['retained'] );
        $this->assertSame( [ 'Tags on this customer’s orders are kept with the orders: they are store labels, not personal data.' ], $result['messages'] );
        $deletes = array_values( array_filter( array_column( $this->db->calls, 1 ), fn( $sql ) => is_string( $sql ) && 0 === strpos( $sql, 'DELETE' ) ) );
        $this->assertSame( [ "DELETE FROM `wp_yaymatik_tag_links` WHERE object_type = 'customer' AND ( ( object_id = 5 AND email = '' ) OR ( object_id = 0 AND email = 'ann@x.test' ) )" ], $deletes, 'no order link is deleted' );
    }

    public function test_erasing_again_removes_nothing(): void {
        $this->db->results = [ 0 ];
        $result            = TagPrivacy::erase( 'ann@x.test' );
        $this->assertFalse( $result['removed'] );
        $this->assertFalse( $result['retained'] );
    }

    public function test_before_the_tables_are_installed_export_is_empty_and_erase_retains(): void {
        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '12' ];
        $this->assertSame( [], TagPrivacy::export( 'ann@x.test' ) );
        $result = TagPrivacy::erase( 'ann@x.test' );
        $this->assertTrue( $result['retained'] );
        $this->assertFalse( $result['removed'] );
        $this->assertSame( [], $this->db->calls );
    }
}
