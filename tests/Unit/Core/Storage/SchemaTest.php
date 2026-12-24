<?php
namespace YayMatik\Tests\Unit\Core\Storage;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Workflow\Core\Storage\Schema;

/** The install records its DB version only when every table, the checked columns and the consent keys are there. */
final class SchemaTest extends TestCase {

    private const TABLES = [ 'workflows', 'workflow_versions', 'runs', 'run_steps', 'unsubscribes', 'carts', 'trigger_claims', 'run_emails', 'accounts', 'segments', 'broadcasts', 'hooks', 'slack_threads', 'tags', 'tag_links', 'due_runs' ];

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
     * What the install's checks read: every table, the columns, then the keys (run_steps' `run_id`; `email` before its drop, the ALTER,
     * `email_channel`, `email` after).
     *
     * @param string|null $column
     * @param string|null $mode
     * @param array       $consent The four consent columns, null for a missing one.
     * @param array|null  $keys    `email` before, ALTER result, `email_channel`, `email` after; null = the swap went through.
     * @param string|null $hidden
     * @param string|null $expires
     */
    private function found( ?string $column, ?string $mode = 'mode', array $consent = [ 'channel', 'status', 'source', 'updated_at' ], ?array $keys = null, ?string $hidden = 'hidden', ?string $expires = 'expires_on' ): void {
        $keys              = $keys ?? [ 'email', 1, 'email_channel', null ];
        $this->db->results = array_merge( array_map( fn( string $name ) => 'wp_yaymatik_' . $name, self::TABLES ), [ $column, $hidden, $mode ], $consent, [ $expires, null ], $keys );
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

    public function test_with_the_columns_and_keys_the_version_moves_to_21(): void {
        $this->found( 'settings' );
        Schema::maybe_install();

        $this->assertSame( '21', get_option( 'yaymatik_db_version' ) );
    }

    public function test_due_runs_has_its_run_key_and_item_key(): void {
        $this->found( 'settings' );
        Schema::maybe_install();

        $links = implode( "\n", array_filter( $GLOBALS['yaymatik_test_dbdelta'][0], fn( string $sql ) => false !== strpos( $sql, 'wp_yaymatik_due_runs (' ) ) );
        $this->assertStringContainsString( 'item_hash char(64) NOT NULL,', $links );
        $this->assertStringContainsString( 'due_on date NOT NULL,', $links );
        $this->assertStringContainsString( 'PRIMARY KEY  (run_id)', $links );
        $this->assertStringContainsString( 'KEY item (item_hash,workflow_id)', $links );
    }

    public function test_a_missing_due_runs_table_keeps_20(): void {
        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '20' ];
        $this->db->results                = array_merge( array_map( fn( string $name ) => 'wp_yaymatik_' . $name, array_diff( self::TABLES, [ 'due_runs' ] ) ), [ null ] );
        Schema::maybe_install();

        $this->assertSame( '20', get_option( 'yaymatik_db_version' ) );
        $this->assertFalse( Schema::due_ready() );
        $this->assertStringContainsString( "SHOW TABLES LIKE 'wp\\\\_yaymatik\\\\_due\\\\_runs'", $this->db->last_sql() );
    }

    public function test_claims_get_a_nullable_expiry_with_its_key(): void {
        $this->found( 'settings' );
        Schema::maybe_install();

        $claims = implode( "\n", array_filter( $GLOBALS['yaymatik_test_dbdelta'][0], fn( string $sql ) => false !== strpos( $sql, 'wp_yaymatik_trigger_claims (' ) ) );
        $this->assertStringContainsString( 'expires_on date NULL,', $claims, 'earlier claims read as never expiring' );
        $this->assertStringContainsString( 'KEY expires_on (expires_on)', $claims );
        $this->assertStringContainsString( 'UNIQUE KEY workflow_subject (workflow_id,subject)', $claims );
    }

    public function test_a_missing_expires_on_column_keeps_19(): void {
        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '19' ];
        $this->found( 'settings', 'mode', [ 'channel', 'status', 'source', 'updated_at' ], null, 'hidden', null );
        Schema::maybe_install();

        $this->assertSame( '19', get_option( 'yaymatik_db_version' ) );
        $this->assertFalse( Schema::due_ready() );
        $this->assertStringContainsString( "SHOW COLUMNS FROM `wp_yaymatik_trigger_claims` LIKE 'expires_on'", $this->db->last_sql() );
    }

    public function test_due_dates_are_ready_from_db_21_up(): void {
        foreach ( [
            '21' => true,
            '22' => true,
            '20' => false,
        ] as $version => $ready ) {
            $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => (string) $version ];
            $this->assertSame( $ready, Schema::due_ready(), (string) $version );
        }
        $GLOBALS['yaymatik_test_options'] = [];
        $this->assertFalse( Schema::due_ready(), 'no option' );
    }

    public function test_unsubscribes_swaps_its_email_key_for_email_channel(): void {
        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '18' ];
        $this->found( 'settings' );
        Schema::maybe_install();

        $unsubs = implode( "\n", array_filter( $GLOBALS['yaymatik_test_dbdelta'][0], fn( string $sql ) => false !== strpos( $sql, 'wp_yaymatik_unsubscribes (' ) ) );
        $this->assertStringContainsString( 'UNIQUE KEY email_channel (email,channel)', $unsubs );
        $this->assertStringNotContainsString( 'UNIQUE KEY email (email)', $unsubs );
        $this->assertStringContainsString( "channel varchar(20) NOT NULL DEFAULT 'email',", $unsubs, '1.0 rows read email' );
        $this->assertStringContainsString( "status varchar(20) NOT NULL DEFAULT 'unsubscribed',", $unsubs, '1.0 rows read unsubscribed' );
        $this->assertStringContainsString( "source varchar(20) NOT NULL DEFAULT '',", $unsubs );
        $this->assertStringContainsString( 'updated_at datetime NULL,', $unsubs );
        $sql = array_column( $this->db->calls, 1 );
        $this->assertContains( 'ALTER TABLE `wp_yaymatik_unsubscribes` DROP INDEX `email`', $sql );
        $this->assertSame( "SHOW INDEX FROM `wp_yaymatik_unsubscribes` WHERE Key_name = 'email'", $this->db->last_sql(), 'checked after the drop' );
        $this->assertSame( '21', get_option( 'yaymatik_db_version' ) );
    }

    public function test_the_old_email_key_left_keeps_18(): void {
        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '18' ];
        // The ALTER failed with no exception: the key is still there afterwards.
        $this->found( 'settings', 'mode', [ 'channel', 'status', 'source', 'updated_at' ], [ 'email', false, 'email_channel', 'email' ] );
        Schema::maybe_install();

        $this->assertSame( '18', get_option( 'yaymatik_db_version' ) );
        $this->assertFalse( Schema::consent_ready() );
    }

    public function test_no_email_channel_key_keeps_18(): void {
        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '18' ];
        $this->found( 'settings', 'mode', [ 'channel', 'status', 'source', 'updated_at' ], [ 'email', 1, null, null ] );
        Schema::maybe_install();

        $this->assertSame( '18', get_option( 'yaymatik_db_version' ) );
    }

    public function test_a_missing_consent_column_keeps_18(): void {
        foreach ( [ 'channel', 'status', 'source', 'updated_at' ] as $missing ) {
            $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '18' ];
            $this->db->calls                  = [];
            $this->found( 'settings', 'mode', array_map( fn( string $column ) => $column === $missing ? null : $column, [ 'channel', 'status', 'source', 'updated_at' ] ) );
            Schema::maybe_install();

            $this->assertSame( '18', get_option( 'yaymatik_db_version' ), $missing );
            $this->assertStringContainsString( "SHOW COLUMNS FROM `wp_yaymatik_unsubscribes` LIKE '{$missing}'", $this->db->last_sql() );
        }
    }

    public function test_consent_is_ready_from_db_19_up(): void {
        foreach ( [
            '19' => true,
            '20' => true,
            '18' => false,
        ] as $version => $ready ) {
            $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => (string) $version ];
            $this->assertSame( $ready, Schema::consent_ready(), (string) $version );
        }
        $GLOBALS['yaymatik_test_options'] = [];
        $this->assertFalse( Schema::consent_ready(), 'no option' );
    }

    public function test_a_missing_tag_table_keeps_the_old_version(): void {
        $this->db->results = array_merge( array_map( fn( string $name ) => 'wp_yaymatik_' . $name, array_slice( self::TABLES, 0, (int) array_search( 'tag_links', self::TABLES, true ) ) ), [ null ] );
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
        $this->found( 'settings', 'mode', [ 'channel', 'status', 'source', 'updated_at' ], null, null );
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
