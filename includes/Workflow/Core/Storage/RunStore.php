<?php
namespace YayMatik\Workflow\Core\Storage;

use YayMatik\Workflow\Core\Runtime\DueTiming;
use YayMatik\Utils\Logger;
use YayMatik\Workflow\Core\Data\Ref;
use YayMatik\Workflow\Triggers\CalledBy;
use YayMatik\Workflow\Core\Email\UnsubscribeLink;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/** Rows of the `runs` table; dates in GMT, `position` and `scope` as JSON. */
final class RunStore {

    public const STATUS_QUEUED    = 'queued';
    public const STATUS_RUNNING   = 'running';
    public const STATUS_WAITING   = 'waiting';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_FAILED    = 'failed';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_SKIPPED   = 'skipped';

    public const STATUSES = [
        self::STATUS_QUEUED,
        self::STATUS_RUNNING,
        self::STATUS_WAITING,
        self::STATUS_COMPLETED,
        self::STATUS_FAILED,
        self::STATUS_CANCELLED,
        self::STATUS_SKIPPED,
    ];

    /** Ended: reaching one sets `finished_at`. */
    public const FINISHED = [ self::STATUS_COMPLETED, self::STATUS_FAILED, self::STATUS_CANCELLED, self::STATUS_SKIPPED ];

    public const MODE_LIVE = 'live';
    public const MODE_TEST = 'test';

    /** Scope key of a failed run erase changed: it can't run again. */
    public const ERASED = 'erased';

    public const PER_PAGE = 20;

    /** A worker holds the run's scope in memory; writing to it now would be undone. */
    private const IN_PROGRESS = [ self::STATUS_QUEUED, self::STATUS_RUNNING ];

    /**
     * A queued run, or a skipped one that never runs; one with no parent is its own root.
     *
     * @param array $run `workflow_id`, `version_id`, `trigger_id`, `subject`, `scope` (array), and when
     *                   another run started it `parent_run_id`, `root_run_id`, `depth`; `status` skipped
     *                   with its `error` for a run a trigger refused; `mode` (default live).
     * @return int Run id; 0 when the insert failed (logged).
     */
    public static function create( array $run ): int {
        global $wpdb;
        $scope   = (string) wp_json_encode( $run['scope'] ?? [] );
        $skipped = self::STATUS_SKIPPED === ( $run['status'] ?? '' );
        $now     = current_time( 'mysql', true );
        $ok      = $wpdb->insert(
            self::table(),
            [
                'workflow_id'   => (int) $run['workflow_id'],
                'version_id'    => (int) $run['version_id'],
                'trigger_id'    => (string) ( $run['trigger_id'] ?? '' ),
                'subject'       => (string) ( $run['subject'] ?? '' ),
                'status'        => $skipped ? self::STATUS_SKIPPED : self::STATUS_QUEUED,
                'scope'         => $scope,
                'error'         => $skipped ? (string) ( $run['error'] ?? '' ) : null,
                'parent_run_id' => (int) ( $run['parent_run_id'] ?? 0 ),
                'root_run_id'   => (int) ( $run['root_run_id'] ?? 0 ),
                'depth'         => (int) ( $run['depth'] ?? 0 ),
                'mode'          => self::MODE_TEST === ( $run['mode'] ?? '' ) ? self::MODE_TEST : self::MODE_LIVE,
                'started_at'    => $now,
                'finished_at'   => $skipped ? $now : null,
            ],
            [ '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s', '%s' ]
        );
        if ( ! $ok ) {
            Logger::error( 'Could not create a run: ' . $wpdb->last_error, [ 'workflow_id' => (int) $run['workflow_id'] ] );
            return 0;
        }
        $id = (int) $wpdb->insert_id;
        if ( empty( $run['root_run_id'] ) ) {
            $wpdb->update( self::table(), [ 'root_run_id' => $id ], [ 'id' => $id ], [ '%d' ], [ '%d' ] );
        }
        // Rows a failed delete left for this id belong to an older run: MySQL 5.7 can hand out an id again after a restart.
        $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE run_id = %d', Schema::table( Schema::RUN_EMAILS ), $id ) );
        self::index_emails( [ $scope ], $skipped ? [ (string) ( $run['error'] ?? '' ) ] : [], 'SELECT %d AS run_id', [ $id ] );
        self::index_keys( $id, array_values( array_filter( (array) ( $run['about'] ?? [] ), fn( $key ) => is_string( $key ) && ( [] !== self::ref_keys( [ $key ] ) || is_email( $key ) ) ) ) );
        return $id;
    }

    /**
     * A run with `position` and `scope` decoded, or null.
     *
     * @param int $id
     */
    public static function find( int $id ): ?array {
        global $wpdb;
        $table = self::table();
        $row   = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $table, $id ), ARRAY_A );
        return $row ? self::decode( $row ) : null;
    }

    /**
     * One page, newest first. `scope` (it can be large) only for `email:` runs, whose list label is the guest's email in it; [] for the rest.
     *
     * @param array $args Optional `workflow_id`, `status` (string or list), `mode`, `page` (1-based).
     * @return array[]
     */
    public static function list( array $args = [] ): array {
        global $wpdb;
        list( $filter, $params ) = self::filter( $args );
        $params[]                = self::PER_PAGE;
        $params[]                = ( max( 1, (int) ( $args['page'] ?? 1 ) ) - 1 ) * self::PER_PAGE;

        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- $filter has placeholders for $params.
        $rows = $wpdb->get_results(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $filter has placeholders for $params.
            $wpdb->prepare( "SELECT id, workflow_id, version_id, trigger_id, subject, status, position, wait_until, error, parent_run_id, root_run_id, depth, mode, started_at, finished_at, IF(LEFT(subject, 6) = 'email:', scope, NULL) AS scope FROM %i {$filter} ORDER BY id DESC LIMIT %d OFFSET %d", array_merge( [ self::table() ], $params ) ),
            ARRAY_A
        );
        return array_map( [ self::class, 'decode' ], (array) $rows );
    }

    /**
     * How many runs `list()` pages through.
     *
     * @param array $args Optional `workflow_id`, `status` (string or list), `mode`.
     */
    public static function count( array $args = [] ): int {
        global $wpdb;
        list( $filter, $params ) = self::filter( $args );
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $filter has placeholders for $params.
        return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i {$filter}", array_merge( [ self::table() ], $params ) ) );
    }

    /**
     * Per workflow, in one query: live runs started in the last 30 days, waiting runs, and the newest live run by id.
     *
     * @param int[] $workflow_ids
     * @return array[] Workflow id => `recent`, `waiting`, `last_id`, `last_run` (GMT), `last_status`; workflows
     *                 without runs are left out.
     */
    public static function stats( array $workflow_ids ): array {
        global $wpdb;
        $ids = array_filter( array_map( 'intval', $workflow_ids ) );
        if ( ! $ids ) {
            return [];
        }
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- Schema::in() gives one %d per workflow.
        $rows = $wpdb->get_results(
            // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Schema::in() gives one %d per workflow.
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
                'SELECT s.workflow_id, s.recent, s.waiting, s.last_id, r.started_at AS last_run, r.status AS last_status FROM (SELECT workflow_id, SUM(started_at >= %s) AS recent, SUM(status = %s) AS waiting, MAX(id) AS last_id FROM %i WHERE workflow_id IN (' . Schema::in( count( $ids ) ) . ') AND mode = %s GROUP BY workflow_id) s INNER JOIN %i r ON r.id = s.last_id',
                array_merge( [ gmdate( 'Y-m-d H:i:s', time() - 30 * 86400 ), self::STATUS_WAITING, self::table() ], array_values( $ids ), [ self::MODE_LIVE, self::table() ] )
            ),
            ARRAY_A
        );
        $stats = [];
        foreach ( (array) $rows as $row ) {
            $stats[ (int) $row['workflow_id'] ] = [
                'recent'      => (int) $row['recent'],
                'waiting'     => (int) $row['waiting'],
                'last_id'     => (int) $row['last_id'],
                'last_run'    => $row['last_run'],
                'last_status' => (string) $row['last_status'],
            ];
        }
        return $stats;
    }

    /**
     * `WHERE …` and its params for `list()` and `count()`.
     *
     * @param array $args
     * @return array [ string $sql, array $params ]
     */
    private static function filter( array $args ): array {
        $where  = [];
        $params = [];
        if ( ! empty( $args['workflow_id'] ) ) {
            $where[]  = 'workflow_id = %d';
            $params[] = (int) $args['workflow_id'];
        }
        if ( in_array( $args['mode'] ?? '', [ self::MODE_LIVE, self::MODE_TEST ], true ) ) {
            $where[]  = 'mode = %s';
            $params[] = $args['mode'];
        }
        $statuses = array_values( array_intersect( (array) ( $args['status'] ?? [] ), self::STATUSES ) );
        if ( $statuses ) {
            $where[] = 'status IN (' . Schema::in( count( $statuses ), '%s' ) . ')';
            $params  = array_merge( $params, $statuses );
        }
        return [ $where ? 'WHERE ' . implode( ' AND ', $where ) : '', $params ];
    }

    /**
     * Live runs of a workflow started in the last `$seconds`.
     *
     * @param int $workflow_id
     * @param int $seconds
     * @return array `direct` (depth 0), `chained` (depth > 0), `subjects` (subject => its chained runs).
     */
    public static function recent_counts( int $workflow_id, int $seconds ): array {
        global $wpdb;
        $table  = self::table();
        $cutoff = gmdate( 'Y-m-d H:i:s', time() - $seconds );
        $row    = $wpdb->get_row( $wpdb->prepare( 'SELECT COALESCE(SUM(depth = 0), 0) AS direct, COALESCE(SUM(depth > 0), 0) AS chained FROM %i WHERE workflow_id = %d AND mode = %s AND started_at >= %s', $table, $workflow_id, self::MODE_LIVE, $cutoff ), ARRAY_A );
        $counts = [
            'direct'   => (int) ( $row['direct'] ?? 0 ),
            'chained'  => (int) ( $row['chained'] ?? 0 ),
            'subjects' => [],
        ];
        if ( $counts['chained'] ) {
            foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT IF(LEFT(subject, 5) = \'call:\', \'call:\', subject) AS subject, COUNT(*) AS runs FROM %i WHERE workflow_id = %d AND mode = %s AND depth > 0 AND started_at >= %s GROUP BY 1', $table, $workflow_id, self::MODE_LIVE, $cutoff ), ARRAY_A ) as $group ) {
                $counts['subjects'][ (string) $group['subject'] ] = (int) $group['runs'];
            }
        }
        return $counts;
    }

    /**
     * Live runs a workflow started in the last `$seconds`, counted up to `$cap`; skipped rows never started.
     *
     * @param int $workflow_id
     * @param int $seconds
     * @param int $cap
     * @throws \RuntimeException When the query fails.
     */
    public static function started_since( int $workflow_id, int $seconds, int $cap ): int {
        global $wpdb;
        $cutoff = gmdate( 'Y-m-d H:i:s', time() - $seconds );
        $count  = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ( SELECT 1 FROM %i WHERE workflow_id = %d AND mode = %s AND status <> %s AND started_at >= %s LIMIT %d ) started', self::table(), $workflow_id, self::MODE_LIVE, self::STATUS_SKIPPED, $cutoff, $cap ) );
        self::fail_on_error( $count );
        return (int) $count;
    }

    /**
     * Runs in a root run's tree, the root included.
     *
     * @param int $root_run_id
     */
    public static function tree_size( int $root_run_id ): int {
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE root_run_id = %d', self::table(), $root_run_id ) );
    }

    /**
     * The workflow's live run on this subject, 0 when it has none.
     *
     * @param int    $workflow_id
     * @param string $subject
     * @throws \RuntimeException When the query fails.
     */
    public static function run_by_subject( int $workflow_id, string $subject ): int {
        global $wpdb;
        $found = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE subject = %s AND workflow_id = %d AND mode = %s LIMIT 1', self::table(), $subject, $workflow_id, self::MODE_LIVE ) );
        self::fail_on_error( $found );
        return (int) $found;
    }

    /**
     * Whether the workflow has a live run queued, running or waiting.
     *
     * @param int $workflow_id
     * @throws \RuntimeException When the query fails.
     */
    public static function has_unfinished( int $workflow_id ): bool {
        global $wpdb;
        $found = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE workflow_id = %d AND mode = %s AND status IN (%s, %s, %s) LIMIT 1', self::table(), $workflow_id, self::MODE_LIVE, self::STATUS_QUEUED, self::STATUS_RUNNING, self::STATUS_WAITING ) );
        self::fail_on_error( $found );
        return null !== $found;
    }

    /**
     * @param string|null $result A `get_var()` result.
     * @throws \RuntimeException When it is null because the query failed.
     */
    private static function fail_on_error( $result ): void {
        global $wpdb;
        if ( null === $result && '' !== $wpdb->last_error ) {
            throw new \RuntimeException( esc_html( 'Could not read the runs: ' . $wpdb->last_error ) );
        }
    }

    /**
     * Moves a run to `running` if it is still in one of `$from`; the single UPDATE is the row lock.
     *
     * @param int      $id
     * @param string[] $from Statuses it may be taken from.
     */
    public static function claim( int $id, array $from = [ self::STATUS_QUEUED, self::STATUS_WAITING ] ): bool {
        global $wpdb;
        $from = array_values( array_intersect( $from, self::STATUSES ) );
        if ( ! $from ) {
            return false;
        }
        $table = self::table();
        if ( in_array( self::STATUS_RUNNING, $from, true ) ) {
            // Back to `queued` first: an UPDATE that leaves a row as it was counts 0 rows in MySQL.
            $wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %s WHERE id = %d AND status = %s', $table, self::STATUS_QUEUED, $id, self::STATUS_RUNNING ) );
            $from = array_values( array_unique( array_merge( array_diff( $from, [ self::STATUS_RUNNING ] ), [ self::STATUS_QUEUED ] ) ) );
        }
        // A waiting run only once its wait is over; `wait_until` stays, so the Executor can tell a woken
        // wait from an interrupted one.
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- Schema::in() gives the list placeholders.
        $done = $wpdb->query(
            // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders are built to match the array.
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Schema::in() gives the list placeholders.
                'UPDATE %i SET status = %s WHERE id = %d AND status IN (' . Schema::in( count( $from ), '%s' ) . ') AND ( status <> %s OR wait_until IS NULL OR wait_until <= %s )',
                array_merge( [ $table, self::STATUS_RUNNING, $id ], $from, [ self::STATUS_WAITING, current_time( 'mysql', true ) ] )
            )
        );
        return 1 === $done;
    }

    /**
     * Failed → queued in one UPDATE, so two calls start one run: the error, `finished_at` and `wait_until` go, `position` is as given.
     *
     * @param int        $id
     * @param array|null $position
     */
    public static function requeue( int $id, ?array $position ): bool {
        global $wpdb;
        $sql  = 'UPDATE %i SET status = %s, error = NULL, finished_at = NULL, wait_until = NULL, position = ' . ( null === $position ? 'NULL' : '%s' ) . ' WHERE id = %d AND status = %s';
        $args = array_merge( [ self::table(), self::STATUS_QUEUED ], null === $position ? [] : [ wp_json_encode( $position ) ], [ $id, self::STATUS_FAILED ] );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- only the position's placeholder varies.
        return 1 === $wpdb->query( $wpdb->prepare( $sql, $args ) );
    }

    /**
     * Ids of a workflow's waiting runs.
     *
     * @param int $workflow_id
     * @return int[]
     */
    public static function waiting_ids( int $workflow_id ): array {
        global $wpdb;
        $table = self::table();
        $ids   = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE workflow_id = %d AND status = %s', $table, $workflow_id, self::STATUS_WAITING ) );
        return array_map( 'intval', (array) $ids );
    }

    /**
     * Waiting runs about these subjects.
     *
     * @param string[] $subjects
     * @return int[]
     */
    public static function waiting_ids_for_subjects( array $subjects ): array {
        global $wpdb;
        if ( ! $subjects ) {
            return [];
        }
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Schema::in() gives one %s per subject.
        $ids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE status = %s AND subject IN (' . Schema::in( count( $subjects ), '%s' ) . ')', array_merge( [ self::table(), self::STATUS_WAITING ], array_values( $subjects ) ) ) );
        return array_map( 'intval', (array) $ids );
    }

    /**
     * Live runs that should have a job by now: queued since before `$queued_before`, waiting past `$waiting_before`, any running; oldest first. A test run never has a job: recovering one would go on in the background on a draft that may have changed.
     *
     * @param string $queued_before GMT datetime.
     * @param string $waiting_before GMT datetime.
     * @param int    $limit
     * @return array[] `id`, `status`, `started_at`, `wait_until`.
     */
    public static function overdue( string $queued_before, string $waiting_before, int $limit ): array {
        global $wpdb;
        $table = self::table();
        return (array) $wpdb->get_results(
            $wpdb->prepare(
                'SELECT id, status, started_at, wait_until FROM %i WHERE mode = %s AND ((status = %s AND started_at < %s) OR (status = %s AND wait_until < %s) OR status = %s) ORDER BY id LIMIT %d',
                $table,
                self::MODE_LIVE,
                self::STATUS_QUEUED,
                $queued_before,
                self::STATUS_WAITING,
                $waiting_before,
                self::STATUS_RUNNING,
                $limit
            ),
            ARRAY_A
        );
    }

    /**
     * Ends these runs as cancelled if still waiting, in one UPDATE, so a run its job took meanwhile is left alone.
     *
     * @param int[]  $ids
     * @param string $reason
     * @return int How many runs were cancelled.
     */
    public static function cancel_waiting( array $ids, string $reason ): int {
        global $wpdb;
        if ( ! $ids ) {
            return 0;
        }
        $ids = array_map( 'intval', array_values( $ids ) );
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- Schema::in() gives the list placeholders.
        $done = $wpdb->query(
            // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Schema::in() gives one %d per run.
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Schema::in() gives the list placeholders.
                'UPDATE %i SET status = %s, error = %s, wait_until = NULL, finished_at = %s WHERE id IN (' . Schema::in( count( $ids ) ) . ') AND status = %s',
                array_merge( [ self::table(), self::STATUS_CANCELLED, $reason, current_time( 'mysql', true ) ], $ids, [ self::STATUS_WAITING ] )
            )
        );
        if ( false === $done ) {
            Logger::error( 'Could not cancel waiting runs: ' . $wpdb->last_error, [ 'run_ids' => $ids ] );
            return 0;
        }
        if ( $done ) {
            // Only the runs this call ended: one its job took meanwhile never got the reason.
            self::index_emails( [], [ $reason ], 'SELECT id AS run_id FROM %i WHERE id IN (' . Schema::in( count( $ids ) ) . ') AND status = %s AND error = %s', array_merge( [ self::table() ], $ids, [ self::STATUS_CANCELLED, $reason ] ) );
        }
        return (int) $done;
    }

    /**
     * The claims of due runs among `$ids` that `cancel_waiting()` ended with `$reason` before any step ran.
     *
     * @param int[]  $ids
     * @param string $reason
     * @return array[] `[ workflow_id, claim_key ]`.
     */
    public static function unstarted_due_claims( array $ids, string $reason ): array {
        global $wpdb;
        if ( ! $ids ) {
            return [];
        }
        $ids = array_map( 'intval', array_values( $ids ) );
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Schema::in() gives one %d per run.
        $rows   = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT r.workflow_id, r.scope FROM %i r WHERE r.id IN (' . Schema::in( count( $ids ) ) . ') AND r.status = %s AND r.error = %s AND NOT EXISTS ( SELECT 1 FROM %i s WHERE s.run_id = r.id )', array_merge( [ self::table() ], $ids, [ self::STATUS_CANCELLED, $reason, RunStepStore::table() ] ) ), ARRAY_A );
        $claims = [];
        foreach ( $rows as $row ) {
            $trigger = json_decode( (string) $row['scope'], true )['trigger'] ?? [];
            if ( isset( $trigger[ DueTiming::ITEM ], $trigger[ DueTiming::CLAIM_KEY ] ) ) {
                $claims[] = [ (int) $row['workflow_id'], (string) $trigger[ DueTiming::CLAIM_KEY ] ];
            }
        }
        return $claims;
    }

    /**
     * Saves only the given fields; a finishing status sets `finished_at`.
     *
     * @param int   $id
     * @param array $fields `position`, `scope` (arrays), `status`, `wait_until` (GMT `Y-m-d H:i:s` or null), `error`.
     */
    public static function save( int $id, array $fields ): bool {
        global $wpdb;
        $row = self::row( $fields );
        if ( null === $row ) {
            return false;
        }
        if ( ! $row ) {
            return true;
        }
        if ( false === $wpdb->update( self::table(), $row, [ 'id' => $id ] ) ) {
            Logger::error( 'Could not save a run: ' . $wpdb->last_error, [ 'run_id' => $id ] );
            return false;
        }
        self::index_emails( array_filter( [ $row['scope'] ?? null ] ), array_filter( [ $row['error'] ?? null ] ), 'SELECT id AS run_id FROM %i WHERE id = %d', [ self::table(), $id ] );
        return true;
    }

    /**
     * Saves the fields with the status `failed` in one UPDATE that only takes a run still going (queued, running, waiting), so a failure counts once and a run another request cancelled or finished stays as it is.
     *
     * @param int   $id
     * @param array $fields As for `save()`, without `status`.
     * @return bool True when this call failed the run.
     */
    public static function fail( int $id, array $fields ): bool {
        global $wpdb;
        $row = self::row( [ 'status' => self::STATUS_FAILED ] + $fields );
        if ( null === $row ) {
            return false;
        }
        $sets = [];
        $args = [ self::table() ];
        foreach ( $row as $column => $value ) {
            $sets[] = null === $value ? "{$column} = NULL" : "{$column} = %s";
            if ( null !== $value ) {
                $args[] = $value;
            }
        }
        array_push( $args, $id, self::STATUS_QUEUED, self::STATUS_RUNNING, self::STATUS_WAITING );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the columns are this method's own.
        $done = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET ' . implode( ', ', $sets ) . ' WHERE id = %d AND status IN (%s, %s, %s)', $args ) );
        if ( false === $done ) {
            Logger::error( 'Could not fail a run: ' . $wpdb->last_error, [ 'run_id' => $id ] );
            return false;
        }
        if ( 1 === $done ) {
            self::index_emails( array_filter( [ $row['scope'] ?? null ] ), array_filter( [ $row['error'] ?? null ] ), 'SELECT id AS run_id FROM %i WHERE id = %d', [ self::table(), $id ] );
        }
        return 1 === $done;
    }

    /**
     * The columns a save writes; null for a status that doesn't exist.
     *
     * @param array $fields
     */
    private static function row( array $fields ): ?array {
        $row = [];
        foreach ( [ 'position', 'scope' ] as $key ) {
            if ( array_key_exists( $key, $fields ) ) {
                $row[ $key ] = null === $fields[ $key ] ? null : wp_json_encode( $fields[ $key ] );
            }
        }
        foreach ( [ 'wait_until', 'error' ] as $key ) {
            if ( array_key_exists( $key, $fields ) ) {
                $row[ $key ] = null === $fields[ $key ] ? null : (string) $fields[ $key ];
            }
        }
        if ( isset( $fields['status'] ) ) {
            if ( ! in_array( $fields['status'], self::STATUSES, true ) ) {
                return null;
            }
            $row['status'] = $fields['status'];
            if ( in_array( $fields['status'], self::FINISHED, true ) ) {
                $row['finished_at'] = current_time( 'mysql', true );
            }
        }
        return $row;
    }

    /**
     * Finished runs, deleted workflows' included, that finished before the cutoff; oldest ids first.
     *
     * @param string $before GMT datetime.
     * @param int    $limit
     * @return int[]
     */
    public static function finished_before( string $before, int $limit ): array {
        global $wpdb;
        $table = self::table();
        $open  = array_values( array_diff( self::STATUSES, self::FINISHED ) );
        // A chain with an open run keeps all its runs: the loop guard walks parent_run_id and stops at a missing row.
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- Schema::in() gives the list placeholders.
        $ids = $wpdb->get_col(
            // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders are built to match the array.
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Schema::in() gives the list placeholders.
                'SELECT r.id FROM %i r WHERE r.status IN (' . Schema::in( count( self::FINISHED ), '%s' ) . ') AND r.finished_at < %s AND NOT EXISTS (SELECT 1 FROM %i o WHERE o.root_run_id = r.root_run_id AND o.status IN (' . Schema::in( count( $open ), '%s' ) . ')) ORDER BY r.id LIMIT %d',
                array_merge( [ $table ], self::FINISHED, [ $before, $table ], $open, [ $limit ] )
            )
        );
        return array_map( 'intval', (array) $ids );
    }

    /**
     * Steps and due links first, so a failure in between leaves none without their run; index rows last, as one left over is never joined.
     *
     * @param int[] $ids
     */
    public static function delete_with_steps( array $ids ): bool {
        global $wpdb;
        $ids = array_map( 'intval', array_values( $ids ) );
        if ( ! $ids ) {
            return true;
        }
        $in = Schema::in( count( $ids ) );
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Schema::in() gives one %d per run.
        // While DB 21 installs, `due_runs` may not be there yet; no run is linked before it is.
        if ( false === $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE run_id IN ({$in})", array_merge( [ RunStepStore::table() ], $ids ) ) ) || ( Schema::due_ready() && false === $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE run_id IN ({$in})", array_merge( [ DueRunStore::table() ], $ids ) ) ) ) || false === $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE id IN ({$in})", array_merge( [ self::table() ], $ids ) ) ) || false === $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE run_id IN ({$in})", array_merge( [ Schema::table( Schema::RUN_EMAILS ) ], $ids ) ) ) ) {
            Logger::error( 'Could not delete old runs: ' . $wpdb->last_error );
            return false;
        }
        return true;
    }

    /**
     * Runs about a person (`about()`), any status; `workflow_name` null once deleted.
     *
     * @param string   $email Normalized.
     * @param string[] $subjects `PersonSubjects::for_email()`: by subject and, for core shapes, by the index's ref keys.
     * @param int      $limit
     * @param int      $offset
     * @return array[] `id`, `status`, `started_at`, `workflow_name`.
     */
    public static function for_export( string $email, array $subjects, int $limit, int $offset ): array {
        global $wpdb;
        list( $about, $params ) = self::about( $email, $subjects, $subjects, false );
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- $about has placeholders for $params.
        $rows = $wpdb->get_results(
            // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders are built to match the array.
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $about has placeholders for $params.
                "SELECT r.id, r.status, r.started_at, w.name AS workflow_name FROM %i r INNER JOIN {$about} ON m.id = r.id LEFT JOIN %i w ON w.id = r.workflow_id ORDER BY r.id LIMIT %d OFFSET %d",
                array_merge( [ self::table() ], $params, [ Schema::table( Schema::WORKFLOWS ), $limit, $offset ] )
            ),
            ARRAY_A
        );
        return (array) $rows;
    }

    /**
     * The first runs erase changes: those whose index holds the email or one of the person's ref keys, and waiting
     * runs about the waiting subjects; queued and running ones left out.
     *
     * @param string   $email   Normalized.
     * @param string[] $strict  `PersonSubjects::for_email()`: its core shapes are looked up as ref keys.
     * @param string[] $waiting `PersonSubjects::waiting_for_email()`: matched by subject, waiting runs only.
     * @param int      $limit
     * @return string[] Run id => status.
     */
    public static function ids_mentioning( string $email, array $strict, array $waiting, int $limit ): array {
        global $wpdb;
        $busy                   = Schema::in( count( self::IN_PROGRESS ), '%s' );
        list( $about, $params ) = self::about( $email, $strict, $waiting, true );
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- $busy and $about are placeholders.
        $rows = $wpdb->get_results(
            // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders are built to match the array.
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $busy and $about are placeholders.
                "SELECT r.id, r.status FROM %i r INNER JOIN {$about} ON m.id = r.id WHERE r.status NOT IN ({$busy}) ORDER BY r.id LIMIT %d",
                array_merge( [ self::table() ], $params, self::IN_PROGRESS, [ $limit ] )
            ),
            ARRAY_A
        );
        return array_column( (array) $rows, 'status', 'id' );
    }

    /**
     * Whether a queued or running run is about the person.
     *
     * @param string   $email Normalized.
     * @param string[] $subjects `PersonSubjects::waiting_for_email()`: a billing-matched account's run may mail them later.
     */
    public static function in_progress_mentioning( string $email, array $subjects ): bool {
        global $wpdb;
        $busy                   = Schema::in( count( self::IN_PROGRESS ), '%s' );
        list( $about, $params ) = self::about( $email, $subjects, $subjects, false );
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- $busy and $about are placeholders.
        $found = $wpdb->get_var(
            // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders are built to match the array.
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $busy and $about are placeholders.
                "SELECT r.id FROM %i r INNER JOIN {$about} ON m.id = r.id WHERE r.status IN ({$busy}) LIMIT 1",
                array_merge( [ self::table() ], $params, self::IN_PROGRESS )
            )
        );
        return null !== $found;
    }

    /**
     * Derived table `m` of the ids of runs whose index holds the email, claim key or one of the person's ref keys,
     * or about one of the subjects.
     *
     * @param string   $email
     * @param string[] $strict           The person's own subjects; their core shapes are the ref keys.
     * @param string[] $subjects
     * @param bool     $waiting_subjects Subjects match waiting runs only: a finished run is found by its ref keys.
     * @return array [ string $sql, array $params ]
     */
    private static function about( string $email, array $strict, array $subjects, bool $waiting_subjects ): array {
        // A guest's milestone run holds only the claim key made from the email; a run a core trigger started
        // holds refs, indexed as ref keys. A guest's run by email holds the email itself.
        $keys   = array_merge( [ self::index_key( $email ), self::index_key( TriggerClaimStore::email_key( $email ) ) ], self::ref_keys( $strict ) );
        $sql    = 'SELECT run_id AS id FROM %i WHERE email IN (' . Schema::in( count( $keys ), '%s' ) . ')';
        $params = array_merge( [ Schema::table( Schema::RUN_EMAILS ) ], $keys );
        if ( $subjects ) {
            $sql   .= ' UNION SELECT id FROM %i WHERE subject IN (' . Schema::in( count( $subjects ), '%s' ) . ')' . ( $waiting_subjects ? ' AND status = %s' : '' );
            $params = array_merge( $params, [ self::table() ], array_values( $subjects ), $waiting_subjects ? [ self::STATUS_WAITING ] : [] );
        }
        return [ "({$sql}) m", $params ];
    }

    /**
     * Of these runs, those about several people: loop rows over orders, customers, carts or reviews, and a subject
     * not the person's. Erase leaves them running and blanks only the person's rows. A failed read gives none, so
     * each is erased whole.
     *
     * @param int[]    $ids
     * @param string   $email Normalized.
     * @param string[] $own   `PersonSubjects::waiting_for_email()`: a run about one of these is the person's own.
     * @return int[]
     */
    public static function covering_others( array $ids, string $email, array $own ): array {
        global $wpdb;
        $ids = array_map( 'intval', array_values( $ids ) );
        if ( ! $ids ) {
            return [];
        }
        $own   = array_values( array_merge( $own, [ TriggerClaimStore::email_key( $email ) ] ) );
        $items = array_map( fn( string $type ) => '%' . $wpdb->esc_like( '"' . RunStepStore::ITEM_KEY . "\":\"{$type}:" ) . '%', [ 'order', 'customer', 'cart', 'review' ] );
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- Schema::in() gives the list placeholders.
        $found = $wpdb->get_col(
            // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders are built to match the array.
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Schema::in() gives the list placeholders.
                'SELECT DISTINCT r.id FROM %i r INNER JOIN %i s ON s.run_id = r.id WHERE r.id IN (' . Schema::in( count( $ids ) ) . ') AND r.subject NOT IN (' . Schema::in( count( $own ), '%s' ) . ') AND (s.input LIKE %s OR s.input LIKE %s OR s.input LIKE %s OR s.input LIKE %s) ORDER BY r.id',
                array_merge( [ self::table(), RunStepStore::table() ], $ids, $own, $items )
            )
        );
        if ( '' !== $wpdb->last_error ) {
            Logger::error( 'Could not read which runs are about several people: ' . $wpdb->last_error, [ 'run_ids' => $ids ] );
            return [];
        }
        return array_map( 'intval', (array) $found );
    }

    /**
     * The email → `[deleted]` in runs' scope and error, steps' input, output and error, and `RunScrub`'s Set variable
     * text and rule values; statuses and dates stay. The runs' index rows of the email and of the person's ref keys
     * go, so the next erase page doesn't find them.
     *
     * @param int[]    $ids      Queued and running ones are left alone.
     * @param string   $email    Normalized.
     * @param string[] $strict   `PersonSubjects::for_email()`: only these ref keys' rows are deleted, never another person's.
     * @param int[]    $covering `covering_others()`: in these, `RunScrub` reaches only the loop rows about the person
     *                           (inner loops' rows of her iteration too), and a step's scope value only when its last
     *                           row is one of them; a waiting one keeps its scope's rule values and index rows, as it
     *                           still reads the one and a later erase must find it again after it ends.
     * @return int Runs with a row changed or an index link removed.
     */
    public static function anonymize( array $ids, string $email, array $strict, array $covering = [] ): int {
        global $wpdb;
        $ids = array_map( 'intval', array_values( $ids ) );
        if ( ! $ids ) {
            return 0;
        }
        // A waiting run its job took meanwhile is running now.
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- Schema::in() gives the list placeholders.
        $ids = $wpdb->get_col(
            // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders are built to match the array.
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Schema::in() gives the list placeholders.
                'SELECT id FROM %i WHERE id IN (' . Schema::in( count( $ids ) ) . ') AND status NOT IN (' . Schema::in( count( self::IN_PROGRESS ), '%s' ) . ')',
                array_merge( [ self::table() ], $ids, self::IN_PROGRESS )
            )
        );
        $ids = array_map( 'intval', (array) $ids );
        if ( ! $ids ) {
            return 0;
        }
        $changed  = [];
        $failed   = [];
        $covering = array_flip( array_map( 'intval', $covering ) );
        $mine     = array_flip( self::ref_keys( $strict ) );
        // Steps first: their rows tell which scope values are Set variable text, and whose a loop step's last row is.
        $tables   = [
            RunStepStore::table() => [ 'run_id', [ 'input', 'output' ], [ 'error' ], [ 'step_id', 'path' ] ],
            self::table()         => [ 'id', [ 'scope' ], [ 'error' ], [ 'status', 'trigger_id' ] ],
        ];
        $text     = [];
        $last     = [];
        $resuming = [];
        foreach ( $tables as $table => list( $run_column, $json_columns, $text_columns, $extra ) ) {
            $columns = array_merge( [ 'id', $run_column ], $json_columns, $text_columns, $extra );
            // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- Schema::in() gives the list placeholders.
            $rows = (array) $wpdb->get_results(
                // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one value per %i and %d.
                $wpdb->prepare(
                    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Schema::in() gives the list placeholders.
                    'SELECT ' . Schema::in( count( $columns ), '%i' ) . ' FROM %i WHERE %i IN (' . Schema::in( count( $ids ) ) . ')',
                    array_merge( $columns, [ $table, $run_column ], $ids )
                ),
                ARRAY_A
            );
            // An unread table may still hold the email: keep every run findable for the next erase.
            if ( '' !== $wpdb->last_error ) {
                Logger::error( 'Could not read runs to erase: ' . $wpdb->last_error, [ 'run_ids' => $ids ] );
                return count( $changed );
            }
            // Loop positions of the person's items: an inner loop's rows (`3.1`) carry only their own item, a product.
            $hers = [];
            foreach ( $rows as $row ) {
                if ( isset( $row['step_id'] ) && isset( $mine[ self::row_item( (string) $row['input'] ) ] ) ) {
                    $hers[ (int) $row['run_id'] ][ (string) $row['path'] ] = true;
                }
            }
            foreach ( $rows as $row ) {
                $update = [];
                foreach ( $json_columns as $column ) {
                    $update[ $column ] = self::replace_json( (string) $row[ $column ], $email );
                }
                $run_id = (int) $row[ $run_column ];
                if ( isset( $row['step_id'] ) ) {
                    $path = (string) $row['path'];
                    $ours = ! isset( $covering[ $run_id ] ) || self::within( $path, $hers[ $run_id ] ?? [] );
                    if ( $ours ) {
                        list( $update['input'], $update['output'] ) = RunScrub::step( $update['input'], $update['output'] );
                    }
                    if ( '' !== $path && (int) $row['id'] > ( $last[ $run_id ][ $row['step_id'] ][0] ?? 0 ) ) {
                        $last[ $run_id ][ $row['step_id'] ] = [ (int) $row['id'], $ours ];
                    }
                    if ( RunScrub::is_text_variable( json_decode( (string) $row['input'], true ) ) ) {
                        $text[ $run_id ][ (string) $row['step_id'] ] = true;
                    }
                } elseif ( isset( $covering[ $run_id ] ) ) {
                    $waiting = self::STATUS_WAITING === ( $row['status'] ?? '' );
                    if ( $waiting ) {
                        $resuming[] = $run_id;
                    }
                    $steps           = array_keys( array_filter( $last[ $run_id ] ?? [], fn( array $latest ) => $latest[1] ) );
                    $update['scope'] = RunScrub::scope( $update['scope'], array_values( array_intersect( $steps, array_keys( $text[ $run_id ] ?? [] ) ) ), $waiting ? [] : $steps );
                } else {
                    $update['scope'] = RunScrub::scope( $update['scope'], array_keys( $text[ $run_id ] ?? [] ) );
                }
                if ( CalledBy::ID === ( $row['trigger_id'] ?? '' ) && ! isset( $covering[ $run_id ] ) ) {
                    $update['scope'] = RunScrub::inputs( $update['scope'] );
                }
                foreach ( $text_columns as $column ) {
                    $update[ $column ] = self::replace_text( (string) $row[ $column ], $email );
                }
                $update = array_filter( $update, fn( $value, $column ) => $value !== (string) $row[ $column ], ARRAY_FILTER_USE_BOTH );
                // Run again would go on from `[deleted]` values: a Get data filter blanked matches nearly every order.
                if ( self::STATUS_FAILED === ( $row['status'] ?? '' ) && ( $update || isset( $changed[ $run_id ] ) ) ) {
                    $scope = json_decode( $update['scope'] ?? (string) $row['scope'], true );
                    if ( is_array( $scope ) && empty( $scope[ self::ERASED ] ) ) {
                        $scope[ self::ERASED ] = true;
                        $update['scope']       = (string) wp_json_encode( $scope );
                    }
                }
                if ( ! $update ) {
                    continue;
                }
                $done = $wpdb->update( $table, $update, [ 'id' => (int) $row['id'] ] );
                if ( false === $done ) {
                    Logger::error( 'Could not erase an email from a run: ' . $wpdb->last_error, [ 'run_id' => $run_id ] );
                }
                // No row changed, so the email may still be there.
                if ( ! $done ) {
                    $failed[ $run_id ] = true;
                } else {
                    $changed[ $run_id ] = true;
                }
            }
        }
        // A run whose scrub failed stays findable, so the next erase tries again.
        $ids = array_values( array_diff( $ids, array_keys( $failed ) ) );
        if ( ! $ids ) {
            return count( $changed );
        }
        // A guest's run by email has the email's hash as its subject, which anyone with the email can recompute.
        $in = Schema::in( count( $ids ) );
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Schema::in() gives the list placeholders.
        if ( false === $wpdb->query( $wpdb->prepare( "UPDATE %i SET subject = %s WHERE id IN ({$in}) AND subject = %s", array_merge( [ self::table(), 'email:[deleted]' ], $ids, [ TriggerClaimStore::email_key( $email ) ] ) ) ) ) {
            Logger::error( 'Could not erase an email from a run\'s subject: ' . $wpdb->last_error, [ 'run_ids' => $ids ] );
            return count( $changed );
        }
        // A cut address may be another's too, so its link stays: a later erase only visits the run again.
        $keys = array_merge( array_values( array_filter( [ strlen( $email ) <= 190 ? $email : '', TriggerClaimStore::email_key( $email ) ] ) ), self::ref_keys( $strict ) );
        $of   = Schema::in( count( $keys ), '%s' );
        // A link left by an overwritten value counts as erased, so a page of only those isn't reported as failed.
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Schema::in() gives the list placeholders.
        $linked  = (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT run_id FROM %i WHERE run_id IN ({$in}) AND email IN ({$of})", array_merge( [ Schema::table( Schema::RUN_EMAILS ) ], $ids, $keys ) ) );
        $linking = array_values( array_diff( $ids, $resuming ) );
        if ( ! $linking ) {
            return count( $changed + array_fill_keys( array_map( 'intval', $linked ), true ) );
        }
        $in = Schema::in( count( $linking ) );
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Schema::in() gives the list placeholders.
        if ( false === $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE run_id IN ({$in}) AND email IN ({$of})", array_merge( [ Schema::table( Schema::RUN_EMAILS ) ], $linking, $keys ) ) ) ) {
            Logger::error( 'Could not remove an erased email from the run index: ' . $wpdb->last_error, [ 'run_ids' => $ids ] );
            return count( $changed );
        }
        return count( $changed + array_fill_keys( array_map( 'intval', $linked ), true ) );
    }

    /**
     * Adds the emails and ref keys in these values to `run_emails` for the runs `$runs` selects; logs a failure, never throws.
     *
     * @param string[] $json Values of JSON columns, as stored.
     * @param string[] $text Values of text columns.
     * @param string   $runs `SELECT` of a `run_id` column; its placeholders take `$params`.
     * @param array    $params
     */
    public static function index_emails( array $json, array $text, string $runs, array $params ): void {
        global $wpdb;
        try {
            $emails = self::emails_in( $json, $text );
            if ( ! $emails ) {
                return;
            }
            $list = implode( ' UNION ALL ', array_fill( 0, count( $emails ), 'SELECT %s AS email' ) );
            // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- $runs and $list are placeholders.
            $done = $wpdb->query(
                // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders are built to match the array.
                $wpdb->prepare(
                    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $runs and $list are placeholders.
                    "INSERT IGNORE INTO %i (run_id, email) SELECT r.run_id, e.email FROM ({$runs}) r CROSS JOIN ({$list}) e",
                    array_merge( [ Schema::table( Schema::RUN_EMAILS ) ], $params, $emails )
                )
            );
            if ( false === $done ) {
                Logger::error( 'Could not index a run\'s emails: ' . $wpdb->last_error, [ 'runs' => $params ] );
            }
        } catch ( \Throwable $e ) {
            Logger::error( 'Could not index a run\'s emails: ' . $e->getMessage(), [ 'runs' => $params ] );
        }
    }

    /**
     * Index values: JSON strings `replace_json()` would replace, text addresses `replace_text()` would, and the ref
     * keys of the people the run is about.
     *
     * @param string[] $json
     * @param string[] $text
     * @return string[]
     */
    private static function emails_in( array $json, array $text ): array {
        $found = [];
        foreach ( $json as $value ) {
            self::json_emails( json_decode( (string) $value, true ), $found );
        }
        foreach ( $text as $value ) {
            self::text_emails( (string) $value, $found );
        }
        return array_keys( $found );
    }

    /**
     * The index key of a person ref (`order:12`; a customer by order or account; a guest customer's address), null
     * for a product.
     *
     * @param Ref $ref
     */
    public static function person_key( Ref $ref ): ?string {
        $key = self::ref_key( $ref->type(), $ref->id() );
        if ( null === $key && 'customer' === $ref->type() && is_email( $ref->id() ) ) {
            $key = self::index_key( UnsubscribeLink::normalize( $ref->id() ) );
        }
        return $key;
    }

    /**
     * The index keys of the people a run is about; none when the read fails.
     *
     * @param int $run_id
     * @return string[]
     */
    public static function person_keys( int $run_id ): array {
        global $wpdb;
        $rows = (array) $wpdb->get_col( $wpdb->prepare( 'SELECT email FROM %i WHERE run_id = %d ORDER BY email', Schema::table( Schema::RUN_EMAILS ), $run_id ) );
        return self::ref_keys( array_map( 'strval', $rows ) );
    }

    /**
     * Adds these index keys to a run; logs a failure, as any index write.
     *
     * @param int      $run_id
     * @param string[] $keys
     */
    private static function index_keys( int $run_id, array $keys ): void {
        global $wpdb;
        if ( ! $keys ) {
            return;
        }
        $list = implode( ' UNION ALL ', array_fill( 0, count( $keys ), 'SELECT %s AS email' ) );
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $list has one placeholder per key.
        if ( false === $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i (run_id, email) SELECT %d, e.email FROM ({$list}) e", array_merge( [ Schema::table( Schema::RUN_EMAILS ), $run_id ], $keys ) ) ) ) {
            Logger::error( 'Could not index who a run is for: ' . $wpdb->last_error, [ 'run_id' => $run_id ] );
        }
    }

    /**
     * A step row's loop item as an index key (`customer:order:12` → `order:12`), '' outside loops or for a product.
     *
     * @param string $input JSON.
     */
    private static function row_item( string $input ): string {
        $value = json_decode( $input, true );
        $item  = is_array( $value ) && is_string( $value[ RunStepStore::ITEM_KEY ] ?? null ) ? explode( ':', $value[ RunStepStore::ITEM_KEY ], 2 ) : [];
        return 2 === count( $item ) ? (string) self::ref_key( $item[0], $item[1] ) : '';
    }

    /**
     * Whether a loop position is one of these or inside one: `3.1` is inside `3`.
     *
     * @param string $path
     * @param true[] $positions Position => true.
     */
    private static function within( string $path, array $positions ): bool {
        for ( $at = $path; '' !== $at; $at = (string) substr( $at, 0, (int) strrpos( $at, '.' ) ) ) {
            if ( isset( $positions[ $at ] ) ) {
                return true;
            }
            if ( false === strpos( $at, '.' ) ) {
                break;
            }
        }
        return false;
    }

    /**
     * The person subjects of core shapes, as the index holds them for refs: `order:N`, `cart:N`, `review:N`, `user:N`.
     *
     * @param string[] $subjects
     * @return string[]
     */
    private static function ref_keys( array $subjects ): array {
        return array_values( array_filter( $subjects, fn( $subject ) => is_string( $subject ) && 1 === preg_match( '/^(order|cart|review|user):[0-9]+$/', $subject ) ) );
    }

    /**
     * The index key of a ref: `order:N`, `cart:N`, `review:N`; a customer's own id when it's `order:N` or `user:N`.
     * Products, coupons and the rest aren't about a person.
     *
     * @param string $type
     * @param string $id
     */
    private static function ref_key( string $type, string $id ): ?string {
        if ( in_array( $type, [ 'order', 'cart', 'review' ], true ) && ctype_digit( $id ) ) {
            return "{$type}:{$id}";
        }
        return 'customer' === $type && preg_match( '/^(order|user):[0-9]+$/', $id ) ? $id : null;
    }

    /**
     * @param mixed $value Decoded JSON.
     * @param array $found Index value => true.
     */
    private static function json_emails( $value, array &$found ): void {
        $ref = Ref::from_json( $value );
        if ( $ref ) {
            $key = self::ref_key( $ref->type(), $ref->id() );
            if ( null !== $key ) {
                $found[ $key ] = true;
            }
        }
        // A loop row's item: `Ref::key()`, `customer:order:12`.
        if ( is_array( $value ) && is_string( $value[ RunStepStore::ITEM_KEY ] ?? null ) ) {
            $item = explode( ':', $value[ RunStepStore::ITEM_KEY ], 2 );
            $key  = 2 === count( $item ) ? self::ref_key( $item[0], $item[1] ) : null;
            if ( null !== $key ) {
                $found[ $key ] = true;
            }
        }
        if ( is_string( $value ) ) {
            $lower = strtolower( $value );
            // Untrimmed, as `replace_json()` replaces only the whole JSON string.
            if ( ( false !== strpos( $value, '@' ) && UnsubscribeLink::normalize( $value ) === $lower ) || preg_match( '/^email:[0-9a-f]{64}$/', $lower ) ) {
                $found[ self::index_key( $lower ) ] = true;
            }
            return;
        }
        if ( is_array( $value ) ) {
            foreach ( $value as $key => $item ) {
                // JSON object keys were in the scanned text too.
                if ( is_string( $key ) ) {
                    self::json_emails( $key, $found );
                }
                if ( RunStepStore::DETAIL === $key && is_array( $item ) ) {
                    // Run history's request and response: whole texts, whose addresses sit inside them.
                    array_walk_recursive(
                        $item,
                        function ( $text ) use ( &$found ) {
                            if ( is_string( $text ) ) {
                                self::text_emails( $text, $found );
                            }
                        }
                    );
                    continue;
                }
                self::json_emails( $item, $found );
            }
        }
    }

    /**
     * Each `@` with every start and end `replace_text()`'s boundaries allow, kept when it is an email.
     *
     * @param string $text
     * @param array  $found Index value => true.
     */
    private static function text_emails( string $text, array &$found ): void {
        $alnum = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
        $in    = fn( string $char, string $chars ) => '' !== $char && false !== strpos( $chars, $char );
        $at    = strpos( $text, '@' );
        while ( false !== $at ) {
            $starts = [];
            $i      = $at - 1;
            while ( $i >= 0 && $in( $text[ $i ], $alnum . "!#$%&'*+/=?^_`{|}~.-" ) ) {
                // Not `$text[-1]`: a negative offset reads from the end.
                if ( 0 === $i || ! $in( $text[ $i - 1 ], $alnum . '._%+-' ) ) {
                    $starts[] = $i;
                }
                --$i;
            }
            $ends = [];
            $i    = $at + 1;
            while ( $in( $text[ $i ] ?? '', $alnum . '.-' ) ) {
                ++$i;
                $next = $text[ $i ] ?? '';
                if ( ! $in( $next, $alnum . '-' ) && ! ( '.' === $next && $in( $text[ $i + 1 ] ?? '', $alnum ) ) ) {
                    $ends[] = $i;
                }
            }
            foreach ( $starts as $start ) {
                foreach ( $ends as $end ) {
                    $email = strtolower( substr( $text, $start, $end - $start ) );
                    if ( is_email( $email ) ) {
                        $found[ self::index_key( $email ) ] = true;
                    }
                }
            }
            $at = strpos( $text, '@', $at + 1 );
        }
    }

    /**
     * An email or claim key as `run_emails` keeps it.
     *
     * @param string $email Lowercased.
     */
    private static function index_key( string $email ): string {
        return substr( $email, 0, 190 );
    }

    /**
     * @param string $json
     * @param string $email
     */
    private static function replace_json( string $json, string $email ): string {
        // A guest's milestone run keeps the claim key made from the email.
        $found = [ (string) wp_json_encode( $email ), (string) wp_json_encode( TriggerClaimStore::email_key( $email ) ) ];
        $json  = str_ireplace( $found, '"[deleted]"', $json );
        $value = false === strpos( $json, '"' . RunStepStore::DETAIL . '"' ) ? null : json_decode( $json, true );
        if ( ! is_array( $value ) || ! is_array( $value[ RunStepStore::DETAIL ] ?? null ) ) {
            return $json;
        }
        array_walk_recursive(
            $value[ RunStepStore::DETAIL ],
            function ( &$text ) use ( $email ) {
                $text = is_string( $text ) ? self::replace_text( $text, $email ) : $text;
            }
        );
        return (string) wp_json_encode( $value );
    }

    /**
     * @param string $text
     * @param string $email
     */
    private static function replace_text( string $text, string $email ): string {
        return (string) preg_replace( '/(?<![A-Za-z0-9._%+-])' . preg_quote( $email, '/' ) . '(?![A-Za-z0-9-]|\.[A-Za-z0-9])/i', '[deleted]', $text );
    }

    public static function table(): string {
        return Schema::table( Schema::RUNS );
    }

    private static function decode( array $row ): array {
        foreach ( [ 'id', 'workflow_id', 'version_id', 'parent_run_id', 'root_run_id', 'depth' ] as $key ) {
            $row[ $key ] = (int) $row[ $key ];
        }
        $row['position'] = null === $row['position'] ? null : json_decode( $row['position'], true );
        if ( array_key_exists( 'scope', $row ) ) {
            $row['scope'] = null === $row['scope'] ? [] : (array) json_decode( $row['scope'], true );
        }
        return $row;
    }
}
