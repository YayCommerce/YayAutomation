<?php
/**
 * For check-due-dates.sh, in wp-cli: phase `run` (a Reward expires workflow, 20,000 rewards, two sweeps, a hidden workflow never swept,
 * EXPLAIN, reported changes, a held run, two requests on one locked run; then Customer birthday: 20,000 users, sweeps this year and
 * next, EXPLAIN, and three yearly follow-ups), phase `cleanup`, and `lock-claim` / `lock-move`, the
 * two requests `run` starts while it holds a run row.
 *
 * @package YayMatik
 */

// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- check rows.

require_once __DIR__ . '/check-run.php';
require_once __DIR__ . '/lib/due-dev.php';

use YayMatik\Workflow\Core\Runtime\Cancellation;
use YayMatik\Workflow\Core\Runtime\DbRunRepository;
use YayMatik\Workflow\Core\Runtime\DueChangeJob;
use YayMatik\Workflow\Core\Runtime\DueChanges;
use YayMatik\Workflow\Core\Runtime\DueFollow;
use YayMatik\Workflow\Core\Runtime\DueMove;
use YayMatik\Workflow\Core\Runtime\DueSweep;
use YayMatik\Workflow\Core\Runtime\DueTiming;
use YayMatik\Workflow\Core\Runtime\GraphSource;
use YayMatik\Workflow\Core\Runtime\VersionGraphSource;
use YayMatik\Workflow\Core\Steps\StepRegistry;
use YayMatik\Workflow\Core\Storage\DueRunStore;
use YayMatik\Workflow\Core\Storage\RunStore;
use YayMatik\Workflow\Core\Storage\Schema;
use YayMatik\Workflow\Core\Storage\WorkflowStore;

const CHECK_DUE_TRIGGER = YAYMATIK_DUE_TRIGGERS[0];
const CHECK_DUE_PREFIX  = 'Check due dates:';
const CHECK_DUE_STATE   = 'yaymatik_check_due_dates';
const CHECK_DUE_NAME    = 'check-due-dates-';
const CHECK_DUE_REWARDS = 20000;
const CHECK_DUE_DAYS    = 30;
// The yearly part: Customer birthday, bulk users by this login prefix, a fake today far from the browser steps' dates too.
const CHECK_DUE_BIRTHDAY = YAYMATIK_DUE_TRIGGERS[1];
const CHECK_DUE_USERS    = 'check-due-y-';
const CHECK_DUE_Y_TODAY  = '2031-03-07';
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

// The real code of each request, in its own process and connection, at the real time.
if ( 'lock-claim' === $phase ) {
    echo RunStore::claim( (int) $args[1] ) ? 'claimed' : 'not claimed', "\n";
    return;
}
if ( 'lock-move' === $phase ) {
    $trigger = StepRegistry::get( CHECK_DUE_TRIGGER );
    $item    = ( new YayMatik\Workflow\Extension\Run\DueList( new Yaymatik_Due_Clock( time() ) ) )->find( $trigger, (string) $args[2] );
    $runs    = new DbRunRepository();
    $follow  = new DueFollow( $runs, new VersionGraphSource(), new Yaymatik_Due_Queue( time() ), new Yaymatik_Due_Clock( time() ), [ StepRegistry::class, 'get' ] );
    echo $follow->move( (int) $args[1], $trigger, (array) $item, false ), "\n";
    return;
}

if ( 'cleanup' === $phase ) {
    $state = (array) get_option( CHECK_DUE_STATE, [] );
    $flows = array_map( 'intval', (array) ( $state['flows'] ?? [] ) );
    if ( $flows ) {
        $wpdb->query( 'DELETE FROM ' . Schema::table( Schema::TRIGGER_CLAIMS ) . ' WHERE workflow_id IN (' . implode( ',', $flows ) . ')' );
        $wpdb->query( 'DELETE FROM ' . DueRunStore::table() . ' WHERE workflow_id IN (' . implode( ',', $flows ) . ')' );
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
    $option = DueSweep::SWEPT . CHECK_DUE_TRIGGER;
    if ( array_key_exists( 'swept', $state ) && false !== $state['swept'] ) {
        update_option( $option, $state['swept'], false );
    } else {
        delete_option( $option );
    }
    $option = DueSweep::SWEPT . CHECK_DUE_BIRTHDAY;
    if ( array_key_exists( 'birthday_swept', $state ) && false !== $state['birthday_swept'] ) {
        update_option( $option, $state['birthday_swept'], false );
    } else {
        delete_option( $option );
    }
    $users = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT ID FROM %i WHERE user_login LIKE %s', $wpdb->users, $wpdb->esc_like( CHECK_DUE_USERS ) . '%' ) ) );
    $dates = Acme_Rewards::dates_table();
    $known = (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $dates ) );
    foreach ( array_chunk( $users, 1000 ) as $chunk ) {
        if ( $known ) {
            $wpdb->query( "DELETE FROM {$dates} WHERE user_id IN (" . implode( ',', $chunk ) . ')' );
        }
        $wpdb->query( "DELETE FROM {$wpdb->usermeta} WHERE user_id IN (" . implode( ',', $chunk ) . ')' );
        $wpdb->query( "DELETE FROM {$wpdb->users} WHERE ID IN (" . implode( ',', $chunk ) . ')' );
    }
    echo 'Cleaned up ', count( $users ), " users.\n";
    if ( ! empty( $state['customer'] ) ) {
        require_once ABSPATH . 'wp-admin/includes/user.php';
        wp_delete_user( (int) $state['customer'] );
    }
    delete_option( CHECK_DUE_STATE );
    echo 'Cleaned up ', count( $ids ), " rewards.\n";
    return;
}

yaymatik_due_dev_only();
$others = array_column( WorkflowStore::active_for_trigger( CHECK_DUE_TRIGGER ), 'id' );
if ( $others ) {
    echo 'FAIL active workflows on Reward expires already (', implode( ', ', $others ), "): run ./run.sh due-reset first\n";
    return;
}
$others = array_column( WorkflowStore::active_for_trigger( CHECK_DUE_BIRTHDAY ), 'id' );
if ( $others ) {
    echo 'FAIL active workflows on Customer birthday already (', implode( ', ', $others ), "): run ./run.sh due-reset first\n";
    return;
}
$state = [
    'swept'          => get_option( DueSweep::SWEPT . CHECK_DUE_TRIGGER ),
    'birthday_swept' => get_option( DueSweep::SWEPT . CHECK_DUE_BIRTHDAY ),
];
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
                'block'  => CHECK_DUE_TRIGGER,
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
update_option( DueSweep::SWEPT . CHECK_DUE_TRIGGER, DueTiming::shift( CHECK_DUE_TODAY, -1 ), false );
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
$ok( CHECK_DUE_TODAY === get_option( DueSweep::SWEPT . CHECK_DUE_TRIGGER ), 'the finished chain marks ' . CHECK_DUE_TODAY . ' swept' );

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

// The run links the sweep wrote, looked up as a change job (any workflow) and a sweep page (its workflows) do, on KEY item. A
// link stays with its run, so a site holds a month of them, nearly all for finished runs: 20,000 such runs and links are added
// for the EXPLAIN (with this day's 667 alone, MySQL rightly reads the live runs first).
for ( $batch = 0; $batch < CHECK_DUE_REWARDS / 1000; $batch++ ) {
    $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (workflow_id, version_id, trigger_id, subject, status, started_at) SELECT %d, 0, %s, %s, %s, %s FROM ( SELECT 1 FROM %i LIMIT 1000 ) AS n', RunStore::table(), $flow, CHECK_DUE_TRIGGER, 'check-due-filler', RunStore::STATUS_COMPLETED, $now, $wpdb->posts ) );
}
$wpdb->query( $wpdb->prepare( "INSERT INTO %i (run_id, workflow_id, item_hash, due_on) SELECT id, workflow_id, SHA2(CONCAT('filler ', id), 256), DATE_ADD(%s, INTERVAL id %% %d DAY) FROM %i WHERE subject = %s", DueRunStore::table(), CHECK_DUE_TODAY, CHECK_DUE_DAYS, RunStore::table(), 'check-due-filler' ) );
$wpdb->query( 'ANALYZE TABLE ' . DueRunStore::table() );
$live_hashes = array_map( fn( $id ) => DueRunStore::hash( CHECK_DUE_TRIGGER, (string) $id ), $wpdb->get_col( $wpdb->prepare( "SELECT reward_id FROM {$table} WHERE expires_on = %s ORDER BY reward_id LIMIT 200", $due_day ) ) );
$explain     = function ( array $hashes, array $workflow_ids ) use ( $wpdb ): array {
    $sql = 'EXPLAIN SELECT d.run_id, d.workflow_id, d.item_hash, d.due_on, r.status FROM %i d INNER JOIN %i r ON r.id = d.run_id WHERE d.item_hash IN (' . implode( ',', array_fill( 0, count( $hashes ), '%s' ) ) . ')'
        . ( $workflow_ids ? ' AND d.workflow_id IN (' . implode( ',', array_fill( 0, count( $workflow_ids ), '%d' ) ) . ')' : '' ) . " AND r.status IN ('queued','running','waiting')";
    return array_column( (array) $wpdb->get_results( $wpdb->prepare( $sql, array_merge( [ DueRunStore::table(), RunStore::table() ], $hashes, $workflow_ids ) ), ARRAY_A ), null, 'table' );
};
// MySQL picks the cheaper index by count: the links by `item`, or this day's few live runs by `status` and then each link by
// its PRIMARY key. Either way no table is read in full.
foreach ( [
    'the change lookup (a job, 50 rewards)'   => $explain( array_slice( $live_hashes, 0, 50 ), [] ),
    'the report lookup (200 rewards)'         => $explain( $live_hashes, [] ),
    'the page lookup (200 rewards, its flow)' => $explain( $live_hashes, [ $flow ] ),
] as $what => $rows ) {
    $d = $rows['d'] ?? [];
    $r = $rows['r'] ?? [];
    $ok(
        in_array( $d['key'] ?? '', [ 'item', 'PRIMARY' ], true ) && in_array( $d['type'] ?? '', [ 'range', 'ref', 'eq_ref' ], true ) && in_array( $r['type'] ?? '', [ 'range', 'ref', 'eq_ref' ], true ),
        sprintf( '%s reads by index: links by %s (%s, %s rows), runs by %s (%s, %s rows)', $what, $d['key'] ?? 'none', $d['type'] ?? '?', $d['rows'] ?? '?', $r['key'] ?? 'none', $r['type'] ?? '?', $r['rows'] ?? '?' )
    );
}
$wpdb->query( $wpdb->prepare( 'DELETE d FROM %i d INNER JOIN %i r ON r.id = d.run_id WHERE r.subject = %s', DueRunStore::table(), RunStore::table(), 'check-due-filler' ) );
$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE subject = %s', RunStore::table(), 'check-due-filler' ) );

// 5,000 rewards changed that no run follows: the report reads only the run links, so no job and no find.
$jobs    = [];
$record  = function ( int $at, string $hook, array $job ) use ( &$jobs ): void {
    $jobs[] = $job;
};
$changes = new DueChanges( new DbRunRepository(), new Yaymatik_Due_Clock( time() ), fn() => null, [ StepRegistry::class, 'get' ], $record );
$quiet   = $wpdb->get_col( $wpdb->prepare( "SELECT reward_id FROM {$table} WHERE expires_on <> %s ORDER BY reward_id LIMIT 5000", $due_day ) );
$start   = microtime( true );
foreach ( $quiet as $reward ) {
    $changes->report( CHECK_DUE_TRIGGER, (string) $reward );
}
$changes->shutdown();
$ok( 5000 === count( $quiet ) && ! $jobs, sprintf( '%d changed rewards no run follows queue %d jobs, so find runs 0 times, in %.2f s', count( $quiet ), count( $jobs ), microtime( true ) - $start ) );

// Rewards of their own for a workflow with a Wait: a day no other reward is due, swept with every query logged.
WorkflowStore::deactivate( $flow );
$wait_graph            = $graph;
$wait_graph['nodes'][] = [
    'id'       => 'wait',
    'kind'     => 'action',
    'position' => [
        'x' => 0,
        'y' => 75,
    ],
    'data'     => [
        'block'  => 'wait',
        'config' => [
            'delay' => [
                'value' => 1,
                'unit'  => 'days',
            ],
        ],
    ],
];
$wait_graph['edges']   = [
    [
        'id'     => 'e1',
        'source' => 'trigger',
        'target' => 'wait',
    ],
    [
        'id'     => 'e2',
        'source' => 'wait',
        'target' => 'email',
    ],
];
$waits                 = WorkflowStore::create( CHECK_DUE_PREFIX . ' wait (temporary)', $wait_graph );
$waits                 = is_array( $waits ) ? (int) $waits['id'] : 0;
$state['flows'][]      = $waits;
update_option( CHECK_DUE_STATE, $state, false );
$ok( $waits && true === WorkflowStore::activate( $waits ), 'a before-3 workflow with a Wait activates' );
$wait_today = DueTiming::shift( CHECK_DUE_TODAY, 40 );
$wait_due   = DueTiming::shift( $wait_today, 3 );
$mine       = [];
foreach ( [ 'storm', 'hold', 'lock' ] as $name ) {
    $wpdb->insert(
        $wpdb->posts,
        [
            'post_author'   => $customer,
            'post_title'    => 'Free shipping',
            'post_status'   => 'publish',
            'post_name'     => CHECK_DUE_NAME . $name,
            'post_type'     => Acme_Rewards::REWARD,
            'post_date_gmt' => $now,
        ]
    );
    $mine[ $name ] = (int) $wpdb->insert_id;
    $wpdb->insert(
        $table,
        [
            'reward_id'  => $mine[ $name ],
            'user_id'    => $customer,
            'points'     => 200,
            'expires_on' => $wait_due,
        ]
    );
}
update_option( DueSweep::SWEPT . CHECK_DUE_TRIGGER, DueTiming::shift( $wait_today, -1 ), false );
if ( ! defined( 'SAVEQUERIES' ) ) {
    define( 'SAVEQUERIES', true );
}
$wpdb->queries = [];
$runtime       = yaymatik_due_dev_runtime( yaymatik_due_dev_time( $wait_today ) );
$started       = yaymatik_due_dev_sweep( $runtime );
$logged        = array_column( (array) $wpdb->queries, 0 );
$wpdb->queries = [];
$lookups       = count( array_filter( $logged, fn( $sql ) => false !== strpos( $sql, 'FROM `' . DueRunStore::table() . '` d' ) ) );
$page_reads    = count( array_filter( $logged, fn( $sql ) => false !== strpos( $sql, 'FROM `' . $table . '` WHERE expires_on BETWEEN' ) ) );
$ok( 3 === count( $started ) && $page_reads > 0 && $lookups === $page_reads, sprintf( 'a sweep page reads its run links in one query: %d page(s), %d lookup(s), %d run(s) started', $page_reads, $lookups, count( $started ) ) );
yaymatik_due_dev_run( $runtime, $started );
$run_of = [];
foreach ( $started as $run_id ) {
    $run = RunStore::find( $run_id );
    if ( $run && RunStore::STATUS_WAITING === $run['status'] ) {
        $run_of[ array_search( (int) $run['scope']['trigger']['due_item'], $mine, true ) ] = $run_id;
    }
}
$ok( 3 === count( $run_of ), 'the three runs wait on their Wait: ' . count( $run_of ) );
$later   = DueTiming::shift( $wait_due, 2 );
$trigger = StepRegistry::get( CHECK_DUE_TRIGGER );
$link_of = fn( int $run_id ) => (string) $wpdb->get_var( $wpdb->prepare( 'SELECT due_on FROM %i WHERE run_id = %d', DueRunStore::table(), $run_id ) );

// A storm of 200 reports for one reward two days later: one job, one move.
$wpdb->update( $table, [ 'expires_on' => $later ], [ 'reward_id' => $mine['storm'] ] );
$jobs    = [];
$changes = new DueChanges( new DbRunRepository(), new Yaymatik_Due_Clock( time() ), fn() => null, [ StepRegistry::class, 'get' ], $record );
for ( $n = 0; $n < 200; $n++ ) {
    $changes->report( CHECK_DUE_TRIGGER, (string) $mine['storm'] );
}
$changes->shutdown();
$storm  = $run_of['storm'] ?? 0;
$before = (string) ( RunStore::find( $storm )['wait_until'] ?? '' );
$job    = new DueChangeJob( new DbRunRepository(), $runtime['follow'], $runtime['clock'], [ StepRegistry::class, 'get' ], $record, [ Cancellation::class, 'due_gone' ] );
$queued = $jobs;
$jobs   = [];
foreach ( $queued as $args_of ) {
    $job->run( ...$args_of );
}
$after = (string) ( RunStore::find( $storm )['wait_until'] ?? '' );
$ok(
    1 === count( $queued ) && [ $storm ] === $runtime['queue']->moved && ! $jobs && $later === $link_of( $storm ) && strtotime( $after ) - strtotime( $before ) === 2 * DAY_IN_SECONDS,
    sprintf( '200 reports for one reward: %d job, %d move, link on %s, Wait %s → %s', count( $queued ), count( $runtime['queue']->moved ), $link_of( $storm ), $before, $after )
);

// Two requests on one locked run, each in its own process: a Worker taking it (its wait is over) and a second move. Both wait on
// the row this move holds; the move wins, so the Worker finds the wait pushed on and the second move finds the date already moved.
$lock = $run_of['lock'] ?? 0;
$wpdb->update( $table, [ 'expires_on' => $later ], [ 'reward_id' => $mine['lock'] ] );
$wpdb->update( RunStore::table(), [ 'wait_until' => gmdate( 'Y-m-d H:i:s', time() - 60 ) ], [ 'id' => $lock ] );
$children = [];
$waited   = 0;
$graphs   = new class( function () use ( &$children, &$waited, $lock, $mine, $wpdb ) {
    foreach ( [ [ 'lock-claim', $lock ], [ 'lock-move', $lock, $mine['lock'] ] ] as $phase_args ) {
        $pipes      = [];
        // phpcs:ignore Generic.PHP.ForbiddenFunctions.Found, WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- a second request needs its own process and connection.
        $process    = proc_open(
            array_merge( [ 'wp', 'eval-file', __FILE__ ], array_map( 'strval', $phase_args ), [ '--path=' . ABSPATH ] ),
            [
                1 => [ 'pipe', 'w' ],
                2 => [ 'pipe', 'w' ],
            ],
            $pipes
        );
        $children[] = [ $process, $pipes ];
    }
    $until = microtime( true ) + 30;
    while ( $waited < 2 && microtime( true ) < $until ) {
        usleep( 200000 );
        $waited = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM information_schema.innodb_trx WHERE trx_state = 'LOCK WAIT' AND trx_query LIKE %s", '%' . $wpdb->esc_like( RunStore::table() ) . '%' ) );
    }
} ) implements GraphSource {

    /** @var callable */
    private $hold;

    /**
     * @param callable $hold
     */
    public function __construct( callable $hold ) {
        $this->hold = $hold;
    }

    public function graph( int $version_id ): ?array {
        ( $this->hold )();
        return ( new VersionGraphSource() )->graph( $version_id );
    }
};
$follow   = new DueFollow( new DbRunRepository(), $graphs, new Yaymatik_Due_Queue( time() ), new Yaymatik_Due_Clock( time() ), [ StepRegistry::class, 'get' ] );
$answer   = $follow->move( $lock, $trigger, (array) ( new YayMatik\Workflow\Extension\Run\DueList( new Yaymatik_Due_Clock( time() ) ) )->find( $trigger, (string) $mine['lock'] ), false );
$said     = [];
foreach ( $children as list( $process, $pipes ) ) {
    $said[] = trim( (string) stream_get_contents( $pipes[1] ) ) . trim( (string) stream_get_contents( $pipes[2] ) );
    proc_close( $process );
}
$locked = RunStore::find( $lock );
$ok(
    2 === $waited && DueRunStore::MOVED === $answer && [ 'not claimed', DueRunStore::SAME ] === $said && RunStore::STATUS_WAITING === ( $locked['status'] ?? '' ) && $later === $link_of( $lock ),
    sprintf( 'a Worker taking a run and a second move both wait on its locked row (%d waiting); the move holding it wins (%s): the Worker says "%s", the second move "%s", the run is %s on %s', $waited, $answer, $said[0] ?? '?', $said[1] ?? '?', $locked['status'] ?? 'gone', $link_of( $lock ) )
);

// Unreported, the check before the email holds the run; an Update then cancels it and its claim stays, as a step ran.
$hold = $run_of['hold'] ?? 0;
$wpdb->update( $table, [ 'expires_on' => $later ], [ 'reward_id' => $mine['hold'] ] );
$wpdb->update( RunStore::table(), [ 'wait_until' => gmdate( 'Y-m-d H:i:s', time() - 60 ) ], [ 'id' => $hold ] );
yaymatik_due_dev_run( $runtime, [ $hold ] );
$held = RunStore::find( $hold );
$ok( $held && RunStore::STATUS_WAITING === $held['status'] && DueMove::HOLD === DueMove::state( $held ) && $later === $link_of( $hold ), 'the check before the email holds the run, linked to ' . $link_of( $hold ) . ': ' . ( $held ? $held['status'] . ', ' . DueMove::state( $held ) : 'none' ) );
$key = (string) ( $held['scope']['trigger']['claim_key'] ?? '' );
Cancellation::waiting( $waits, Cancellation::updated() );
$claim = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE workflow_id = %d AND subject = %s', Schema::table( Schema::TRIGGER_CLAIMS ), $waits, $key ) );
$ok( RunStore::STATUS_CANCELLED === ( RunStore::find( $hold )['status'] ?? '' ) && 1 === $claim, "an Update cancels the held run and its claim on {$later} stays: {$claim}" );
update_option( CHECK_DUE_STATE, $state, false );
WorkflowStore::deactivate( $waits );

// Yearly: 20,000 customers with a birthday over 30 month-days in turn, written in bulk, and a before-3 Customer birthday workflow.
$acme = Acme_Rewards::instance();
$acme->install_dates();
$dates = Acme_Rewards::dates_table();
$start = microtime( true );
for ( $batch = 0; $batch < CHECK_DUE_REWARDS / 1000; $batch++ ) {
    $values = [];
    for ( $n = 0; $n < 1000; $n++ ) {
        $login    = CHECK_DUE_USERS . ( $batch * 1000 + $n );
        $values[] = $wpdb->prepare( "(%s, '', %s, %s, %s, %s)", $login, $login, $login . '@example.test', $now, $login );
    }
    $wpdb->query( "INSERT INTO {$wpdb->users} (user_login, user_pass, user_nicename, user_email, user_registered, display_name) VALUES " . implode( ',', $values ) );
}
$wpdb->query(
    $wpdb->prepare(
        "INSERT INTO {$dates} (kind, user_id, md, since_year) SELECT 'birthday', ID, DATE_FORMAT(DATE_ADD('2031-03-01', INTERVAL ( CAST( SUBSTRING( user_login, %d ) AS UNSIGNED ) %% %d ) DAY), '%%m-%%d'), NULL FROM {$wpdb->users} WHERE user_login LIKE %s",
        strlen( CHECK_DUE_USERS ) + 1,
        CHECK_DUE_DAYS,
        $wpdb->esc_like( CHECK_DUE_USERS ) . '%'
    )
);
$y_due_day = DueTiming::shift( CHECK_DUE_Y_TODAY, 3 );
$y_md      = substr( $y_due_day, 5 );
$y_due     = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$dates} WHERE kind = 'birthday' AND md = %s", $y_md ) );
$ok( $y_due > 600, sprintf( '%d customers with a birthday over %d month-days written in %.1f s; %d on %s', CHECK_DUE_REWARDS, CHECK_DUE_DAYS, microtime( true ) - $start, $y_due, $y_md ) );

$y_graph                                   = $graph;
$y_graph['nodes'][0]['data']['block']      = CHECK_DUE_BIRTHDAY;
$birthday                                  = WorkflowStore::create( CHECK_DUE_PREFIX . ' birthday before 3 (temporary)', $y_graph );
$birthday                                  = is_array( $birthday ) ? (int) $birthday['id'] : 0;
$state['flows'][]                          = $birthday;
update_option( CHECK_DUE_STATE, $state, false );
$ok( $birthday && true === WorkflowStore::activate( $birthday ), 'a before-3 workflow on Customer birthday activates' );

$y_sweep = function ( string $day ) use ( $wpdb, $birthday ): array {
    update_option( DueSweep::SWEPT . CHECK_DUE_BIRTHDAY, DueTiming::shift( $day, -1 ), false );
    $runtime = yaymatik_due_dev_runtime( yaymatik_due_dev_time( $day ) );
    $slowest = 0.0;
    $start   = microtime( true );
    $started = yaymatik_due_dev_sweep( $runtime, $slowest );
    return [ $started, $slowest, microtime( true ) - $start, $runtime ];
};
$y_runs = fn( string $due_day ) => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE workflow_id = %d AND JSON_UNQUOTE(JSON_EXTRACT(scope, '$.trigger.due_date')) = %s", RunStore::table(), $birthday, $due_day ) );
list( $started, $slowest, $took ) = $y_sweep( CHECK_DUE_Y_TODAY );
$ok( count( $started ) === $y_due && $y_runs( $y_due_day ) === $y_due, sprintf( 'the sweep of %s starts one run per birthday on %s: %d runs, in %.1f s', CHECK_DUE_Y_TODAY, $y_md, $y_runs( $y_due_day ), $took ) );
$ok( $slowest < 1.0, sprintf( 'the slowest yearly page (200 customers) took %.2f s, under 1 s', $slowest ) );
$y_claims = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE workflow_id = %d AND subject LIKE %s AND expires_on = %s', Schema::table( Schema::TRIGGER_CLAIMS ), $birthday, 'due:%', '2033-01-02' ) );
$ok( $y_claims === $y_due, "each yearly run holds a claim that expires 2033-01-02, 2 January two years on: {$y_claims}" );
list( $again ) = $y_sweep( CHECK_DUE_Y_TODAY );
$ok( ! $again, 'a second yearly sweep of the same day starts none: ' . count( $again ) );
// The run limit counts real hours: last year's runs, started a moment ago, are dated back a year.
$wpdb->query( $wpdb->prepare( 'UPDATE %i SET started_at = DATE_SUB(started_at, INTERVAL 1 YEAR) WHERE workflow_id = %d', RunStore::table(), $birthday ) );
$next_year = DueTiming::shift( CHECK_DUE_Y_TODAY, 366 );
list( $next )      = $y_sweep( $next_year );
$ok( count( $next ) === $y_due && $y_runs( '2032-03-10' ) === $y_due, sprintf( 'the same day next year (%s) starts one per birthday again, beside last year’s runs: %d', $next_year, count( $next ) ) );

$last = $wpdb->get_row( $wpdb->prepare( "SELECT user_id, md FROM {$dates} WHERE kind = 'birthday' AND md = %s ORDER BY user_id LIMIT 199, 1", $y_md ), ARRAY_A );
$plan = $wpdb->get_row( $wpdb->prepare( 'EXPLAIN SELECT user_id, md, since_year FROM %i WHERE kind = %s AND md BETWEEN %s AND %s AND ( md > %s OR ( md = %s AND user_id > %d ) ) ORDER BY md, user_id LIMIT 200', $dates, 'birthday', $y_md, $y_md, $y_md, $y_md, (int) $last['user_id'] ), ARRAY_A );
$ok( 'md' === ( $plan['key'] ?? '' ), 'the birthday list uses KEY md: key ' . ( $plan['key'] ?? 'none' ) . ', type ' . ( $plan['type'] ?? '?' ) . ', rows ' . ( $plan['rows'] ?? '?' ) );
WorkflowStore::deactivate( $birthday );

// Yearly follow-ups on a Wait workflow, each customer on a month-day no bulk customer has.
$y_wait                             = $wait_graph;
$y_wait['nodes'][0]['data']['block'] = CHECK_DUE_BIRTHDAY;
$y_waits                            = WorkflowStore::create( CHECK_DUE_PREFIX . ' birthday wait (temporary)', $y_wait );
$y_waits                            = is_array( $y_waits ) ? (int) $y_waits['id'] : 0;
$state['flows'][]                   = $y_waits;
update_option( CHECK_DUE_STATE, $state, false );
$ok( $y_waits && true === WorkflowStore::activate( $y_waits ), 'a before-3 Customer birthday workflow with a Wait activates' );
$person = function ( string $name, string $md ) use ( $wpdb, $acme, $now ): int {
    $wpdb->insert(
        $wpdb->users,
        [
            'user_login'      => CHECK_DUE_USERS . $name,
            'user_email'      => CHECK_DUE_USERS . $name . '@example.test',
            'user_registered' => $now,
        ]
    );
    $id = (int) $wpdb->insert_id;
    $acme->save_date( 'birthday', $id, $md, null );
    return $id;
};
$run_of_person = function ( int $user, array $started ): int {
    foreach ( $started as $run_id ) {
        $run = RunStore::find( $run_id );
        if ( $run && (string) $user === (string) ( $run['scope']['trigger']['due_item'] ?? '' ) ) {
            return (int) $run_id;
        }
    }
    return 0;
};
$y_link = fn( int $run_id ) => (string) $wpdb->get_var( $wpdb->prepare( 'SELECT due_on FROM %i WHERE run_id = %d', DueRunStore::table(), $run_id ) );
$y_key  = fn( int $run_id ) => $wpdb->get_results( $wpdb->prepare( 'SELECT subject, expires_on FROM %i WHERE workflow_id = %d AND subject = %s', Schema::table( Schema::TRIGGER_CLAIMS ), $y_waits, (string) ( RunStore::find( $run_id )['scope']['trigger']['claim_key'] ?? '' ) ), ARRAY_A );

// (a) Edited after its run completed: the sweep of the new fire day starts none.
$a                          = $person( 'a', '06-10' );
list( $started, , , $rt )  = $y_sweep( '2031-06-07' );
$a_run                      = $run_of_person( $a, $started );
yaymatik_due_dev_run( $rt, [ $a_run ] );
$wpdb->update( RunStore::table(), [ 'wait_until' => gmdate( 'Y-m-d H:i:s', time() - 60 ) ], [ 'id' => $a_run ] );
yaymatik_due_dev_run( yaymatik_due_dev_runtime( yaymatik_due_dev_time( '2031-06-08' ) ), [ $a_run ] );
$acme->save_date( 'birthday', $a, '06-20', null );
list( $after_edit ) = $y_sweep( '2031-06-17' );
$ok( RunStore::STATUS_COMPLETED === ( RunStore::find( $a_run )['status'] ?? '' ) && ! $after_edit, 'a birthday edited after its run completed: the sweep of the new fire day starts none: ' . count( $after_edit ) );

// (b) A waiting run moved 60 days inside the year: still waiting, the same claim row, linked to the new day.
$b                         = $person( 'b', '07-10' );
list( $started, , , $rt ) = $y_sweep( '2031-07-07' );
$b_run                     = $run_of_person( $b, $started );
yaymatik_due_dev_run( $rt, [ $b_run ] );
$claim_before = $y_key( $b_run );
$acme->save_date( 'birthday', $b, '09-08', null );
$b_job = new DueChangeJob( new DbRunRepository(), $rt['follow'], $rt['clock'], [ StepRegistry::class, 'get' ], function () {}, [ Cancellation::class, 'due_gone' ] );
$b_job->run( CHECK_DUE_BIRTHDAY, [ (string) $b ], 0, 0 );
$b_now = RunStore::find( $b_run );
$ok(
    RunStore::STATUS_WAITING === ( $b_now['status'] ?? '' ) && 1 === count( $claim_before ) && $claim_before === $y_key( $b_run ) && '2033-01-02' === ( $claim_before[0]['expires_on'] ?? '' ) && '2031-09-08' === $y_link( $b_run ),
    sprintf( 'a waiting run moved 60 days inside its year still waits (%s), on one claim row with the same key and expiry (%s), linked to %s', $b_now['status'] ?? 'gone', $claim_before[0]['expires_on'] ?? 'none', $y_link( $b_run ) )
);

// (c) Last year's waiting run: this year's sweep neither moves nor ends it, and starts one new run.
$c                         = $person( 'c', '08-10' );
list( $started, , , $rt ) = $y_sweep( '2031-08-07' );
$c_run                     = $run_of_person( $c, $started );
yaymatik_due_dev_run( $rt, [ $c_run ] );
$wpdb->update( RunStore::table(), [ 'wait_until' => '2032-12-01 07:00:00' ], [ 'id' => $c_run ] );
list( $started ) = $y_sweep( '2032-08-07' );
$c_new           = $run_of_person( $c, $started );
$c_old           = RunStore::find( $c_run );
$ok(
    $c_new && RunStore::STATUS_WAITING === ( $c_old['status'] ?? '' ) && '2032-12-01 07:00:00' === ( $c_old['wait_until'] ?? '' ) && '2031-08-10' === $y_link( $c_run ) && '2032-08-10' === $y_link( $c_new ),
    sprintf( 'last year’s waiting run stays %s on %s; this year’s sweep starts run %d on %s', $c_old['status'] ?? 'gone', $y_link( $c_run ), $c_new, $c_new ? $y_link( $c_new ) : 'none' )
);
WorkflowStore::deactivate( $y_waits );
update_option( CHECK_DUE_STATE, $state, false );
echo $fails ? "{$fails} check(s) failed.\n" : '';
