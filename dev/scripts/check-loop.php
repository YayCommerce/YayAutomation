<?php
/**
 * Loop actions on real orders (wp-cli), one order store per call: argument `posts` or `hpos` (for the label only; check-loop.sh moves the store).
 * Interval → Get orders → For each → note + status; a listener on the status change; the chained run limits.
 *
 * @package YayMatik
 */

use YayMatik\Workflow\Core\Runtime\Dispatcher;
use YayMatik\Workflow\Core\Runtime\IntervalJob;
use YayMatik\Workflow\Core\Runtime\Runtime;
use YayMatik\Workflow\Core\Steps\StepRegistry;
use YayMatik\Workflow\Core\Storage\RunStepStore;
use YayMatik\Workflow\Core\Storage\RunStore;
use YayMatik\Workflow\Core\Storage\WorkflowStore;
use YayMatik\Workflow\Triggers\Interval;

require_once __DIR__ . '/check-run.php';

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.GlobalVariablesOverride.Prohibited -- a dev check on a wp-env site.

const CHECK_LOOP_PREFIX = 'check-loop';
const CHECK_LOOP_TOTAL  = '8888.88';

global $wpdb;
$mode  = (string) ( $args[0] ?? '' );
$fails = 0;
$ok    = function ( $pass, string $what ) use ( &$fails, $mode ) {
    echo ( $pass ? 'PASS ' : 'FAIL ' ), "[{$mode}] ", $what, "\n";
    $fails += $pass ? 0 : 1;
};
$node  = fn( string $id, string $kind, string $block, array $config, ?string $container = null ) => [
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
    ],
] + ( $container ? [ 'parentId' => $container ] : [] );
$edge  = fn( string $source, string $target, ?string $handle = null ) => [
    'id'           => "{$source}-{$target}",
    'source'       => $source,
    'target'       => $target,
    'sourceHandle' => $handle,
];
$since = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(MAX(id), 0) FROM %i', RunStore::table() ) );
$flows = [];
$users = [];
$ids   = [];
$notes = fn( int $order_id ) => array_column( wc_get_order_notes( [ 'order_id' => $order_id ] ), 'content' );
/** Runs a queued run to its end, as the queue would. */
$work = function ( int $run_id ) {
    $status = '';
    for ( $i = 0; $i < 10; $i++ ) {
        $status = (string) Runtime::worker()->run( $run_id );
        if ( ! in_array( $status, [ 'queued', 'running' ], true ) ) {
            break;
        }
    }
    return $status;
};
$runs = fn( int $flow_id ) => array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE workflow_id = %d AND id > %d ORDER BY id', RunStore::table(), $flow_id, $since ) ) );

try {
    // Fixtures: three accounts and two guests, all processing, one total nobody else has.
    $orders = [];
    foreach ( [ 'ann', 'bao', 'cy', 'dee', 'eve' ] as $i => $name ) {
        $customer = $i < 3 ? (int) wp_insert_user(
            [
                'user_login' => "check-loop-{$name}-" . wp_rand(),
                'user_email' => "check-loop-{$name}." . wp_rand() . '@example.test',
                'user_pass'  => wp_generate_password(),
                'role'       => 'customer',
            ]
        ) : 0;
        $users[]  = $customer;
        $order    = wc_create_order( [ 'customer_id' => $customer ] );
        $order->set_billing_email( "check-loop-{$name}." . wp_rand() . '@example.test' );
        $order->set_total( CHECK_LOOP_TOTAL );
        $order->set_status( 'processing' );
        $order->save();
        $orders[ $order->get_id() ] = $order->get_billing_email();
    }
    $ids      = array_keys( $orders );
    $trigger  = ( new Interval() )->sanitize(
        [
            'unit' => 'days',
            'time' => '09:00',
        ]
    );
    $create   = function ( string $name, array $graph ) use ( &$flows ) {
        $flow    = WorkflowStore::create( CHECK_LOOP_PREFIX . " {$name}", $graph );
        $flows[] = is_array( $flow ) ? (int) $flow['id'] : 0;
        $done    = is_array( $flow ) ? WorkflowStore::activate( (int) $flow['id'] ) : null;
        return true === $done ? (int) $flow['id'] : 0;
    };
    $listener = $create(
        'listener',
        [
            'nodes' => [
                $node( 't', 'trigger', 'order_status_changed', [ 'to' => [ 'completed' ] ] ),
                $node( 'seen', 'action', 'add_order_note', [ 'note' => 'check-loop listener saw {{ order.number }}' ] ),
            ],
            'edges' => [ $edge( 't', 'seen' ) ],
        ]
    );
    $looper   = $create(
        'looper',
        [
            'nodes' => [
                $node( 'trigger', 'trigger', Interval::ID, $trigger ),
                $node(
                    'get',
                    'action',
                    'get_orders',
                    [
                        'match' => 'all',
                        'rules' => [
                            [
                                'field'     => 'order.status',
                                'operator'  => 'is',
                                'value'     => 'processing',
                                'valueType' => 'value',
                            ],
                            [
                                'field'     => 'order.total',
                                'operator'  => 'equal',
                                'value'     => CHECK_LOOP_TOTAL,
                                'valueType' => 'value',
                            ],
                        ],
                        'sort'  => 'desc',
                    ]
                ),
                $node( 'loop', 'action', 'for_each', [ 'source' => 'steps.get.orders' ] ),
                $node(
                    'note',
                    'action',
                    'add_order_note',
                    [
                        'note' => 'check-loop {{ order.number }} for {{ customer.email }}',
                        'type' => 'private',
                    ],
                    'loop'
                ),
                $node( 'status', 'action', 'change_order_status', [ 'status' => 'completed' ], 'loop' ),
            ],
            'edges' => [ $edge( 'trigger', 'get' ), $edge( 'get', 'loop' ), $edge( 'loop', 'note', 'body' ), $edge( 'note', 'status' ) ],
        ]
    );
    $ok( $listener && $looper, 'the looper and the listener activate' );
    if ( ! $listener || ! $looper ) {
        throw new RuntimeException( 'Workflows did not activate.' );
    }

    // One tick, its run, the listener's runs.
    $wpdb->query( $wpdb->prepare( 'UPDATE %i SET activated_at = activated_at - INTERVAL 2 DAY WHERE id = %d', $wpdb->prefix . 'yaymatik_workflows', $looper ) );
    do_action( IntervalJob::HOOK, $looper );
    $root_ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE workflow_id = %d AND id > %d', RunStore::table(), $looper, $since ) ) );
    $ok( 1 === count( $root_ids ), 'the tick starts one run' );
    $root = $root_ids[0] ?? 0;
    $ok( 'completed' === $work( $root ), 'the run completes' );
    Runtime::dispatcher()->flush();
    $run = RunStore::find( $root );
    $ok( 0 === strpos( (string) $run['subject'], 'interval:' ), "the run's subject is the tick (" . $run['subject'] . ')' );
    $steps = RunStepStore::for_run( $root );
    foreach ( $orders as $order_id => $email ) {
        $order = wc_get_order( $order_id );
        $ok( 'completed' === $order->get_status(), "order {$order_id} is completed" );
        $ok( in_array( "check-loop {$order->get_order_number()} for {$email}", $notes( $order_id ), true ), "order {$order_id} has its own note with its own customer" );
    }
    $rows = array_values( array_filter( $steps, fn( $row ) => 'note' === $row['step_id'] ) );
    $keys = array_unique( array_column( $rows, 'iteration' ) );
    $ok( 5 === count( $rows ) && 5 === count( $keys ), 'five note rows with distinct iterations' );
    $items = array_map( fn( $row ) => $row['input'][ RunStepStore::ITEM_KEY ] ?? '', $rows );
    sort( $items );
    $want = array_map( fn( $id ) => "order:{$id}", $ids );
    sort( $want );
    $ok( $items === $want, 'each row was written with its order' );

    // Run detail names each order.
    $admin = (int) get_users(
        [
            'role'   => 'administrator',
            'number' => 1,
            'fields' => 'ID',
        ]
    )[0];
    wp_set_current_user( $admin );
    $detail = rest_do_request( new WP_REST_Request( 'GET', "/yaymatik/v1/runs/{$root}" ) )->get_data();
    $loop   = array_values( array_filter( $detail['steps'] ?? [], fn( $row ) => 'loop' === $row['stepId'] ) )[0] ?? [];
    $labels = array_map( fn( $each ) => $each['item']['label'] ?? '', $loop['items']['list'] ?? [] );
    $wanted = array_map( fn( $id ) => 'Order #' . wc_get_order( $id )->get_order_number(), $ids );
    sort( $labels );
    sort( $wanted );
    $ok( $labels === $wanted, 'run detail lists the five orders by number: ' . implode( ', ', $labels ) );
    $ok( 0 === strpos( (string) ( $detail['subjectLabel'] ?? '' ), 'Scheduled' ), "the run's own subject is still the tick" );

    $heard = $runs( $listener );
    $kids  = array_filter( array_map( fn( $id ) => RunStore::find( $id ), $heard ), fn( $row ) => 1 === (int) $row['depth'] && (int) $row['root_run_id'] === $root );
    $ok( 5 === count( $kids ), 'the listener started five chained runs under the loop run' );
    foreach ( $heard as $listener_run ) {
        $work( $listener_run );
    }
    $heard_notes = 0;
    foreach ( $ids as $order_id ) {
        $heard_notes += count( array_filter( $notes( $order_id ), fn( $note ) => 0 === strpos( $note, 'check-loop listener saw' ) ) );
    }
    $ok( 5 === $heard_notes, 'every listener run noted its order' );
    $ok( 'active' === WorkflowStore::find( $listener )['status'], 'the listener is still active' );

    // The limits. Fixture runs are inserted as rows; a start is asked of the Dispatcher after each.
    $tr         = StepRegistry::get( 'order_status_changed' );
    $event      = fn( int $n ) => [
        'order_id' => $ids[0],
        'from'     => 'processing',
        'to'       => 'completed',
        'event'    => $n,
    ];
    $insert     = function ( int $count, int $depth, int $root_id ) use ( $listener, $wpdb ) {
        $before = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(MAX(id), 0) FROM %i', RunStore::table() ) );
        for ( $i = 0; $i < $count; $i++ ) {
            RunStore::create(
                [
                    'workflow_id'   => $listener,
                    'version_id'    => WorkflowStore::live_version_id( $listener ),
                    'trigger_id'    => 'order_status_changed',
                    'subject'       => 'order:' . ( 900000 + $i ),
                    'scope'         => [],
                    'parent_run_id' => $depth ? $root_id : 0,
                    'root_run_id'   => $root_id,
                    'depth'         => $depth,
                ]
            );
        }
        // Seeding 5,000 rows can outlast the 60 s window: stamp them inside it, so the counts don't depend on speed.
        $wpdb->query( $wpdb->prepare( 'UPDATE %i SET started_at = %s WHERE workflow_id = %d AND id > %d', RunStore::table(), gmdate( 'Y-m-d H:i:s', time() - 10 ), $listener, $before ) );
    };
    $wipe       = function ( int $mark ) use ( $listener, $wpdb ) {
        $stale = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE workflow_id = %d AND id > %d', RunStore::table(), $listener, $mark ) ) );
        foreach ( $stale as $run_id ) {
            as_unschedule_all_actions( YayMatik\Workflow\Core\Runtime\ActionSchedulerQueue::HOOK, [ $run_id ], YayMatik\Workflow\Core\Runtime\ActionSchedulerQueue::GROUP );
        }
        if ( $stale ) {
            RunStore::delete_with_steps( $stale );
        }
    };
    $dispatcher = Runtime::dispatcher();
    $mark       = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(MAX(id), 0) FROM %i', RunStore::table() ) );

    $insert( 1010, 1, $root );
    $started = $dispatcher->start_run( WorkflowStore::find( $listener ), $tr, $event( 1 ), RunStore::find( $root ) );
    $ok( $started > 0 && 'active' === WorkflowStore::find( $listener )['status'], '1,010 chained runs of a workflow: the next one starts and the workflow stays active' );
    $dispatcher->flush();
    $wipe( $mark );

    $insert( Dispatcher::CHAINED_CEILING, 1, 0 );
    $refused = $dispatcher->start_run( WorkflowStore::find( $listener ), $tr, $event( 2 ), RunStore::find( $root ) );
    $dispatcher->flush();
    $ok( 0 === $refused && 'active' === WorkflowStore::find( $listener )['status'], '5,000 chained runs from many roots: the next one is refused and the workflow stays active' );
    $ok( false !== strpos( (string) RunStore::find( $root )['error'], 'were not started: chained run limit' ) && 'completed' === RunStore::find( $root )['status'], 'the root run has the note, and its status is still completed' );
    $wipe( $mark );

    $insert( Dispatcher::CEILING + 10, 0, 0 );
    $paused = $dispatcher->start_run( WorkflowStore::find( $listener ), $tr, $event( 3 ) );
    $ok( 0 === $paused && 'inactive' === WorkflowStore::find( $listener )['status'], '1,010 direct runs: the next is refused and the workflow is turned off, as in 1.0' );
    $wipe( $mark );
} catch ( Throwable $e ) {
    $ok( false, 'a step threw: ' . $e->getMessage() );
} finally {
    $left = yaymatik_check_remove_runs( $since, $flows ? array_filter( $flows ) : [], $ids );
    foreach ( $flows as $flow_id ) {
        if ( $flow_id ) {
            WorkflowStore::deactivate( $flow_id );
            WorkflowStore::delete( $flow_id );
            as_unschedule_all_actions( IntervalJob::HOOK, [ $flow_id ], 'yaymatik' );
        }
    }
    foreach ( $ids as $order_id ) {
        $order = wc_get_order( $order_id );
        if ( $order ) {
            $order->delete( true );
        }
    }
    require_once ABSPATH . 'wp-admin/includes/user.php';
    foreach ( array_filter( $users ) as $user_id ) {
        wp_delete_user( $user_id );
    }
}
exit( $fails > 0 ? 1 : 0 );
