<?php
namespace YayMatik\Tests\Unit\Core\Storage;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Workflow\Core\Runtime\DueTiming;
use YayMatik\Workflow\Core\Storage\DueRunStore;
use YayMatik\Workflow\Core\Storage\RunStore;

/** `due_runs`: one link per due run, replaced over a stale row, deleted with its run. */
final class DueRunStoreTest extends TestCase {

    /** @var FakeWpdb */
    private $db;

    /** @var string */
    private $log;

    /** @var string|false */
    private $old_log;

    protected function setUp(): void {
        $this->db        = new FakeWpdb();
        $GLOBALS['wpdb'] = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress here.
        $this->log       = (string) tempnam( sys_get_temp_dir(), 'yaymatik-log' );
        $this->old_log   = ini_set( 'error_log', $this->log ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Logger writes to the PHP error log without WooCommerce.
    }

    protected function tearDown(): void {
        ini_set( 'error_log', (string) $this->old_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky
        unlink( $this->log ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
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

    public function test_live_runs_of_items_are_read_in_one_query_on_the_item_key(): void {
        $this->db->result = [
            [
                'run_id'      => '4',
                'workflow_id' => '9',
                'item_hash'   => 'h1',
                'due_on'      => '2027-03-10',
                'status'      => 'waiting',
            ],
        ];

        $this->assertSame(
            [
                [
                    'run_id'      => 4,
                    'workflow_id' => 9,
                    'item_hash'   => 'h1',
                    'due_on'      => '2027-03-10',
                    'status'      => 'waiting',
                ],
            ],
            DueRunStore::live_for_items( [ 'h1', 'h2' ], [ 9, 11 ] )
        );
        $this->assertCount( 1, $this->db->calls );
        $this->assertSame(
            "SELECT d.run_id, d.workflow_id, d.item_hash, d.due_on, r.status FROM `wp_yaymatik_due_runs` d INNER JOIN `wp_yaymatik_runs` r ON r.id = d.run_id WHERE d.item_hash IN ('h1','h2') AND d.workflow_id IN (9,11) AND r.status IN ('queued','running','waiting')",
            $this->db->last_sql()
        );

        DueRunStore::live_for_items( [ 'h1' ], null );
        $this->assertStringNotContainsString( 'workflow_id IN', $this->db->last_sql(), 'any workflow' );
    }

    public function test_no_items_read_nothing_and_a_failed_read_is_null(): void {
        $this->assertSame( [], DueRunStore::live_for_items( [], null ) );
        $this->assertSame( [], DueRunStore::live_for_items( [ 'h1' ], [] ) );
        $this->assertSame( [], $this->db->calls );

        // As wpdb: an empty array, and the error.
        $this->db->result     = [];
        $this->db->last_error = 'gone away';
        $this->assertNull( DueRunStore::live_for_items( [ 'h1' ], null ) );
    }

    /**
     * The locked runs row: workflow 3, on `due:old` for 2027-03-10.
     *
     * @param string $status
     */
    private static function row( string $status = 'running' ): array {
        return [
            'id'          => '7',
            'workflow_id' => '3',
            'version_id'  => '5',
            'trigger_id'  => 'acme_reward_expires',
            'status'      => $status,
            'position'    => null,
            'scope'       => '{"trigger":{"claim_key":"due:old","due_date":"2027-03-10"},"vars":{"a":1}}',
            'wait_until'  => null,
            'mode'        => 'live',
        ];
    }

    /**
     * A move plan to `$key` for 2027-03-12.
     *
     * @param string $key
     * @param array  $more
     */
    private static function plan( string $key = 'due:new', array $more = [] ): array {
        return $more + [
            'do'        => 'move',
            'trigger'   => [
                'claim_key' => $key,
                'due_date'  => '2027-03-12',
            ],
            'key'       => $key,
            'expires'   => '2027-03-22',
            'item_hash' => str_repeat( 'b', 64 ),
            'due_on'    => '2027-03-12',
        ];
    }

    /**
     * Runs `move()` on run 7; `$reads` are START TRANSACTION, the locked row, the step-row read, then the queries that follow.
     *
     * @param array $reads
     * @param array $plan
     * @param array $seen  What `$build` got.
     */
    private function move( array $reads, array $plan, array &$seen = [] ): array {
        $this->db->results = $reads;
        return DueRunStore::move(
            7,
            'running',
            function ( array $run, bool $steps ) use ( $plan, &$seen ) {
                $seen = [ $run, $steps ];
                return $plan;
            }
        );
    }

    /** @return string[] The SQL and write calls, in order. */
    private function sent(): array {
        return array_map(
            function ( array $call ) {
                if ( 'delete' === $call[0] ) {
                    return 'DELETE ' . $call[1] . ' ' . ( $call[2]['subject'] ?? '' );
                }
                return 'update' === $call[0] ? 'UPDATE ' . $call[1] : $call[1];
            },
            $this->db->calls
        );
    }

    public function test_a_move_locks_the_run_first_then_writes_claims_link_run_and_row_in_one_transaction(): void {
        $seen = [];
        $out  = $this->move(
            [ 1, self::row(), '11', 1, 1, '1', 1 ],
            self::plan(
                'due:new',
                [
                    'row' => [
                        'id'     => 11,
                        'status' => 'waiting',
                        'error'  => null,
                        'output' => [ 'until' => 'x' ],
                    ],
                ]
            ),
            $seen
        );

        $this->assertSame( DueRunStore::MOVED, $out['answer'] );
        $this->assertSame(
            [
                'claim_key' => 'due:new',
                'due_date'  => '2027-03-12',
            ],
            $out['scope'],
            'the trigger scope it wrote'
        );
        $this->assertSame( [ 'a' => 1 ], $seen[0]['scope']['vars'], '$build gets the locked row decoded' );
        $this->assertTrue( $seen[1], 'with step rows' );
        $sent = $this->sent();
        $this->assertSame( 'START TRANSACTION', $sent[0] );
        $this->assertStringEndsWith( 'FROM `wp_yaymatik_runs` WHERE id = 7 FOR UPDATE', $sent[1] );
        $this->assertStringStartsWith( 'SELECT id FROM `wp_yaymatik_run_steps` WHERE run_id = 7', $sent[2] );
        $this->assertStringStartsWith( "INSERT IGNORE INTO `wp_yaymatik_trigger_claims` (workflow_id, subject, claimed_at, expires_on) VALUES (3, 'due:new', ", $sent[3] );
        $this->assertStringEndsWith( ", '2027-03-22')", $sent[3] );
        $this->assertSame( 'DELETE wp_yaymatik_trigger_claims due:old', $sent[4] );
        $this->assertStringStartsWith( 'INSERT INTO `wp_yaymatik_due_runs`', $sent[5] );
        $this->assertSame( 'UPDATE wp_yaymatik_runs', $sent[6] );
        $this->assertSame( "SELECT COUNT(*) FROM `wp_yaymatik_run_steps` WHERE id = 11 AND status IN ('running','waiting') FOR UPDATE", $sent[7], 'only an open row' );
        $this->assertSame( 'UPDATE wp_yaymatik_run_steps', $sent[8] );
        $this->assertSame( 'COMMIT', $sent[9] );
        $saved = json_decode( $this->db->calls[6][2]['scope'], true );
        $this->assertSame( [ 'a' => 1 ], $saved['vars'], 'the rest of the scope kept' );
        $this->assertSame( 'due:new', $saved['trigger']['claim_key'] );
    }

    public function test_a_step_row_already_holding_the_values_still_moves(): void {
        $plan = self::plan(
            'due:new',
            [
                'row' => [
                    'id'     => 11,
                    'output' => [],
                ],
            ]
        );

        $this->assertSame( DueRunStore::MOVED, $this->move( [ 1, self::row(), '11', 1, 1, '1', 0, 1 ], $plan )['answer'] );
        $this->assertSame( 'UPDATE wp_yaymatik_run_steps', $this->sent()[8], 'an update that changes no row is no failure' );
    }

    public function test_a_move_on_its_own_key_writes_no_claim(): void {
        $out = $this->move( [ 1, self::row(), null, 1, 1 ], self::plan( 'due:old' ) );

        $this->assertSame( DueRunStore::MOVED, $out['answer'] );
        $this->assertStringNotContainsString( 'trigger_claims', implode( "\n", $this->sent() ) );
    }

    public function test_a_yearly_move_inside_its_year_keeps_its_claim_row(): void {
        list( $key )       = DueTiming::claim( 'yearly', 'acme_reward_expires', '1', '2027-03-10', '2027-03-07' );
        $row               = self::row( 'waiting' );
        $row['scope']      = (string) wp_json_encode(
            [
                'trigger' => [
                    'claim_key' => $key,
                    'due_date'  => '2027-03-10',
                ],
            ]
        );
        $this->db->results = [ 1, $row, null, 1, 1 ];

        $out = DueRunStore::move( 7, 'waiting', fn() => self::plan( DueTiming::claim( 'yearly', 'acme_reward_expires', '1', '2027-05-09', '2027-05-06' )[0], [ 'due_on' => '2027-05-09' ] ) );

        $this->assertSame( DueRunStore::MOVED, $out['answer'] );
        $this->assertStringNotContainsString( 'trigger_claims', implode( "\n", $this->sent() ), 'no insert, no delete' );
        $this->assertStringContainsString( 'wp_yaymatik_due_runs', implode( "\n", $this->sent() ) );
    }

    public function test_a_move_whose_old_claim_already_expired_still_moves(): void {
        // The delete of a row that is gone matches none: 0 is not a failure.
        $this->db->deleted = 0;

        $this->assertSame( DueRunStore::MOVED, $this->move( [ 1, self::row(), null, 1, 1, 1 ], self::plan() )['answer'] );
    }

    public function test_the_same_date_on_the_locked_row_writes_nothing(): void {
        $this->assertSame( [ 'answer' => DueRunStore::SAME ], $this->move( [ 1, self::row(), null, 1 ], [ 'do' => 'same' ] ) );
        $this->assertSame( [ 'START TRANSACTION', 'COMMIT' ], [ $this->sent()[0], $this->sent()[3] ] );
        $this->assertCount( 4, $this->db->calls );
    }

    public function test_a_second_move_of_one_run_reads_same(): void {
        $build = function ( array $run ) {
            return '2027-03-12' === ( $run['scope']['trigger']['due_date'] ?? '' ) ? [ 'do' => 'same' ] : self::plan();
        };
        $moved = self::row();

        $this->db->results = [ 1, $moved, null, 1, 1, 1 ];
        $this->assertSame( DueRunStore::MOVED, DueRunStore::move( 7, 'running', $build )['answer'] );
        $moved['scope']    = $this->db->calls[6][2]['scope'];
        $this->db->results = [ 1, $moved, null, 1 ];
        $this->assertSame( DueRunStore::SAME, DueRunStore::move( 7, 'running', $build )['answer'] );
    }

    public function test_a_leave_writes_nothing(): void {
        $this->assertSame( [ 'answer' => DueRunStore::LEFT ], $this->move( [ 1, self::row(), null, 1 ], [ 'do' => 'leave' ] ) );
        $this->assertCount( 4, $this->db->calls );
    }

    public function test_a_row_in_another_status_or_gone_is_lost_and_build_is_never_asked(): void {
        $asked = false;
        foreach ( [ self::row( 'cancelled' ), null ] as $row ) {
            $this->db->results = [ 1, $row, 1 ];
            $out               = DueRunStore::move(
                7,
                'running',
                function () use ( &$asked ) {
                    $asked = true;
                    return self::plan();
                }
            );
            $this->assertSame( [ 'answer' => DueRunStore::LOST ], $out );
        }
        $this->assertFalse( $asked );
    }

    public function test_an_end_without_step_rows_gives_the_claim_back(): void {
        $this->assertSame(
            [ 'answer' => DueRunStore::ENDED ],
            $this->move(
                [ 1, self::row(), null, 1, 1 ],
                [
                    'do'     => 'end',
                    'reason' => 'gone',
                ]
            )
        );
        $sent = $this->sent();
        $this->assertSame( [ 'UPDATE wp_yaymatik_runs', 'DELETE wp_yaymatik_trigger_claims due:old' ], array_slice( $sent, 3, 2 ), 'claims before steps' );
        $this->assertStringStartsWith( "UPDATE `wp_yaymatik_run_steps` SET status = 'cancelled', error = 'gone'", $sent[5] );
        $this->assertSame( 'COMMIT', $sent[6] );
        $this->assertSame( 'cancelled', $this->db->calls[3][2]['status'] );
    }

    public function test_an_end_with_step_rows_keeps_the_claim(): void {
        $this->assertSame(
            DueRunStore::ENDED,
            $this->move(
                [ 1, self::row(), '11', 1, 1 ],
                [
                    'do'     => 'end',
                    'reason' => 'gone',
                ]
            )['answer']
        );
        $this->assertNotContains( 'DELETE wp_yaymatik_trigger_claims due:old', $this->sent() );
    }

    public function test_a_held_new_key_writes_nothing_and_logs_nothing(): void {
        $this->assertSame( [ 'answer' => DueRunStore::TAKEN ], $this->move( [ 1, self::row(), null, 0, 1 ], self::plan() ) );
        $sent = $this->sent();
        $this->assertSame( 'COMMIT', end( $sent ) );
        $this->assertCount( 5, $sent, 'no delete, link or save' );
        $this->assertSame( '', (string) file_get_contents( $this->log ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file.
    }

    public function test_a_held_new_key_ends_the_run_when_asked_releasing_its_key_only_without_step_rows(): void {
        $plan = self::plan( 'due:new', [ 'taken' => 'already handled' ] );

        $this->assertSame( DueRunStore::TAKEN, $this->move( [ 1, self::row(), null, 0, 1, 1 ], $plan )['answer'] );
        $this->assertContains( 'DELETE wp_yaymatik_trigger_claims due:old', $this->sent() );
        $this->assertSame( 'already handled', $this->db->calls[4][2]['error'] );

        $this->db->calls = [];
        $this->assertSame( DueRunStore::TAKEN, $this->move( [ 1, self::row(), '11', 0, 1, 1 ], $plan )['answer'] );
        $this->assertNotContains( 'DELETE wp_yaymatik_trigger_claims due:old', $this->sent(), 'a run that ran steps keeps its key' );
        $this->assertSame( 'cancelled', $this->db->calls[4][2]['status'] );
    }

    /** @return array[] The reads, and the fake's update and delete answers, that fail one write each. */
    public function failed_writes(): array {
        return [
            'claim insert'     => [ [ 1, self::row(), null, false ], 1, 1 ],
            'old claim delete' => [ [ 1, self::row(), null, 1 ], 1, false ],
            'link'             => [ [ 1, self::row(), null, 1, false ], 1, 1 ],
            'run save'         => [ [ 1, self::row(), null, 1, 1 ], false, 1 ],
            'closed step row'  => [ [ 1, self::row(), null, 1, 1, 0, '0' ], 1, 1 ],
        ];
    }

    /**
     * @dataProvider failed_writes
     * @param array     $reads
     * @param int|false $updated
     * @param int|false $deleted
     */
    public function test_a_failed_write_rolls_back_and_is_failed_with_no_scope( array $reads, $updated, $deleted ): void {
        $this->db->updated = $updated;
        $this->db->deleted = $deleted;

        $plan = self::plan(
            'due:new',
            [
                'row' => [
                    'id'     => 11,
                    'status' => 'waiting',
                ],
            ]
        );
        $this->assertSame( [ 'answer' => DueRunStore::FAILED ], $this->move( $reads, $plan ) );
        $sent = $this->sent();
        $this->assertSame( 'ROLLBACK', end( $sent ) );
        $this->assertNotContains( 'COMMIT', $sent );
        $this->assertStringContainsString( 'Could not move a due run to its new date', (string) file_get_contents( $this->log ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file.
    }
}
