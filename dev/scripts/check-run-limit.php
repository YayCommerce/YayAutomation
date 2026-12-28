<?php
/**
 * Run limit (wp-cli): real orders over the limit, the refusal counter, PATCH through REST, the sliding windows,
 * EXPLAIN on the runs index, an Interval tick over the limit. check-run-limit.sh runs it. Prints PASS / FAIL lines.
 *
 * @package YayMatik
 */

use YayMatik\Workflow\Core\Runtime\ActionSchedulerQueue;
use YayMatik\Workflow\Core\Runtime\IntervalJob;
use YayMatik\Workflow\Core\Runtime\RefusedStarts;
use YayMatik\Workflow\Core\Runtime\Runtime;
use YayMatik\Workflow\Core\Steps\StepRegistry;
use YayMatik\Workflow\Core\Storage\RunStore;
use YayMatik\Workflow\Core\Storage\Schema;
use YayMatik\Workflow\Core\Storage\WorkflowStore;
use YayMatik\Workflow\Triggers\Interval;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery, WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.GlobalVariablesOverride.Prohibited -- a dev check on a wp-env site.

const CHECK_RUN_LIMIT = 'check-run-limit';

global $wpdb;
wp_set_current_user( 1 );
$fails    = 0;
$ok       = function ( $pass, string $what ) use ( &$fails ) {
    echo ( $pass ? 'PASS ' : 'FAIL ' ), $what, "\n";
    $fails += $pass ? 0 : 1;
};
$node     = fn( string $id, string $kind, string $block, array $config ) => [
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
];
$flows    = [];
$flow     = function ( string $name, array $trigger, array $config = [] ) use ( $node, &$flows ) {
    $created = WorkflowStore::create(
        CHECK_RUN_LIMIT . ' ' . $name,
        [
            'nodes' => [
                $node( 'trigger', 'trigger', $trigger[0], $config ),
                $node(
                    'wait',
                    'action',
                    'wait',
                    [
                        'delay' => [
                            'value' => 1,
                            'unit'  => 'days',
                        ],
                    ]
                ),
            ],
            'edges' => [
                [
                    'id'           => 'e1',
                    'source'       => 'trigger',
                    'target'       => 'wait',
                    'sourceHandle' => null,
                ],
            ],
        ]
    );
    $id      = (int) $created['id'];
    $flows[] = $id;
    $done    = WorkflowStore::activate( $id );
    return true === $done ? $id : 0;
};
$rest     = function ( string $method, string $path, array $body = [] ) {
    $request = new WP_REST_Request( $method, '/yaymatik/v1' . $path );
    if ( $body ) {
        $request->set_header( 'content-type', 'application/json' );
        $request->set_body( wp_json_encode( $body ) );
    }
    return rest_do_request( $request );
};
$limit    = fn( $hour, $day ) => [
    'settings' => [
        'runLimit' => [
            'perHour' => $hour,
            'perDay'  => $day,
        ],
    ],
];
$runs     = fn( int $id ) => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE workflow_id = %d AND status <> %s', RunStore::table(), $id, RunStore::STATUS_SKIPPED ) );
$raw      = fn( int $id ) => (string) $wpdb->get_var( $wpdb->prepare( 'SELECT settings FROM %i WHERE id = %d', $wpdb->prefix . 'yaymatik_workflows', $id ) );
$versions = fn( int $id ) => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE workflow_id = %d', $wpdb->prefix . 'yaymatik_workflow_versions', $id ) );
$order    = function () use ( &$orders ) {
    $order = wc_create_order();
    $order->set_billing_email( CHECK_RUN_LIMIT . '@example.test' );
    $order->save();
    $orders[] = $order->get_id();
    return $order->get_id();
};
$orders   = [];
$dispatch = function ( array $order_ids ) {
    $trigger = StepRegistry::get( 'order_created' );
    foreach ( $order_ids as $order_id ) {
        Runtime::dispatcher()->collect( $trigger, [ 'order_id' => $order_id ] );
    }
    Runtime::dispatcher()->flush();
};

try {
    $ok( 'settings' === $wpdb->get_row( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $wpdb->prefix . 'yaymatik_workflows', 'settings' ), ARRAY_A )['Field'], 'the workflows table has the settings column' );
    $ok( '21' === get_option( 'yaymatik_db_version' ), 'yaymatik_db_version is 21 (' . get_option( 'yaymatik_db_version' ) . ')' );

    echo "--- PATCH through REST\n";
    $id = $flow( 'rest', [ 'order_created' ] );
    $ok( $id > 0, 'a workflow on Order created is active' );
    $before = $rest( 'GET', "/workflows/{$id}" )->get_data();
    $ok(
        [
            'runLimit'      => [
                'perHour' => null,
                'perDay'  => null,
            ],
            'replaces'      => [],
            'transactional' => false,
            'template'      => null,
        ] === $before['settings'],
        'a new workflow reads settings with no limit, typed'
    );
    $ok( false === strpos( (string) wp_json_encode( $before ), '"settings":[]' ), 'no empty array encodes as [] in the response' );
    $ok( 0 === $before['refusedRuns'] && null === $before['lastRefusedAt'], 'it carries refusedRuns 0 and lastRefusedAt null' );

    $count = $versions( $id );
    $saved = $rest( 'PATCH', "/workflows/{$id}", $limit( 100, 500 ) );
    $data  = $saved->get_data();
    $ok( 200 === $saved->get_status() && 100 === $data['settings']['runLimit']['perHour'] && 500 === $data['settings']['runLimit']['perDay'], 'PATCH saves a run limit and answers with it' );
    $ok( null === $data['draft'] && $versions( $id ) === $count, 'on an active workflow: no draft, no new version' );
    $ok( 'active' === $data['status'], 'the workflow stays active' );

    $stamp = $wpdb->get_var( $wpdb->prepare( 'SELECT updated_at FROM %i WHERE id = %d', $wpdb->prefix . 'yaymatik_workflows', $id ) );
    $wpdb->query( $wpdb->prepare( 'UPDATE %i SET settings = %s WHERE id = %d', $wpdb->prefix . 'yaymatik_workflows', '{"runLimit":{"perHour":100,"perDay":500},"keepMe":{"deep":[1],"empty":{}}}', $id ) );
    $rest( 'PATCH', "/workflows/{$id}", $limit( 100, 500 ) );
    $ok( false !== strpos( $raw( $id ), '"empty":{}' ), 'saving equal values writes nothing' );
    $rest( 'PATCH', "/workflows/{$id}", $limit( 7, null ) );
    $ok( false !== strpos( $raw( $id ), '"keepMe":{"deep":[1],"empty":{}}' ) && false !== strpos( $raw( $id ), '"perHour":7' ), 'saving runLimit keeps the keys the column holds' );
    $ok( $stamp === $wpdb->get_var( $wpdb->prepare( 'SELECT updated_at FROM %i WHERE id = %d', $wpdb->prefix . 'yaymatik_workflows', $id ) ), 'and does not move updated_at' );

    foreach ( [
        'zero'         => $limit( 0, null ),
        'over the max' => $limit( 100001, null ),
        'a string'     => $limit( '5', null ),
        'a float'      => $limit( null, 2.5 ),
    ] as $what => $body ) {
        $bad = $rest( 'PATCH', "/workflows/{$id}", $body );
        $ok( 400 === $bad->get_status() && 0 === strpos( (string) ( $bad->get_data()['data']['field'] ?? '' ), 'settings.runLimit.' ), "{$what}: 400 naming the field" );
    }
    $ok( false !== strpos( $raw( $id ), '"perHour":7' ), 'a refused save changes nothing, nothing is clamped' );

    $rest( 'PATCH', "/workflows/{$id}", [ 'name' => CHECK_RUN_LIMIT . ' renamed' ] );
    $after = $rest( 'GET', "/workflows/{$id}" )->get_data();
    $ok( 7 === $after['settings']['runLimit']['perHour'] && false !== strpos( $raw( $id ), 'keepMe' ), 'a PATCH with only the name leaves settings alone' );
    $rest( 'PATCH', "/workflows/{$id}", [ 'graph' => $after['graph'] ] );
    $ok( false !== strpos( $raw( $id ), 'keepMe' ), 'a PATCH with only the graph leaves settings alone' );

    $wpdb->query( $wpdb->prepare( 'UPDATE %i SET settings = %s WHERE id = %d', $wpdb->prefix . 'yaymatik_workflows', '{"runLimit":', $id ) );
    $broken = $rest( 'GET', "/workflows/{$id}" )->get_data();
    $ok(
        [
            'runLimit'      => [
                'perHour' => null,
                'perDay'  => null,
            ],
            'replaces'      => [],
            'transactional' => false,
            'template'      => null,
        ] === $broken['settings'],
        'broken JSON reads as no limit'
    );

    $draft = $flow( 'never', [ 'order_created' ] );
    WorkflowStore::deactivate( $draft );
    $off = $rest( 'PATCH', "/workflows/{$draft}", $limit( 3, null ) )->get_data();
    $ok( 3 === $off['settings']['runLimit']['perHour'], 'an inactive workflow takes a limit too' );

    echo "--- real orders over the limit\n";
    $id = $flow( 'orders', [ 'order_created' ] );
    $rest( 'PATCH', "/workflows/{$id}", $limit( 2, null ) );
    $first = [ $order(), $order(), $order() ];
    $dispatch( $first );
    $ok( 2 === $runs( $id ), 'three orders, a limit of 2 per hour: two runs started (' . $runs( $id ) . ')' );
    $ok( WorkflowStore::is_active( $id ), 'the workflow is still active' );
    $info = $rest( 'GET', "/workflows/{$id}" )->get_data();
    $ok( 1 === $info['refusedRuns'] && ! empty( $info['lastRefusedAt'] ), 'one refusal counted, with its time (' . $info['refusedRuns'] . ')' );

    $dispatch( [ $order(), $order() ] );
    $info = $rest( 'GET', "/workflows/{$id}" )->get_data();
    $ok( 3 === $info['refusedRuns'] && 2 === $runs( $id ), 'two flushes add up in the counter (' . $info['refusedRuns'] . ')' );

    $rest( 'PATCH', "/workflows/{$id}", $limit( 4, null ) );
    $info = $rest( 'GET', "/workflows/{$id}" )->get_data();
    $ok( 3 === $info['refusedRuns'], 'changing the limit does not reset the counter' );
    $dispatch( [ $order() ] );
    $ok( 3 === $runs( $id ), 'a limit changed between two flushes applies to the next one (' . $runs( $id ) . ')' );
    $dispatch( [ $first[2] ] );
    $ok( 3 === $runs( $id ), 'an order refused over the limit does not start the workflow again, also when room is left' );

    // Before the next workflow: every Order created workflow sees every new order.
    $flash  = $rest( 'GET', '/workflows' )->get_data();
    $listed = array_values( array_filter( $flash, fn( $one ) => (int) $one['id'] === $id ) );
    $ok( $listed && 3 === $listed[0]['refusedRuns'] && 4 === $listed[0]['settings']['runLimit']['perHour'], 'the list carries the settings and the refusals too' );

    $day = $flow( 'day', [ 'order_created' ] );
    $rest( 'PATCH', "/workflows/{$day}", $limit( 50, 1 ) );
    $dispatch( [ $order(), $order() ] );
    $ok( 1 === $runs( $day ), 'a daily limit of 1 refuses the second order' );

    echo "--- the sliding windows\n";
    $win = $flow( 'window', [ 'order_created' ] );
    $rest( 'PATCH', "/workflows/{$win}", $limit( 1, null ) );
    $old     = RunStore::create(
        [
            'workflow_id' => $win,
            'version_id'  => WorkflowStore::live_version_id( $win ),
            'subject'     => 'order:1',
        ]
    );
    $age     = fn( int $run, int $minutes ) => $wpdb->query( $wpdb->prepare( 'UPDATE %i SET started_at = %s, status = %s WHERE id = %d', RunStore::table(), gmdate( 'Y-m-d H:i:s', time() - $minutes * 60 ), 'completed', $run ) );
    $trigger = StepRegistry::get( 'order_created' );
    $age( $old, 59 );
    $one = $order();
    $ok( 0 === Runtime::dispatcher()->start_run( WorkflowStore::find( $win ), $trigger, [ 'order_id' => $one ] ), 'a run 59 minutes old counts' );
    $age( $old, 61 );
    // A flush ends the request's counts; without it the 59-minute read would stand for a minute.
    Runtime::dispatcher()->flush();
    $ok( Runtime::dispatcher()->start_run( WorkflowStore::find( $win ), $trigger, [ 'order_id' => $one ] ) > 0, 'a run 61 minutes old does not' );
    $rest( 'PATCH', "/workflows/{$win}", $limit( null, 1 ) );
    $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE workflow_id = %d', RunStore::table(), $win ) );
    $old = RunStore::create(
        [
            'workflow_id' => $win,
            'version_id'  => WorkflowStore::live_version_id( $win ),
            'subject'     => 'order:1',
        ]
    );
    $age( $old, 23 * 60 );
    $ok( 1 === RunStore::started_since( $win, 86400, 5 ) && 0 === RunStore::started_since( $win, 3600, 5 ), 'a run 23 hours old is in the day and out of the hour' );
    $age( $old, 25 * 60 );
    $ok( 0 === RunStore::started_since( $win, 86400, 5 ), 'a run 25 hours old is out of the day' );
    $skipped = RunStore::create(
        [
            'workflow_id' => $win,
            'version_id'  => WorkflowStore::live_version_id( $win ),
            'status'      => RunStore::STATUS_SKIPPED,
        ]
    );
    $ok( $skipped > 0 && 0 === RunStore::started_since( $win, 3600, 5 ), 'a skipped row is no start' );

    echo "--- EXPLAIN\n";
    $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE trigger_id = %s', RunStore::table(), CHECK_RUN_LIMIT . '-explain' ) );
    for ( $batch = 0; $batch < 20; $batch++ ) {
        $values = [];
        for ( $n = 0; $n < 1000; $n++ ) {
            $values[] = $wpdb->prepare( "(%d, 1, %s, %s, 'completed', %s)", $win, CHECK_RUN_LIMIT . '-explain', 'x:' . ( $batch * 1000 + $n ), gmdate( 'Y-m-d H:i:s', time() - 600 ) );
        }
        $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (workflow_id, version_id, trigger_id, subject, status, started_at) VALUES ', RunStore::table() ) . implode( ',', $values ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- values prepared above.
    }
    $sql  = $wpdb->prepare( 'EXPLAIN SELECT COUNT(*) FROM ( SELECT 1 FROM %i WHERE workflow_id = %d AND status <> %s AND started_at >= %s LIMIT %d ) started', RunStore::table(), $win, 'skipped', gmdate( 'Y-m-d H:i:s', time() - 86400 ), 100 ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed query.
    $plan = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
    $keys = array_column( $plan, 'key' );
    $ok( in_array( 'workflow_id', $keys, true ), 'the count uses the workflow_id index (' . implode( ', ', array_map( fn( $row ) => ( $row['table'] ?? '?' ) . ':' . ( $row['type'] ?? '?' ) . ':' . ( $row['key'] ?? 'none' ), $plan ) ) . ')' );
    $ok( 100 === RunStore::started_since( $win, 86400, 100 ) && 20000 <= RunStore::started_since( $win, 86400, 30000 ), 'with 20,000 runs the count stops at the cap and counts them all below it' );
    $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE trigger_id = %s', RunStore::table(), CHECK_RUN_LIMIT . '-explain' ) );

    echo "--- an Interval tick over the limit\n";
    $tick = $flow(
        'interval',
        [ Interval::ID ],
        ( new Interval() )->sanitize(
            [
                'unit' => 'days',
                'time' => '09:00',
            ]
        )
    );
    $ok( $tick > 0, 'an Interval workflow is active' );
    $wpdb->query( $wpdb->prepare( 'UPDATE %i SET activated_at = activated_at - INTERVAL 2 DAY WHERE id = %d', $wpdb->prefix . 'yaymatik_workflows', $tick ) );
    $rest( 'PATCH', "/workflows/{$tick}", $limit( 1, null ) );
    $had = RunStore::create(
        [
            'workflow_id' => $tick,
            'version_id'  => WorkflowStore::live_version_id( $tick ),
            'subject'     => 'interval:1',
        ]
    );
    RunStore::save( $had, [ 'status' => RunStore::STATUS_COMPLETED ] );
    do_action( IntervalJob::HOOK, $tick );
    $info = $rest( 'GET', "/workflows/{$tick}" )->get_data();
    $ok( 1 === $runs( $tick ), 'the tick over the limit starts no run' );
    $ok( 1 === $info['refusedRuns'] && 0 === $info['skippedTicks'], 'it counts as a refused run, not a skipped tick' );
    $next = as_get_scheduled_actions(
        [
            'hook'     => IntervalJob::HOOK,
            'args'     => [ $tick ],
            'group'    => 'yaymatik',
            'status'   => 'pending',
            'per_page' => -1,
        ],
        'ids'
    );
    $ok( 1 === count( $next ), 'the next tick is scheduled' );

    echo "--- the counter across processes\n";
    $across = $flow( 'across', [ 'order_created' ] );
    $since  = (int) strtotime( (string) WorkflowStore::find( $across )['activatedAt'] );
    $lock   = new YayMatik\Workflow\Core\Runtime\MysqlLock();
    RefusedStarts::add( $lock, $across, $since, 1, time() );
    // A second wp process adds 50 while this one holds its cached copy of the option.
    $code = sprintf( 'YayMatik\\Workflow\\Core\\Runtime\\RefusedStarts::add( new YayMatik\\Workflow\\Core\\Runtime\\MysqlLock(), %d, %d, 50, time() );', $across, $since );
    exec( 'wp --path=' . escapeshellarg( ABSPATH ) . ' --allow-root eval ' . escapeshellarg( $code ) . ' 2>&1', $other, $status ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- a second process is the point.
    $ok( 0 === $status, 'a second wp process wrote the counter' . ( $status ? ': ' . implode( ' ', $other ) : '' ) );
    RefusedStarts::add( $lock, $across, $since, 1, time() );
    $stored = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, 'yaymatik_run_limit_refused_' . $across ) );
    $ok( 52 === (int) ( maybe_unserialize( $stored )['count'] ?? 0 ), 'the write after it keeps its 50: 1 + 50 + 1 = 52 (' . ( maybe_unserialize( $stored )['count'] ?? 'none' ) . ')' );
    WorkflowStore::deactivate( $across );
    WorkflowStore::delete( $across );
    array_pop( $flows );

    echo "--- the counter goes with the workflow\n";
    $gone = $flows[ array_key_last( $flows ) ];
    WorkflowStore::deactivate( $gone );
    $ok( null !== RefusedStarts::of( WorkflowStore::find( $gone ) ), 'the Interval workflow has a counter' );
    WorkflowStore::delete( $gone );
    $ok( false === get_option( 'yaymatik_run_limit_refused_' . $gone ), 'deleting the workflow deletes its counter' );
    array_pop( $flows );
} finally {
    foreach ( $flows as $flow_id ) {
        $ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE workflow_id = %d', RunStore::table(), $flow_id ) ) );
        foreach ( $ids as $run_id ) {
            as_unschedule_all_actions( ActionSchedulerQueue::HOOK, [ $run_id ], ActionSchedulerQueue::GROUP );
        }
        if ( $ids ) {
            RunStore::delete_with_steps( $ids );
        }
        WorkflowStore::deactivate( $flow_id );
        WorkflowStore::delete( $flow_id );
        as_unschedule_all_actions( IntervalJob::HOOK, [ $flow_id ], 'yaymatik' );
    }
    $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE trigger_id = %s', RunStore::table(), CHECK_RUN_LIMIT . '-explain' ) );
    foreach ( $orders as $order_id ) {
        $found = wc_get_order( $order_id );
        if ( $found ) {
            $found->delete( true );
        }
    }
}
exit( $fails > 0 ? 1 : 0 );
