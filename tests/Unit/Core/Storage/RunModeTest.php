<?php
namespace YayMatik\Tests\Unit\Core\Storage;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeRunRepository;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Workflow\Core\Storage\RunStore;

/** Every count, limit and lookup reads live runs only; the list and privacy read both. Real tables: `check-manual-runs`. */
final class RunModeTest extends TestCase {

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

    public function test_a_run_is_saved_live_unless_it_is_a_test(): void {
        RunStore::create(
            [
                'workflow_id' => 3,
                'version_id'  => 4,
            ]
        );
        RunStore::create(
            [
                'workflow_id' => 3,
                'version_id'  => 4,
                'mode'        => 'test',
            ]
        );
        RunStore::create(
            [
                'workflow_id' => 3,
                'version_id'  => 4,
                'mode'        => 'other',
            ]
        );

        $modes = array_column( array_column( array_filter( $this->db->calls, fn( array $call ) => 'insert' === $call[0] ), 2 ), 'mode' );
        $this->assertSame( [ 'live', 'test', 'live' ], $modes );
    }

    public function test_the_subject_lookup_and_the_busy_check_read_live_runs_only(): void {
        $this->db->result = '0';
        RunStore::run_by_subject( 5, 'interval:1700000000' );
        $this->assertSame( "SELECT id FROM `wp_yaymatik_runs` WHERE subject = 'interval:1700000000' AND workflow_id = 5 AND mode = 'live' LIMIT 1", $this->db->last_sql() );

        RunStore::has_unfinished( 5 );
        $this->assertSame( "SELECT id FROM `wp_yaymatik_runs` WHERE workflow_id = 5 AND mode = 'live' AND status IN ('queued', 'running', 'waiting') LIMIT 1", $this->db->last_sql() );
    }

    public function test_the_stuck_run_check_never_offers_a_test_run(): void {
        $this->db->result = [];
        RunStore::overdue( '2026-10-12 09:00:00', '2026-10-12 09:00:00', 50 );

        $this->assertStringStartsWith( "SELECT id, status, started_at, wait_until FROM `wp_yaymatik_runs` WHERE mode = 'live' AND ((status = 'queued'", $this->db->last_sql() );
    }

    public function test_the_list_shows_both_kinds_unless_asked_for_one(): void {
        $this->db->result = [];
        RunStore::list( [ 'workflow_id' => 5 ] );
        $this->assertStringContainsString( 'WHERE workflow_id = 5 ORDER BY', $this->db->last_sql() );
        $this->assertStringContainsString( ' mode, ', $this->db->last_sql(), 'a row says which kind it is' );

        RunStore::list(
            [
                'workflow_id' => 5,
                'mode'        => 'test',
            ]
        );
        $this->assertStringContainsString( "WHERE workflow_id = 5 AND mode = 'test' ORDER BY", $this->db->last_sql() );

        RunStore::count(
            [
                'workflow_id' => 5,
                'mode'        => 'live',
                'status'      => 'failed',
            ]
        );
        $this->assertSame( "SELECT COUNT(*) FROM `wp_yaymatik_runs` WHERE workflow_id = 5 AND mode = 'live' AND status IN ('failed')", $this->db->last_sql() );

        RunStore::count(
            [
                'workflow_id' => 5,
                'mode'        => 'bogus',
            ]
        );
        $this->assertSame( 'SELECT COUNT(*) FROM `wp_yaymatik_runs` WHERE workflow_id = 5', $this->db->last_sql() );
    }

    public function test_export_and_erase_find_test_runs_too(): void {
        $this->db->result = [];
        RunStore::for_export( 'jane@example.com', [ 'user:5' ], 10, 0 );
        $export = $this->db->last_sql();
        RunStore::ids_mentioning( 'jane@example.com', [ 'user:5' ], [ 'user:5' ], 10 );

        $this->assertStringNotContainsString( 'mode', $export );
        $this->assertStringNotContainsString( 'mode', $this->db->last_sql() );
    }

    public function test_the_fake_repository_counts_and_finds_live_runs_only(): void {
        $runs = new FakeRunRepository();
        $test = [
            'workflow_id' => 5,
            'version_id'  => 1,
            'subject'     => 'interval:100',
            'mode'        => 'test',
        ];
        $runs->create_run( $test );
        $runs->create_run( [ 'depth' => 1 ] + $test );

        $this->assertSame( 0, $runs->run_by_subject( 5, 'interval:100' ) );
        $this->assertFalse( $runs->has_unfinished( 5 ) );
        $this->assertSame( 0, $runs->started_since( 5, 3600, 10 ) );
        $this->assertSame(
            [
                'direct'   => 0,
                'chained'  => 0,
                'subjects' => [],
            ],
            $runs->recent_counts( 5, 60 )
        );

        $runs->create_run( [ 'mode' => 'live' ] + $test );
        $this->assertSame( 3, $runs->run_by_subject( 5, 'interval:100' ) );
        $this->assertTrue( $runs->has_unfinished( 5 ) );
    }
}
