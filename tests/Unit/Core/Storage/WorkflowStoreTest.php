<?php
namespace YayMatik\Tests\Unit\Core\Storage;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Workflow\Core\Storage\WorkflowStore;

/** A workflow's delete and the hook a plugin cleans up on. */
final class WorkflowStoreTest extends TestCase {

    /** @var FakeWpdb */
    private $db;

    /** @var array */
    private $filters;

    /** @var array[] [ id, graphs ] per call of the hook. */
    private $deleted = [];

    protected function setUp(): void {
        global $wpdb;
        $this->filters = $GLOBALS['yaymatik_test_filters'] ?? [];
        $this->db      = new FakeWpdb();
        $wpdb          = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the store reads the global.
        add_action(
            'yaymatik_workflow_deleted',
            function ( int $id, array $graphs ) {
                $this->deleted[] = [ $id, $graphs ];
            }
        );
    }

    protected function tearDown(): void {
        global $wpdb;
        $GLOBALS['yaymatik_test_filters'] = $this->filters;
        $wpdb                             = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the bootstrap's empty one.
    }

    public function test_the_hook_gets_every_version_and_draft_graph_after_the_delete(): void {
        $this->db->results = [ [ '{"nodes":[{"id":"live"}]}', '{"nodes":[{"id":"draft"}]}', 'not json' ], true, true, '1', [] ];
        $this->db->result  = true;

        $this->assertTrue( WorkflowStore::delete( 7 ) );
        $this->assertSame( [ [ 7, [ [ 'nodes' => [ [ 'id' => 'live' ] ] ], [ 'nodes' => [ [ 'id' => 'draft' ] ] ] ] ] ], $this->deleted );
        $deletes = array_values( array_filter( $this->db->calls, fn( $call ) => 'delete' === $call[0] ) );
        $this->assertSame( [ [ 'delete', 'wp_yaymatik_workflow_versions', [ 'workflow_id' => 7 ] ], [ 'delete', 'wp_yaymatik_workflows', [ 'id' => 7 ] ] ], $deletes );
    }

    public function test_a_failed_delete_fires_nothing(): void {
        $this->db->results = [ [ '{"nodes":[]}' ], false ];

        $this->assertInstanceOf( \WP_Error::class, WorkflowStore::delete( 7 ) );
        $this->assertSame( [], $this->deleted );
    }

    public function test_a_plugin_that_throws_leaves_the_delete_done(): void {
        add_action(
            'yaymatik_workflow_deleted',
            function () {
                throw new \RuntimeException( 'YayMail is down.' );
            }
        );
        $this->db->results = [ [], true, true, '1', [] ];
        $this->db->result  = true;

        $this->assertTrue( WorkflowStore::delete( 7 ) );
        $this->assertCount( 1, $this->deleted );
    }
}
