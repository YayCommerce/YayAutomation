<?php
namespace YayMatik\Workflow\Core\Storage;

use YayMatik\Utils\Logger;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/** `due_runs`: which item each due run follows, and on which due day. */
final class DueRunStore {

    /**
     * The key of an item across due runs: one length, and never a plain id or email.
     *
     * @param string $trigger_id
     * @param string $item_id
     */
    public static function hash( string $trigger_id, string $item_id ): string {
        return hash( 'sha256', $trigger_id . '|' . $item_id );
    }

    /**
     * Writes the run's link; a row left by an earlier run with the same id is replaced.
     *
     * @param int    $run_id
     * @param int    $workflow_id
     * @param string $item_hash
     * @param string $due_on Store date `Y-m-d`.
     */
    public static function link( int $run_id, int $workflow_id, string $item_hash, string $due_on ): bool {
        global $wpdb;
        $done = $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (run_id, workflow_id, item_hash, due_on) VALUES (%d, %d, %s, %s) ON DUPLICATE KEY UPDATE workflow_id = VALUES(workflow_id), item_hash = VALUES(item_hash), due_on = VALUES(due_on)', self::table(), $run_id, $workflow_id, $item_hash, $due_on ) );
        if ( false === $done ) {
            Logger::error( 'Could not link a due run: ' . $wpdb->last_error, [ 'run_id' => $run_id ] );
        }
        return false !== $done;
    }

    public static function table(): string {
        return Schema::table( Schema::DUE_RUNS );
    }
}
