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
        $GLOBALS['yaymatik_test_options']   = [ 'yaymatik_db_version' => '18' ];
        $GLOBALS['yaymatik_test_users']     = [
            5 => (object) [
                'ID'         => 5,
                'user_email' => 'ann@x.test',
            ],
        ];
        $GLOBALS['yaymatik_test_order_ids'] = [];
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

    /**
     * Order tag rows as the grouped read returns them.
     *
     * @param array $tags Order id => names.
     */
    private static function order_rows( array $tags ): array {
        $rows = [];
        foreach ( $tags as $id => $names ) {
            foreach ( $names as $name ) {
                $rows[] = [
                    'object_id' => (string) $id,
                    'name'      => $name,
                ];
            }
        }
        return $rows;
    }

    public function test_export_holds_the_accounts_and_the_addresss_tags_and_its_tagged_orders(): void {
        $GLOBALS['yaymatik_test_order_ids']           = [ 31, 32, 33 ];
        \YayMatik\Tests\Support\FakeOrder::$found[31] = new \YayMatik\Tests\Support\FakeOrder( [ 'order_number' => 'A-1001' ] );
        $this->db->results                            = [ [ self::row( 'vip' ), self::row( 'bounced' ) ], self::order_rows( [ 31 => [ 'RUSH' ] ] ) ];
        $items                                        = TagPrivacy::export( 'ann@x.test' );

        $this->assertSame( [ 'yaymatik-tags', 'yaymatik-tags' ], array_column( $items, 'group_id' ) );
        $this->assertSame( 'VIP, BOUNCED', $items[0]['data'][0]['value'] );
        $this->assertStringContainsString( "5 > 0 AND l.object_id = 5 AND l.email = ''", $this->db->calls[0][1], 'the account whose email it is' );
        $this->assertStringContainsString( "'ann@x.test' <> '' AND l.object_id = 0 AND l.email = 'ann@x.test'", $this->db->calls[0][1], 'and the address' );
        $this->assertSame(
            [
                [
                    'name'  => 'Order #A-1001',
                    'value' => 'RUSH',
                ],
            ],
            $items[1]['data'],
            'the order number the customer knows; untagged orders are left out'
        );
        $this->assertStringContainsString( 'l.object_id IN (31,32,33)', $this->db->calls[1][1], 'one grouped read for every order' );
        $this->assertSame( 'ann@x.test', $GLOBALS['yaymatik_test_order_queries'][0]['billing_email'] );
        \YayMatik\Tests\Support\FakeOrder::$found = [];
    }

    public function test_over_200_tagged_orders_the_rest_are_counted_and_untagged_ones_make_no_group(): void {
        $tags = [];
        for ( $id = 1; $id <= 205; $id++ ) {
            $tags[ $id ] = [ 'RUSH' ];
        }
        $GLOBALS['yaymatik_test_order_ids'] = array_keys( $tags );
        $this->db->results                  = [ [], self::order_rows( $tags ) ];
        $rows                               = TagPrivacy::export( 'ann@x.test' )[0]['data'];
        $this->assertCount( 201, $rows );
        $this->assertSame( 'Order #205', $rows[0]['name'], 'newest first' );
        $this->assertSame(
            [
                'name'  => 'Orders not listed',
                'value' => 'and 5 more',
            ],
            $rows[200]
        );

        $GLOBALS['yaymatik_test_order_ids'] = range( 1, 250 );
        $this->db->results                  = [ [], [] ];
        $this->assertSame( [], TagPrivacy::export( 'ann@x.test' ), 'many orders, no tags: no Tags group' );
    }

    public function test_a_storage_error_leaves_the_tags_out_of_the_export_but_not_the_rest(): void {
        $this->db->results    = [ false ];
        $this->db->last_error = 'Table is locked';
        $this->assertSame( [], TagPrivacy::export( 'ann@x.test' ) );
    }

    public function test_an_address_with_no_account_of_its_own_reads_and_erases_its_links_only(): void {
        TagPrivacy::export( 'typed@x.test' );
        $this->assertStringNotContainsString( 'object_id = 7', $this->db->calls[0][1] );

        $this->db->results = [ 0 ];
        TagPrivacy::erase( 'typed@x.test' );
        $this->assertSame( "DELETE FROM `wp_yaymatik_tag_links` WHERE object_type = 'customer' AND ( ( 0 > 0 AND object_id = 0 AND email = '' ) OR ( 'typed@x.test' <> '' AND object_id = 0 AND email = 'typed@x.test' ) )", $this->db->last_sql() );
    }

    public function test_erase_removes_the_account_and_address_links_and_keeps_order_tags(): void {
        $GLOBALS['yaymatik_test_order_ids'] = [ 31, 250 ];
        $this->db->results                  = [ 3, self::order_rows( [ 250 => [ 'RUSH' ] ] ) ];
        $result                             = TagPrivacy::erase( 'ann@x.test' );

        $this->assertTrue( $result['removed'] );
        $this->assertTrue( $result['retained'] );
        $this->assertSame( [ 'Tags on this customer’s orders are kept with the orders: they are store labels, not personal data.' ], $result['messages'] );
        $deletes = array_values( array_filter( array_column( $this->db->calls, 1 ), fn( $sql ) => is_string( $sql ) && 0 === strpos( $sql, 'DELETE' ) ) );
        $this->assertSame( [ "DELETE FROM `wp_yaymatik_tag_links` WHERE object_type = 'customer' AND ( ( 5 > 0 AND object_id = 5 AND email = '' ) OR ( 'ann@x.test' <> '' AND object_id = 0 AND email = 'ann@x.test' ) )" ], $deletes, 'no order link is deleted' );
    }

    public function test_a_storage_error_during_erase_is_reported_not_thrown(): void {
        $GLOBALS['yaymatik_test_order_ids'] = [ 31 ];
        $this->db->results                  = [ 1, false ];
        $this->db->last_error               = 'Table is locked';
        $result                             = TagPrivacy::erase( 'ann@x.test' );
        $this->assertTrue( $result['retained'] );
        $this->assertStringContainsString( 'could not be erased', $result['messages'][0] );
    }

    public function test_erasing_again_removes_nothing(): void {
        $this->db->results = [ 0 ];
        $result            = TagPrivacy::erase( 'ann@x.test' );
        $this->assertFalse( $result['removed'] );
        $this->assertFalse( $result['retained'] );
        $this->assertSame( [], $result['messages'] );
    }

    public function test_before_the_tables_are_installed_export_is_empty_and_erase_retains(): void {
        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '17' ];
        $this->assertSame( [], TagPrivacy::export( 'ann@x.test' ) );
        $result = TagPrivacy::erase( 'ann@x.test' );
        $this->assertTrue( $result['retained'] );
        $this->assertFalse( $result['removed'] );
        $this->assertSame( [], $this->db->calls );
    }
}
