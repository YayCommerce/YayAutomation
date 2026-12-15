<?php
/**
 * Interval trigger (wp-cli), one phase per call; check-interval.sh drives them, with plugin deactivate / activate between.
 *   setup               a temporary active Interval workflow; prints `FLOW <id>`
 *   pending <id> <n>    PASS when the workflow has n pending tick actions in group yaymatik
 *   deactivate <id>     turns the workflow off
 *   activate <id>       turns it on
 *   delete <id>         deletes it
 *   backdate <id>       moves its activation back two days, so a tick is due
 *   action <id>         prints `ACTION <action id>` of its pending tick
 *   runs <id> <n>       PASS when it has n tick runs
 *   twice <id>          the tick hook twice for the same tick: still the runs it had
 *   lock <id>           a second connection holds the workflow's lock: the tick starts nothing and counts no skip; released, it starts one run
 *   busy <id>           with a waiting run, the tick starts nothing and counts one skip
 *   explain <id>        20,000 finished runs; the tick's two queries use an index
 *   digest              the Daily order digest graph activates, and its tick's run reads the last 24 hours of orders; prints `FLOW <id>`
 *   cleanup             removes every workflow named check-interval*, and their actions
 * Prints PASS / FAIL lines. Run through check-interval.sh.
 *
 * @package YayMatik
 */

use YayMatik\Workflow\Core\Runtime\ActionSchedulerQueue;
use YayMatik\Workflow\Core\Runtime\IntervalJob;
use YayMatik\Workflow\Core\Storage\RunStore;
use YayMatik\Workflow\Core\Storage\WorkflowStore;
use YayMatik\Workflow\Triggers\Interval;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.Security.EscapeOutput.OutputNotEscaped -- a dev check on a wp-env site.

global $wpdb;
$fails = 0;
$ok    = function ( $pass, $what ) use ( &$fails ) {
    echo ( $pass ? 'PASS ' : 'FAIL ' ), $what, "\n";
    $fails += $pass ? 0 : 1;
};
$node  = function ( string $flow_id, string $kind, string $block, array $config, int $y ) {
    return [
        'id'       => $flow_id,
        'kind'     => $kind,
        'type'     => $kind,
        'position' => [
            'x' => 0,
            'y' => $y,
        ],
        'data'     => [
            'block'  => $block,
            'config' => $config,
        ],
    ];
};

$runs  = function ( int $flow_id ) use ( $wpdb ) {
    return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE workflow_id = %d AND subject LIKE %s', RunStore::table(), $flow_id, 'interval:%' ) );
};
$clear = function ( int $flow_id ) use ( $wpdb ) {
    $ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE workflow_id = %d', RunStore::table(), $flow_id ) ) );
    foreach ( $ids as $run_id ) {
        as_unschedule_all_actions( ActionSchedulerQueue::HOOK, [ $run_id ], ActionSchedulerQueue::GROUP );
    }
    if ( $ids ) {
        RunStore::delete_with_steps( $ids );
    }
};

switch ( $args[0] ?? '' ) {
    case 'setup':
        $graph = [
            'nodes' => [
                $node(
                    'trigger',
                    'trigger',
                    Interval::ID,
                    ( new Interval() )->sanitize(
                        [
                            'unit' => 'days',
                            'time' => '09:00',
                        ]
                    ),
                    0
                ),
                $node(
                    'wait',
                    'action',
                    'wait',
                    [
                        'delay' => [
                            'value' => 1,
                            'unit'  => 'days',
                        ],
                    ],
                    100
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
        ];
        $flow  = WorkflowStore::create( 'check-interval', $graph );
        if ( ! is_array( $flow ) ) {
            WP_CLI::error( 'Could not create a temporary workflow.' );
        }
        $done = WorkflowStore::activate( (int) $flow['id'] );
        if ( is_wp_error( $done ) ) {
            WP_CLI::error( 'Activate: ' . $done->get_error_message() );
        }
        echo 'FLOW ', $flow['id'], "\n";
        exit( 0 );

    case 'pending':
        $flow_id = (int) $args[1];
        $found   = as_get_scheduled_actions(
            [
                'hook'     => IntervalJob::HOOK,
                'args'     => [ $flow_id ],
                'group'    => 'yaymatik',
                'status'   => 'pending',
                'per_page' => -1,
            ],
            'ids'
        );
        $ok( count( $found ) === (int) $args[2], "{$args[2]} pending tick action(s) for workflow {$flow_id} (found " . count( $found ) . ')' );
        break;

    case 'deactivate':
    case 'activate':
    case 'delete':
        $done = WorkflowStore::{$args[0]}( (int) $args[1] );
        $ok( true === $done, "{$args[0]} workflow {$args[1]}" );
        break;

    case 'backdate':
        $wpdb->query( $wpdb->prepare( 'UPDATE %i SET activated_at = activated_at - INTERVAL 2 DAY WHERE id = %d', $wpdb->prefix . 'yaymatik_workflows', (int) $args[1] ) );
        $ok( true, 'activation moved back two days' );
        break;

    case 'action':
        $found = as_get_scheduled_actions(
            [
                'hook'   => IntervalJob::HOOK,
                'args'   => [ (int) $args[1] ],
                'group'  => 'yaymatik',
                'status' => 'pending',
            ],
            'ids'
        );
        echo 'ACTION ', (int) reset( $found ), "\n";
        exit( 0 );

    case 'runs':
        $ok( $runs( (int) $args[1] ) === (int) $args[2], "{$args[2]} tick run(s) for workflow {$args[1]} (found " . $runs( (int) $args[1] ) . ')' );
        break;

    case 'twice':
        $before = $runs( (int) $args[1] );
        do_action( IntervalJob::HOOK, (int) $args[1] );
        do_action( IntervalJob::HOOK, (int) $args[1] );
        $ok( $runs( (int) $args[1] ) === max( 1, $before ), 'the same tick twice leaves one run (found ' . $runs( (int) $args[1] ) . ')' );
        break;

    case 'lock':
        $flow_id = (int) $args[1];
        $clear( $flow_id );
        delete_option( 'yaymatik_interval_skips_' . $flow_id );
        // A second connection: a lock belongs to its connection, so this one can't take it.
        $other = new mysqli( DB_HOST, DB_USER, DB_PASSWORD, DB_NAME ); // phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli -- a second connection is the point.
        $name  = $wpdb->prefix . 'yaymatik_interval_' . $flow_id;
        $other->query( "SELECT GET_LOCK( '{$name}', 0 )" );
        do_action( IntervalJob::HOOK, $flow_id );
        $ok( 0 === $runs( $flow_id ), 'a tick with the lock held elsewhere starts no run' );
        $ok( null === IntervalJob::skips( WorkflowStore::find( $flow_id ) ), 'and counts no skip' );
        $other->query( "SELECT RELEASE_LOCK( '{$name}' )" );
        $other->close();
        do_action( IntervalJob::HOOK, $flow_id );
        $ok( 1 === $runs( $flow_id ), 'with the lock free it starts one run' );
        break;

    case 'busy':
        $flow_id = (int) $args[1];
        $clear( $flow_id );
        delete_option( 'yaymatik_interval_skips_' . $flow_id );
        $flow = WorkflowStore::find( $flow_id );
        $busy = RunStore::create(
            [
                'workflow_id' => $flow_id,
                'version_id'  => WorkflowStore::live_version_id( $flow_id ),
                'subject'     => 'order:1',
            ]
        );
        RunStore::save( $busy, [ 'status' => RunStore::STATUS_WAITING ] );
        do_action( IntervalJob::HOOK, $flow_id );
        $ok( 0 === $runs( $flow_id ), 'a tick while a run waits starts no run' );
        $ok( 1 === ( IntervalJob::skips( $flow )['count'] ?? 0 ), 'and counts one skip' );
        $clear( $flow_id );
        break;

    case 'explain':
        $flow_id = (int) $args[1];
        $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE trigger_id = %s', RunStore::table(), 'check-interval-explain' ) );
        for ( $batch = 0; $batch < 20; $batch++ ) {
            $values = [];
            for ( $n = 0; $n < 1000; $n++ ) {
                $values[] = $wpdb->prepare( "(%d, 1, 'check-interval-explain', %s, 'completed', '2026-01-01 00:00:00')", $flow_id, 'interval:' . ( $batch * 1000 + $n ) );
            }
            $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (workflow_id, version_id, trigger_id, subject, status, started_at) VALUES ', RunStore::table() ) . implode( ',', $values ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- values prepared above.
        }
        $queries = [
            'the busy query' => $wpdb->prepare( "EXPLAIN SELECT id FROM %i WHERE workflow_id = %d AND status IN ('queued', 'running', 'waiting') LIMIT 1", RunStore::table(), $flow_id ),
            'the tick query' => $wpdb->prepare( 'EXPLAIN SELECT id FROM %i WHERE subject = %s AND workflow_id = %d LIMIT 1', RunStore::table(), 'interval:5', $flow_id ),
        ];
        foreach ( $queries as $what => $sql ) {
            $plan = $wpdb->get_row( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
            $ok( $plan && 'ALL' !== $plan['type'] && ! empty( $plan['key'] ), "{$what} uses an index ({$plan['type']} on {$plan['key']}, ~{$plan['rows']} rows of 20,000)" );
        }
        $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE trigger_id = %s', RunStore::table(), 'check-interval-explain' ) );
        break;

    case 'digest':
        // The template's graph (templates/daily-order-digest/index.ts).
        $graph = [
            'nodes' => [
                $node(
                    'trigger',
                    'trigger',
                    Interval::ID,
                    ( new Interval() )->sanitize(
                        [
                            'unit' => 'days',
                            'time' => '08:00',
                        ]
                    ),
                    0
                ),
                $node(
                    'orders',
                    'action',
                    'get_orders',
                    [
                        'match' => 'all',
                        'rules' => [
                            [
                                'field'     => 'order.status',
                                'operator'  => 'is_any_of',
                                'value'     => [ 'processing', 'completed' ],
                                'valueType' => 'value',
                            ],
                            [
                                'field'     => 'order.created_date',
                                'operator'  => 'in_last',
                                'value'     => '24',
                                'unit'      => 'hours',
                                'valueType' => 'value',
                            ],
                        ],
                        'sort'  => 'desc',
                    ],
                    100
                ),
                $node(
                    'email',
                    'action',
                    'send_internal_email',
                    [
                        'recipients' => '',
                        'subject'    => 'Orders in the last 24 hours on {{ site.name }}',
                        'message'    => '{{ steps.orders.count }} orders, {{ steps.orders.total }} in the last 24 hours.',
                    ],
                    200
                ),
            ],
            'edges' => [
                [
                    'id'     => 'e1',
                    'source' => 'trigger',
                    'target' => 'orders',
                ],
                [
                    'id'     => 'e2',
                    'source' => 'orders',
                    'target' => 'email',
                ],
            ],
        ];
        $flow  = WorkflowStore::create( 'check-interval digest', $graph );
        $done  = is_array( $flow ) ? WorkflowStore::activate( (int) $flow['id'] ) : null;
        $ok( true === $done, 'the digest graph activates' . ( is_wp_error( $done ) ? ': ' . $done->get_error_message() : '' ) );
        if ( true !== $done ) {
            break;
        }
        $flow_id = (int) $flow['id'];
        $wpdb->query( $wpdb->prepare( 'UPDATE %i SET activated_at = activated_at - INTERVAL 2 DAY WHERE id = %d', $wpdb->prefix . 'yaymatik_workflows', $flow_id ) );
        do_action( IntervalJob::HOOK, $flow_id );
        $ok( 1 === $runs( $flow_id ), 'its tick starts one run' );
        $run = $wpdb->get_row( $wpdb->prepare( 'SELECT id FROM %i WHERE workflow_id = %d', RunStore::table(), $flow_id ), ARRAY_A );
        \YayMatik\Workflow\Core\Runtime\Runtime::worker()->run( (int) $run['id'] );
        $steps = array_column( \YayMatik\Workflow\Core\Storage\RunStepStore::for_run( (int) $run['id'] ), null, 'step_id' );
        $ok( 'completed' === ( $steps['orders']['status'] ?? '' ) && isset( $steps['orders']['output']['count'] ), 'Get orders read the orders of the last 24 hours (count ' . ( $steps['orders']['output']['count'] ?? '?' ) . ')' );
        $ok( isset( $steps['email'] ), 'and the email step ran (' . ( $steps['email']['status'] ?? 'not reached' ) . ')' );
        break;

    case 'cleanup':
        $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE trigger_id = %s', RunStore::table(), 'check-interval-explain' ) );
        foreach ( WorkflowStore::all() as $flow ) {
            if ( 0 === strpos( $flow['name'], 'check-interval' ) ) {
                $clear( (int) $flow['id'] );
                WorkflowStore::deactivate( (int) $flow['id'] );
                WorkflowStore::delete( (int) $flow['id'] );
                as_unschedule_all_actions( IntervalJob::HOOK, [ (int) $flow['id'] ], 'yaymatik' );
            }
        }
        break;

    default:
        WP_CLI::error( 'Unknown phase.' );
}
exit( $fails > 0 ? 1 : 0 );
