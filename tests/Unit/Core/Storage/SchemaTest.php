<?php
namespace YayMatik\Tests\Unit\Core\Storage;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Workflow\Core\Storage\Schema;

/** The install records its DB version only when every table and the `settings` column are there. */
final class SchemaTest extends TestCase {

    private const TABLES = [ 'workflows', 'workflow_versions', 'runs', 'run_steps', 'unsubscribes', 'carts', 'trigger_claims', 'run_emails', 'accounts', 'segments', 'broadcasts', 'hooks', 'slack_threads', 'tags', 'tag_links' ];

    /** @var FakeWpdb */
    private $db;

    protected function setUp(): void {
        global $wpdb;
        $this->db                         = new FakeWpdb();
        $wpdb                             = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the schema reads the global.
        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '10' ];
        $GLOBALS['yaymatik_test_dbdelta'] = [];
    }

    protected function tearDown(): void {
        global $wpdb;
        $wpdb = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the bootstrap's empty one.
        unset( $GLOBALS['yaymatik_test_options'], $GLOBALS['yaymatik_test_dbdelta'] );
    }

    /**
     * What the install's checks read: every table, then the column.
     *
     * @param string|null $column
     * @param string|null $mode
     * @param string|null $hidden
     */
    private function found( ?string $column, ?string $mode = 'mode', ?string $hidden = 'hidden' ): void {
        $this->db->results = array_merge( array_map( fn( string $name ) => 'wp_yaymatik_' . $name, self::TABLES ), [ $column, $hidden, $mode ] );
    }

    public function test_the_workflows_table_has_the_settings_column(): void {
        $this->found( 'settings' );
        Schema::maybe_install();

        $this->assertStringContainsString( 'settings text NULL', $GLOBALS['yaymatik_test_dbdelta'][0][0] );
    }

    public function test_a_missing_column_keeps_the_old_version_so_the_next_load_tries_again(): void {
        $this->found( null );
        Schema::maybe_install();

        $this->assertSame( '10', get_option( 'yaymatik_db_version' ) );
        $this->assertFalse( get_option( 'yaymatik_db_installing' ), 'the install lock is gone' );
        $this->assertStringContainsString( "SHOW COLUMNS FROM `wp_yaymatik_workflows` LIKE 'settings'", $this->db->last_sql() );
    }

    public function test_with_the_columns_the_version_moves_to_18(): void {
        $this->found( 'settings' );
        Schema::maybe_install();

        $this->assertSame( '18', get_option( 'yaymatik_db_version' ) );
    }

    public function test_a_missing_tag_table_keeps_the_old_version(): void {
        $this->db->results = array_merge( array_map( fn( string $name ) => 'wp_yaymatik_' . $name, array_slice( self::TABLES, 0, -1 ) ), [ null ] );
        Schema::maybe_install();

        $this->assertSame( '10', get_option( 'yaymatik_db_version' ) );
        $this->assertStringContainsString( "SHOW TABLES LIKE 'wp\\\\_yaymatik\\\\_tag\\\\_links'", $this->db->last_sql() );
    }

    public function test_the_tag_tables_have_their_unique_keys(): void {
        $this->found( 'settings' );
        Schema::maybe_install();

        $sql = implode( "\n", $GLOBALS['yaymatik_test_dbdelta'][0] );
        $this->assertStringContainsString( 'UNIQUE KEY tag_key (tag_key)', $sql );
        $this->assertStringContainsString( 'UNIQUE KEY name_key (name_key)', $sql );
        $this->assertStringContainsString( 'PRIMARY KEY  (tag_id,object_type,object_id,email)', $sql );
        $this->assertStringContainsString( 'KEY email (object_type,email)', $sql );
    }

    public function test_tags_are_ready_from_db_18_up(): void {
        $cases = [
            '18' => true,
            '19' => true,
            '17' => false,
        ];
        foreach ( $cases as $version => $ready ) {
            $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => (string) $version ];
            $this->assertSame( $ready, Schema::tags_ready(), (string) $version );
        }
        $GLOBALS['yaymatik_test_options'] = [];
        $this->assertFalse( Schema::tags_ready(), 'no option' );
    }

    public function test_a_missing_runs_mode_column_keeps_the_old_version(): void {
        $this->found( 'settings', null );
        Schema::maybe_install();

        $this->assertSame( '10', get_option( 'yaymatik_db_version' ) );
        $this->assertStringContainsString( "SHOW COLUMNS FROM `wp_yaymatik_runs` LIKE 'mode'", $this->db->last_sql() );
    }

    public function test_a_missing_hidden_column_keeps_the_old_version(): void {
        $this->found( 'settings', 'mode', null );
        Schema::maybe_install();

        $this->assertSame( '10', get_option( 'yaymatik_db_version' ) );
        $this->assertStringContainsString( "SHOW COLUMNS FROM `wp_yaymatik_workflows` LIKE 'hidden'", $this->db->last_sql() );
    }

    public function test_runs_get_a_mode_column_that_reads_live_for_old_rows(): void {
        $this->found( 'settings' );
        Schema::maybe_install();

        $runs = implode( "\n", array_filter( $GLOBALS['yaymatik_test_dbdelta'][0], fn( string $sql ) => false !== strpos( $sql, 'wp_yaymatik_runs (' ) ) );
        $this->assertStringContainsString( "mode varchar(10) NOT NULL DEFAULT 'live',", $runs );
    }
}
