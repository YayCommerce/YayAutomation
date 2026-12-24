<?php
namespace YayMatik\Workflow\Core\Storage;

use YayMatik\Utils\Logger;
use YayMatik\Workflow\Core\Email\DeliveryStatus;
use YayMatik\Workflow\Core\Runtime\StepKey;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/** Rows of the `run_steps` table, one per step and loop iteration a run ran; dates in GMT, `input` and `output` as JSON. */
final class RunStepStore {

    public const STATUS_RUNNING   = 'running';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_SKIPPED   = 'skipped';
    public const STATUS_FAILED    = 'failed';
    public const STATUS_WAITING   = 'waiting';
    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_RUNNING,
        self::STATUS_COMPLETED,
        self::STATUS_SKIPPED,
        self::STATUS_FAILED,
        self::STATUS_WAITING,
        self::STATUS_CANCELLED,
    ];

    /** Not finished yet. */
    public const OPEN = [ self::STATUS_RUNNING, self::STATUS_WAITING ];

    /**
     * Output key of a row a test run left undone: `effect`, `wait` or `items`. A hyphen, so no step can declare it as an output.
     */
    public const TEST_MARK = 'test-run';

    /** Output key of a step's `StepResult::detail()`, hyphenated like TEST_MARK. */
    public const DETAIL = 'run-detail';

    /** Input key of a row in a loop body: the item's ref key, written with the row so it outlives every status the row ends in. */
    public const ITEM_KEY = '__item';

    /**
     * A `running` row, written before the step runs, so one still `running` after a crash shows it was interrupted.
     *
     * @param int    $run_id
     * @param string $step_id   Node id in the pinned graph.
     * @param int    $iteration
     * @param array  $input     Config, merge tags unrendered.
     * @param string $path
     * @return int Row id; 0 when the insert failed (logged).
     */
    public static function start( int $run_id, string $step_id, int $iteration, array $input, string $path = '' ): int {
        global $wpdb;
        $json = (string) wp_json_encode( $input );
        $ok   = $wpdb->insert(
            self::table(),
            [
                'run_id'     => $run_id,
                'step_id'    => $step_id,
                'iteration'  => $iteration,
                'status'     => self::STATUS_RUNNING,
                'path'       => '' === $path ? null : $path,
                'input'      => $json,
                'started_at' => current_time( 'mysql', true ),
            ],
            [ '%d', '%s', '%d', '%s', '%s', '%s', '%s' ]
        );
        if ( ! $ok ) {
            Logger::error( 'Could not save a step: ' . $wpdb->last_error, [ 'run_id' => $run_id ] );
            return 0;
        }
        $id = (int) $wpdb->insert_id;
        RunStore::index_emails( [ $json ], [], 'SELECT id AS run_id FROM %i WHERE id = %d', [ RunStore::table(), $run_id ] );
        return $id;
    }

    /**
     * `waiting` leaves `finished_at` empty: the step finishes when the run resumes.
     *
     * @param int         $id
     * @param string      $status One of `STATUSES`.
     * @param array       $output
     * @param string|null $error
     * @param string|null $handle
     */
    public static function finish( int $id, string $status, array $output = [], ?string $error = null, ?string $handle = null ): bool {
        global $wpdb;
        if ( ! in_array( $status, self::STATUSES, true ) ) {
            return false;
        }
        $row = [
            'status' => $status,
            'handle' => $handle,
            'output' => wp_json_encode( $output ),
            'error'  => $error,
        ];
        if ( ! in_array( $status, self::OPEN, true ) ) {
            $row['finished_at'] = current_time( 'mysql', true );
        }
        if ( false === $wpdb->update( self::table(), $row, [ 'id' => $id ] ) ) {
            Logger::error( 'Could not save a step: ' . $wpdb->last_error, [ 'run_step_id' => $id ] );
            return false;
        }
        RunStore::index_emails( [ $row['output'] ], array_filter( [ $error ] ), 'SELECT run_id FROM %i WHERE id = %d', [ self::table(), $id ] );
        return true;
    }

    /**
     * A running row waits for its next try; one already closed stays as it is.
     *
     * @param int    $id
     * @param string $error
     */
    public static function wait_retry( int $id, string $error ): bool {
        global $wpdb;
        $done = $wpdb->update(
            self::table(),
            [
                'status' => self::STATUS_WAITING,
                'error'  => $error,
            ],
            [
                'id'     => $id,
                'status' => self::STATUS_RUNNING,
            ]
        ); // phpcs:ignore Universal.Arrays.MultiLineArrayItemPerLine -- one statement.
        if ( false === $done ) {
            Logger::error( 'Could not save a step: ' . $wpdb->last_error, [ 'run_step_id' => $id ] );
        } elseif ( $done ) {
            RunStore::index_emails( [], [ $error ], 'SELECT run_id FROM %i WHERE id = %d', [ self::table(), $id ] );
        }
        return 1 === $done;
    }

    /**
     * Changes an open row's status (to an open one), error or output, as a date move does inside its transaction.
     *
     * @param int   $id
     * @param array $fields `status`, `error` (null clears it), `output` (array).
     */
    public static function update( int $id, array $fields ): bool {
        global $wpdb;
        if ( isset( $fields['status'] ) && ! in_array( $fields['status'], self::OPEN, true ) ) {
            return false;
        }
        $row = array_intersect_key( $fields, array_flip( [ 'status', 'error' ] ) );
        if ( isset( $fields['output'] ) ) {
            $row['output'] = wp_json_encode( $fields['output'] );
        }
        if ( ! $row ) {
            return true;
        }
        $sets   = implode( ', ', array_map( fn( string $column ) => null === $row[ $column ] ? "{$column} = NULL" : "{$column} = %s", array_keys( $row ) ) );
        $values = array_values( array_filter( $row, fn( $value ) => null !== $value ) );
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- the column names are fixed above.
        $done = $wpdb->query(
            // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders are built to match the array.
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the column names are fixed above, one %s per value.
                'UPDATE %i SET ' . $sets . ' WHERE id = %d AND status IN (' . Schema::in( count( self::OPEN ), '%s' ) . ')',
                array_merge( [ self::table() ], $values, [ $id ], self::OPEN )
            )
        );
        // MySQL counts changed rows: 0 is a row already holding these values, or one closed in the meantime, which the move must not
        // report as waiting.
        if ( 0 === $done ) {
            $done = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE id = %d AND status IN (' . Schema::in( count( self::OPEN ), '%s' ) . ')', array_merge( [ self::table(), $id ], self::OPEN ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Schema::in() gives one %s per status.
        }
        if ( 1 !== $done ) {
            Logger::error( 'Could not save a step: ' . ( false === $done ? $wpdb->last_error : 'not open' ), [ 'run_step_id' => $id ] );
            return false;
        }
        RunStore::index_emails( array_filter( [ $row['output'] ?? null ] ), array_filter( [ $row['error'] ?? null ] ), 'SELECT run_id FROM %i WHERE id = %d', [ self::table(), $id ] );
        return true;
    }

    /**
     * The row's next try: running, no error, not finished; its output stays.
     *
     * @param int $id
     * @param int $attempt
     */
    public static function reopen( int $id, int $attempt ): bool {
        global $wpdb;
        $done = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %s, attempt = %d, error = NULL, finished_at = NULL WHERE id = %d', self::table(), self::STATUS_RUNNING, $attempt, $id ) );
        if ( false === $done ) {
            Logger::error( 'Could not reopen a step: ' . $wpdb->last_error, [ 'run_step_id' => $id ] );
        }
        return false !== $done;
    }

    /**
     * Puts a finished email step's delivery status, `{ status, at, reason? }`, in its output as `delivery`.
     *
     * @param string $key
     * @param array  $delivery
     */
    public static function set_delivery( string $key, array $delivery ): bool {
        $found = self::by_key( $key );
        // Still running, or not an email step: every finished email step outputs `to`.
        if ( ! $found || ! isset( $found['output']['to'] ) || ! DeliveryStatus::replaces( $delivery['status'], $found['output']['delivery'] ?? null ) ) {
            return false;
        }
        $found['output']['delivery'] = $delivery;
        return self::save_output( $found['id'], $found['output'] );
    }

    /**
     * Writes "the mail was accepted" on the row of a step still running, so a crash or a second try knows it went; a failed mark is replaced.
     *
     * @param string               $key
     * @param string|string[]|null $to Recipients as the step outputs them; null = not known yet.
     */
    public static function mark_sent( string $key, $to ): bool {
        $found = self::by_key( $key );
        if ( ! $found ) {
            return false;
        }
        $output = $found['output'];
        $was    = $output['delivery']['status'] ?? null;
        if ( null === $was || in_array( $was, [ DeliveryStatus::FAILED, DeliveryStatus::BOUNCED ], true ) ) {
            $output['delivery'] = [
                'status' => DeliveryStatus::SENT,
                'at'     => gmdate( 'c' ),
            ];
        }
        if ( null !== $to ) {
            $output['to'] = $to;
        }
        return $output === $found['output'] || self::save_output( $found['id'], $output );
    }

    /**
     * The row a step key names and its decoded output; null when the key is of an older run that reused the id.
     *
     * @param string $key
     * @return array{id: int, output: array}|null
     */
    private static function by_key( string $key ): ?array {
        global $wpdb;
        $id   = StepKey::row( $key );
        $step = $wpdb->get_row( $wpdb->prepare( 'SELECT s.output, r.started_at FROM %i s INNER JOIN %i r ON r.id = s.run_id WHERE s.id = %d', self::table(), RunStore::table(), $id ), ARRAY_A );
        // A row id reused after the tables started over belongs to a newer run: the key holds its run's start.
        if ( ! $step || StepKey::of( $id, (string) $step['started_at'] ) !== $key ) {
            return null;
        }
        $output = json_decode( (string) $step['output'], true );
        return [
            'id'     => $id,
            'output' => is_array( $output ) ? $output : [],
        ];
    }

    private static function save_output( int $id, array $output ): bool {
        global $wpdb;
        if ( false === $wpdb->update( self::table(), [ 'output' => wp_json_encode( $output ) ], [ 'id' => $id ] ) ) {
            Logger::error( 'Could not save an email status: ' . $wpdb->last_error, [ 'run_step_id' => $id ] );
            return false;
        }
        return true;
    }

    /**
     * Ends a run's unfinished rows (running, waiting) with the run's own end status and reason.
     *
     * @param int    $run_id
     * @param string $status One of `STATUSES`, not an open one.
     * @param string $error
     */
    public static function close_open( int $run_id, string $status, string $error ): bool {
        global $wpdb;
        if ( ! in_array( $status, array_diff( self::STATUSES, self::OPEN ), true ) ) {
            return false;
        }
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- Schema::in() gives one %s per status.
        $done = $wpdb->query(
            // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders are built to match the array.
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Schema::in() gives one %s per status.
                'UPDATE %i SET status = %s, error = %s, finished_at = %s WHERE run_id = %d AND status IN (' . Schema::in( count( self::OPEN ), '%s' ) . ')',
                array_merge( [ self::table(), $status, $error, current_time( 'mysql', true ), $run_id ], self::OPEN )
            )
        );
        if ( false === $done ) {
            Logger::error( 'Could not close a run\'s steps: ' . $wpdb->last_error, [ 'run_id' => $run_id ] );
            return false;
        }
        if ( $done ) {
            RunStore::index_emails( [], [ $error ], 'SELECT id AS run_id FROM %i WHERE id = %d', [ RunStore::table(), $run_id ] );
        }
        return true;
    }

    /**
     * The open rows (the waiting step, and the containers it waits in) of these runs → cancelled, for those `RunStore::cancel_waiting()` cancelled.
     *
     * @param int[]  $run_ids
     * @param string $reason
     */
    public static function cancel_waiting( array $run_ids, string $reason ): void {
        global $wpdb;
        $ids = array_map( 'intval', $run_ids );
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- Schema::in() gives one %d per run.
        $done = $wpdb->query(
            // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders are built to match the array.
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Schema::in() gives one %d per run.
                'UPDATE %i s INNER JOIN %i r ON r.id = s.run_id SET s.status = %s, s.error = %s, s.finished_at = %s WHERE s.run_id IN (' . Schema::in( count( $ids ) ) . ') AND r.status = %s AND s.status IN (' . Schema::in( count( self::OPEN ), '%s' ) . ')',
                array_merge( [ self::table(), RunStore::table(), self::STATUS_CANCELLED, $reason, current_time( 'mysql', true ) ], $ids, [ RunStore::STATUS_CANCELLED ], self::OPEN )
            )
        );
        if ( false === $done ) {
            Logger::error( 'Could not cancel waiting steps: ' . $wpdb->last_error, [ 'run_ids' => $run_ids ] );
        } elseif ( $done ) {
            RunStore::index_emails( [], [ $reason ], 'SELECT DISTINCT run_id FROM %i WHERE run_id IN (' . Schema::in( count( $ids ) ) . ') AND status = %s AND error = %s', array_merge( [ self::table() ], $ids, [ self::STATUS_CANCELLED, $reason ] ) );
        }
    }

    /**
     * A run's steps in the order they ran, `input` and `output` decoded.
     *
     * @param int $run_id
     * @return array[]
     */
    public static function for_run( int $run_id ): array {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE run_id = %d ORDER BY id ASC', self::table(), $run_id ), ARRAY_A );
        return array_map( [ self::class, 'decode' ], (array) $rows );
    }

    /**
     * A run's steps outside loops, in the order they ran, decoded.
     *
     * @param int $run_id
     * @return array[]
     */
    public static function top_level( int $run_id ): array {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE run_id = %d AND path IS NULL ORDER BY id ASC', self::table(), $run_id ), ARRAY_A );
        return array_map( [ self::class, 'decode' ], (array) $rows );
    }

    /**
     * One page of a loop's items: how many it has, their paths in the order they started, and its body steps' rows in them.
     *
     * @param int      $run_id
     * @param string[] $body
     * @param string   $prefix
     * @param int      $page
     * @param int      $per_page
     * @return array{total: int, paths: string[], rows: array[]}
     */
    public static function item_page( int $run_id, array $body, string $prefix, int $page, int $per_page ): array {
        global $wpdb;
        $page_of = [
            'total' => 0,
            'paths' => [],
            'rows'  => [],
        ];
        if ( ! $body ) {
            return $page_of;
        }
        $steps = Schema::in( count( $body ), '%s' );
        // The body's own steps sit one level under the loop row's path ('' outside loops): `3` for a top-level loop, `2.3` inside item 2.
        $where = array_merge( [ self::table(), $run_id ], array_values( $body ), [ '' === $prefix ? '%' : $wpdb->esc_like( $prefix ) . '.%' ] );
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Schema::in() gives one %s per step.
        $page_of['total'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT path) FROM %i WHERE run_id = %d AND step_id IN ($steps) AND path LIKE %s", $where ) );
        if ( ! $page_of['total'] ) {
            return $page_of;
        }
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Schema::in() gives one %s per step.
        $page_of['paths'] = array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT path FROM %i WHERE run_id = %d AND step_id IN ($steps) AND path LIKE %s GROUP BY path ORDER BY MIN(id) LIMIT %d OFFSET %d", array_merge( $where, [ $per_page, ( max( 1, $page ) - 1 ) * $per_page ] ) ) ) );
        if ( ! $page_of['paths'] ) {
            return $page_of;
        }
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Schema::in() gives one %s per step and per path.
        $rows            = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE run_id = %d AND step_id IN ($steps) AND path IN (" . Schema::in( count( $page_of['paths'] ), '%s' ) . ') ORDER BY id ASC', array_merge( [ self::table(), $run_id ], array_values( $body ), $page_of['paths'] ) ), ARRAY_A );
        $page_of['rows'] = array_map( [ self::class, 'decode' ], (array) $rows );
        return $page_of;
    }

    /**
     * One row of a run by its id, decoded.
     *
     * @param int $run_id
     * @param int $id
     */
    public static function row( int $run_id, int $id ): ?array {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE run_id = %d AND id = %d', self::table(), $run_id, $id ), ARRAY_A );
        return is_array( $row ) ? self::decode( $row ) : null;
    }

    /**
     * A step's row in one loop iteration, `input` and `output` decoded; the latest when there are more.
     *
     * @param int    $run_id
     * @param string $step_id
     * @param int    $iteration
     */
    public static function find( int $run_id, string $step_id, int $iteration ): ?array {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE run_id = %d AND step_id = %s AND iteration = %d ORDER BY id DESC LIMIT 1', self::table(), $run_id, $step_id, $iteration ), ARRAY_A );
        return is_array( $row ) ? self::decode( $row ) : null;
    }

    /**
     * The step a run failed at: its last failed row with the run's error, without input and output; a failed row that went on (`continue`) has another error. Null when none.
     *
     * @param int    $run_id
     * @param string $error
     */
    public static function failed_at( int $run_id, string $error ): ?array {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT id, run_id, step_id, iteration, attempt, status, error FROM %i WHERE run_id = %d AND status = 'failed' AND error = %s ORDER BY id DESC LIMIT 1", self::table(), $run_id, $error ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the status is a literal.
        if ( ! is_array( $row ) ) {
            return null;
        }
        foreach ( [ 'id', 'run_id', 'iteration', 'attempt' ] as $key ) {
            $row[ $key ] = (int) $row[ $key ];
        }
        return $row;
    }

    /**
     * How many steps each run ran, in one grouped query.
     *
     * @param int[] $run_ids
     * @return int[] Run id => count; runs without steps are left out.
     */
    public static function counts( array $run_ids ): array {
        global $wpdb;
        $ids = array_filter( array_map( 'intval', $run_ids ) );
        if ( ! $ids ) {
            return [];
        }
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Schema::in() gives one %d per run.
        $rows = $wpdb->get_results( $wpdb->prepare( 'SELECT run_id, COUNT(*) AS steps FROM %i WHERE run_id IN (' . Schema::in( count( $ids ) ) . ') GROUP BY run_id', array_merge( [ self::table() ], array_values( $ids ) ) ), ARRAY_A );
        return array_map( 'intval', array_column( (array) $rows, 'steps', 'run_id' ) );
    }

    public static function table(): string {
        return Schema::table( Schema::RUN_STEPS );
    }

    private static function decode( array $row ): array {
        foreach ( [ 'id', 'run_id', 'iteration', 'attempt' ] as $key ) {
            $row[ $key ] = (int) $row[ $key ];
        }
        // JSON objects → arrays; null, empty or broken JSON → [].
        foreach ( [ 'input', 'output' ] as $key ) {
            $value       = null === $row[ $key ] ? null : json_decode( (string) $row[ $key ], true );
            $row[ $key ] = is_array( $value ) ? $value : [];
        }
        return $row;
    }
}
