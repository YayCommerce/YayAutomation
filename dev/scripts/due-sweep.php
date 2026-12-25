<?php
/**
 * For due-sweep.sh, in wp-cli: the due-date sweep as if today were the day, at 08:00 store time, then the runs it started and
 * the waiting runs it moved to the date it listed.
 *
 * @package YayMatik
 */

// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.GlobalVariablesOverride.Prohibited -- a dev script, in global scope.

require_once __DIR__ . '/lib/due-dev.php';

yaymatik_due_dev_only();
$day        = (string) ( $args[0] ?? '' );
$queue_only = in_array( 'queue-only', $args, true );
$runtime    = yaymatik_due_dev_runtime( yaymatik_due_dev_time( $day ) );
$started    = yaymatik_due_dev_sweep( $runtime );
if ( ! $queue_only ) {
    yaymatik_due_dev_run( $runtime, $started );
}
$moved = array_values( array_unique( $runtime['queue']->moved ) );
echo count( $started ), ' run(s) started for ', $day, ', ', count( $moved ), ' moved', ( $queue_only ? ', left queued with no job.' : '.' ), "\n";
foreach ( $started as $id ) {
    echo yaymatik_due_dev_status( $id ), "\n";
}
foreach ( $moved as $id ) {
    echo yaymatik_due_dev_moved( $id ), "\n";
}
