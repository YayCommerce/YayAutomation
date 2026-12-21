<?php
/**
 * Run now and test runs on a real site (wp-cli). `all`: every check on the current order store; `prefill <store>`: the
 * test-run pre-fill and lookup on that store.
 *
 * @package YayMatik
 */

use YayMatik\Workflow\Core\Runtime\ActionSchedulerQueue;
use YayMatik\Workflow\Core\Runtime\IntervalJob;
use YayMatik\Workflow\Core\Runtime\Runtime;
use YayMatik\Workflow\Core\Storage\RunStepStore;
use YayMatik\Workflow\Core\Storage\RunStore;
use YayMatik\Workflow\Core\Storage\Schema;
use YayMatik\Workflow\Core\Storage\WorkflowStore;
use YayMatik\Workflow\Triggers\Interval;

require_once __DIR__ . '/check-run.php';

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.GlobalVariablesOverride.Prohibited -- a dev check on a wp-env site.

const CHECK_MANUAL_PREFIX = 'check-manual';
const CHECK_MANUAL_TOTAL  = '7777.77';

global $wpdb;
$mode  = (string) ( $args[0] ?? 'all' );
$store = (string) ( $args[1] ?? '' );
$fails = 0;
$ok    = function ( $pass, string $what ) use ( &$fails, $store ) {
    echo ( $pass ? 'PASS ' : 'FAIL ' ), $store ? "[{$store}] " : '', $what, "\n";
    $fails += $pass ? 0 : 1;
};
$node  = fn( string $id, string $kind, string $block, array $config = [], ?string $container = null ) => [
    'id'       => $id,
    'kind'     => $kind,
    'type'     => $kind,
    'position' => [
        'x' => 0,
        'y' => 0,
    ],
    'data'     => [
        'block'  => $block,
        'config' => (object) $config,
    ],
] + ( $container ? [ 'parentId' => $container ] : [] );
$edge  = fn( string $source, string $target, ?string $handle = null ) => [
    'id'           => "{$source}-{$target}",
    'source'       => $source,
    'target'       => $target,
    'sourceHandle' => $handle,
];
// Trigger, then each node below the one before.
$chain   = function ( array $nodes ) use ( $edge ) {
    $edges = [];
    $count = count( $nodes );
    for ( $i = 1; $i < $count; $i++ ) {
        $edges[] = $edge( $nodes[ $i - 1 ]['id'], $nodes[ $i ]['id'] );
    }
    return [
        'nodes' => $nodes,
        'edges' => $edges,
    ];
};
$rest    = function ( string $method, string $route, ?array $body = null, int $user = 1 ) {
    $was = get_current_user_id();
    wp_set_current_user( $user );
    $request = new WP_REST_Request( $method, '/yaymatik/v1/' . $route );
    if ( 'GET' === $method ) {
        $request->set_query_params( (array) $body );
    } elseif ( null !== $body ) {
        $request->set_header( 'content-type', 'application/json' );
        $request->set_body( (string) wp_json_encode( (object) $body ) );
    }
    $response = rest_do_request( $request );
    wp_set_current_user( $was );
    // Plain arrays, as the app reads the JSON: an empty output is an object in the response.
    $response->set_data( json_decode( (string) wp_json_encode( $response->get_data() ), true ) );
    return $response;
};
$since   = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(MAX(id), 0) FROM %i', RunStore::table() ) );
$flows   = [];
$orders  = [];
$users   = [];
$create  = function ( string $name, array $graph, bool $activate = false ) use ( &$flows ) {
    $flow    = WorkflowStore::create( CHECK_MANUAL_PREFIX . " {$name} (temporary)", $graph );
    $id      = is_array( $flow ) ? (int) $flow['id'] : 0;
    $flows[] = $id;
    return $id && ( ! $activate || true === WorkflowStore::activate( $id ) ) ? $id : 0;
};
$order   = function ( string $status = 'processing', string $total = '30.00' ) use ( &$orders ) {
    $made = wc_create_order();
    $made->set_billing_email( 'check-manual.' . wp_rand() . '@example.test' );
    $made->set_billing_first_name( 'Check' );
    $made->set_total( $total );
    $made->set_status( $status );
    $made->save();
    $orders[] = $made->get_id();
    return $made;
};
$work    = function ( int $run_id ) {
    $status = '';
    for ( $i = 0; $i < 400; $i++ ) {
        $status = (string) Runtime::worker()->run( $run_id );
        if ( ! in_array( $status, [ 'queued', 'running' ], true ) ) {
            break;
        }
    }
    return $status;
};
$test    = fn( int $flow_id, int $subject = 0, int $user = 1 ) => $rest( 'POST', "workflows/{$flow_id}/test-run", [ 'subject' => $subject ], $user );
$row     = function ( array $run, string $step_id ) {
    foreach ( $run['steps'] ?? [] as $step ) {
        if ( $step_id === $step['stepId'] ) {
            return $step;
        }
    }
    return [];
};
$runs_of = fn( int $flow_id ) => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE workflow_id = %d', RunStore::table(), $flow_id ) );
$body    = fn( int $run_id, string $step_id ) => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE run_id = %d AND step_id = %s', RunStepStore::table(), $run_id, $step_id ) );

try {
    yaymatik_check_remove_workflows( CHECK_MANUAL_PREFIX );
    if ( 'prefill' === $mode ) {
        // A real order, then a newer refund of it, a checkout draft and a trashed order.
        $flow    = $create( 'prefill', $chain( [ $node( 't', 'trigger', 'order_created' ), $node( 'note', 'action', 'add_order_note', [ 'note' => 'check-manual prefill' ] ) ] ) );
        $real    = $order( 'processing', '10.00' );
        $refund  = wc_create_refund(
            [
                'order_id' => $real->get_id(),
                'amount'   => 1,
            ]
        );
        $draft   = $order( 'checkout-draft' );
        $trash   = $order( 'completed' );
        $trashed = $trash->get_id();
        // Trashing sets the object's id to 0.
        $trash->delete( false );
        $orders[] = is_wp_error( $refund ) ? 0 : $refund->get_id();
        $filled   = $rest( 'GET', "workflows/{$flow}/test-subject", [ 'subject' => 0 ] )->get_data();
        $ok( $real->get_id() === (int) ( $filled['subject'] ?? 0 ) && $filled['line'], 'the pre-fill is the newest real order: ' . ( $filled['line'] ?? '' ) );
        foreach (
            [
                'refund'         => is_wp_error( $refund ) ? 0 : $refund->get_id(),
                'checkout draft' => $draft->get_id(),
                'trashed order'  => $trashed,
            ] as $what => $id
        ) {
            $looked = $rest( 'GET', "workflows/{$flow}/test-subject", [ 'subject' => $id ] )->get_data();
            $ok( $id && is_array( $looked ) && array_key_exists( 'line', $looked ) && null === $looked['line'], "a {$what} reads \"No order with this id\"" );
        }
    } else {
        $mails = 0;
        add_filter(
            'pre_wp_mail',
            function () use ( &$mails ) {
                ++$mails;
                return true;
            }
        );
        $coupons = fn() => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE post_type = %s', $wpdb->posts, 'shop_coupon' ) );

        // 1. A test run sends and changes nothing.
        $effects     = $create(
            'effects',
            $chain(
                [
                    $node( 't', 'trigger', 'order_created' ),
                    $node(
                        'mail',
                        'action',
                        'send_email',
                        [
                            'to'      => '{{ customer.email }}',
                            'subject' => 'check-manual',
                            'heading' => 'check-manual',
                            'message' => '<p>check-manual</p>',
                        ]
                    ),
                    $node( 'coupon', 'action', 'generate_coupon', (array) \YayMatik\Workflow\Core\Steps\StepRegistry::get( 'generate_coupon' )->sanitize( [ 'limit_to_customer' => false ] ) ),
                    $node( 'note', 'action', 'add_order_note', [ 'note' => 'check-manual note' ] ),
                    $node( 'status', 'action', 'change_order_status', [ 'status' => 'completed' ] ),
                ]
            )
        );
        $paid        = $order();
        $coupons_was = $coupons();
        $mails       = 0;
        $response    = $test( $effects, $paid->get_id() );
        $run         = $response->get_data()['run'] ?? [];
        $fresh       = wc_get_order( $paid->get_id() );
        $ok( 200 === $response->get_status() && RunStore::STATUS_COMPLETED === ( $run['status'] ?? '' ) && 'test' === ( $run['mode'] ?? '' ), 'the test run completes in the request, mode test' );
        $ok( 0 === $mails, "test run sends no mail ({$mails})" );
        $ok( $coupons() === $coupons_was, 'test run makes no coupon' );
        $ok( ! in_array( 'check-manual note', array_column( wc_get_order_notes( [ 'order_id' => $paid->get_id() ] ), 'content' ), true ) && 'processing' === $fresh->get_status(), 'test run adds no note and leaves the status' );
        $marks = array_map( fn( $id ) => $row( $run, $id )['output']['test-run'] ?? '', [ 'mail', 'coupon', 'note', 'status' ] );
        $ok( [ 'effect', 'effect', 'effect', 'effect' ] === $marks, 'every effect row has the test-run mark (' . implode( ',', $marks ) . ')' );
        $ok( $fresh->get_billing_email() === ( $row( $run, 'mail' )['output']['to'] ?? '' ), 'the email row holds the address it would send to' );

        // 2. No Call child.
        $child  = $create(
            'child',
            [
                'nodes' => [ $node( 't', 'trigger', 'called_by', [ 'inputs' => [] ] ) ],
                'edges' => [],
            ],
            true
        );
        $caller = $create(
            'caller',
            $chain(
                [
                    $node( 't', 'trigger', 'manual' ),
                    $node(
                        'call',
                        'action',
                        'call_workflow',
                        [
                            'workflow' => (string) $child,
                            'inputs'   => [],
                        ]
                    ),
                ]
            )
        );
        $was    = $runs_of( $child );
        $run    = $test( $caller )->get_data()['run'] ?? [];
        Runtime::dispatcher()->flush();
        $ok( $runs_of( $child ) === $was && 0 === (int) ( $row( $run, 'call' )['output']['run_id'] ?? -1 ), 'no Call child: the target has no new run, run_id 0' );

        // 3. The example extension's action sees is_test(): its handle skips in a test and gives points live.
        if ( \YayMatik\Workflow\Core\Steps\StepRegistry::get( 'acme_rewards_add_points' ) ) {
            $user    = wp_insert_user(
                [
                    'user_login' => 'check-manual-' . wp_rand(),
                    'user_email' => 'check-manual.' . wp_rand() . '@example.test',
                    'user_pass'  => wp_generate_password(),
                    'role'       => 'customer',
                ]
            );
            $users[] = (int) $user;
            $points  = $create( 'points', $chain( [ $node( 't', 'trigger', 'customer_account_created' ), $node( 'add', 'action', 'acme_rewards_add_points', [ 'points' => 5 ] ) ] ), true );
            $tested  = $row( $test( $points, (int) $user )->get_data()['run'] ?? [], 'add' );
            $live    = yaymatik_check_run( $points, 'customer_account_created', [ 'customer_id' => (int) $user ] );
            $live    = array_values( array_filter( $live['steps'] ?? [], fn( $s ) => 'add' === $s['step_id'] ) )[0] ?? [];
            $ok( 'skipped' === ( $tested['status'] ?? '' ) && 'A test gives no points.' === ( $tested['error'] ?? '' ), 'extension: in a test the handle sees is_test() and skips' );
            $ok( 'completed' === ( $live['status'] ?? '' ) && 5 === (int) get_user_meta( (int) $user, 'acme_points', true ), 'extension: a live run of the same graph gives the points' );
        } else {
            $ok( false, 'extension: acme-rewards (dev/example-extension) is active' );
        }

        // 4. Run now starts a live run.
        $manual  = $create(
            'manual',
            $chain(
                [
                    $node( 't', 'trigger', 'manual' ),
                    $node(
                        'set',
                        'action',
                        'set_variable',
                        [
                            'name'  => 'seen',
                            'value' => '{{ trigger.started_by }}',
                        ]
                    ),
                ]
            ),
            true
        );
        $started = $rest( 'POST', "workflows/{$manual}/run-now" );
        $run_id  = (int) ( $started->get_data()['id'] ?? 0 );
        $live    = RunStore::find( $run_id );
        $ok( 200 === $started->get_status() && 'manual:1' === ( $live['subject'] ?? '' ) && RunStore::MODE_LIVE === ( $live['mode'] ?? '' ), 'Run now starts one live run, subject manual:1' );
        $ok( 'completed' === $work( $run_id ), 'the Run now run completes' );
        WorkflowStore::deactivate( $manual );
        $ok( 409 === $rest( 'POST', "workflows/{$manual}/run-now" )->get_status(), 'Run now on a workflow that is off: 409' );

        // 5. Readers: a test never counts.
        $limited = $create(
            'limited',
            $chain(
                [
                    $node( 't', 'trigger', 'manual' ),
                    $node(
                        'set',
                        'action',
                        'set_variable',
                        [
                            'name'  => 'seen',
                            'value' => 'x',
                        ]
                    ),
                ]
            ),
            true
        );
        $rest(
            'PATCH',
            "workflows/{$limited}",
            [
                'settings' => [
                    'runLimit' => [
                        'perHour' => 1,
                        'perDay'  => null,
                    ],
                ],
            ]
        );
        for ( $i = 0; $i < 5; $i++ ) {
            $test( $limited );
        }
        $ok( [] === RunStore::stats( [ $limited ] ), 'after five tests the stats (30 days, last run) are still empty' );
        $first  = $rest( 'POST', "workflows/{$limited}/run-now" );
        $second = $rest( 'POST', "workflows/{$limited}/run-now" );
        $ok( 200 === $first->get_status() && 409 === $second->get_status() && false !== strpos( (string) ( $second->get_data()['message'] ?? '' ), 'run limit' ), 'limit still free for a live run after five tests; the next live run is refused (' . ( $second->get_data()['message'] ?? '' ) . ')' );
        $interval = $create(
            'interval',
            $chain(
                [
                    $node(
                        't',
                        'trigger',
                        Interval::ID,
                        ( new Interval() )->sanitize(
                            [
                                'unit' => 'days',
                                'time' => '09:00',
                            ]
                        )
                    ),
                    $node(
                        'set',
                        'action',
                        'set_variable',
                        [
                            'name'  => 'seen',
                            'value' => 'x',
                        ]
                    ),
                ]
            ),
            true
        );
        $test( $interval );
        $ok( ! RunStore::has_unfinished( $interval ), 'Interval: a test leaves no unfinished run' );
        $wpdb->query( $wpdb->prepare( 'UPDATE %i SET activated_at = activated_at - INTERVAL 2 DAY WHERE id = %d', Schema::table( Schema::WORKFLOWS ), $interval ) );
        $ticks = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE workflow_id = %d AND mode = %s', RunStore::table(), $interval, RunStore::MODE_LIVE ) );
        do_action( IntervalJob::HOOK, $interval );
        $ok( $ticks + 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE workflow_id = %d AND mode = %s', RunStore::table(), $interval, RunStore::MODE_LIVE ) ), 'Interval: the next real tick starts a run' );

        // 6. Claims.
        $paid_flow = $create( 'paid', $chain( [ $node( 't', 'trigger', 'order_paid' ), $node( 'note', 'action', 'add_order_note', [ 'note' => 'check-manual paid' ] ) ] ) );
        $claimed   = $order();
        $claims    = fn() => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Schema::table( Schema::TRIGGER_CLAIMS ) ) );
        $was       = $claims();
        $meta      = wc_get_order( $claimed->get_id() )->get_meta( '_yaymatik_order_paid' );
        $tested    = $test( $paid_flow, $claimed->get_id() );
        $ok( 200 === $tested->get_status() && $claims() === $was && wc_get_order( $claimed->get_id() )->get_meta( '_yaymatik_order_paid' ) === $meta, 'claims unchanged by a test of an Order paid workflow' );

        // 7. Off, never on, issues, replay.
        $off = $create(
            'off',
            $chain(
                [
                    $node( 't', 'trigger', 'manual' ),
                    $node(
                        'set',
                        'action',
                        'set_variable',
                        [
                            'name'  => 'seen',
                            'value' => 'x',
                        ]
                    ),
                ]
            ),
            true
        );
        WorkflowStore::deactivate( $off );
        $never = $create(
            'never',
            $chain(
                [
                    $node( 't', 'trigger', 'manual' ),
                    $node(
                        'set',
                        'action',
                        'set_variable',
                        [
                            'name'  => 'seen',
                            'value' => 'x',
                        ]
                    ),
                ]
            )
        );
        $ok( RunStore::STATUS_COMPLETED === ( $test( $off )->get_data()['run']['status'] ?? '' ) && RunStore::STATUS_COMPLETED === ( $test( $never )->get_data()['run']['status'] ?? '' ), 'a workflow that is off and one never turned on both test to the end' );
        $broken  = $create( 'broken', $chain( [ $node( 't', 'trigger', 'order_created' ), $node( 'note', 'action', 'add_order_note', [ 'note' => '' ] ) ] ) );
        $refused = $test( $broken, $paid->get_id() );
        $ok( 400 === $refused->get_status(), 'a workflow with an issue refuses the test: ' . ( $refused->get_data()['message'] ?? '' ) );
        $done_id = (int) ( $test( $never )->get_data()['run']['id'] ?? 0 );
        $wpdb->update( RunStore::table(), [ 'status' => RunStore::STATUS_FAILED ], [ 'id' => $done_id ] );
        $replay = $rest( 'POST', "runs/{$done_id}/replay" );
        $ok( 409 === $replay->get_status() && 'Start a new test run.' === ( $replay->get_data()['message'] ?? '' ), 'a failed test run refuses Replay: ' . ( $replay->get_data()['message'] ?? $replay->get_status() ) );

        // A test run whose request died ends Failed where it is read: the run detail, then the runs list.
        $stale  = function () use ( $test, $never, $wpdb ): int {
            $id = (int) ( $test( $never )->get_data()['run']['id'] ?? 0 );
            $wpdb->update(
                RunStore::table(),
                [
                    'status'     => RunStore::STATUS_RUNNING,
                    'started_at' => gmdate( 'Y-m-d H:i:s', time() - 600 ),
                ],
                [ 'id' => $id ]
            );
            $wpdb->update( RunStepStore::table(), [ 'status' => RunStepStore::STATUS_RUNNING ], [ 'run_id' => $id ] );
            return $id;
        };
        $detail = $rest( 'GET', 'runs/' . $stale() )->get_data();
        $ok( RunStore::STATUS_FAILED === ( $detail['status'] ?? '' ) && 'The test run stopped before it finished.' === ( $detail['error'] ?? '' ) && [ RunStepStore::STATUS_FAILED ] === array_values( array_unique( array_column( $detail['steps'] ?? [], 'status' ) ) ), 'a stale test run reads Failed in its detail, its steps closed' );
        $listed = $stale();
        $items  = array_column( $rest( 'GET', "workflows/{$never}/runs", [ 'mode' => 'test' ] )->get_data()['items'] ?? [], null, 'id' );
        $ok( RunStore::STATUS_FAILED === ( $items[ (string) $listed ]['status'] ?? '' ) && 'The test run stopped before it finished.' === ( $items[ (string) $listed ]['error'] ?? '' ), 'a stale test run reads Failed in the runs list' );

        // 8. The loop cap: 150 orders, 20 body passes in the whole test run.
        for ( $i = 0; $i < 150; $i++ ) {
            $order( 'on-hold', CHECK_MANUAL_TOTAL );
        }
        $capped  = $create(
            'cap',
            [
                'nodes' => [
                    $node( 't', 'trigger', 'manual' ),
                    $node(
                        'get',
                        'action',
                        'get_orders',
                        [
                            'match' => 'all',
                            'rules' => [
                                [
                                    'field'     => 'order.total',
                                    'operator'  => 'equal',
                                    'value'     => CHECK_MANUAL_TOTAL,
                                    'valueType' => 'value',
                                ],
                            ],
                            'sort'  => 'desc',
                        ]
                    ),
                    $node( 'one', 'action', 'for_each', [ 'source' => 'steps.get.orders' ] ),
                    $node(
                        'b1',
                        'action',
                        'set_variable',
                        [
                            'name'  => 'a',
                            'value' => '{{ loop.index }}',
                        ],
                        'one'
                    ),
                    $node( 'two', 'action', 'for_each', [ 'source' => 'steps.get.orders' ] ),
                    $node(
                        'b2',
                        'action',
                        'set_variable',
                        [
                            'name'  => 'b',
                            'value' => '{{ loop.index }}',
                        ],
                        'two'
                    ),
                ],
                'edges' => [ $edge( 't', 'get' ), $edge( 'get', 'one' ), $edge( 'one', 'b1', 'body' ), $edge( 'one', 'two', 'done' ), $edge( 'two', 'b2', 'body' ) ],
            ],
            true
        );
        $clock   = microtime( true );
        $queries = $wpdb->num_queries;
        $run     = $test( $capped )->get_data()['run'] ?? [];
        echo 'INFO test of 150 orders: ', round( microtime( true ) - $clock, 2 ), 's, ', $wpdb->num_queries - $queries, " queries\n";
        $run_id = (int) ( $run['id'] ?? 0 );
        $one    = $row( $run, 'one' );
        $two    = $row( $run, 'two' );
        $ok(
            RunStore::STATUS_COMPLETED === ( $run['status'] ?? '' ) && ! as_get_scheduled_actions(
                [
                    'hook' => ActionSchedulerQueue::HOOK,
                    'args' => [ $run_id ],
                ],
                'ids'
            ),
            'the capped test completes in the request with no queue job'
        );
        $ok( 20 === $body( $run_id, 'b1' ) && 'items' === ( $one['output']['test-run'] ?? '' ) && 'Test run: stopped at 20 loop items.' === ( $one['error'] ?? '' ), 'test run stopped at 20 loop items (' . $body( $run_id, 'b1' ) . ' passes)' );
        $ok( 0 === $body( $run_id, 'b2' ) && 0 === (int) ( $two['output']['count'] ?? -1 ) && 'items' === ( $two['output']['test-run'] ?? '' ), 'the second loop closes at once with count 0 and the mark' );
        $live_id = (int) ( $rest( 'POST', "workflows/{$capped}/run-now" )->get_data()['id'] ?? 0 );
        $status  = $work( $live_id );
        echo 'INFO live run: second loop ', $body( $live_id, 'b2' ), " passes\n";
        $ok( 'completed' === $status && 150 === $body( $live_id, 'b1' ), "the same graph live runs all 150 ({$status}, " . $body( $live_id, 'b1' ) . ')' );

        // 10. Permissions.
        $manager = wp_insert_user(
            [
                'user_login' => 'check-manual-shop-' . wp_rand(),
                'user_email' => 'check-manual.shop.' . wp_rand() . '@example.test',
                'user_pass'  => wp_generate_password(),
                'role'       => 'shop_manager',
            ]
        );
        $owner   = wp_insert_user(
            [
                'user_login' => 'check-manual-owner-' . wp_rand(),
                'user_email' => 'check-manual.owner.' . wp_rand() . '@example.test',
                'user_pass'  => wp_generate_password(),
                'role'       => 'subscriber',
            ]
        );
        $users[] = (int) $manager;
        $users[] = (int) $owner;
        ( new WP_User( (int) $owner ) )->add_cap( 'manage_options' );
        $ok( 403 === $test( $never, 0, (int) $owner )->get_status(), 'test-run: 403 for a user who can manage YayMatik but not WooCommerce' );
        $ok( 403 === $test( $never, 0, (int) $manager )->get_status(), 'test-run: 403 for a shop manager without the YayMatik capability' );
        $ok( 403 === $rest( 'GET', "workflows/{$effects}/test-subject", [ 'subject' => 0 ], (int) $owner )->get_status() && 403 === $rest( 'GET', "workflows/{$effects}/test-subject", [ 'subject' => 0 ], (int) $manager )->get_status(), 'test-subject: 403 for each of them too' );
    }
} catch ( Throwable $e ) {
    $ok( false, 'a step threw: ' . $e->getMessage() );
} finally {
    Runtime::dispatcher()->flush();
    $left = yaymatik_check_remove_runs( $since, array_filter( $flows ), array_filter( $orders ) );
    foreach ( array_filter( $flows ) as $flow_id ) {
        WorkflowStore::deactivate( $flow_id );
        WorkflowStore::delete( $flow_id );
        as_unschedule_all_actions( IntervalJob::HOOK, [ $flow_id ], 'yaymatik' );
    }
    foreach ( array_filter( $orders ) as $order_id ) {
        $made = wc_get_order( $order_id );
        if ( $made ) {
            $made->delete( true );
        }
    }
    require_once ABSPATH . 'wp-admin/includes/user.php';
    foreach ( $users as $user_id ) {
        wp_delete_user( $user_id );
    }
    $ok( 0 === (int) ( $left['runs'] ?? 0 ) && 0 === (int) ( $left['jobs'] ?? 0 ), 'the check left no runs or jobs behind' );
}
exit( $fails > 0 ? 1 : 0 );
