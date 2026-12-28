<?php
namespace YayMatik\Tests\Unit\Core\Storage;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeClock;
use YayMatik\Tests\Support\FakeCondition;
use YayMatik\Tests\Support\FakeGraphSource;
use YayMatik\Tests\Support\FakeQueue;
use YayMatik\Tests\Support\FakeStep;
use YayMatik\Tests\Support\FakeWorkflows;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Workflow\Core\Data\RefResolver;
use YayMatik\Workflow\Core\Runtime\Cancellation;
use YayMatik\Workflow\Core\Runtime\DbRunRepository;
use YayMatik\Workflow\Core\Runtime\Executor;
use YayMatik\Workflow\Core\Runtime\StepKey;
use YayMatik\Workflow\Core\Storage\RunStepStore;
use YayMatik\Workflow\Core\Storage\RunStore;

/** What the run stores send to the database. The real tables are checked with `./run.sh check-runs`. */
final class RunStepStoreTest extends TestCase {

    /** @var FakeWpdb */
    private $db;

    protected function setUp(): void {
        global $wpdb;
        $this->db = new FakeWpdb();
        $wpdb     = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the store reads the global.
    }

    protected function tearDown(): void {
        global $wpdb;
        $wpdb = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the bootstrap's empty one.
    }

    public function test_start_inserts_a_running_row_with_json_input(): void {
        $id = RunStepStore::start( 7, 'n2', 0, [ 'note' => 'Hi {{ order.number }}' ] );

        $this->assertSame( 1, $id );
        list( , $table, $data ) = $this->db->calls[0];
        $this->assertSame( 'wp_yaymatik_run_steps', $table );
        $this->assertSame( 7, $data['run_id'] );
        $this->assertSame( 'n2', $data['step_id'] );
        $this->assertSame( 'running', $data['status'] );
        $this->assertSame( '{"note":"Hi {{ order.number }}"}', $data['input'] );
        $this->assertNotEmpty( $data['started_at'] );
    }

    public function test_a_delivery_is_saved_only_on_the_row_and_run_its_key_names(): void {
        $step              = [
            'output'     => '{"to":"a@x.com"}',
            'started_at' => '2026-10-12 10:00:00',
        ];
        $this->db->results = [ $step, $step ];

        $this->assertFalse( RunStepStore::set_delivery( '12.1700000000', [ 'status' => 'opened' ] ), 'row 12 reused by a newer run' );
        $this->assertTrue( RunStepStore::set_delivery( StepKey::of( 12, '2026-10-12 10:00:00' ), [ 'status' => 'opened' ] ) );
        $this->assertSame( [ 'update', 'wp_yaymatik_run_steps', [ 'output' => '{"to":"a@x.com","delivery":{"status":"opened"}}' ], [ 'id' => 12 ] ], array_slice( end( $this->db->calls ), 0, 4 ) );
        $this->assertSame( 0, StepKey::row( '12' ), 'a bare row id is not a key' );
    }

    public function test_mark_sent_writes_the_mark_and_recipients_on_a_running_row_and_keeps_a_later_stage(): void {
        $key  = StepKey::of( 12, '2026-10-12 10:00:00' );
        $step = fn( string $output ) => [
            'output'     => $output,
            'started_at' => '2026-10-12 10:00:00',
        ];

        $this->db->results = [ $step( '' ) ];
        $this->assertTrue( RunStepStore::mark_sent( $key, [ 'a@x.com' ] ) );
        $saved = json_decode( end( $this->db->calls )[2]['output'], true );
        $this->assertSame( [ 'sent', [ 'a@x.com' ] ], [ $saved['delivery']['status'], $saved['to'] ] );

        $this->db->calls   = [];
        $this->db->results = [ $step( '{"delivery":{"status":"failed"}}' ) ];
        RunStepStore::mark_sent( $key, null );
        $this->assertSame( 'sent', json_decode( end( $this->db->calls )[2]['output'], true )['delivery']['status'], 'a failed mark is replaced' );

        $this->db->calls   = [];
        $this->db->results = [ $step( '{"to":"a@x.com","delivery":{"status":"opened"}}' ) ];
        $this->assertTrue( RunStepStore::mark_sent( $key, 'a@x.com' ) );
        $this->assertSame( [ 'get_row' ], array_column( $this->db->calls, 0 ), 'nothing to change, nothing written' );

        $this->db->results = [ $step( '' ) ];
        $this->assertFalse( RunStepStore::mark_sent( StepKey::of( 12, '2025-01-01 00:00:00' ), null ), 'the id of an older run' );
    }

    public function test_requeue_is_one_update_that_only_takes_a_failed_run(): void {
        $this->db->result = 1;
        $this->assertTrue(
            RunStore::requeue(
                7,
                [
                    'retry' => [
                        'row'    => 3,
                        'replay' => true,
                    ],
                ]
            )
        );
        $this->assertSame(
            "UPDATE `wp_yaymatik_runs` SET status = 'queued', error = NULL, finished_at = NULL, wait_until = NULL, position = '{\\\"retry\\\":{\\\"row\\\":3,\\\"replay\\\":true}}' WHERE id = 7 AND status = 'failed'",
            $this->db->calls[0][1]
        );

        $this->db->result = 0;
        $this->assertFalse( RunStore::requeue( 7, null ), 'a second click matches nothing' );
        $this->assertStringContainsString( 'position = NULL WHERE id = 7 AND status = \'failed\'', $this->db->calls[1][1] );
    }

    public function test_fail_is_one_update_that_only_takes_a_run_still_going(): void {
        $this->db->result = 1;
        $this->assertTrue( RunStore::fail( 7, [ 'error' => 'Broke.' ] ) );
        $sql = $this->db->calls[0][1];
        $this->assertStringContainsString( "status = 'failed'", $sql );
        $this->assertStringContainsString( "error = 'Broke.'", $sql );
        $this->assertStringContainsString( "finished_at = '", $sql );
        $this->assertStringEndsWith( "WHERE id = 7 AND status IN ('queued', 'running', 'waiting')", $sql );

        $this->db->result = 0;
        $this->assertFalse( RunStore::fail( 7, [ 'error' => 'Again.' ] ), 'a second failure matches nothing' );
    }

    public function test_finish_sets_finished_at_except_while_waiting(): void {
        $this->assertTrue( RunStepStore::finish( 3, RunStepStore::STATUS_COMPLETED, [ 'to' => 'a@x.com' ] ) );
        $this->assertTrue( RunStepStore::finish( 4, RunStepStore::STATUS_WAITING ) );
        $this->assertFalse( RunStepStore::finish( 5, 'nope' ) );

        list( , , $done, $where ) = $this->db->calls[0];
        $this->assertSame( [ 'id' => 3 ], $where );
        $this->assertSame( 'completed', $done['status'] );
        $this->assertSame( '{"to":"a@x.com"}', $done['output'] );
        $this->assertNull( $done['error'] );
        $this->assertArrayHasKey( 'finished_at', $done );
        $this->assertArrayNotHasKey( 'finished_at', $this->db->calls[2][2] );
        $this->assertCount( 3, $this->db->calls );
    }

    public function test_for_run_decodes_rows_in_order(): void {
        $this->db->result = [
            [
                'id'          => '1',
                'run_id'      => '7',
                'step_id'     => 'n2',
                'iteration'   => '0',
                'status'      => 'completed',
                'input'       => '{"note":"x"}',
                'output'      => null,
                'error'       => null,
                'attempt'     => '1',
                'started_at'  => '2026-10-12 10:00:00',
                'finished_at' => '2026-10-12 10:00:01',
            ],
        ];

        $rows = RunStepStore::for_run( 7 );

        $this->assertSame( 'SELECT * FROM `wp_yaymatik_run_steps` WHERE run_id = 7 ORDER BY id ASC', $this->db->last_sql() );
        $this->assertSame( 1, $rows[0]['id'] );
        $this->assertSame( [ 'note' => 'x' ], $rows[0]['input'] );
        $this->assertSame( [], $rows[0]['output'] );
    }

    public function test_top_level_reads_only_rows_outside_loops(): void {
        RunStepStore::top_level( 7 );

        $this->assertSame( 'SELECT * FROM `wp_yaymatik_run_steps` WHERE run_id = 7 AND path IS NULL ORDER BY id ASC', $this->db->last_sql() );
    }

    public function test_item_page_counts_the_items_then_reads_one_page_of_paths_in_start_order_and_their_body_rows(): void {
        $this->db->results = [ '3', [ '3' ], [ self::db_row( 'n', null ) ] ];

        $page = RunStepStore::item_page( 7, [ 'n', 'w' ], '2', 2, 2 );

        $this->assertSame( 3, $page['total'] );
        $this->assertSame( [ '3' ], $page['paths'] );
        $this->assertSame( 'n', $page['rows'][0]['step_id'] );
        $where = "FROM `wp_yaymatik_run_steps` WHERE run_id = 7 AND path LIKE '2.%' AND step_id IN ('n','w')";
        $this->assertSame( "SELECT COUNT(DISTINCT path) $where", $this->db->calls[0][1] );
        $this->assertSame( "SELECT path $where GROUP BY path ORDER BY MIN(id) LIMIT 2 OFFSET 2", $this->db->calls[1][1] );
        $this->assertSame( "SELECT * FROM `wp_yaymatik_run_steps` WHERE run_id = 7 AND step_id IN ('n','w') AND path IN ('3') ORDER BY id ASC", $this->db->calls[2][1] );
    }

    public function test_item_page_of_a_top_level_loop_matches_any_path_and_reads_no_more_once_empty(): void {
        $this->db->results = [ '0' ];

        $page = RunStepStore::item_page( 7, [ 'n' ], '', 1, 20 );

        $this->assertSame( [ 0, [], [] ], [ $page['total'], $page['paths'], $page['rows'] ] );
        $this->assertCount( 1, $this->db->calls );
        $this->assertStringEndsWith( "path LIKE '%' AND step_id IN ('n')", $this->db->last_sql() );
    }

    public function test_row_reads_one_row_of_the_run(): void {
        $this->db->result = self::db_row( 'loop', null );

        $this->assertSame( 'loop', RunStepStore::row( 7, 4 )['step_id'] );
        $this->assertSame( 'SELECT * FROM `wp_yaymatik_run_steps` WHERE run_id = 7 AND id = 4', $this->db->last_sql() );
        $this->db->result = null;
        $this->assertNull( RunStepStore::row( 7, 5 ) );
    }

    public function test_started_since_counts_up_to_the_cap_over_a_sliding_window_and_skips_no_run(): void {
        $this->db->result = '2';

        $this->assertSame( 2, RunStore::started_since( 5, 3600, 3 ) );
        $this->assertMatchesRegularExpression(
            "/^SELECT COUNT\\(\\*\\) FROM \\( SELECT 1 FROM `wp_yaymatik_runs` WHERE workflow_id = 5 AND mode = 'live' AND status <> 'skipped' AND started_at >= '(\\d{4}-\\d\\d-\\d\\d \\d\\d:\\d\\d:\\d\\d)' LIMIT 3 \\) started$/",
            $this->db->last_sql(),
            'the subquery stops at the cap'
        );
        preg_match( "/started_at >= '([^']+)'/", $this->db->last_sql(), $found );
        $this->assertEqualsWithDelta( time() - 3600, strtotime( $found[1] . ' UTC' ), 2, 'a run 59 minutes old is inside, one 61 minutes old outside' );
        RunStore::started_since( 5, 86400, 9 );
        preg_match( "/started_at >= '([^']+)'/", $this->db->last_sql(), $found );
        $this->assertEqualsWithDelta( time() - 86400, strtotime( $found[1] . ' UTC' ), 2 );
    }

    public function test_started_since_throws_when_the_query_fails(): void {
        $this->db->result     = null;
        $this->db->last_error = 'gone away';

        $this->expectException( \RuntimeException::class );
        RunStore::started_since( 5, 3600, 3 );
    }

    public function test_recent_counts_splits_a_workflows_runs_since_the_cutoff_into_direct_and_chained_ones(): void {
        $this->db->results = [
            [
                'direct'  => '150',
                'chained' => '3',
            ],
            [
                [
                    'subject' => 'order:9',
                    'runs'    => '2',
                ],
                [
                    'subject' => 'order:10',
                    'runs'    => '1',
                ],
            ],
        ];

        $this->assertSame(
            [
                'direct'   => 150,
                'chained'  => 3,
                'subjects' => [
                    'order:9'  => 2,
                    'order:10' => 1,
                ],
            ],
            RunStore::recent_counts( 5, 60 )
        );
        $this->assertMatchesRegularExpression(
            "/^SELECT IF\\(LEFT\\(subject, 5\\) = 'call:', 'call:', subject\\) AS subject, COUNT\\(\\*\\) AS runs FROM `wp_yaymatik_runs` WHERE workflow_id = 5 AND mode = 'live' AND depth > 0 AND started_at >= '[0-9: -]+' GROUP BY 1$/",
            $this->db->last_sql()
        );
        $this->assertMatchesRegularExpression(
            "/^SELECT COALESCE\(SUM\(depth = 0\), 0\) AS direct, COALESCE\(SUM\(depth > 0\), 0\) AS chained FROM `wp_yaymatik_runs` WHERE workflow_id = 5 AND mode = 'live' AND started_at >= '\d{4}-\d\d-\d\d \d\d:\d\d:\d\d'$/",
            $this->db->calls[0][1]
        );
    }

    public function test_tree_size_counts_the_runs_of_a_root_run(): void {
        $this->db->result = '12';

        $this->assertSame( 12, RunStore::tree_size( 40 ) );
        $this->assertSame( 'SELECT COUNT(*) FROM `wp_yaymatik_runs` WHERE root_run_id = 40', $this->db->last_sql() );
    }

    /**
     * A stored row as `$wpdb` returns it: every column a string, JSON as text.
     *
     * @param string      $step_id
     * @param string|null $output  JSON.
     */
    private static function db_row( string $step_id, ?string $output ): array {
        return [
            'id'          => '1',
            'run_id'      => '7',
            'step_id'     => $step_id,
            'iteration'   => '0',
            'status'      => 'completed',
            'input'       => '{"rules":[]}',
            'output'      => $output,
            'error'       => null,
            'attempt'     => '1',
            'started_at'  => '2026-10-12 10:00:00',
            'finished_at' => '2026-10-12 10:00:01',
        ];
    }

    public function test_json_columns_decode_to_arrays_and_anything_else_to_empty(): void {
        $this->db->result = [
            self::db_row( 'a', '{"result":"yes"}' ),
            self::db_row( 'b', null ),
            self::db_row( 'c', '"text"' ),
            self::db_row( 'd', '{broken' ),
        ];

        $rows = ( new DbRunRepository() )->steps( 7 );

        $this->assertSame( [ 'rules' => [] ], $rows[0]['input'] );
        $this->assertSame( [ 'result' => 'yes' ], $rows[0]['output'] );
        $this->assertSame( [ [], [], [] ], array_column( array_slice( $rows, 1 ), 'output' ) );
    }

    public function test_resumed_condition_row_from_the_table_follows_its_stored_branch(): void {
        // The condition's finished row, as 1.0 saved it (no handle): a crash came after it, before the cursor save.
        $this->db->results       = [ self::db_row( 'c', '{"result":"yes"}' ) ];
        $this->db->result        = null;
        $condition               = new FakeCondition();
        $then                    = new FakeStep( 'act' );
        $graphs                  = new FakeGraphSource();
        $graphs->graphs[3]       = [
            'nodes' => [
                [
                    'id'   => 't',
                    'kind' => 'trigger',
                    'data' => [
                        'block'  => 'order_created',
                        'config' => [],
                    ],
                ],
                [
                    'id'   => 'c',
                    'kind' => 'condition',
                    'data' => [
                        'block'  => 'fake_condition',
                        'config' => [],
                    ],
                ],
                [
                    'id'   => 'yes',
                    'kind' => 'action',
                    'data' => [
                        'block'  => 'act',
                        'config' => [],
                    ],
                ],
            ],
            'edges' => [
                [
                    'source'       => 't',
                    'target'       => 'c',
                    'sourceHandle' => null,
                ],
                [
                    'source'       => 'c',
                    'target'       => 'yes',
                    'sourceHandle' => 'then',
                ],
            ],
        ];
        $steps                   = [
            'fake_condition' => $condition,
            'act'            => $then,
        ];
        $workflows               = new FakeWorkflows();
        $workflows->workflows[9] = [ 'status' => 'active' ];
        $executor                = new Executor( new DbRunRepository(), $graphs, new FakeQueue(), $workflows, new FakeClock(), fn( string $id ) => $steps[ $id ] ?? null, fn() => new RefResolver( [] ) );

        $status = $executor->run(
            [
                'id'          => 7,
                'workflow_id' => 9,
                'version_id'  => 3,
                'position'    => null,
                'scope'       => [],
                'started_at'  => '2026-10-12 10:00:00',
            ]
        );

        $this->assertSame( 'completed', $status );
        $this->assertSame( 0, $condition->runs );
        $this->assertSame( 1, $then->runs );
        $inserts = array_values( array_filter( $this->db->calls, fn( array $call ) => 'insert' === $call[0] ) );
        $this->assertSame( [ 'yes' ], array_map( fn( array $call ) => $call[2]['step_id'], $inserts ) );
        $updates = array_filter( $this->db->calls, fn( array $call ) => 'update' === $call[0] );
        $last    = end( $updates );
        $this->assertSame( [ 'result' => 'yes' ], json_decode( $last[2]['scope'], true )['steps']['c'] );
    }

    public function test_find_reads_the_latest_row_of_a_step_in_one_iteration(): void {
        $this->db->results = [ self::db_row( 'c', '{"result":"no"}' ), null ];

        $row = RunStepStore::find( 7, 'c', 3 );

        $this->assertSame( "SELECT * FROM `wp_yaymatik_run_steps` WHERE run_id = 7 AND step_id = 'c' AND iteration = 3 ORDER BY id DESC LIMIT 1", $this->db->last_sql() );
        $this->assertSame( [ 1, [ 'result' => 'no' ] ], [ $row['id'], $row['output'] ] );
        $this->assertNull( RunStepStore::find( 7, 'c', 4 ) );
    }

    public function test_start_saves_the_iteration_and_finish_the_handle(): void {
        RunStepStore::start( 7, 'n2', 5, [] );
        RunStepStore::finish( 1, RunStepStore::STATUS_COMPLETED, [], null, 'then' );

        $writes = array_values( array_filter( $this->db->calls, fn( array $call ) => in_array( $call[0], [ 'insert', 'update' ], true ) ) );
        $this->assertSame( 5, $writes[0][2]['iteration'] );
        $this->assertSame( 'then', $writes[1][2]['handle'] );
    }

    public function test_start_saves_the_item_path_and_none_at_top_level(): void {
        RunStepStore::start( 7, 'n2', 4, [], '3.1' );
        RunStepStore::start( 7, 'n3', 0, [] );

        $inserts = array_values( array_filter( $this->db->calls, fn( array $call ) => 'insert' === $call[0] ) );
        $this->assertSame( [ '3.1', null ], [ $inserts[0][2]['path'], $inserts[1][2]['path'] ] );
    }

    public function test_claim_takes_a_waiting_run_only_after_its_time(): void {
        $this->db->result = 1;

        $this->assertTrue( RunStore::claim( 7 ) );
        $this->assertCount( 1, $this->db->calls );
        $this->assertMatchesRegularExpression(
            "/^UPDATE `wp_yaymatik_runs` SET status = 'running' WHERE id = 7 AND status IN \('queued','waiting'\) AND \( status <> 'waiting' OR wait_until IS NULL OR wait_until <= '[0-9: -]+' \)$/",
            $this->db->last_sql()
        );
    }

    public function test_claim_from_running_hands_the_run_back_as_queued_first(): void {
        $this->db->result = 1;

        $this->assertTrue( RunStore::claim( 7, [ 'queued', 'waiting', 'running' ] ) );
        $this->assertSame( "UPDATE `wp_yaymatik_runs` SET status = 'queued' WHERE id = 7 AND status = 'running'", $this->db->calls[0][1] );
        $this->assertStringContainsString( "status IN ('queued','waiting')", $this->db->calls[1][1] );
    }

    public function test_cancel_waiting_ends_only_runs_still_waiting_in_one_update(): void {
        $this->assertSame( 0, RunStore::cancel_waiting( [], 'Off.' ) );
        $this->assertCount( 0, $this->db->calls );

        $this->db->result = 2;
        $this->assertSame( 2, RunStore::cancel_waiting( [ 4, 5 ], 'Off.' ) );
        $this->assertMatchesRegularExpression(
            "/^UPDATE `wp_yaymatik_runs` SET status = 'cancelled', error = 'Off.', wait_until = NULL, finished_at = '[0-9: -]+' WHERE id IN \\(4,5\\) AND status = 'waiting'$/",
            $this->db->last_sql()
        );
    }

    public function test_cancellation_cancels_the_waiting_runs_then_their_waiting_rows(): void {
        $this->db->results = [ [] ];
        $this->assertSame( 0, Cancellation::waiting( 9, 'Off.' ) );
        $this->assertSame( "SELECT id FROM `wp_yaymatik_runs` WHERE workflow_id = 9 AND status = 'waiting'", $this->db->last_sql() );
        $this->assertCount( 1, $this->db->calls );

        $this->db->calls   = [];
        $this->db->results = [ [ '4', '5' ], 1, 1, [] ];
        $this->assertSame( 1, Cancellation::waiting( 9, 'Off.' ) );
        $this->assertCount( 4, $this->db->calls, 'then the claims of due runs that never started' );
        $this->assertMatchesRegularExpression(
            "/^UPDATE `wp_yaymatik_run_steps` s INNER JOIN `wp_yaymatik_runs` r ON r.id = s.run_id SET s.status = 'cancelled', s.error = 'Off.', s.finished_at = '[0-9: -]+' WHERE s.run_id IN \\(4,5\\) AND r.status = 'cancelled' AND s.status IN \\('running','waiting'\\)$/",
            $this->db->calls[2][1]
        );
    }

    public function test_close_open_ends_running_and_waiting_rows_with_a_finished_status(): void {
        $this->db->result = 1;

        $this->assertTrue( RunStepStore::close_open( 7, RunStepStore::STATUS_CANCELLED, 'Off.' ) );
        $this->assertMatchesRegularExpression(
            "/^UPDATE `wp_yaymatik_run_steps` SET status = 'cancelled', error = 'Off.', finished_at = '[0-9: -]+' WHERE run_id = 7 AND status IN \('running','waiting'\)$/",
            $this->db->last_sql()
        );
        $this->assertFalse( RunStepStore::close_open( 7, RunStepStore::STATUS_WAITING, 'Off.' ) );
        $this->assertCount( 1, $this->db->calls );
    }

    public function test_workflow_page_and_count_share_the_where_and_page_by_per_page(): void {
        $this->db->result = [];
        RunStore::workflow_page( 9, [ 'waiting', 'nope', 'failed' ], 'live', 2 );
        $this->assertStringEndsWith( "FROM `wp_yaymatik_runs` WHERE workflow_id = 9 AND status IN ('waiting','failed') AND mode IN ('live') ORDER BY id DESC LIMIT 20 OFFSET 20", $this->db->last_sql() );

        $this->db->result = '42';
        $this->assertSame( 42, RunStore::workflow_count( 9, [ 'waiting', 'failed' ], 'live' ) );
        $this->assertSame( "SELECT COUNT(*) FROM `wp_yaymatik_runs` WHERE workflow_id = 9 AND status IN ('waiting','failed') AND mode IN ('live')", $this->db->last_sql() );
    }

    public function test_no_known_status_means_every_status(): void {
        $this->db->result = '3';
        RunStore::workflow_count( 9, [ 'nope' ], 'live' );
        $this->assertStringEndsWith( "WHERE workflow_id = 9 AND status IN ('" . implode( "','", RunStore::STATUSES ) . "') AND mode IN ('live')", $this->db->last_sql() );
    }

    public function test_stats_and_step_counts_are_one_grouped_query_each(): void {
        $this->assertSame( [], RunStore::stats( [] ) );
        $this->assertSame( [], RunStepStore::counts( [] ) );
        $this->assertCount( 0, $this->db->calls );

        $this->db->result = [
            [
                'workflow_id' => '9',
                'recent'      => '3',
                'waiting'     => '1',
                'last_id'     => '31',
                'last_run'    => '2026-10-12 08:03:04',
                'last_status' => 'completed',
            ],
        ];
        $this->assertSame(
            [
                9 => [
                    'recent'      => 3,
                    'waiting'     => 1,
                    'last_id'     => 31,
                    'last_run'    => '2026-10-12 08:03:04',
                    'last_status' => 'completed',
                ],
            ],
            RunStore::stats( [ '9', 12 ] )
        );
        $this->assertMatchesRegularExpression(
            "/^SELECT s.workflow_id, s.recent, s.waiting, s.last_id, r.started_at AS last_run, r.status AS last_status FROM \\(SELECT workflow_id, SUM\\(started_at >= '[0-9: -]+'\\) AS recent, SUM\\(status = 'waiting'\\) AS waiting, MAX\\(id\\) AS last_id FROM `wp_yaymatik_runs` WHERE workflow_id IN \\(9,12\\) AND mode = 'live' GROUP BY workflow_id\\) s INNER JOIN `wp_yaymatik_runs` r ON r.id = s.last_id$/",
            $this->db->last_sql(),
            'the last run, recent and waiting are live: the filter is inside the MAX(id) subquery, so a newer test run is never the last run'
        );

        $this->db->result = [
            [
                'run_id' => '4',
                'steps'  => '2',
            ],
        ];
        $this->assertSame( [ 4 => 2 ], RunStepStore::counts( [ 4, 5 ] ) );
        $this->assertSame( 'SELECT run_id, COUNT(*) AS steps FROM `wp_yaymatik_run_steps` WHERE run_id IN (4,5) GROUP BY run_id', $this->db->last_sql() );
    }
}
