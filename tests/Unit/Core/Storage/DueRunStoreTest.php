<?php
namespace YayMatik\Tests\Unit\Core\Storage;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Workflow\Core\Storage\DueRunStore;
use YayMatik\Workflow\Core\Storage\RunStore;

/** `due_runs`: one link per due run, replaced over a stale row, deleted with its run. */
final class DueRunStoreTest extends TestCase {

    /** @var FakeWpdb */
    private $db;

    protected function setUp(): void {
        $this->db        = new FakeWpdb();
        $GLOBALS['wpdb'] = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress here.
    }

    protected function tearDown(): void {
        unset( $GLOBALS['yaymatik_test_options'] );
        $GLOBALS['wpdb'] = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the bootstrap's empty one.
    }

    public function test_the_item_hash_is_one_length_and_holds_no_plain_id(): void {
        $hash = DueRunStore::hash( 'acme_reward_expires', 'jane@example.com' );

        $this->assertSame( 64, strlen( $hash ) );
        $this->assertStringNotContainsString( 'jane', $hash );
        $this->assertNotSame( $hash, DueRunStore::hash( 'acme_reward_expires', 'jane@example.co' ) );
    }

    public function test_a_link_replaces_a_row_left_with_the_same_run_id(): void {
        $this->db->result = 1;

        $this->assertTrue( DueRunStore::link( 7, 9, str_repeat( 'a', 64 ), '2027-03-10' ) );
        $sql = $this->db->last_sql();
        $this->assertStringContainsString( 'INSERT INTO `wp_yaymatik_due_runs` (run_id, workflow_id, item_hash, due_on) VALUES (7, 9, ', $sql );
        $this->assertStringContainsString( 'ON DUPLICATE KEY UPDATE workflow_id = VALUES(workflow_id), item_hash = VALUES(item_hash), due_on = VALUES(due_on)', $sql );
    }

    public function test_a_failed_link_reads_false(): void {
        $this->db->result = false;

        $this->assertFalse( DueRunStore::link( 7, 9, str_repeat( 'a', 64 ), '2027-03-10' ) );
    }

    public function test_links_go_after_the_steps_and_before_the_runs_row(): void {
        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '21' ];
        $this->db->result                 = 1;
        RunStore::delete_with_steps( [ 3, 4 ] );

        $tables = array_map( fn( array $call ) => preg_replace( '/^DELETE FROM `([a-z_]+)`.*$/', '$1', $call[1] ), $this->db->calls );
        $this->assertSame( [ 'wp_yaymatik_run_steps', 'wp_yaymatik_due_runs', 'wp_yaymatik_runs', 'wp_yaymatik_run_emails' ], $tables );
        $this->assertStringContainsString( 'WHERE run_id IN (3,4)', $this->db->calls[1][1] );
    }

    public function test_while_db_21_installs_runs_still_go_without_touching_links(): void {
        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '20' ];
        $this->db->result                 = 1;

        $this->assertTrue( RunStore::delete_with_steps( [ 3 ] ) );
        foreach ( $this->db->calls as $call ) {
            $this->assertStringNotContainsString( 'due_runs', $call[1] );
        }
    }
}
