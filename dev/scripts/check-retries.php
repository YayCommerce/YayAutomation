<?php
/**
 * Retries on the real Action Scheduler (wp-cli): a Send email that fails for a passing reason waits for a backoff job,
 * the job runs, the same row tries again. check-retries.sh runs it on wp-env, where the dev mail log can be told to fail mails.
 * Prints PASS / FAIL lines.
 *
 * @package YayMatik
 */

use YayMatik\Workflow\Core\Runtime\ActionSchedulerQueue;
use YayMatik\Workflow\Core\Runtime\Runtime;
use YayMatik\Workflow\Core\Steps\StepRegistry;
use YayMatik\Workflow\Core\Storage\RunStepStore;
use YayMatik\Workflow\Core\Storage\RunStore;
use YayMatik\Workflow\Core\Storage\WorkflowStore;

require_once __DIR__ . '/check-run.php';

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.GlobalVariablesOverride.Prohibited -- a dev check on a wp-env site.

const CHECK_RETRIES_PREFIX  = 'check-retries';
const CHECK_RETRIES_SUBJECT = 'check-retries mail';

global $wpdb;
$fails = 0;
$ok    = function ( $pass, string $what ) use ( &$fails ) {
    echo ( $pass ? 'PASS ' : 'FAIL ' ), $what, "\n";
    $fails += $pass ? 0 : 1;
};
$node  = fn( string $id, string $kind, string $block, array $config, array $extra = [] ) => [
    'id'       => $id,
    'kind'     => $kind,
    'type'     => $kind,
    'position' => [
        'x' => 0,
        'y' => 0,
    ],
    'data'     => [
        'block'  => $block,
        'config' => $config,
    ] + $extra,
];
$since = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(MAX(id), 0) FROM %i', RunStore::table() ) );
$flows = [];
$ids   = [];

/** Mails the dev log holds with the check's subject. */
$mails = fn() => count( get_posts( [ 'post_type' => 'yay_mail_log', 'post_status' => 'private', 'numberposts' => -1, 'fields' => 'ids', 's' => CHECK_RETRIES_SUBJECT ] ) );
/** A started run for a new order, run once by the Worker. */
$start = function ( int $flow_id, WC_Order $order ) {
    $run_id = Runtime::dispatcher()->start_run( WorkflowStore::find( $flow_id ), StepRegistry::get( 'order_created' ), [ 'order_id' => $order->get_id() ] );
    as_unschedule_all_actions( ActionSchedulerQueue::HOOK, [ $run_id ], ActionSchedulerQueue::GROUP );
    Runtime::worker()->run( $run_id );
    return $run_id;
};
/** The pending `yaymatik_run` action of a run, or 0. */
$pending = function ( int $run_id ) {
    $found = as_get_scheduled_actions( [ 'hook' => ActionSchedulerQueue::HOOK, 'args' => [ $run_id ], 'group' => ActionSchedulerQueue::GROUP, 'status' => 'pending' ], 'ids' );
    return $found ? (int) reset( $found ) : 0;
};
/** The retry is due: its time passes and its job runs, by id (moving the date alone doesn't make Action Scheduler's job due). */
$due = function ( int $run_id ) use ( $wpdb, $pending ) {
    $action = $pending( $run_id );
    $wpdb->query( $wpdb->prepare( 'UPDATE %i SET wait_until = %s WHERE id = %d', RunStore::table(), gmdate( 'Y-m-d H:i:s', time() - 1 ), $run_id ) );
    if ( $action ) {
        ActionScheduler::runner()->process_action( $action );
    }
};
$step = fn( int $run_id, string $step_id ) => RunStepStore::find( $run_id, $step_id, 0 );

try {
    update_option( 'yaymatik_dev_mail_fail', 0 );
    $order = wc_create_order();
    $order->set_billing_email( 'check-retries@example.test' );
    $order->save();
    $ids[] = $order->get_id();

    $create = function ( string $name, int $retries ) use ( $node, &$flows ) {
        $flow    = WorkflowStore::create(
            CHECK_RETRIES_PREFIX . " {$name}",
            [
                'nodes' => [
                    $node( 'trigger', 'trigger', 'order_created', [] ),
                    $node(
                        'mail',
                        'action',
                        'send_email',
                        [
                            'to'      => 'check-retries@example.test',
                            'subject' => CHECK_RETRIES_SUBJECT,
                            'message' => 'Hello',
                        ],
                        $retries ? [ 'retries' => $retries ] : []
                    ),
                ],
                'edges' => [
                    [
                        'id'           => 'e',
                        'source'       => 'trigger',
                        'target'       => 'mail',
                        'sourceHandle' => null,
                    ],
                ],
            ]
        );
        $flows[] = is_array( $flow ) ? (int) $flow['id'] : 0;
        return is_array( $flow ) && true === WorkflowStore::activate( (int) $flow['id'] ) ? (int) $flow['id'] : 0;
    };
    $retrying = $create( 'retrying', 2 );
    $once     = $create( 'once', 0 );
    $ok( $retrying && $once, 'the workflows activate' );
    $saved = WorkflowStore::find( $retrying );
    $ok( 2 === ( $saved['graph']['nodes'][1]['data']['retries'] ?? null ), 'the count is stored beside the config and read back' );

    // 1. A mail that fails once: the run waits for a job a minute away, the job sends it.
    update_option( 'yaymatik_dev_mail_fail', 1 );
    $before = $mails();
    $run_id = $start( $retrying, $order );
    $run    = RunStore::find( $run_id );
    $row    = $step( $run_id, 'mail' );
    $action = $pending( $run_id );
    $ok( 'waiting' === $run['status'], 'the first failure leaves the run waiting' );
    $job_at = $action ? (int) \ActionScheduler::store()->get_date( (string) $action )->getTimestamp() : 0;
    $ok( $job_at && abs( $job_at - ( time() + 60 ) ) <= 10, 'one pending job about a minute away' );
    $ok( $row && 'waiting' === $row['status'] && 1 === $row['attempt'] && 'Couldn’t send the email.' === $row['error'], 'the row waits with the error, attempt 1' );
    $ok( ! empty( $run['position']['retry']['row'] ) && (int) $run['position']['retry']['row'] === $row['id'], 'the marker names the row' );
    $ok( $mails() === $before, 'no mail went out yet' );

    $due( $run_id );
    $run  = RunStore::find( $run_id );
    $again = $step( $run_id, 'mail' );
    $ok( 'completed' === $run['status'], 'the job runs the retry: the run completes' );
    $ok( $again && $again['id'] === $row['id'] && 2 === $again['attempt'] && 'completed' === $again['status'], 'the same row, attempt 2, completed' );
    $ok( $mails() === $before + 1, 'one mail' );
    $ok( ! isset( $run['position']['retry'] ), 'no marker left' );

    // 2. Every try fails: three tries, the last one fails the run.
    update_option( 'yaymatik_dev_mail_fail', 'all' );
    $run_id = $start( $retrying, $order );
    $due( $run_id );
    $mid = RunStore::find( $run_id );
    $ok( 'waiting' === $mid['status'] && 2 === $step( $run_id, 'mail' )['attempt'], 'the second failure waits again' );
    $ok( abs( strtotime( $mid['wait_until'] . ' UTC' ) - ( time() + 300 ) ) <= 10, 'five minutes this time' );
    $due( $run_id );
    $end = RunStore::find( $run_id );
    $ok( 'failed' === $end['status'] && 3 === $step( $run_id, 'mail' )['attempt'] && 'failed' === $step( $run_id, 'mail' )['status'], 'the third failure is the last: the run fails' );
    $ok( 0 === $pending( $run_id ), 'no job left' );

    // 3. No retries set: the first failure fails the run.
    $run_id = $start( $once, $order );
    $ok( 'failed' === RunStore::find( $run_id )['status'] && 0 === $pending( $run_id ), 'a step without retries fails at once' );

    // 4. Deactivate cancels the wait and its row.
    $run_id = $start( $retrying, $order );
    $ok( 'waiting' === RunStore::find( $run_id )['status'], 'a run waits for its retry' );
    WorkflowStore::deactivate( $retrying );
    \YayMatik\Workflow\Core\Runtime\Cancellation::waiting( $retrying, \YayMatik\Workflow\Core\Runtime\Cancellation::turned_off() );
    $ok( 'cancelled' === RunStore::find( $run_id )['status'] && 'cancelled' === $step( $run_id, 'mail' )['status'], 'Deactivate cancels the run and its row' );
    $due( $run_id );
    $ok( 'cancelled' === RunStore::find( $run_id )['status'], 'the job that still fires does nothing' );
} catch ( \Throwable $e ) {
    $ok( false, 'the check threw: ' . $e->getMessage() );
} finally {
    delete_option( 'yaymatik_dev_mail_fail' );
    yaymatik_check_remove_runs( $since, array_filter( $flows ), $ids );
    foreach ( array_filter( $flows ) as $flow_id ) {
        WorkflowStore::deactivate( $flow_id );
        WorkflowStore::delete( $flow_id );
    }
    foreach ( $ids as $order_id ) {
        $order = wc_get_order( $order_id );
        if ( $order ) {
            $order->delete( true );
        }
    }
    foreach ( get_posts( [ 'post_type' => 'yay_mail_log', 'post_status' => 'private', 'numberposts' => -1, 'fields' => 'ids', 's' => CHECK_RETRIES_SUBJECT ] ) as $mail_id ) {
        wp_delete_post( $mail_id, true );
    }
}
exit( $fails > 0 ? 1 : 0 );
