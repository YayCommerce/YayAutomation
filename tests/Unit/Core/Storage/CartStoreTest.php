<?php
namespace YayMatik\Tests\Unit\Core\Storage;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Workflow\Core\Storage\CartStore;

/** The cart upsert: columns, values and the updated columns line up with their placeholders. */
final class CartStoreTest extends TestCase {

    /** @var FakeWpdb */
    private $db;

    protected function setUp(): void {
        $this->db = new FakeWpdb();
        // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress here.
        $GLOBALS['wpdb'] = $this->db;
    }

    protected function tearDown(): void {
        // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress here.
        $GLOBALS['wpdb'] = new FakeWpdb();
    }

    public function test_upsert_inserts_the_row_if_missing_then_updates_only_the_given_fields(): void {
        $this->db->result = 1;
        $fields           = [
            'email' => 'oneil@shop.test',
            'total' => 12.5,
            'items' => '[]',
        ];
        $this->assertTrue( CartStore::upsert( 'sess', $fields ) );

        $this->assertMatchesRegularExpression(
            "/^INSERT IGNORE INTO `wp_yaymatik_carts` \\(session_key, items, status, last_activity_at, created_at, updated_at\\) VALUES \\('sess', '\\[\\]', 'active', '[0-9: -]+', '[0-9: -]+', '[0-9: -]+'\\)$/",
            $this->db->last_sql()
        );
        $update = end( $this->db->calls );
        $this->assertSame( [ 'update', 'wp_yaymatik_carts', [ 'session_key' => 'sess' ] ], [ $update[0], $update[1], $update[3] ] );
        $this->assertSame( $fields, array_diff_key( $update[2], [ 'updated_at' => true ] ) );
    }
}
