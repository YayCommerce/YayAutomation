<?php
/**
 * Stop waiting runs on real users, orders and run rows, on this order store; phase `main` or `measure`, through check-stop.sh.
 *
 * @package YayMatik
 */

// Its workflows stay inactive and its runs are written straight to the run tables, so no trigger starts and no job is queued.

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.WP.GlobalVariablesOverride.Prohibited

use Automattic\WooCommerce\Utilities\OrderUtil;
use YayMatik\Workflow\Actions\StopWaitingRuns;
use YayMatik\Workflow\Core\Data\Ref;
use YayMatik\Workflow\Core\Data\RefResolver;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Definition\GraphSchema;
use YayMatik\Workflow\Core\Runtime\ActionSchedulerQueue;
use YayMatik\Workflow\Core\Runtime\DueTiming;
use YayMatik\Workflow\Core\Storage\RunStepStore;
use YayMatik\Workflow\Core\Storage\RunStore;
use YayMatik\Workflow\Core\Storage\TriggerClaimStore;
use YayMatik\Workflow\Core\Storage\WorkflowStore;

if ( ! function_exists( 'WC' ) ) {
    WP_CLI::error( 'WooCommerce is not active.' );
}

global $wpdb;
$phase = $args[0] ?? 'main';
if ( defined( 'YAYMATIK_CHECK_POSTS_STORE' ) && OrderUtil::custom_orders_table_usage_is_enabled() ) {
    WP_CLI::error( 'Could not switch this process to the posts store.' );
}
echo 'Order store: ', OrderUtil::custom_orders_table_usage_is_enabled() ? 'HPOS' : 'posts', "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

$fired     = [ 'order_created', 'order_status_changed', 'order_paid', 'order_note_added', 'customer_account_created', 'customer_order_count_reaches', 'customer_total_spend_reaches' ];
$own_flows = array_merge( ...array_map( [ WorkflowStore::class, 'active_for_trigger' ], $fired ) );
if ( $own_flows ) {
    WP_CLI::error( 'Deactivate this site\'s order and account workflows first: this check\'s orders and accounts would start them. Ids: ' . implode( ', ', array_column( $own_flows, 'id' ) ) );
}

// In this process only: no WooCommerce emails, no run jobs.
foreach ( WC()->mailer()->get_emails() as $wc_email ) {
    add_filter( 'woocommerce_email_enabled_' . $wc_email->id, '__return_false' );
}
$no_job = fn( $pre, $hook, $job_args, $group ) => ActionSchedulerQueue::HOOK === $hook && ActionSchedulerQueue::GROUP === $group ? 1 : $pre;
add_filter( 'pre_as_enqueue_async_action', $no_job, 10, 4 );
add_filter( 'pre_as_schedule_single_action', fn( $pre, $timestamp, $hook, $job_args, $group ) => $no_job( $pre, $hook, $job_args, $group ), 10, 5 );

$domain = 'x' . wp_rand( 1000, 9999 ) . '.test';
$flows  = [];
$orders = [];
$users  = [];
$claims = [];

$fails = 0;
$ok    = function ( bool $pass, string $what ) use ( &$fails ) {
    echo ( $pass ? 'PASS ' : 'FAIL ' ), $what, "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    $fails += $pass ? 0 : 1;
};

$cleanup = function () use ( $wpdb, &$flows, &$orders, &$users, &$claims ) {
    foreach ( $claims as list( $flow_id, $key ) ) {
        TriggerClaimStore::release( $flow_id, $key );
    }
    foreach ( $flows as $flow_id ) {
        WorkflowStore::delete( $flow_id );
        $run_ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . RunStore::table() . ' WHERE workflow_id = %d', $flow_id ) ) );
        if ( $run_ids ) {
            RunStore::delete_with_steps( $run_ids );
        }
    }
    foreach ( $orders as $order_id ) {
        $saved = wc_get_order( $order_id );
        if ( $saved ) {
            $saved->delete( true );
        }
    }
    require_once ABSPATH . 'wp-admin/includes/user.php';
    foreach ( $users as $user_id ) {
        wp_delete_user( $user_id );
    }
};
register_shutdown_function( $cleanup );

/** An inactive workflow named `check-stop <name>`: Order created → Add order note. */
$flow = function ( string $name ) use ( &$flows ): int {
    $graph = GraphSchema::prepare(
        [
            'nodes' => [
                [
                    'id'       => 'trigger',
                    'kind'     => 'trigger',
                    'position' => [
                        'x' => 0,
                        'y' => 0,
                    ],
                    'data'     => [
                        'block'  => 'order_created',
                        'config' => [],
                    ],
                ],
                [
                    'id'       => 'note',
                    'kind'     => 'action',
                    'position' => [
                        'x' => 0,
                        'y' => 100,
                    ],
                    'data'     => [
                        'block'  => 'add_order_note',
                        'config' => [
                            'type' => 'private',
                            'note' => 'check-stop',
                        ],
                    ],
                ],
            ],
            'edges' => [
                [
                    'id'     => 'e-note',
                    'source' => 'trigger',
                    'target' => 'note',
                ],
            ],
        ]
    );
    $made  = WorkflowStore::create( 'check-stop ' . $name, $graph );
    if ( is_wp_error( $made ) ) {
        WP_CLI::error( 'Could not create a workflow: ' . $made->get_error_message() );
    }
    $flows[] = (int) $made['id'];
    return (int) $made['id'];
};

/** A run row of this workflow about `$subject`, in this status; its id. */
$run       = function ( int $flow_id, string $subject, string $status, array $scope = [] ): int {
    $id = RunStore::create(
        [
            'workflow_id' => $flow_id,
            'version_id'  => WorkflowStore::latest_version_id( $flow_id ),
            'trigger_id'  => 'order_created',
            'subject'     => $subject,
            'scope'       => $scope,
        ]
    );
    RunStore::save(
        $id,
        [
            'status'     => $status,
            'wait_until' => RunStore::STATUS_WAITING === $status ? gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) : null,
        ]
    );
    return $id;
};
$status_of = fn( int $id ) => (string) ( RunStore::find( $id )['status'] ?? '' );

/** A new account; its id. */
$account = function ( string $login, string $email ) use ( &$users, $domain ): int {
    $id = wp_insert_user(
        [
            'user_login' => $login . '-' . $domain,
            'user_email' => $email,
            'user_pass'  => wp_generate_password(),
            'role'       => 'customer',
        ]
    );
    if ( is_wp_error( $id ) ) {
        WP_CLI::error( 'Could not create an account: ' . $id->get_error_message() );
    }
    $users[] = $id;
    return $id;
};

/** A new order billed to this email for this account (0 = a guest); its id. */
$order = function ( string $email, int $user_id ) use ( &$orders ): int {
    $made = wc_create_order( [ 'customer_id' => $user_id ] );
    $made->set_billing_email( $email );
    $made->set_total( '10' );
    $made->save();
    $orders[] = $made->get_id();
    return $made->get_id();
};

/**
 * Stop waiting runs as this run's step, about this order's customer; `$how` is `run` or `test`.
 *
 * @param int    $run_id
 * @param int    $order_id
 * @param int[]  $workflows
 * @param string $how
 */
$stop = function ( int $run_id, int $order_id, array $workflows, string $how = 'run' ) {
    $scope = new Scope(
        [
            'trigger' => [
                'order'    => new Ref( 'order', (string) $order_id ),
                'customer' => new Ref( 'customer', 'order:' . $order_id ),
            ],
        ],
        new RefResolver()
    );
    $scope->set_current_step( $run_id, 'stop', 'stop', '' );
    $step = new StopWaitingRuns();
    return 'test' === $how ? $step->test( $scope, [ 'workflows' => $workflows ] ) : $step->run( $scope, [ 'workflows' => $workflows ] );
};

if ( 'measure' === $phase ) {
    $flow_id = $flow( 'measure' );
    // One stop for a person with this many orders: its query count, with the options cache warmed by a stop before it.
    $measure = function ( string $name, int $orders ) use ( $account, $order, $run, $stop, $status_of, $ok, $domain, $flow_id, $wpdb ): int {
        $user_id = $account( $name, "{$name}@{$domain}" );
        for ( $i = 0; $i < $orders; $i++ ) {
            $last = $order( "{$name}@{$domain}", $user_id );
        }
        $waiting = $run( $flow_id, 'order:' . $last, RunStore::STATUS_WAITING );
        $self    = $run( $flow_id, 'order:' . $last, RunStore::STATUS_RUNNING );
        $before  = $wpdb->num_queries;
        $result  = $stop( $self, $last, [ $flow_id ] );
        $queries = $wpdb->num_queries - $before;
        $ok( 1 === ( $result->outputs()['count'] ?? null ) && RunStore::STATUS_CANCELLED === $status_of( $waiting ), "measure: {$name}'s waiting run ends" );
        return $queries;
    };
    $measure( 'warm', 1 );
    $one  = $measure( 'one', 1 );
    $many = $measure( 'many', 200 );
    echo "MEASURE Stop waiting runs: {$one} queries with 1 order, {$many} with 200\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    $ok( $one === $many, "measure: 200 orders take as many queries as 1 ({$many} and {$one})" );
} else {
    $flow_b = $flow( 'B' );
    $flow_c = $flow( 'C' );
    $flow_s = $flow( 'S' );

    // Ann: an account, one order billed to her login email and one to another email. Bea: a guest. Cid: an account, an order with no email.
    $ann       = $account( 'ann', 'ann@' . $domain );
    $ann_order = $order( 'ann@' . $domain, $ann );
    $ann_other = $order( 'work@' . $domain, $ann );
    $bea_order = $order( 'bea@' . $domain, 0 );
    $cid       = $account( 'cid', 'cid@' . $domain );
    $cid_order = $order( '', $cid );

    $self        = $run( $flow_s, 'order:' . $ann_order, RunStore::STATUS_RUNNING );
    $ann_runs    = [
        'her order'                            => $run( $flow_b, 'order:' . $ann_order, RunStore::STATUS_WAITING ),
        'her order billed to another email'    => $run( $flow_b, 'order:' . $ann_other, RunStore::STATUS_WAITING ),
        'her account'                          => $run( $flow_b, 'user:' . $ann, RunStore::STATUS_WAITING ),
        'her account in the stopping workflow' => $run( $flow_s, 'user:' . $ann, RunStore::STATUS_WAITING ),
    ];
    $left_runs   = [
        'her queued run'                            => [ $run( $flow_b, 'order:' . $ann_order, RunStore::STATUS_QUEUED ), RunStore::STATUS_QUEUED ],
        'her run in a workflow not chosen'          => [ $run( $flow_c, 'order:' . $ann_order, RunStore::STATUS_WAITING ), RunStore::STATUS_WAITING ],
        'Bea’s order'                               => [ $run( $flow_b, 'order:' . $bea_order, RunStore::STATUS_WAITING ), RunStore::STATUS_WAITING ],
        'an interval run (For each over customers)' => [ $run( $flow_b, 'interval:' . time(), RunStore::STATUS_WAITING ), RunStore::STATUS_WAITING ],
        'the stopping run itself'                   => [ $self, RunStore::STATUS_RUNNING ],
    ];
    $order_claim = 'order:' . $ann_order;
    TriggerClaimStore::claim( $flow_b, $order_claim );
    $claims[] = [ $flow_b, $order_claim ];

    $tested = $stop( $self, $ann_order, [ $flow_b, $flow_s ], 'test' );
    $ok( count( $ann_runs ) === ( $tested->outputs()['count'] ?? null ) && RunStore::STATUS_WAITING === $status_of( $ann_runs['her order'] ), 'test run: counts ' . count( $ann_runs ) . ' runs and ends none (' . wp_json_encode( $tested->outputs() ) . ')' );

    $result = $stop( $self, $ann_order, [ $flow_b, $flow_s ] );
    $ok( $result->is_ok() && count( $ann_runs ) === ( $result->outputs()['count'] ?? null ), 'Ann: ' . count( $ann_runs ) . ' runs stopped (' . wp_json_encode( $result->outputs() ) . ')' );
    foreach ( $ann_runs as $what => $id ) {
        $ok( RunStore::STATUS_CANCELLED === $status_of( $id ), "Ann: {$what} → cancelled" );
    }
    foreach ( $left_runs as $what => list( $id, $status ) ) {
        $ok( $status === $status_of( $id ), "Ann: {$what} stays {$status} ({$status_of( $id )})" );
    }
    $reason = sprintf( 'Stopped by “check-stop S” (run #%d).', $self );
    $ok( RunStore::find( $ann_runs['her account'] )['error'] === $reason, "the reason: {$reason}" );
    $ok( TriggerClaimStore::any( $flow_b, [ $order_claim ] ), 'the Order status changed once-per-order claim stays' );

    // Bea, a guest: her order and her milestone run (the guest claim key); its claim stays.
    $guest_key = TriggerClaimStore::email_key( 'bea@' . $domain );
    TriggerClaimStore::claim( $flow_b, $guest_key );
    $claims[] = [ $flow_b, $guest_key ];
    // A due run that has started (waiting at a step): only an unstarted one gives its claim back.
    $milestone = $run(
        $flow_b,
        $guest_key,
        RunStore::STATUS_WAITING,
        [
            'trigger' => [
                DueTiming::ITEM      => 1,
                DueTiming::CLAIM_KEY => $guest_key,
            ],
        ]
    );
    RunStepStore::finish( RunStepStore::start( $milestone, 'wait', 0, [] ), RunStepStore::STATUS_WAITING );
    $bea_self = $run( $flow_s, 'order:' . $bea_order, RunStore::STATUS_RUNNING );
    $result   = $stop( $bea_self, $bea_order, [ $flow_b ] );
    $ok( 2 === ( $result->outputs()['count'] ?? null ) && RunStore::STATUS_CANCELLED === $status_of( $left_runs['Bea’s order'][0] ) && RunStore::STATUS_CANCELLED === $status_of( $milestone ), 'Bea (guest): her order run and her milestone run stopped' );
    $ok( TriggerClaimStore::any( $flow_b, [ $guest_key ] ), 'Bea: the milestone claim stays' );

    // Cid: an account whose order has no email is found by the account.
    $cid_runs = [ $run( $flow_b, 'order:' . $cid_order, RunStore::STATUS_WAITING ), $run( $flow_b, 'user:' . $cid, RunStore::STATUS_WAITING ) ];
    $cid_self = $run( $flow_s, 'order:' . $cid_order, RunStore::STATUS_RUNNING );
    $result   = $stop( $cid_self, $cid_order, [ $flow_b ] );
    $ok( 2 === ( $result->outputs()['count'] ?? null ) && [ RunStore::STATUS_CANCELLED, RunStore::STATUS_CANCELLED ] === array_map( $status_of, $cid_runs ), 'Cid (no email): his order run and account run stopped by the account' );

    // A guest order with neither email nor account is skipped.
    $nobody = $order( '', 0 );
    $result = $stop( $run( $flow_s, 'order:' . $nobody, RunStore::STATUS_RUNNING ), $nobody, [ $flow_b ] );
    $ok( $result->is_skipped() && 'The customer has no email address or account.' === $result->message(), 'no email and no account: skipped' );
}

if ( $fails ) {
    WP_CLI::error( "{$fails} check(s) failed." );
}
WP_CLI::success( 'Stop waiting runs checks passed.' );
