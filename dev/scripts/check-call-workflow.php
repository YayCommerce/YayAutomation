<?php
/**
 * Call workflow on a real site (wp-cli): a caller starts a "Called by workflow" workflow with typed inputs.
 *
 * @package YayMatik
 */

use YayMatik\Workflow\Core\Runtime\Dispatcher;
use YayMatik\Workflow\Core\Runtime\IntervalJob;
use YayMatik\Workflow\Core\Runtime\Runtime;
use YayMatik\Workflow\Core\Storage\RunStepStore;
use YayMatik\Workflow\Core\Storage\RunStore;
use YayMatik\Workflow\Core\Storage\Schema;
use YayMatik\Workflow\Core\Storage\WorkflowStore;
use YayMatik\Workflow\Triggers\CalledBy;
use YayMatik\Workflow\Triggers\Interval;

require_once __DIR__ . '/check-run.php';

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.GlobalVariablesOverride.Prohibited -- a dev check on a wp-env site.

const CHECK_CALL_PREFIX = 'check-call';

global $wpdb;
$fails      = 0;
$ok         = function ( $pass, string $what ) use ( &$fails ) {
    echo ( $pass ? 'PASS ' : 'FAIL ' ), $what, "\n";
    $fails += $pass ? 0 : 1;
};
$node       = fn( string $id, string $kind, string $block, array $config ) => [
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
$edge       = fn( string $source, string $target ) => [
    'id'           => "{$source}-{$target}",
    'source'       => $source,
    'target'       => $target,
    'sourceHandle' => null,
];
$since      = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(MAX(id), 0) FROM %i', RunStore::table() ) );
$flows      = [];
$create     = function ( string $name, array $graph, bool $activate = true ) use ( &$flows ) {
    $flow    = WorkflowStore::create( CHECK_CALL_PREFIX . " {$name} (temporary)", $graph );
    $id      = is_array( $flow ) ? (int) $flow['id'] : 0;
    $flows[] = $id;
    return $id && ( ! $activate || true === WorkflowStore::activate( $id ) ) ? $id : 0;
};
$work       = function ( int $run_id ) {
    $status = '';
    for ( $i = 0; $i < 10; $i++ ) {
        $status = (string) Runtime::worker()->run( $run_id );
        if ( ! in_array( $status, [ 'queued', 'running' ], true ) ) {
            break;
        }
    }
    return $status;
};
$children   = fn( int $flow_id ) => array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE workflow_id = %d AND id > %d ORDER BY id', RunStore::table(), $flow_id, $since ) ) );
$called     = fn( array $inputs, string $block = 'seen' ) => [
    'nodes' => [
        $node( 't', 'trigger', CalledBy::ID, [ 'inputs' => $inputs ] ),
        $node(
            $block,
            'action',
            'set_variable',
            [
                'name'  => 'seen',
                'value' => '{{ trigger.qty }}|{{ trigger.ok }}|{{ trigger.who }}',
            ]
        ),
    ],
    'edges' => [ $edge( 't', $block ) ],
];
$declared   = [
    [
        'label'    => 'Qty',
        'key'      => 'qty',
        'type'     => 'number',
        'required' => true,
    ],
    [
        'label' => 'Ok',
        'key'   => 'ok',
        'type'  => 'boolean',
    ],
    [
        'label' => 'Who',
        'key'   => 'who',
        'type'  => 'email',
    ],
];
$dispatcher = Runtime::dispatcher();
$given      = fn( $qty, $ok_value, $who ) => [
    'qty' => [
        'text'  => (string) $qty,
        'value' => null,
    ],
    'ok'  => [
        'text'  => $ok_value,
        'value' => null,
    ],
    'who' => [
        'text'  => $who,
        'value' => null,
    ],
];

try {
    // Fixtures: a target, and a caller that calls it with inputs.
    $target  = $create( 'target', $called( $declared ) );
    $trigger = ( new Interval() )->sanitize(
        [
            'unit' => 'days',
            'time' => '09:00',
        ]
    );
    $caller  = $create(
        'caller',
        [
            'nodes' => [
                $node( 'trigger', 'trigger', Interval::ID, $trigger ),
                $node(
                    'call',
                    'action',
                    'call_workflow',
                    [
                        'workflow' => (string) $target,
                        'inputs'   => [
                            'qty' => '12',
                            'ok'  => 'yes',
                            'who' => 'Ann@Example.test',
                        ],
                    ]
                ),
            ],
            'edges' => [ $edge( 'trigger', 'call' ) ],
        ]
    );
    $ok( $target && $caller, 'the target and the caller activate' );
    if ( ! $target || ! $caller ) {
        throw new RuntimeException( 'Workflows did not activate.' );
    }

    // One call end to end.
    $wpdb->query( $wpdb->prepare( 'UPDATE %i SET activated_at = activated_at - INTERVAL 2 DAY WHERE id = %d', $wpdb->prefix . 'yaymatik_workflows', $caller ) );
    do_action( IntervalJob::HOOK, $caller );
    $roots = $children( $caller );
    $ok( 1 === count( $roots ), 'the tick starts one caller run' );
    $root = $roots[0] ?? 0;
    $ok( 'completed' === $work( $root ), 'the caller run completes' );
    $kids = $children( $target );
    $ok( 1 === count( $kids ), 'the target has one run' );
    $kid = $kids[0] ?? 0;
    $row = RunStore::find( $kid );
    $ok( $row && 0 === strpos( (string) $row['subject'], 'call:' ) && (int) $row['parent_run_id'] === $root, 'the child run has a call: subject and the caller as parent (' . ( $row['subject'] ?? '' ) . ')' );
    $ok( 'completed' === $work( $kid ), 'the called run completes' );
    $steps = array_values( array_filter( RunStepStore::for_run( $kid ), fn( $s ) => 'seen' === $s['step_id'] ) );
    $out   = wp_json_encode( $steps[0]['output'] ?? [] );
    $ok( false !== strpos( (string) $out, '12|' ) && false !== stripos( (string) $out, 'ann@example.test' ), 'typed inputs reached the called run: ' . $out );
    $indexed = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE run_id = %d AND email = %s', Schema::table( Schema::RUN_EMAILS ), $kid, 'ann@example.test' ) );
    $ok( 1 === $indexed, 'an email input is in run_emails for the called run' );
    RunStore::anonymize( [ $kid ], 'ann@example.test', [] );
    $trigger_after = RunStore::find( $kid )['scope']['trigger'] ?? [];
    $ok( '[deleted]' === ( $trigger_after['who'] ?? '' ), 'erasing the email blanks the email input of the called run (text a step made from it is the Set variable gap)' );

    // A replayed Call (reopened) finds its child; a finished Call row is never reopened.
    $call_key = substr( (string) $row['subject'], 5 );
    $again    = $dispatcher->call( $target, $given( 12, 'yes', 'ann@example.test' ), $root, $call_key, true );
    $ok( $again->run_id() === $kid && 1 === count( $children( $target ) ), 'replay of an interrupted Call: still one child' );
    $fresh = $dispatcher->call( $target, $given( 12, 'yes', 'ann@example.test' ), $root, $call_key . 'x', false );
    $ok( $fresh->run_id() > 0 && $fresh->run_id() !== $kid, 'a finished Call row is not reopened: a new key starts a new child' );

    // Caller turned off while its child waits: the child still runs.
    $waiting = $dispatcher->call( $target, $given( 3, 'no', 'bo@example.test' ), $root, 'wait.1', false )->run_id();
    WorkflowStore::deactivate( $caller );
    $ok( 'queued' === ( RunStore::find( $waiting )['status'] ?? '' ), 'a started child waits in the queue' );
    $ok( 'completed' === $work( $waiting ), 'the child completes after its caller is turned off' );

    // Refusals.
    $ok( ! $dispatcher->call( $target, $given( '', 'no', '' ), $root, 'req.1', false )->run_id(), 'a required input left empty: no child' );
    $off = $create( 'off', $called( $declared ), false );
    $ok( $off && ! $dispatcher->call( $off, $given( 1, 'no', '' ), $root, 'off.1', false )->run_id(), 'a workflow that is off is refused' );
    $gone = $create( 'gone', $called( $declared ) );
    WorkflowStore::deactivate( $gone );
    WorkflowStore::delete( $gone );
    $ok( ! $dispatcher->call( $gone, $given( 1, 'no', '' ), $root, 'gone.1', false )->run_id(), 'a deleted workflow is refused' );

    // 150 calls from one run (For each): all start, all complete, the target stays active.
    $before  = microtime( true );
    $q0      = $wpdb->num_queries;
    $kids150 = [];
    for ( $i = 1; $i <= 150; $i++ ) {
        $kids150[] = $dispatcher->call( $target, $given( $i, 'yes', "bulk{$i}@example.test" ), $root, "bulk.{$i}", false )->run_id();
    }
    $dispatcher->flush();
    echo 'INFO 150 calls: ', round( microtime( true ) - $before, 2 ), 's, ', $wpdb->num_queries - $q0, " queries\n";
    $ok( 150 === count( array_filter( $kids150 ) ), '150 calls from one run all start' );
    $done = 0;
    foreach ( $kids150 as $run_id ) {
        $done += 'completed' === $work( (int) $run_id ) ? 1 : 0;
    }
    $ok( 150 === $done, 'all 150 called runs complete' );
    $ok( 'active' === WorkflowStore::find( $target )['status'], 'the target is still active' );
    $counts = RunStore::recent_counts( $target, 3600 );
    $ok( 1 === count( $counts['subjects'] ) && isset( $counts['subjects']['call:'] ), 'every call: subject is one bucket in recent_counts' );
    $plan = (array) $wpdb->get_results( $wpdb->prepare( "EXPLAIN SELECT IF(LEFT(subject, 5) = 'call:', 'call:', subject) AS subject, COUNT(*) AS runs FROM %i WHERE workflow_id = %d AND depth > 0 GROUP BY 1", RunStore::table(), $target ), ARRAY_A );
    echo 'INFO EXPLAIN key=', $plan[0]['key'] ?? '-', ' rows=', $plan[0]['rows'] ?? '-', "\n";

    // Depth: each workflow calls the next; the chain stops at the depth limit.
    $chain = [];
    for ( $i = 6; $i >= 0; $i-- ) {
        $graph = [
            'nodes' => [ $node( 't', 'trigger', CalledBy::ID, [ 'inputs' => [] ] ) ],
            'edges' => [],
        ];
        if ( $i < 6 ) {
            $graph['nodes'][] = $node(
                'c',
                'action',
                'call_workflow',
                [
                    'workflow' => (string) $chain[ $i + 1 ],
                    'inputs'   => [],
                ]
            );
            $graph['edges'][] = $edge( 't', 'c' );
        }
        $chain[ $i ] = $create( "chain{$i}", $graph );
    }
    $start = $dispatcher->call( $chain[0], [], $root, 'chain.0', false )->run_id();
    $total = 0;
    $queue = [ $start ];
    while ( $queue ) {
        $run_id = array_shift( $queue );
        $work( (int) $run_id );
        ++$total;
        $queue = array_merge( $queue, array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE parent_run_id = %d AND status = %s', RunStore::table(), $run_id, 'queued' ) ) ) );
    }
    $ok( $total <= Dispatcher::MAX_DEPTH + 1 && $total >= 2, "a chain of 7 workflows stops by the depth limit ({$total} runs)" );

    // The input-key fixture against the real remove_accents.
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file.
    $fixture = json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/tests/fixtures/variables.json' ), true )['inputKeys'] ?? [];
    $bad     = [];
    foreach ( $fixture as $case ) {
        $taken = [];
        $keys  = [];
        foreach ( $case['labels'] as $label ) {
            $keys[]  = CalledBy::key_for( $label, $taken );
            $taken[] = end( $keys );
        }
        if ( $keys !== $case['keys'] ) {
            $bad[] = $case['name'];
        }
    }
    $ok( $fixture && ! $bad, 'the inputKeys fixture matches CalledBy::key_for on this site' . ( $bad ? ': ' . implode( ', ', $bad ) : '' ) );
} catch ( Throwable $e ) {
    $ok( false, 'a step threw: ' . $e->getMessage() );
} finally {
    $dispatcher->flush();
    $left = yaymatik_check_remove_runs( $since, array_filter( $flows ) );
    foreach ( array_filter( $flows ) as $flow_id ) {
        WorkflowStore::deactivate( $flow_id );
        WorkflowStore::delete( $flow_id );
        as_unschedule_all_actions( IntervalJob::HOOK, [ $flow_id ], 'yaymatik' );
    }
    $ok( 0 === (int) ( $left['runs'] ?? 0 ) && 0 === (int) ( $left['jobs'] ?? 0 ), 'the check left no runs or jobs behind' );
}
exit( $fails > 0 ? 1 : 0 );
