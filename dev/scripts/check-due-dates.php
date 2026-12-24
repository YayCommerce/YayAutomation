<?php
/**
 * For check-due-dates.sh, in wp-cli: phase `run` (a Reward expires workflow, 20,000 rewards, two sweeps, a hidden workflow never swept,
 * EXPLAIN), phase `cleanup`.
 *
 * @package YayMatik
 */

// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- check rows.

require_once __DIR__ . '/check-run.php';
require_once __DIR__ . '/lib/due-dev.php';

use YayMatik\Workflow\Core\Runtime\DueSweep;
use YayMatik\Workflow\Core\Runtime\DueTiming;
use YayMatik\Workflow\Core\Storage\RunStore;
use YayMatik\Workflow\Core\Storage\Schema;
use YayMatik\Workflow\Core\Storage\WorkflowStore;

const CHECK_DUE_PREFIX  = 'Check due dates:';
const CHECK_DUE_STATE   = 'yaymatik_check_due_dates';
const CHECK_DUE_NAME    = 'check-due-dates-';
const CHECK_DUE_REWARDS = 20000;
const CHECK_DUE_DAYS    = 30;
// Far from the browser steps' 2027 dates.
const CHECK_DUE_TODAY = '2031-01-01';

global $wpdb;
$phase = $args[0] ?? '';
$fails = 0;
$ok    = function ( $pass, string $what ) use ( &$fails ) {
    echo ( $pass ? 'PASS ' : 'FAIL ' ), $what, "\n";
    $fails += $pass ? 0 : 1;
};
$table = Acme_Rewards::expiry_table();

if ( 'cleanup' === $phase ) {
    $state = (array) get_option( CHECK_DUE_STATE, [] );
    $flows = array_map( 'intval', (array) ( $state['flows'] ?? [] ) );
    if ( $flows ) {
        $wpdb->query( 'DELETE FROM ' . Schema::table( Schema::TRIGGER_CLAIMS ) . ' WHERE workflow_id IN (' . implode( ',', $flows ) . ')' );
        yaymatik_check_remove_runs( 0, $flows );
    }
    yaymatik_check_remove_workflows( CHECK_DUE_PREFIX );
    // A hidden workflow is in no list, so the prefix search above can't find it.
    if ( ! empty( $state['hidden'] ) ) {
        WorkflowStore::deactivate( (int) $state['hidden'] );
        WorkflowStore::delete( (int) $state['hidden'] );
    }
    $ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT ID FROM %i WHERE post_type = %s AND post_name LIKE %s', $wpdb->posts, Acme_Rewards::REWARD, CHECK_DUE_NAME . '%' ) ) );
    foreach ( array_chunk( $ids, 1000 ) as $chunk ) {
        $wpdb->query( "DELETE FROM {$table} WHERE reward_id IN (" . implode( ',', $chunk ) . ')' );
        $wpdb->query( "DELETE FROM {$wpdb->posts} WHERE ID IN (" . implode( ',', $chunk ) . ')' );
    }
    $option = DueSweep::SWEPT . YAYMATIK_DUE_TRIGGER;
    if ( array_key_exists( 'swept', $state ) && false !== $state['swept'] ) {
        update_option( $option, $state['swept'], false );
    } else {
        delete_option( $option );
    }
    if ( ! empty( $state['customer'] ) ) {
        require_once ABSPATH . 'wp-admin/includes/user.php';
        wp_delete_user( (int) $state['customer'] );
    }
    delete_option( CHECK_DUE_STATE );
    echo 'Cleaned up ', count( $ids ), " rewards.\n";
    return;
}

yaymatik_due_dev_only();
$others = array_column( WorkflowStore::active_for_trigger( YAYMATIK_DUE_TRIGGER ), 'id' );
if ( $others ) {
    echo 'FAIL active workflows on Reward expires already (', implode( ', ', $others ), "): run ./run.sh due-reset first\n";
    return;
}
$state = [ 'swept' => get_option( DueSweep::SWEPT . YAYMATIK_DUE_TRIGGER ) ];
update_option( CHECK_DUE_STATE, $state, false );

// A customer, and a before-3 workflow, activated now: every 2031 fire day is after it.
$customer          = wp_insert_user(
    [
        'user_login' => 'check-due-' . wp_rand(),
        'user_email' => 'check-due-' . wp_rand() . '@example.test',
        'user_pass'  => wp_generate_password(),
        'role'       => 'customer',
    ]
);
$state['customer'] = $customer;
$graph             = [
    'nodes' => [
        [
            'id'       => 'trigger',
            'kind'     => 'trigger',
            'position' => [
                'x' => 0,
                'y' => 0,
            ],
            'data'     => [
                'block'  => YAYMATIK_DUE_TRIGGER,
                'config' => (object) [],
                'due'    => [
                    'when' => 'before',
                    'days' => 3,
                ],
            ],
        ],
        [
            'id'       => 'email',
            'kind'     => 'action',
            'position' => [
                'x' => 0,
                'y' => 150,
            ],
            'data'     => [
                'block'  => 'send_email',
                'config' => (object) [
                    'to'      => '{{ customer.email }}',
                    'subject' => 'Expires {{ trigger.due_date }}',
                    'heading' => 'Hi',
                    'message' => '<p>check-due-dates</p>',
                ],
            ],
        ],
    ],
    'edges' => [
        [
            'id'     => 'e1',
            'source' => 'trigger',
            'target' => 'email',
        ],
    ],
];
$flow              = WorkflowStore::create( CHECK_DUE_PREFIX . ' before 3 (temporary)', $graph );
$flow              = is_array( $flow ) ? (int) $flow['id'] : 0;
$state['flows']    = [ $flow ];
update_option( CHECK_DUE_STATE, $state, false );
$ok( $flow && true === WorkflowStore::activate( $flow ), 'a before-3 workflow on Reward expires activates' );

// 20,000 rewards, one a day over 30 days in turn, written in bulk: one post each, as the trigger's reward item loads it.
$start = microtime( true );
$now   = current_time( 'mysql', true );
for ( $batch = 0; $batch < CHECK_DUE_REWARDS / 1000; $batch++ ) {
    $values = [];
    for ( $n = 0; $n < 1000; $n++ ) {
        $values[] = $wpdb->prepare( "(%d, %s, %s, '', 'Free shipping', '', 'publish', %s, '', '', %s, %s, '', %s, '')", $customer, $now, $now, CHECK_DUE_NAME . ( $batch * 1000 + $n ), $now, $now, Acme_Rewards::REWARD );
    }
    $wpdb->query( "INSERT INTO {$wpdb->posts} (post_author, post_date, post_date_gmt, post_content, post_title, post_excerpt, post_status, post_name, to_ping, pinged, post_modified, post_modified_gmt, post_content_filtered, post_type, guid) VALUES " . implode( ',', $values ) );
}
$wpdb->query(
    $wpdb->prepare(
        "INSERT INTO {$table} (reward_id, user_id, points, expires_on) SELECT ID, post_author, 200, DATE_ADD(%s, INTERVAL ( CAST( SUBSTRING( post_name, %d ) AS UNSIGNED ) %% %d ) DAY) FROM {$wpdb->posts} WHERE post_type = %s AND post_name LIKE %s",
        CHECK_DUE_TODAY,
        strlen( CHECK_DUE_NAME ) + 1,
        CHECK_DUE_DAYS,
        Acme_Rewards::REWARD,
        CHECK_DUE_NAME . '%'
    )
);
$due_day = DueTiming::shift( CHECK_DUE_TODAY, 3 );
$due     = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} e JOIN {$wpdb->posts} p ON p.ID = e.reward_id WHERE p.post_name LIKE %s AND e.expires_on = %s", CHECK_DUE_NAME . '%', $due_day ) );
$ok( $due > 600, sprintf( '%d rewards over %d days written in %.1f s; %d expire %s', CHECK_DUE_REWARDS, CHECK_DUE_DAYS, microtime( true ) - $start, $due, $due_day ) );

// The sweep of the fake today, yesterday's done (else it catches up on it too): the chain's pages back to back, each timed.
update_option( DueSweep::SWEPT . YAYMATIK_DUE_TRIGGER, DueTiming::shift( CHECK_DUE_TODAY, -1 ), false );
$runtime = yaymatik_due_dev_runtime( yaymatik_due_dev_time( CHECK_DUE_TODAY ) );
$slowest = 0.0;
$start   = microtime( true );
$started = yaymatik_due_dev_sweep( $runtime, $slowest );
$runs    = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE workflow_id = %d', RunStore::table(), $flow ) );
$items   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT JSON_UNQUOTE(JSON_EXTRACT(scope, '$.trigger.due_item'))) FROM %i WHERE workflow_id = %d", RunStore::table(), $flow ) );
$ok( count( $started ) === $due && $runs === $due && $items === $due, sprintf( 'the sweep of %s starts one run per reward due %s: %d runs, %d rewards, in %.1f s', CHECK_DUE_TODAY, $due_day, $runs, $items, microtime( true ) - $start ) );
$ok( $slowest < 1.0, sprintf( 'the slowest page (200 rewards) took %.2f s, under 1 s', $slowest ) );
$expiry = DueTiming::shift( $due_day, 2 );
$claims = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE workflow_id = %d AND subject LIKE %s AND expires_on = %s', Schema::table( Schema::TRIGGER_CLAIMS ), $flow, 'due:%', $expiry ) );
$ok( $claims === $due, "each run holds a due-date claim that expires {$expiry}: {$claims}" );
$ok( CHECK_DUE_TODAY === get_option( DueSweep::SWEPT . YAYMATIK_DUE_TRIGGER ), 'the finished chain marks ' . CHECK_DUE_TODAY . ' swept' );

// A broadcast's workflow is hidden: active on the same trigger, it is never swept, so it holds no claim and starts no run.
$hidden          = WorkflowStore::create( CHECK_DUE_PREFIX . ' hidden (temporary)', $graph, true );
$hidden          = is_array( $hidden ) ? (int) $hidden['id'] : 0;
$state['hidden'] = $hidden;
$state['flows']  = [ $flow, $hidden ];
update_option( CHECK_DUE_STATE, $state, false );
$ok( $hidden && true === WorkflowStore::activate( $hidden ), 'a hidden workflow on Reward expires activates' );

$again = yaymatik_due_dev_sweep( yaymatik_due_dev_runtime( yaymatik_due_dev_time( CHECK_DUE_TODAY ) ) );
$ok( ! $again, 'a second sweep of the same day starts none: ' . count( $again ) );
$hidden_runs   = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE workflow_id = %d', RunStore::table(), $hidden ) );
$hidden_claims = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE workflow_id = %d', Schema::table( Schema::TRIGGER_CLAIMS ), $hidden ) );
$ok( 0 === $hidden_runs && 0 === $hidden_claims, "the hidden workflow is never swept: {$hidden_runs} runs, {$hidden_claims} claims" );

// The list's page after a cursor, and Cleanup's delete of expired claims, both on their expires_on keys.
$last  = $wpdb->get_row( $wpdb->prepare( "SELECT reward_id, expires_on FROM {$table} WHERE expires_on = %s ORDER BY reward_id LIMIT 199, 1", $due_day ), ARRAY_A );
$plans = [
    'the reward list'         => $wpdb->prepare( 'EXPLAIN SELECT * FROM %i WHERE expires_on BETWEEN %s AND %s AND ( expires_on > %s OR ( expires_on = %s AND reward_id > %d ) ) AND used = 0 ORDER BY expires_on, reward_id LIMIT 200', $table, $due_day, $due_day, $due_day, $due_day, (int) $last['reward_id'] ),
    'the expired-claim sweep' => $wpdb->prepare( 'EXPLAIN DELETE FROM %i WHERE expires_on < %s LIMIT 1000', Schema::table( Schema::TRIGGER_CLAIMS ), CHECK_DUE_TODAY ),
];
foreach ( $plans as $what => $sql ) {
    $plan = $wpdb->get_row( $sql, ARRAY_A );
    $ok( 'expires_on' === ( $plan['key'] ?? '' ), "{$what} uses KEY expires_on: key " . ( $plan['key'] ?? 'none' ) . ', type ' . ( $plan['type'] ?? '?' ) . ', rows ' . ( $plan['rows'] ?? '?' ) );
}
update_option( CHECK_DUE_STATE, $state, false );
echo $fails ? "{$fails} check(s) failed.\n" : '';
