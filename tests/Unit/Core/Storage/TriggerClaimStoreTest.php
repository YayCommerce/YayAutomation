<?php
namespace YayMatik\Tests\Unit\Core\Storage;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Workflow\Core\Storage\TriggerClaimStore;

/** Claims: the insert wins once; with a cooldown, an update of an old enough claim wins once more. */
final class TriggerClaimStoreTest extends TestCase {

    /** @var FakeWpdb */
    private $db;

    /** @var string */
    private $log;

    /** @var string|false */
    private $old_log;

    protected function setUp(): void {
        $this->db = new FakeWpdb();
        // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress here.
        $GLOBALS['wpdb'] = $this->db;
        $this->log       = (string) tempnam( sys_get_temp_dir(), 'yaymatik-log' );
        $this->old_log   = ini_set( 'error_log', $this->log ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Logger writes to the PHP error log without WooCommerce.
    }

    protected function tearDown(): void {
        ini_set( 'error_log', (string) $this->old_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky
        unlink( $this->log ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
        // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress here.
        $GLOBALS['wpdb'] = new FakeWpdb();
    }

    public function test_first_claim_is_an_insert_and_wins(): void {
        $this->db->results = [ 1 ];

        $this->assertTrue( TriggerClaimStore::claim( 3, 'user:7', 600 ) );
        $this->assertCount( 1, $this->db->calls, 'no update after a won insert' );
        $this->assertStringStartsWith( 'INSERT IGNORE INTO `wp_yaymatik_trigger_claims`', $this->db->calls[0][1] );
    }

    public function test_without_a_cooldown_a_held_claim_is_refused_without_an_update(): void {
        $this->db->results = [ 0 ];

        $this->assertFalse( TriggerClaimStore::claim( 3, 'order:12' ) );
        $this->assertCount( 1, $this->db->calls );
    }

    public function test_with_a_cooldown_only_an_older_claim_is_taken_again(): void {
        $this->db->results = [ 0, 1 ];
        $before            = time();

        $this->assertTrue( TriggerClaimStore::claim( 3, 'user:7', 600 ) );
        $sql = $this->db->last_sql();
        $this->assertMatchesRegularExpression( "/^UPDATE `wp_yaymatik_trigger_claims` SET claimed_at = '([0-9: -]+)' WHERE workflow_id = 3 AND subject = 'user:7' AND claimed_at < '([0-9: -]+)'$/", $sql );
        preg_match_all( "/'(\\d{4}-[0-9: -]+)'/", $sql, $times );
        $this->assertGreaterThanOrEqual( $before, strtotime( $times[1][0] . ' UTC' ) );
        $this->assertSame( 600, strtotime( $times[1][0] . ' UTC' ) - strtotime( $times[1][1] . ' UTC' ) );
    }

    public function test_two_claims_at_once_one_wins(): void {
        // Both inserts lose to the old row; the first update moves claimed_at, so the second matches no row.
        $this->db->results = [ 0, 1, 0, 0 ];

        $this->assertTrue( TriggerClaimStore::claim( 3, 'user:7', 600 ) );
        $this->assertFalse( TriggerClaimStore::claim( 3, 'user:7', 600 ) );
    }

    public function test_a_failed_write_is_refused_and_logged(): void {
        $this->db->results    = [ 0, false ];
        $this->db->last_error = 'gone away';

        $this->assertFalse( TriggerClaimStore::claim( 3, 'user:7', 600 ) );
        $this->assertStringContainsString( 'Could not claim a trigger subject: gone away', (string) file_get_contents( $this->log ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file.
    }

    public function test_a_due_claim_carries_its_expiry_and_others_leave_the_column_out(): void {
        $this->db->results = [ 1, 1 ];

        $this->assertTrue( TriggerClaimStore::claim( 3, 'due:abc', 0, '2027-03-12' ) );
        $this->assertStringStartsWith( 'INSERT IGNORE INTO `wp_yaymatik_trigger_claims` (workflow_id, subject, claimed_at, expires_on) VALUES (3, \'due:abc\', ', $this->db->calls[0][1] );
        $this->assertStringEndsWith( ", '2027-03-12')", $this->db->calls[0][1] );

        $this->assertTrue( TriggerClaimStore::claim( 3, 'user:7' ) );
        $this->assertStringNotContainsString( 'expires_on', $this->db->calls[1][1], 'a 1.0 shaped insert, so it works while DB 20 installs' );
    }

    public function test_a_due_key_is_one_hashed_shape_that_fits_the_subject_column(): void {
        $key = TriggerClaimStore::due_key( 'acme_rewards_reward_expires', 'customer@shop.test', '2027-03-10' );

        $this->assertSame( 'due:' . hash( 'sha256', 'acme_rewards_reward_expires|customer@shop.test|2027-03-10' ), $key );
        $this->assertSame( 68, strlen( $key ) );
        $this->assertStringNotContainsString( 'customer', $key );
        $this->assertSame( 68, strlen( TriggerClaimStore::due_key( str_repeat( 't', 100 ), str_repeat( 'i', 64 ), '2027-03-10' ) ) );
        $this->assertNotSame( $key, TriggerClaimStore::due_key( 'acme_rewards_reward_expires', 'customer@shop.test', '2027-03-11' ), 'one per due day' );
    }

    public function test_expired_claims_go_in_batches_and_null_never_matches(): void {
        $this->db->results = [ 2 ];

        $this->assertSame( 2, TriggerClaimStore::delete_expired( '2027-03-12', 500 ) );
        // `expires_on < today`: a claim expiring today stays; NULL compares as unknown, so claims without an expiry are never deleted.
        $this->assertSame( "DELETE FROM `wp_yaymatik_trigger_claims` WHERE expires_on < '2027-03-12' LIMIT 500", $this->db->last_sql() );
    }

    public function test_a_failed_expiry_delete_counts_none_and_is_logged(): void {
        $this->db->results    = [ false ];
        $this->db->last_error = 'gone away';

        $this->assertSame( 0, TriggerClaimStore::delete_expired( '2027-03-12', 500 ) );
        $this->assertStringContainsString( 'Could not delete expired trigger claims: gone away', (string) file_get_contents( $this->log ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file.
    }

    public function test_any_reads_every_key_in_one_query_and_is_true_when_a_row_is_found(): void {
        $this->db->results = [ '1' ];

        $this->assertTrue( TriggerClaimStore::any( 3, [ 'user:7', 'email:abc' ] ) );
        $this->assertCount( 1, $this->db->calls );
        $this->assertSame( "SELECT 1 FROM `wp_yaymatik_trigger_claims` WHERE workflow_id = 3 AND subject IN ('user:7','email:abc') LIMIT 1", $this->db->last_sql() );
    }

    public function test_any_is_false_when_no_row_is_found(): void {
        $this->db->results = [ null ];

        $this->assertFalse( TriggerClaimStore::any( 3, [ 'user:7', 'email:abc' ] ) );
        $this->assertCount( 1, $this->db->calls );
    }

    public function test_any_without_keys_is_false_without_a_query(): void {
        $this->assertFalse( TriggerClaimStore::any( 3, [] ) );
        $this->assertSame( [], $this->db->calls );
    }

    public function test_any_throws_on_a_database_error(): void {
        $this->db->results    = [ null ];
        $this->db->last_error = 'gone away';

        $this->expectException( \RuntimeException::class );
        $this->expectExceptionMessage( 'Could not read trigger claims: gone away' );
        TriggerClaimStore::any( 3, [ 'user:7' ] );
    }
}
