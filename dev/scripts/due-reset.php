<?php
/**
 * For due-reset.sh, in wp-cli: deletes the workflows on the example's due-date triggers (Reward expires, Customer birthday,
 * Membership anniversary) with their runs, run links and jobs, the coupons those runs made, the example's rewards, expiry rows
 * and customer dates, every due-date claim, the triggers' pending sweep pages and change jobs, the sweep's day markers and the
 * lists' diagnostics.
 *
 * @package YayMatik
 */

// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.WP.GlobalVariablesOverride.Prohibited -- a dev script, in global scope.

require_once __DIR__ . '/lib/due-dev.php';

use YayMatik\Workflow\Core\Runtime\ActionSchedulerQueue;
use YayMatik\Workflow\Core\Runtime\DueChangeJob;
use YayMatik\Workflow\Core\Runtime\DueSweep;
use YayMatik\Workflow\Extension\Health\Diagnostics;
use YayMatik\Workflow\Core\Storage\DueRunStore;
use YayMatik\Workflow\Core\Storage\RunStepStore;
use YayMatik\Workflow\Core\Storage\RunStore;
use YayMatik\Workflow\Core\Storage\Schema;
use YayMatik\Workflow\Core\Storage\WorkflowStore;

yaymatik_due_dev_only();
global $wpdb;

// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one %s per trigger, built from the same list.
$workflows = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE trigger_id IN (' . implode( ',', array_fill( 0, count( YAYMATIK_DUE_TRIGGERS ), '%s' ) ) . ')', Schema::table( Schema::WORKFLOWS ), ...YAYMATIK_DUE_TRIGGERS ) ) );
$runs      = $workflows ? array_map( 'intval', $wpdb->get_col( 'SELECT id FROM ' . RunStore::table() . ' WHERE workflow_id IN (' . implode( ',', $workflows ) . ')' ) ) : [];
$links     = $runs ? (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . DueRunStore::table() . ' WHERE run_id IN (' . implode( ',', $runs ) . ')' ) : 0;
$coupons   = 0;
if ( $runs ) {
    foreach ( $wpdb->get_col( 'SELECT output FROM ' . RunStepStore::table() . ' WHERE run_id IN (' . implode( ',', $runs ) . ") AND output LIKE '%\"code\"%'" ) as $output ) {
        $code = (string) ( json_decode( (string) $output, true )['code'] ?? '' );
        $id   = '' === $code ? 0 : wc_get_coupon_id_by_code( $code );
        if ( $id && wp_delete_post( $id, true ) ) {
            ++$coupons;
        }
    }
}
foreach ( $workflows as $id ) {
    WorkflowStore::deactivate( $id );
    WorkflowStore::delete( $id );
}
foreach ( $runs as $id ) {
    as_unschedule_all_actions( ActionSchedulerQueue::HOOK, [ $id ], ActionSchedulerQueue::GROUP );
    as_unschedule_all_actions( ActionSchedulerQueue::RECOVER_HOOK, [ $id ], ActionSchedulerQueue::GROUP );
}
RunStore::delete_with_steps( $runs );
// A real 08:00 sweep's chain would go on starting runs after the reset.
foreach ( [ DueSweep::PAGE_HOOK, DueChangeJob::HOOK ] as $hook ) {
    foreach ( as_get_scheduled_actions(
        [
            'hook'     => $hook,
            'status'   => 'pending',
            'per_page' => -1,
        ]
    ) as $action ) {
        if ( in_array( $action->get_args()[0] ?? '', YAYMATIK_DUE_TRIGGERS, true ) ) {
            as_unschedule_action( $hook, $action->get_args(), $action->get_group() );
        }
    }
}

$table   = Acme_Rewards::expiry_table();
$rewards = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) ? array_map( 'intval', $wpdb->get_col( "SELECT reward_id FROM {$table}" ) ) : [];
foreach ( $rewards as $id ) {
    wp_delete_post( $id, true );
}
if ( $rewards ) {
    $wpdb->query( "DELETE FROM {$table}" );
}
$dates   = Acme_Rewards::dates_table();
$dates   = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $dates ) ) ? (int) $wpdb->query( "DELETE FROM {$dates}" ) : 0;
$claims  = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE subject LIKE %s', Schema::table( Schema::TRIGGER_CLAIMS ), 'due:%' ) );
$options = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( 'yaymatik_due_swept_' ) . '%' ) );
wp_cache_flush();
delete_option( Acme_Rewards::FIND_FAILS );
// The diagnostics of the lists and finds (FIND_FAILS makes the reward find throw), so Health check › Extensions is clean again.
// Keyed by module and callback: Diagnostics::record() finds an entry by its key.
$ours = [];
foreach ( YAYMATIK_DUE_TRIGGERS as $trigger_id ) {
    array_push( $ours, "list {$trigger_id}", "find {$trigger_id}", "list {$trigger_id} slow", "find {$trigger_id} slow" );
}
$errors = (array) get_option( Diagnostics::OPTION, [] );
$kept   = array_filter( $errors, fn( $entry ) => ! in_array( $entry['callback'] ?? '', $ours, true ) );
$noted  = count( $errors ) - count( $kept );
update_option( Diagnostics::OPTION, $kept );

printf( "Deleted %d workflow(s), %d run(s), %d run link(s), %d coupon(s), %d reward(s), %d customer date(s), %d due-date claim(s), %d sweep marker(s), %d diagnostic(s).\n", count( $workflows ), count( $runs ), $links, $coupons, count( $rewards ), $dates, $claims, $options, $noted );
