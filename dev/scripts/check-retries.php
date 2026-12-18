<?php
/**
 * Retries on the real Action Scheduler (wp-cli): a Send email that fails for a passing reason waits for a backoff job,
 * the job runs, the same row tries again. check-retries.sh runs it on wp-env, where the dev mail log can be told to fail mails.
 * Prints PASS / FAIL lines.
 *
 * @package YayMatik
 */

use YayMatik\Workflow\Core\Coupon\WcCouponWriter;
use YayMatik\Workflow\Core\Data\Ref;
use YayMatik\Workflow\Core\Data\RefResolver;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Runtime\ActionSchedulerQueue;
use YayMatik\Workflow\Core\Runtime\Runtime;
use YayMatik\Workflow\Core\Steps\StepRegistry;
use YayMatik\Workflow\Core\Storage\RunStepStore;
use YayMatik\Workflow\Core\Storage\RunStore;
use YayMatik\Workflow\Core\Storage\WorkflowStore;

require_once __DIR__ . '/check-run.php';

// phpcs:disable WordPress.DB.SlowDBQuery, WordPress.DB.DirectDatabaseQuery, WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.GlobalVariablesOverride.Prohibited -- a dev check on a wp-env site.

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
$mails = fn() => count(
    get_posts(
        [
            'post_type'   => 'yay_mail_log',
            'post_status' => 'private',
            'numberposts' => -1,
            'fields'      => 'ids',
            's'           => CHECK_RETRIES_SUBJECT,
        ]
    )
);
/** A started run for a new order, run once by the Worker. */
$start = function ( int $flow_id, WC_Order $order ) {
    $run_id = Runtime::dispatcher()->start_run( WorkflowStore::find( $flow_id ), StepRegistry::get( 'order_created' ), [ 'order_id' => $order->get_id() ] );
    as_unschedule_all_actions( ActionSchedulerQueue::HOOK, [ $run_id ], ActionSchedulerQueue::GROUP );
    Runtime::worker()->run( $run_id );
    return $run_id;
};
/** The pending `yaymatik_run` action of a run, or 0. */
$pending = function ( int $run_id ) {
    $found = as_get_scheduled_actions(
        [
            'hook'   => ActionSchedulerQueue::HOOK,
            'args'   => [ $run_id ],
            'group'  => ActionSchedulerQueue::GROUP,
            'status' => 'pending',
        ],
        'ids'
    );
    return $found ? (int) reset( $found ) : 0;
};
/** The retry is due: its time passes and its job runs, by id (moving the date alone doesn't make Action Scheduler's job due). */
$due  = function ( int $run_id ) use ( $wpdb, $pending ) {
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

    $create   = function ( string $name, int $retries ) use ( $node, &$flows ) {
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
    $run   = RunStore::find( $run_id );
    $again = $step( $run_id, 'mail' );
    $ok( 'completed' === $run['status'], 'the job runs the retry: the run completes' );
    $ok( $again && $again['id'] === $row['id'] && 2 === $again['attempt'] && 'completed' === $again['status'], 'the same row, attempt 2, completed' );
    $ok( $mails() === $before + 1, 'one mail' );
    $ok( ! isset( $run['position']['retry'] ), 'no marker left' );
    $ok( 'sent' === ( $again['output']['delivery']['status'] ?? '' ) && 'check-retries@example.test' === ( $again['output']['to'] ?? '' ), 'the row carries the sent mark and its recipient' );

    // 1b. A second try of a step whose mail went sends nothing; with no mark it sends.
    $mail   = StepRegistry::get( 'send_email' );
    $config = $mail->sanitize(
        [
            'to'      => 'check-retries@example.test',
            'subject' => CHECK_RETRIES_SUBJECT,
            'message' => 'Hello',
        ]
    );
    $scope  = function ( ?array $reopened, string $key, string $path = '' ) use ( $order ) {
        $scope = new Scope( [ 'trigger' => [ 'order' => new Ref( 'order', $order->get_id() ) ] ], new RefResolver( [ 'order' => fn() => wc_get_order( $order->get_id() ) ] ) );
        $scope->set_current_step( 987654, 'effect', $key, $path, $reopened );
        return $scope;
    };
    $before = $mails();
    $mail->run( $scope( $again['output'], $again['id'] . '.1' ), $config );
    $ok( $mails() === $before, 'a second try after a sent mark sends no second mail' );
    $mail->run( $scope( [], $again['id'] . '.1' ), $config );
    $ok( $mails() === $before + 1, 'a second try with no mark sends it' );

    // 1c. Coupon and note: a second try finds what the first saved, by the step key.
    $coupons = fn( string $key ) => get_posts(
        [
            'post_type'   => 'shop_coupon',
            'post_status' => 'any',
            'numberposts' => -1,
            'fields'      => 'ids',
            'meta_key'    => WcCouponWriter::META_KEY,
            'meta_value'  => $key,
        ]
    );
    $coupon  = StepRegistry::get( 'generate_coupon' );
    $cfg     = $coupon->sanitize( [ 'limit_to_customer' => false ] );
    $first   = $coupon->run( $scope( null, '987654.1' ), $cfg );
    $second  = $coupon->run( $scope( [], '987654.1' ), $cfg );
    $ok( $first->is_ok() && $second->is_ok() && $first->outputs() === $second->outputs() && 1 === count( $coupons( '987654.1' ) ), 'a coupon’s second try returns the first’s, and there is one' );
    $coupon->run( $scope( [], '987654.2', '2' ), $cfg );
    $ok( 1 === count( $coupons( '987654.2' ) ), 'in a loop a row with no coupon of its own makes one' );
    $old   = ( new WcCouponWriter() )->create(
        [
            'code'           => 'CHECKRETRIES1',
            'discount_type'  => 'percent',
            'amount'         => 5.0,
            'free_shipping'  => false,
            'expires'        => null,
            'minimum_amount' => null,
            'individual_use' => false,
            'email'          => '',
            'run_id'         => 987654,
            'node_id'        => 'old',
            'step_key'       => '',
            'description'    => 'check',
        ]
    );
    $found = ( new WcCouponWriter() )->find( '987654.9', 987654, 'old', false );
    $loop  = ( new WcCouponWriter() )->find( '987654.9', 987654, 'old', true );
    $ok( $old && $found && 'checkretries1' === strtolower( $found['code'] ) && null === $loop, 'a 1.0 coupon (no key) is found by run + node outside a loop, never in one' );

    $note_cfg = StepRegistry::get( 'add_order_note' )->sanitize( [ 'note' => 'check-retries note' ] );
    $notes    = fn( string $key ) => get_comments(
        [
            'post_id'    => $order->get_id(),
            'type'       => 'order_note',
            'fields'     => 'ids',
            'meta_key'   => '_yaymatik_step_key',
            'meta_value' => $key,
        ]
    );
    StepRegistry::get( 'add_order_note' )->run( $scope( null, '987654.3' ), $note_cfg );
    StepRegistry::get( 'add_order_note' )->run( $scope( [], '987654.3' ), $note_cfg );
    remove_filter( 'comments_clauses', [ 'WC_Comments', 'exclude_order_comments' ], 10 );
    $saved_notes = count( $notes( '987654.3' ) );
    add_filter( 'comments_clauses', [ 'WC_Comments', 'exclude_order_comments' ], 10, 1 );
    $ok( 1 === $saved_notes, 'a note’s second try adds none: one note with the step key' );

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

    // 5. Replay: a failed run goes on from its failed step, on the same row; a mail that went is not sent again.
    update_option( 'yaymatik_dev_mail_fail', 'all' );
    $run_id = $start( $once, $order );
    $failed = $step( $run_id, 'mail' );
    $ok( 'failed' === RunStore::find( $run_id )['status'] && $failed && 'failed' === $failed['status'], 'a run whose mail fails is failed' );
    $before = $mails();
    update_option( 'yaymatik_dev_mail_fail', 0 );
    $replay = Runtime::replay();
    $ok( null === $replay->run( RunStore::find( $run_id ) ), 'Replay accepts it' );
    $ok( null !== $replay->run( RunStore::find( $run_id ) ), 'a second click is refused' );
    $queued = RunStore::find( $run_id );
    $ok( 'queued' === $queued['status'] && null === $queued['error'] && null === $queued['finished_at'] && ! empty( $queued['position']['retry']['replay'] ), 'queued, error and finish time cleared, marker saved' );
    $job = $pending( $run_id );
    $ok( (bool) $job, 'one job is queued' );
    ActionScheduler::runner()->process_action( $job );
    $after = $step( $run_id, 'mail' );
    $ok( 'completed' === RunStore::find( $run_id )['status'] && $after['id'] === $failed['id'] && 'completed' === $after['status'] && 1 === $after['attempt'], 'the job runs it: the same row, attempt 1, completed' );
    $ok( $mails() === $before + 1, 'one mail' );

    // 5b. Crash after the mail: the row is cut off with its mark; a replay sends nothing.
    $wpdb->update(
        RunStepStore::table(),
        [
            'status' => 'failed',
            'error'  => 'Interrupted.',
        ],
        [ 'id' => $after['id'] ]
    );
    $wpdb->update(
        RunStore::table(),
        [
            'status'   => 'failed',
            'error'    => 'Interrupted.',
            'position' => wp_json_encode( [ 'queue' => [ 'mail' ] ] ),
        ],
        [ 'id' => $run_id ]
    );
    $before = $mails();
    $ok( null === $replay->run( RunStore::find( $run_id ) ), 'an interrupted run can be replayed' );
    ActionScheduler::runner()->process_action( $pending( $run_id ) );
    $ok( 'completed' === RunStore::find( $run_id )['status'] && $mails() === $before, 'no second mail: the row’s sent mark says it went' );

    // 5c. Replay inside For each: item 2’s mail fails; the replay goes on in item 2 and doesn’t mail item 1 again.
    $product = new WC_Product_Simple();
    $product->set_name( 'check-retries product' );
    $product->set_regular_price( '5' );
    $product->save();
    $ids[]    = $product->get_id();
    $loop_ord = wc_create_order();
    foreach ( [ 1, 2, 3 ] as $unused ) {
        $loop_ord->add_product( $product, 1 );
    }
    $loop_ord->save();
    $ids[]   = $loop_ord->get_id();
    $loop    = WorkflowStore::create(
        CHECK_RETRIES_PREFIX . ' loop',
        [
            'nodes' => [
                $node( 'trigger', 'trigger', 'order_created', [] ),
                $node( 'each', 'action', 'for_each', [ 'source' => 'order.items' ] ),
                $node(
                    'mail',
                    'action',
                    'send_email',
                    [
                        'to'      => 'check-retries@example.test',
                        'subject' => CHECK_RETRIES_SUBJECT,
                        'message' => 'Hello',
                    ],
                    []
                ) + [ 'parentId' => 'each' ],
            ],
            'edges' => [
                [
                    'id'           => 'e1',
                    'source'       => 'trigger',
                    'target'       => 'each',
                    'sourceHandle' => null,
                ],
                [
                    'id'           => 'e2',
                    'source'       => 'each',
                    'target'       => 'mail',
                    'sourceHandle' => 'body',
                ],
            ],
        ]
    );
    $flows[] = is_array( $loop ) ? (int) $loop['id'] : 0;
    $ok( is_array( $loop ) && true === WorkflowStore::activate( (int) $loop['id'] ), 'the For each workflow activates' );
    $before = $mails();
    update_option( 'yaymatik_dev_mail_skip', 1 );
    update_option( 'yaymatik_dev_mail_fail', 'all' );
    $run_id = $start( (int) $loop['id'], $loop_ord );
    $ok( 'failed' === RunStore::find( $run_id )['status'] && $mails() === $before + 1, 'item 1 is mailed, item 2’s mail fails and fails the run' );
    update_option( 'yaymatik_dev_mail_fail', 0 );
    $ok( null === $replay->run( RunStore::find( $run_id ) ), 'the For each run can be replayed' );
    ActionScheduler::runner()->process_action( $pending( $run_id ) );
    $ok( 'completed' === RunStore::find( $run_id )['status'], 'the replay completes the run' );
    $ok( $mails() === $before + 3, 'three mails in all: items 2 and 3 after the failure, item 1 only once' );

    // 5d. The REST route: detail says whether it can replay; POST queues once; an off workflow is refused with its reason.
    wp_set_current_user( 1 );
    $rest = function ( string $method, string $path ) {
        $response = rest_do_request( new WP_REST_Request( $method, '/yaymatik/v1/' . $path ) );
        return [ $response->get_status(), $response->get_data() ];
    };
    update_option( 'yaymatik_dev_mail_fail', 'all' );
    $run_id = $start( $once, $order );
    update_option( 'yaymatik_dev_mail_fail', 0 );
    list( , $detail ) = $rest( 'GET', "runs/{$run_id}" );
    $ok( true === $detail['canReplay'] && null === $detail['replayBlocked'], 'run detail says a failed run can be replayed' );
    list( $code, $detail ) = $rest( 'POST', "runs/{$run_id}/replay" );
    $ok( 200 === $code && 'queued' === $detail['status'] && false === $detail['canReplay'], 'POST replay answers with the queued run' );
    list( $code, $refused ) = $rest( 'POST', "runs/{$run_id}/replay" );
    $ok( 409 === $code && 'yaymatik_replay_refused' === ( $refused['code'] ?? '' ), 'a second POST is refused with 409' );
    ActionScheduler::runner()->process_action( $pending( $run_id ) );
    update_option( 'yaymatik_dev_mail_fail', 'all' );
    $run_id = $start( $once, $order );
    update_option( 'yaymatik_dev_mail_fail', 0 );
    WorkflowStore::deactivate( $once );
    list( , $detail ) = $rest( 'GET', "runs/{$run_id}" );
    $ok( false === $detail['canReplay'] && 'Turn the workflow on to run this again.' === $detail['replayBlocked'], 'a workflow that is off blocks it, with the reason' );
    list( $code ) = $rest( 'POST', "runs/{$run_id}/replay" );
    $ok( 409 === $code && 'failed' === RunStore::find( $run_id )['status'], 'and the POST changes nothing' );
    // 6. A failed run starts the alert workflow once; a replay that fails again starts it again; the alert's own run starts none.
    $alert_flow = WorkflowStore::create(
        CHECK_RETRIES_PREFIX . ' alert',
        [
            'nodes' => [
                $node( 'trigger', 'trigger', 'run_failed', [] ),
                $node(
                    'mail',
                    'action',
                    'send_email',
                    [
                        'to'      => 'check-retries@example.test',
                        'subject' => CHECK_RETRIES_SUBJECT . ' alert',
                        'message' => 'A run failed',
                    ]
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
    $flows[]    = is_array( $alert_flow ) ? (int) $alert_flow['id'] : 0;
    $alert_id   = is_array( $alert_flow ) && true === WorkflowStore::activate( (int) $alert_flow['id'] ) ? (int) $alert_flow['id'] : 0;
    $failing    = $create( 'failing', 0 );
    // The alerts of one failed run: another active Run failed workflow makes the Dispatcher listen from the start, so the failures of the sections above are collected until a flush.
    $alert_runs = fn( int $failed ) => $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE workflow_id = %d AND subject = %s ORDER BY id', RunStore::table(), $alert_id, 'run:' . $failed ), ARRAY_A );
    $ok( $alert_id && $failing, 'the alert and the failing workflow activate' );
    Runtime::dispatcher()->flush();
    update_option( 'yaymatik_dev_mail_fail', 'all' );
    $failed_id = $start( $failing, $order );
    update_option( 'yaymatik_dev_mail_fail', 0 );
    Runtime::dispatcher()->flush();
    $alerts = $alert_runs( $failed_id );
    $ok( 'failed' === RunStore::find( $failed_id )['status'], 'the run failed' );
    $ok( 1 === count( $alerts ), 'one alert run was started' );
    $alert = $alerts ? end( $alerts ) : null;
    $ok( $alert && 'run:' . $failed_id === $alert['subject'], 'its subject is run:<id> of the failed run' );
    if ( $alert ) {
        ActionScheduler::runner()->process_action( $pending( (int) $alert['id'] ) );
    }
    $alert = $alert ? RunStore::find( (int) $alert['id'] ) : null;
    $ok( $alert && 'completed' === $alert['status'], 'the alert run completes and sends its mail' );
    $ok( $alert && false !== strpos( (string) wp_json_encode( $alert['scope']['trigger'] ?? [] ), 'check-retries failing' ), 'its trigger facts name the failed workflow' );
    $ok( $alert && false === strpos( (string) wp_json_encode( $alert['scope']['trigger'] ?? [] ), '@' ), 'and hold no address' );

    update_option( 'yaymatik_dev_mail_fail', 'all' );
    list( $code ) = $rest( 'POST', "runs/{$failed_id}/replay" );
    ActionScheduler::runner()->process_action( $pending( $failed_id ) );
    update_option( 'yaymatik_dev_mail_fail', 0 );
    Runtime::dispatcher()->flush();
    $ok( 200 === $code && 'failed' === RunStore::find( $failed_id )['status'], 'the replay fails again' );
    $ok( 2 === count( $alert_runs( $failed_id ) ), 'and starts a second alert run' );
    // 7. A customer note whose mail crashes: the note is kept with its key, the run fails, a replay adds no second note and no second mail.
    $note_flow = WorkflowStore::create(
        CHECK_RETRIES_PREFIX . ' note',
        [
            'nodes' => [
                $node( 'trigger', 'trigger', 'order_created', [] ),
                $node(
                    'note',
                    'action',
                    'add_order_note',
                    [
                        'type' => 'customer',
                        'note' => 'check-retries customer note',
                    ]
                ),
            ],
            'edges' => [
                [
                    'id'           => 'e',
                    'source'       => 'trigger',
                    'target'       => 'note',
                    'sourceHandle' => null,
                ],
            ],
        ]
    );
    $flows[]   = is_array( $note_flow ) ? (int) $note_flow['id'] : 0;
    $note_id   = is_array( $note_flow ) && true === WorkflowStore::activate( (int) $note_flow['id'] ) ? (int) $note_flow['id'] : 0;
    $ok( (bool) $note_id, 'the customer note workflow activates' );
    $customer_mails = 0;
    $crash          = true;
    $hook           = function () use ( &$customer_mails, &$crash ) {
        ++$customer_mails;
        if ( $crash ) {
            throw new \RuntimeException( 'The customer note mail crashed.' );
        }
    };
    add_action( 'woocommerce_new_customer_note', $hook );
    $keyed_notes = function () use ( $order ) {
        remove_filter( 'comments_clauses', [ 'WC_Comments', 'exclude_order_comments' ], 10 );
        try {
            return get_comments(
                [
                    'post_id'  => $order->get_id(),
                    'type'     => 'order_note',
                    'search'   => 'check-retries customer note',
                    'meta_key' => '_yaymatik_step_key',
                ]
            ); // phpcs:ignore WordPress.DB.SlowDBQuery
        } finally {
            add_filter( 'comments_clauses', [ 'WC_Comments', 'exclude_order_comments' ], 10, 1 );
        }
    };
    $note_run    = $start( $note_id, $order );
    $kept        = $keyed_notes();
    $ok( 'failed' === RunStore::find( $note_run )['status'] && 1 === $customer_mails, 'the mail crash fails the run after one customer mail' );
    $ok( 1 === count( $kept ) && '' !== (string) get_comment_meta( (int) $kept[0]->comment_ID, '_yaymatik_step_key', true ), 'one note is kept, with the step key' );
    $crash        = false;
    list( $code ) = $rest( 'POST', "runs/{$note_run}/replay" );
    ActionScheduler::runner()->process_action( $pending( $note_run ) );
    $ok( 200 === $code && 'completed' === RunStore::find( $note_run )['status'], 'the replay completes the run' );
    $ok( 1 === count( $keyed_notes() ) && 1 === $customer_mails, 'still one note and no second customer mail' );
    remove_action( 'woocommerce_new_customer_note', $hook );
    wp_set_current_user( 0 );
} catch ( \Throwable $e ) {
    $ok( false, 'the check threw: ' . $e->getMessage() );
} finally {
    delete_option( 'yaymatik_dev_mail_fail' );
    delete_option( 'yaymatik_dev_mail_skip' );
    foreach ( get_posts(
        [
            'post_type'   => 'shop_coupon',
            'post_status' => 'any',
            'numberposts' => -1,
            'fields'      => 'ids',
            'meta_key'    => WcCouponWriter::META_RUN,
            'meta_value'  => 987654,
        ]
    ) as $coupon_id ) { // phpcs:ignore WordPress.DB.SlowDBQuery
        wp_delete_post( $coupon_id, true );
    }
    foreach ( get_posts(
        [
            'post_type'   => 'shop_coupon',
            'post_status' => 'any',
            'numberposts' => -1,
            'fields'      => 'ids',
            'meta_key'    => WcCouponWriter::META_KEY,
            'meta_value'  => '987654.2',
        ]
    ) as $coupon_id ) { // phpcs:ignore WordPress.DB.SlowDBQuery
        wp_delete_post( $coupon_id, true );
    }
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
    foreach ( get_posts(
        [
            'post_type'   => 'yay_mail_log',
            'post_status' => 'private',
            'numberposts' => -1,
            'fields'      => 'ids',
            's'           => CHECK_RETRIES_SUBJECT,
        ]
    ) as $mail_id ) {
        wp_delete_post( $mail_id, true );
    }
}
exit( $fails > 0 ? 1 : 0 );
