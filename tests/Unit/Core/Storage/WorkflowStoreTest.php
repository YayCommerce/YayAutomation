<?php
namespace YayMatik\Tests\Unit\Core\Storage;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Workflow\Core\Storage\WorkflowStore;

/** A workflow's delete and the hook a plugin cleans up on, its settings column, and hidden workflows. */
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
        $this->db->results = [ [ '{"nodes":[{"id":"live"}]}', '{"nodes":[{"id":"draft"}]}', 'not json' ], true, true, '1', [], [] ];
        $this->db->result  = true;

        $this->assertTrue( WorkflowStore::delete( 7 ) );
        $this->assertSame( [ [ 7, [ [ 'nodes' => [ [ 'id' => 'live' ] ] ], [ 'nodes' => [ [ 'id' => 'draft' ] ] ] ] ] ], $this->deleted );
        $deletes = array_values( array_filter( $this->db->calls, fn( $call ) => 'delete' === $call[0] ) );
        $this->assertSame( [ [ 'delete', 'wp_yaymatik_workflow_versions', [ 'workflow_id' => 7 ] ], [ 'delete', 'wp_yaymatik_workflows', [ 'id' => 7 ] ], [ 'delete', 'wp_yaymatik_hooks', [ 'workflow_id' => 7 ] ] ], $deletes );
    }

    public function test_lists_and_lookups_leave_hidden_workflows_out_unless_asked(): void {
        $this->db->result = [];
        WorkflowStore::all();
        $this->assertStringContainsString( 'w.hidden = 0', $this->db->last_sql(), 'the list' );
        WorkflowStore::active_for_trigger( 'manual' );
        $this->assertStringContainsString( "WHERE w.status = 'active' AND w.trigger_id = 'manual' AND w.hidden = 0", $this->db->last_sql(), 'the runner\'s lookup' );
        WorkflowStore::find( 7 );
        $this->assertStringContainsString( 'WHERE w.id = 7 AND w.hidden = 0', $this->db->last_sql(), 'a REST lookup' );
        WorkflowStore::find( 7, true );
        $this->assertStringNotContainsString( 'hidden', $this->db->last_sql(), 'the runtime\'s lookup' );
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
        $this->db->results = [ [], true, true, '1', [], [] ];
        $this->db->result  = true;

        $this->assertTrue( WorkflowStore::delete( 7 ) );
        $this->assertCount( 1, $this->deleted );
    }

    /**
     * A joined workflow row, as `select()` returns it.
     *
     * @param array $extra
     */
    private static function row( array $extra = [] ): array {
        return $extra + [
            'id'           => '7',
            'name'         => 'Workflow',
            'status'       => 'active',
            'live_graph'   => '{"nodes":[],"edges":[]}',
            'live_layout'  => null,
            'updated_at'   => '2026-10-12 08:00:00',
            'activated_at' => '2026-10-01 08:00:00',
        ];
    }

    public function test_a_workflow_always_carries_the_complete_typed_settings(): void {
        foreach ( [ null, '', '{', '{"runLimit":{"perHour":5,"perDay":null}}' ] as $column ) {
            $this->db->result = [ self::row( [ 'settings' => $column ] ) ];
            $settings         = WorkflowStore::find( 7 )['settings'];

            $this->assertSame( [ 'runLimit', 'replaces', 'transactional', 'template' ], array_keys( $settings ) );
            $this->assertSame( [ 'perHour', 'perDay' ], array_keys( $settings['runLimit'] ) );
            $this->assertStringContainsString( '"settings":{"runLimit":{"perHour"', (string) wp_json_encode( WorkflowStore::find( 7 ) ) );
            $this->assertStringNotContainsString( '"settings":[]', (string) wp_json_encode( WorkflowStore::find( 7 ) ) );
        }
        $this->db->result = [ self::row( [ 'settings' => '{"runLimit":{"perHour":5,"perDay":null}}' ] ) ];
        $this->assertSame( 5, WorkflowStore::find( 7 )['settings']['runLimit']['perHour'] );
    }

    public function test_a_table_without_the_column_reads_as_no_limit(): void {
        $this->db->result = [ self::row() ];

        $this->assertSame(
            [
                'runLimit'      => [
                    'perHour' => null,
                    'perDay'  => null,
                ],
                'replaces'      => [],
                'transactional' => false,
                'template'      => null,
            ],
            WorkflowStore::find( 7 )['settings']
        );
    }

    public function test_saving_the_run_limit_keeps_the_other_keys_and_writes_the_column_alone(): void {
        $this->db->results = [ true, [ 'settings' => '{"runLimit":{"perHour":1,"perDay":null},"keepMe":{"deep":[1]}}' ], true ];

        $saved = WorkflowStore::save_run_limit(
            7,
            [
                'perHour' => null,
                'perDay'  => 500,
            ]
        );

        $this->assertTrue( $saved );
        $updates = array_values( array_filter( $this->db->calls, fn( $call ) => 'update' === $call[0] ) );
        $this->assertSame( [ [ 'update', 'wp_yaymatik_workflows', [ 'settings' => '{"runLimit":{"perHour":null,"perDay":500},"keepMe":{"deep":[1]}}' ], [ 'id' => 7 ] ] ], $updates );
    }

    public function test_saving_transactional_keeps_the_other_keys(): void {
        $this->db->results = [ true, [ 'settings' => '{"runLimit":{"perHour":1,"perDay":null},"replaces":["x"]}' ], true ];

        $this->assertTrue( WorkflowStore::save_transactional( 7, true ) );
        $updates = array_values( array_filter( $this->db->calls, fn( $call ) => 'update' === $call[0] ) );
        $this->assertSame( [ 'settings' => '{"runLimit":{"perHour":1,"perDay":null},"replaces":["x"],"transactional":true}' ], $updates[0][2] );
    }
}
