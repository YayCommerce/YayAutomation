<?php
namespace YayMatik\Tests\Unit\Core\Storage;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Workflow\Core\Consent\ConsentUnavailable;
use YayMatik\Workflow\Core\Storage\ConsentStore;

/** Consent reads fail closed (throw), writes are upserts; nothing runs before the DB 14 install. */
final class ConsentStoreTest extends TestCase {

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

    public function test_status_reads_the_channel_row_of_the_normalized_address(): void {
        $this->db->results = [ [ [ 'status' => 'unsubscribed' ] ] ];
        $this->assertSame( 'unsubscribed', ConsentStore::status( ' Ann@Example.TEST ' ) );
        $this->assertSame( "SELECT status FROM `wp_yaymatik_unsubscribes` WHERE email = 'ann@example.test' AND channel = 'email'", $this->db->last_sql() );

        $this->db->results = [ null ];
        $this->assertNull( ConsentStore::status( 'ann@example.test' ), 'no row' );
    }

    public function test_status_of_no_address_reads_nothing(): void {
        $this->assertNull( ConsentStore::status( 'not an email' ) );
        $this->assertSame( [], $this->db->calls );
    }

    public function test_a_failed_read_throws_instead_of_reading_as_no_row(): void {
        // query() returns false for an error, a query a filter dropped and a lost connection: last_error may be empty.
        $this->db->results = [ false ];
        $this->expectException( ConsentUnavailable::class );
        ConsentStore::status( 'ann@example.test' );
    }

    public function test_a_read_while_another_load_installs_throws_and_queries_nothing(): void {
        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '18' ];
        try {
            ConsentStore::status( 'ann@example.test' );
            $this->fail( 'no exception' );
        } catch ( ConsentUnavailable $e ) {
            $this->assertSame( [], $this->db->calls );
        }
        $this->expectException( ConsentUnavailable::class );
        ConsentStore::find( 'ann@example.test' );
    }

    public function test_find_lists_every_channel_and_throws_on_a_failed_read(): void {
        $rows              = [
            [
                'channel'    => 'email',
                'status'     => 'subscribed',
                'source'     => 'checkout',
                'created_at' => '2026-12-01 10:00:00',
                'updated_at' => null,
            ],
        ];
        $this->db->results = [ $rows ];
        $this->assertSame( $rows, ConsentStore::find( 'Ann@example.test' ) );
        $this->assertStringContainsString( "WHERE email = 'ann@example.test' ORDER BY id", $this->db->last_sql() );

        $this->db->results = [ false ];
        $this->expectException( ConsentUnavailable::class );
        ConsentStore::find( 'ann@example.test' );
    }

    public function test_unsubscribe_is_an_upsert_that_turns_any_row_unsubscribed(): void {
        $this->db->results = [ 2 ];
        $this->assertTrue( ConsentStore::unsubscribe( 'Ann@example.test', 'link' ) );
        $sql = $this->db->last_sql();
        $this->assertStringStartsWith( "INSERT INTO `wp_yaymatik_unsubscribes` (email, channel, status, source, created_at, updated_at) VALUES ('ann@example.test', 'email', 'unsubscribed', 'link',", $sql );
        $this->assertStringNotContainsString( 'IGNORE', $sql );
        // A `subscribed` row takes the new source and date; `status` is assigned last, so the IFs read the old one.
        $this->assertMatchesRegularExpression( "/ON DUPLICATE KEY UPDATE source = IF\\(status = 'unsubscribed', source, 'link'\\), updated_at = IF\\(status = 'unsubscribed', updated_at, '[0-9: -]+'\\), status = 'unsubscribed'$/", $sql );
    }

    public function test_unsubscribe_refuses_no_address_an_unready_table_and_a_failed_write(): void {
        $this->assertFalse( ConsentStore::unsubscribe( 'nope', 'link' ) );
        $this->assertFalse( ConsentStore::unsubscribe( 'ann@' . implode( '.', array_fill( 0, 4, str_repeat( 'b', 50 ) ) ) . '.test', 'link' ), 'longer than the column' );
        $this->assertSame( [], $this->db->calls );

        $this->db->results = [ false ];
        $this->assertFalse( ConsentStore::unsubscribe( 'ann@example.test', 'link' ) );

        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '18' ];
        $this->db->calls                  = [];
        $this->assertFalse( ConsentStore::unsubscribe( 'ann@example.test', 'link' ) );
        $this->assertSame( [], $this->db->calls, 'no write on the old table' );
    }

    public function test_subscribe_lifts_an_unsubscribe_only_when_asked(): void {
        $this->db->results = [ 1, 1 ];

        $this->assertTrue( ConsentStore::subscribe( 'Ann@example.test', 'link', true ) );
        $lift = $this->db->last_sql();
        $this->assertTrue( ConsentStore::subscribe( 'Ann@example.test', 'checkout', false ) );
        $keep = $this->db->last_sql();

        $this->assertStringStartsWith( "INSERT INTO `wp_yaymatik_unsubscribes` (email, channel, status, source, created_at, updated_at) VALUES ('ann@example.test', 'email', 'subscribed', 'link',", $lift );
        $this->assertMatchesRegularExpression( "/ON DUPLICATE KEY UPDATE source = IF\\(status = 'subscribed', source, 'link'\\), updated_at = IF\\(status = 'subscribed', updated_at, '[0-9: -]+'\\), status = 'subscribed'$/", $lift );
        $this->assertStringEndsWith( 'ON DUPLICATE KEY UPDATE status = status', $keep, 'an existing row, unsubscribed or not, stays as it is' );
    }

    public function test_subscribe_refuses_no_address_an_unready_table_and_a_failed_write(): void {
        $this->assertFalse( ConsentStore::subscribe( 'nope', 'checkout', false ) );
        $this->db->results = [ false ];
        $this->assertFalse( ConsentStore::subscribe( 'ann@example.test', 'checkout', false ) );
        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '18' ];
        $this->db->calls                  = [];
        $this->assertFalse( ConsentStore::subscribe( 'ann@example.test', 'checkout', true ) );
        $this->assertSame( [], $this->db->calls );
    }

    public function test_delete_subscribed_deletes_only_the_opt_ins(): void {
        $this->db->results = [ 1 ];
        $this->assertSame( 1, ConsentStore::delete_subscribed( 'Bob@example.test' ) );
        $this->assertSame( "DELETE FROM `wp_yaymatik_unsubscribes` WHERE email = 'bob@example.test' AND status = 'subscribed'", $this->db->last_sql() );

        $this->db->results = [ false ];
        $this->assertFalse( ConsentStore::delete_subscribed( 'bob@example.test' ), 'a failed delete' );
        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '18' ];
        $this->db->calls                  = [];
        $this->assertFalse( ConsentStore::delete_subscribed( 'bob@example.test' ), 'another load is installing' );
        $this->assertSame( [], $this->db->calls );
        $this->assertSame( 0, ConsentStore::delete_subscribed( 'nope' ) );
    }

    public function test_the_opted_in_count_is_null_when_unreadable(): void {
        $this->db->results = [ [ [ 'n' => '3' ] ] ];
        $this->assertSame( 3, ConsentStore::subscribed_count() );
        $this->db->results = [ false ];
        $this->assertNull( ConsentStore::subscribed_count() );
        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '18' ];
        $this->assertNull( ConsentStore::subscribed_count() );
    }
}
