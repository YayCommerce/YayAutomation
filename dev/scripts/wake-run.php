<?php
/**
 * For wake-run.sh, in wp-cli: ends a queued or waiting run's wait now and runs it as if today were the day (default: today).
 *
 * @package YayMatik
 */

// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.DB.DirectDatabaseQuery, WordPress.WP.GlobalVariablesOverride.Prohibited -- a dev script, in global scope.

require_once __DIR__ . '/lib/due-dev.php';

use YayMatik\Workflow\Core\Storage\RunStore;

yaymatik_due_dev_only();
$id  = (int) ( $args[0] ?? 0 );
$day = (string) ( $args[1] ?? wp_date( 'Y-m-d' ) );
$at  = yaymatik_due_dev_time( $day );
$run = RunStore::find( $id );
if ( ! $run ) {
    echo "No run {$id}.\n";
    exit( 1 );
}
if ( in_array( $run['status'], [ RunStore::STATUS_QUEUED, RunStore::STATUS_WAITING ], true ) ) {
    // The stored wait is on the day's clock; the claim compares it with the real one.
    if ( RunStore::STATUS_WAITING === $run['status'] ) {
        $GLOBALS['wpdb']->update( RunStore::table(), [ 'wait_until' => current_time( 'mysql', true ) ], [ 'id' => $id ] );
    }
    yaymatik_due_dev_run( yaymatik_due_dev_runtime( $at ), [ $id ] );
}
echo yaymatik_due_dev_status( $id ), "\n";
