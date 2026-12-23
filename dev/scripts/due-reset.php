<?php
/**
 * For due-reset.sh, in wp-cli: deletes the workflows on the example's "Reward expires" trigger with their runs, the coupons those
 * runs made, the example's rewards and expiry rows, every due-date claim, the sweep's day markers and the list's diagnostics.
 *
 * @package YayMatik
 */

// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.WP.GlobalVariablesOverride.Prohibited -- a dev script, in global scope.

require_once __DIR__ . '/lib/due-dev.php';

use YayMatik\Workflow\Extension\Health\Diagnostics;
use YayMatik\Workflow\Core\Storage\RunStepStore;
use YayMatik\Workflow\Core\Storage\RunStore;
use YayMatik\Workflow\Core\Storage\Schema;
use YayMatik\Workflow\Core\Storage\WorkflowStore;

yaymatik_due_dev_only();
global $wpdb;

$workflows = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE trigger_id = %s', Schema::table( Schema::WORKFLOWS ), YAYMATIK_DUE_TRIGGER ) ) );
$runs      = $workflows ? array_map( 'intval', $wpdb->get_col( 'SELECT id FROM ' . RunStore::table() . ' WHERE workflow_id IN (' . implode( ',', $workflows ) . ')' ) ) : [];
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
if ( $runs ) {
    $wpdb->query( 'DELETE FROM ' . RunStepStore::table() . ' WHERE run_id IN (' . implode( ',', $runs ) . ')' );
    $wpdb->query( 'DELETE FROM ' . RunStore::table() . ' WHERE id IN (' . implode( ',', $runs ) . ')' );
}

$table   = Acme_Rewards::expiry_table();
$rewards = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) ? array_map( 'intval', $wpdb->get_col( "SELECT reward_id FROM {$table}" ) ) : [];
foreach ( $rewards as $id ) {
    wp_delete_post( $id, true );
}
if ( $rewards ) {
    $wpdb->query( "DELETE FROM {$table}" );
}
$claims  = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE subject LIKE %s', Schema::table( Schema::TRIGGER_CLAIMS ), 'due:%' ) );
$options = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( 'yaymatik_due_swept_' ) . '%' ) );
wp_cache_flush();
delete_option( Acme_Rewards::FIND_FAILS );
// The diagnostics of the reward list and find (step 14 makes find throw), so Health check › Extensions is clean again.
$errors = (array) get_option( Diagnostics::OPTION, [] );
$kept   = array_values( array_filter( $errors, fn( $entry ) => ! in_array( $entry['callback'] ?? '', [ 'list ' . YAYMATIK_DUE_TRIGGER, 'find ' . YAYMATIK_DUE_TRIGGER ], true ) ) );
$noted  = count( $errors ) - count( $kept );
update_option( Diagnostics::OPTION, $kept );

printf( "Deleted %d workflow(s), %d run(s), %d coupon(s), %d reward(s), %d due-date claim(s), %d sweep marker(s), %d diagnostic(s).\n", count( $workflows ), count( $runs ), $coupons, count( $rewards ), $claims, $options, $noted );
