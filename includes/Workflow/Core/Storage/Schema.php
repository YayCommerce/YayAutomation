<?php
namespace YayMatik\Workflow\Core\Storage;

use YayMatik\Utils\Logger;
use YayMatik\Workflow\Core\Email\UnsubscribeLink;

defined( 'ABSPATH' ) || exit;

/** The plugin's tables, `{prefix}yaymatik_<name>`, and their installer. Dates are GMT. */
final class Schema {

    // Bump when a table below changes; dbDelta() then upgrades the tables on the next load.
    private const DB_VERSION        = '21';
    private const DB_VERSION_OPTION = 'yaymatik_db_version';

    /** The DB version that added the tag tables; any later one has them too. */
    private const TAGS_SINCE = 18;

    /** The DB version that keeps consent per channel in `unsubscribes`. */
    private const CONSENT_SINCE = 19;

    /** The DB version that gives `trigger_claims` its `expires_on` column and adds `due_runs`. */
    private const DUE_SINCE = 21;

    /** Set while a load installs (its start time), not autoloaded; older than INSTALL_LOCK seconds = a load that died. */
    private const INSTALLING_OPTION = 'yaymatik_db_installing';
    private const INSTALL_LOCK      = 60;

    public const WORKFLOWS         = 'workflows';
    public const WORKFLOW_VERSIONS = 'workflow_versions';
    public const RUNS              = 'runs';
    public const RUN_STEPS         = 'run_steps';
    public const UNSUBSCRIBES      = 'unsubscribes';
    public const CARTS             = 'carts';
    public const TRIGGER_CLAIMS    = 'trigger_claims';
    public const RUN_EMAILS        = 'run_emails';
    public const ACCOUNTS          = 'accounts';
    public const SEGMENTS          = 'segments';
    public const BROADCASTS        = 'broadcasts';
    public const HOOKS             = 'hooks';
    public const SLACK_THREADS     = 'slack_threads';
    public const TAGS              = 'tags';
    public const TAG_LINKS         = 'tag_links';
    public const DUE_RUNS          = 'due_runs';

    /**
     * @param string $name One of the table constants.
     */
    public static function table( string $name ): string {
        global $wpdb;
        return $wpdb->prefix . 'yaymatik_' . $name;
    }

    /**
     * Placeholders for an `IN (…)` list in `$wpdb->prepare()`, e.g. `%d,%d,%d`; '' for none, so an empty list fails loudly.
     *
     * @param int    $count
     * @param string $placeholder
     */
    public static function in( int $count, string $placeholder = '%d' ): string {
        return $count > 0 ? implode( ',', array_fill( 0, $count, $placeholder ) ) : '';
    }

    /** Whether the tag tables exist. */
    public static function tags_ready(): bool {
        // A load can run while another installs (`maybe_install()` returns on its lock); `>=`, so a later bump keeps tags working.
        return (int) get_option( self::DB_VERSION_OPTION ) >= self::TAGS_SINCE;
    }

    /** Whether `unsubscribes` has its channel and status columns and the `email_channel` key. */
    public static function consent_ready(): bool {
        return (int) get_option( self::DB_VERSION_OPTION ) >= self::CONSENT_SINCE;
    }

    /** Whether `trigger_claims` has `expires_on` and its key, and `due_runs` is there. */
    public static function due_ready(): bool {
        return (int) get_option( self::DB_VERSION_OPTION ) >= self::DUE_SINCE;
    }

    /** Creates or upgrades the tables; runs on every load, so plugin updates are covered. */
    public static function maybe_install(): void {
        if ( self::DB_VERSION === get_option( self::DB_VERSION_OPTION ) ) {
            return;
        }
        // Two first loads at once would both run dbDelta: the second's ALTERs fail on what the first just added.
        // add_option() is the lock, as the option name is unique; a load that finds it waits for a later load.
        if ( ! add_option( self::INSTALLING_OPTION, time(), '', false ) ) {
            if ( time() - (int) get_option( self::INSTALLING_OPTION ) < self::INSTALL_LOCK ) {
                return;
            }
            update_option( self::INSTALLING_OPTION, time(), false );
        }
        try {
            self::install();
        } finally {
            delete_option( self::INSTALLING_OPTION );
        }
    }

    private static function install(): void {
        UnsubscribeLink::create_secret();
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        dbDelta( array_map( fn( string $columns ) => $columns . " {$charset};", self::tables() ) );
        // Without every table, keep the old version so the next load tries again.
        foreach ( [ self::WORKFLOWS, self::WORKFLOW_VERSIONS, self::RUNS, self::RUN_STEPS, self::UNSUBSCRIBES, self::CARTS, self::TRIGGER_CLAIMS, self::RUN_EMAILS, self::ACCOUNTS, self::SEGMENTS, self::BROADCASTS, self::HOOKS, self::SLACK_THREADS, self::TAGS, self::TAG_LINKS, self::DUE_RUNS ] as $name ) {
            $table = self::table( $name );
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- install check, runs once per DB version.
            if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) {
                Logger::error( 'Install left a table missing: ' . $wpdb->last_error, [ 'table' => $table ] );
                return;
            }
        }
        // dbDelta() can leave an added column out without an error: the run limit would read as none, and every run insert would fail.
        $columns = [ [ self::WORKFLOWS, 'settings' ], [ self::WORKFLOWS, 'hidden' ], [ self::RUNS, 'mode' ], [ self::UNSUBSCRIBES, 'channel' ], [ self::UNSUBSCRIBES, 'status' ], [ self::UNSUBSCRIBES, 'source' ], [ self::UNSUBSCRIBES, 'updated_at' ], [ self::TRIGGER_CLAIMS, 'expires_on' ] ];
        foreach ( $columns as list( $name, $column ) ) {
            $table = self::table( $name );
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- install check, runs once per DB version.
            if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, $column ) ) ) {
                Logger::error( 'Install left a column missing: ' . $wpdb->last_error, [ 'column' => $table . '.' . $column ] );
                return;
            }
        }
        self::drop_index( self::RUN_STEPS, 'run_id' );
        self::drop_index( self::UNSUBSCRIBES, 'email' );
        // A leftover `email` key would make a second channel's row for an address a duplicate, refused with no error a reader sees.
        $unsubs = self::table( self::UNSUBSCRIBES );
        if ( ! self::has_index( $unsubs, 'email_channel' ) || self::has_index( $unsubs, 'email' ) ) {
            Logger::error( 'Install left the unsubscribes keys unchanged: ' . $wpdb->last_error, [ 'table' => $unsubs ] );
            return;
        }
        update_option( self::DB_VERSION_OPTION, self::DB_VERSION );
    }

    /**
     * Drops an index the tables no longer list: dbDelta() only adds.
     *
     * @param string $name
     * @param string $index
     */
    private static function drop_index( string $name, string $index ): void {
        global $wpdb;
        $table = self::table( $name );
        if ( self::has_index( $table, $index ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- install step, runs once per DB version.
            $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP INDEX %i', $table, $index ) );
        }
    }

    /**
     * @param string $table Full name.
     * @param string $index
     */
    private static function has_index( string $table, string $index ): bool {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- install step, runs once per DB version.
        return (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $table, $index ) );
    }

    /**
     * `CREATE TABLE` statements without the charset. dbDelta() needs two spaces after PRIMARY KEY;
     * `trigger` and `cursor` are MySQL reserved words, hence `trigger_id` and `position`.
     */
    private static function tables(): array {
        $workflows = self::table( self::WORKFLOWS );
        $versions  = self::table( self::WORKFLOW_VERSIONS );
        $runs      = self::table( self::RUNS );
        $steps     = self::table( self::RUN_STEPS );
        $unsubs    = self::table( self::UNSUBSCRIBES );
        $carts     = self::table( self::CARTS );
        $claims    = self::table( self::TRIGGER_CLAIMS );
        $emails    = self::table( self::RUN_EMAILS );
        $accounts  = self::table( self::ACCOUNTS );
        $segments  = self::table( self::SEGMENTS );
        $broadcast = self::table( self::BROADCASTS );
        $hooks     = self::table( self::HOOKS );
        $threads   = self::table( self::SLACK_THREADS );
        $tags      = self::table( self::TAGS );
        $links     = self::table( self::TAG_LINKS );
        $due_runs  = self::table( self::DUE_RUNS );
        return [
            // `trigger_id` is the live graph's trigger. `settings` is JSON the graph doesn't hold (`runLimit`). A draft exists only once turned on (`activated_at`
            // set); never turned on, edits go to the live row in place. `hidden` 1: a broadcast's, run but never listed.
            "CREATE TABLE {$workflows} (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                name text NOT NULL,
                status varchar(20) NOT NULL,
                trigger_id varchar(100) NOT NULL DEFAULT '',
                live_version_id bigint(20) unsigned NOT NULL DEFAULT 0,
                draft_version_id bigint(20) unsigned NOT NULL DEFAULT 0,
                activated_at datetime NULL,
                settings text NULL,
                hidden tinyint(1) unsigned NOT NULL DEFAULT 0,
                created_at datetime NOT NULL,
                updated_at datetime NOT NULL,
                PRIMARY KEY  (id),
                KEY status (status,trigger_id)
            )",
            // A version's logic (`graph`) never changes, only the draft row's; its `layout` may, as moving a step isn't an edit.
            "CREATE TABLE {$versions} (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                workflow_id bigint(20) unsigned NOT NULL,
                action varchar(20) NOT NULL,
                graph longtext NOT NULL,
                layout longtext NULL,
                user_id bigint(20) unsigned NOT NULL DEFAULT 0,
                created_at datetime NOT NULL,
                updated_at datetime NOT NULL,
                PRIMARY KEY  (id),
                KEY workflow_id (workflow_id)
            )",
            // One per workflow match. Pins the version it started on; `subject` is what it's about (`order:12`).
            // `mode` `test`: a test run, which no count, limit, guard or stuck-run check reads.
            "CREATE TABLE {$runs} (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                workflow_id bigint(20) unsigned NOT NULL,
                version_id bigint(20) unsigned NOT NULL,
                trigger_id varchar(100) NOT NULL DEFAULT '',
                subject varchar(100) NOT NULL DEFAULT '',
                status varchar(20) NOT NULL,
                position text NULL,
                scope longtext NULL,
                wait_until datetime NULL,
                error text NULL,
                parent_run_id bigint(20) unsigned NOT NULL DEFAULT 0,
                root_run_id bigint(20) unsigned NOT NULL DEFAULT 0,
                depth smallint(5) unsigned NOT NULL DEFAULT 0,
                mode varchar(10) NOT NULL DEFAULT 'live',
                started_at datetime NOT NULL,
                finished_at datetime NULL,
                PRIMARY KEY  (id),
                KEY status (status),
                KEY workflow_id (workflow_id,started_at),
                KEY root_run_id (root_run_id),
                KEY wait_until (wait_until),
                KEY subject (subject,status)
            )",
            "CREATE TABLE {$steps} (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                run_id bigint(20) unsigned NOT NULL,
                step_id varchar(100) NOT NULL,
                iteration int(10) unsigned NOT NULL DEFAULT 0,
                status varchar(20) NOT NULL,
                handle varchar(100) NULL,
                path varchar(64) NULL,
                input longtext NULL,
                output longtext NULL,
                error text NULL,
                attempt smallint(5) unsigned NOT NULL DEFAULT 1,
                started_at datetime NULL,
                finished_at datetime NULL,
                PRIMARY KEY  (id),
                KEY step (run_id,step_id,iteration),
                KEY item (run_id,path)
            )",
            // Consent per address and channel, lowercased: `unsubscribed` or `subscribed`. The defaults are what a 1.0 row (an unsubscribe
            // from the link) means. `source` '' = before 1.1. 190 chars keeps the key within utf8mb4 index limits.
            "CREATE TABLE {$unsubs} (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                email varchar(190) NOT NULL,
                channel varchar(20) NOT NULL DEFAULT 'email',
                status varchar(20) NOT NULL DEFAULT 'unsubscribed',
                source varchar(20) NOT NULL DEFAULT '',
                created_at datetime NOT NULL,
                updated_at datetime NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY email_channel (email,channel)
            )",
            // One per WooCommerce session (`session_key` = WC customer id: a user id, or `t_…` for a guest).
            // `items` is a JSON list of lines; `total` and line prices as the cart showed them.
            // `abandoned_at` and `abandon_trigger` hold the abandon that started the cycle's reminder series (`series_at`),
            // kept when the shopper returns.
            "CREATE TABLE {$carts} (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                session_key varchar(100) NOT NULL,
                user_id bigint(20) unsigned NOT NULL DEFAULT 0,
                email varchar(190) NOT NULL DEFAULT '',
                first_name varchar(190) NOT NULL DEFAULT '',
                items longtext NOT NULL,
                total decimal(19,4) NOT NULL DEFAULT 0,
                currency char(3) NOT NULL DEFAULT '',
                status varchar(20) NOT NULL,
                abandoned_at datetime NULL,
                abandon_trigger varchar(30) NOT NULL DEFAULT '',
                series_at datetime NULL,
                checkout_at datetime NULL,
                order_id bigint(20) unsigned NOT NULL DEFAULT 0,
                restored_at datetime NULL,
                last_activity_at datetime NOT NULL,
                created_at datetime NOT NULL,
                updated_at datetime NOT NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY session_key (session_key),
                KEY email (email),
                KEY status (status,last_activity_at),
                KEY order_id (order_id)
            )",
            // One per workflow and subject (`order:12`), for triggers that start once per subject. `expires_on` is a store date
            // after which the daily cleanup deletes the claim; NULL = kept as long as the workflow.
            "CREATE TABLE {$claims} (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                workflow_id bigint(20) unsigned NOT NULL,
                subject varchar(100) NOT NULL,
                claimed_at datetime NOT NULL,
                expires_on date NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY workflow_subject (workflow_id,subject),
                KEY expires_on (expires_on)
            )",
            // The emails and guest claim keys a run's scope, error or steps hold, lowercased and cut to 190 chars,
            // so a privacy request finds its runs without reading every row.
            "CREATE TABLE {$emails} (
                run_id bigint(20) unsigned NOT NULL,
                email varchar(190) NOT NULL,
                PRIMARY KEY  (run_id,email),
                KEY email (email,run_id)
            )",
            // Sign-ins to outside apps. `secret` is sealed by `SecretBox`; `meta` is JSON of the app's other fields.
            "CREATE TABLE {$accounts} (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                app varchar(60) NOT NULL,
                label varchar(190) NOT NULL,
                secret text NOT NULL,
                meta text NULL,
                created_at datetime NOT NULL,
                updated_at datetime NOT NULL,
                PRIMARY KEY  (id),
                KEY app (app)
            )",
            // YayMatik Pro's saved groups of customers: `rules` is JSON `{ match, rules }`, read when a segment is used, never its members.
            "CREATE TABLE {$segments} (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                name varchar(190) NOT NULL,
                rules longtext NOT NULL,
                template_id varchar(100) NOT NULL DEFAULT '',
                created_at datetime NOT NULL,
                updated_at datetime NOT NULL,
                PRIMARY KEY  (id)
            )",
            // YayMatik Pro's one-time emails to a segment, each sent by its hidden workflow. `email` is JSON `{ subject, preheader, heading, message }`.
            // `send_at` is set while scheduled; `run_id` once sending starts, which locks the broadcast.
            "CREATE TABLE {$broadcast} (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                workflow_id bigint(20) unsigned NOT NULL DEFAULT 0,
                segment_id bigint(20) unsigned NOT NULL DEFAULT 0,
                email longtext NOT NULL,
                send_at datetime NULL,
                run_id bigint(20) unsigned NOT NULL DEFAULT 0,
                created_at datetime NOT NULL,
                updated_at datetime NOT NULL,
                PRIMARY KEY  (id),
                KEY segment_id (segment_id)
            )",
            // YayMatik Pro's incoming webhooks, one per workflow. `secret` is sealed by `SecretBox`; `sample` is JSON of the fields
            // learned from the last test call; `calls_today` counts calls on the store date in `calls_day`.
            "CREATE TABLE {$hooks} (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                workflow_id bigint(20) unsigned NOT NULL,
                token varchar(64) NOT NULL,
                secret text NOT NULL,
                listen_until datetime NULL,
                sample longtext NULL,
                sampled_at datetime NULL,
                last_call_at datetime NULL,
                last_status varchar(20) NOT NULL DEFAULT '',
                calls_day date NULL,
                calls_today int(10) unsigned NOT NULL DEFAULT 0,
                created_at datetime NOT NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY workflow_id (workflow_id),
                UNIQUE KEY token (token)
            )",
            // YayMatik Pro's Slack threads: the first message a Slack account sent to `target` (a channel or person id) about an order.
            // `channel` and `ts` are where Slack put it; later messages reply under it.
            "CREATE TABLE {$threads} (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                account_id bigint(20) unsigned NOT NULL,
                target varchar(32) NOT NULL,
                order_id bigint(20) unsigned NOT NULL,
                channel varchar(32) NOT NULL,
                ts varchar(32) NOT NULL,
                created_at datetime NOT NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY thread (account_id,target,order_id)
            )",
            // `tag_key` never changes (graphs store it); `name_key` is the key the current name makes, so a typed name finds its tag.
            "CREATE TABLE {$tags} (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                tag_key varchar(100) NOT NULL,
                name_key varchar(100) NOT NULL,
                name varchar(100) NOT NULL,
                created_at datetime NOT NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY tag_key (tag_key),
                UNIQUE KEY name_key (name_key)
            )",
            // `object_type` `customer`: an account (`object_id` = user id, `email` '') or a guest (`object_id` 0, `email` lowercased);
            // `order`: `object_id` = order id. No NULL in the key: a NULL would let one link be stored twice.
            "CREATE TABLE {$links} (
                tag_id bigint(20) unsigned NOT NULL,
                object_type varchar(10) NOT NULL,
                object_id bigint(20) unsigned NOT NULL DEFAULT 0,
                email varchar(190) NOT NULL DEFAULT '',
                created_at datetime NOT NULL,
                PRIMARY KEY  (tag_id,object_type,object_id,email),
                KEY object (object_type,object_id),
                KEY email (object_type,email)
            )",
            // A live due run's item: `item_hash` = sha256( trigger id | item id ), `due_on` = the run scope's `due_date`, always written with it.
            "CREATE TABLE {$due_runs} (
                run_id bigint(20) unsigned NOT NULL,
                workflow_id bigint(20) unsigned NOT NULL,
                item_hash char(64) NOT NULL,
                due_on date NOT NULL,
                PRIMARY KEY  (run_id),
                KEY item (item_hash,workflow_id)
            )",
        ];
    }
}
