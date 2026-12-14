<?php
/**
 * Interval trigger (wp-cli), one phase per call; check-interval.sh drives them, with plugin deactivate / activate between.
 *   setup               a temporary active Interval workflow; prints `FLOW <id>`
 *   pending <id> <n>    PASS when the workflow has n pending tick actions in group yaymatik
 *   deactivate <id>     turns the workflow off
 *   activate <id>       turns it on
 *   delete <id>         deletes it
 *   cleanup             removes every workflow named check-interval*, and their actions
 * Prints PASS / FAIL lines. Run through check-interval.sh.
 *
 * @package YayMatik
 */

use YayMatik\Workflow\Core\Runtime\IntervalJob;
use YayMatik\Workflow\Core\Storage\WorkflowStore;
use YayMatik\Workflow\Triggers\Interval;

// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- a dev check on a wp-env site.

$fails = 0;
$ok    = function ( $pass, $what ) use ( &$fails ) {
    echo ( $pass ? 'PASS ' : 'FAIL ' ), $what, "\n";
    $fails += $pass ? 0 : 1;
};
$node  = function ( string $id, string $kind, string $block, array $config, int $y ) {
    return [
        'id'       => $id,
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
        $id    = (int) $args[1];
        $found = as_get_scheduled_actions(
            [
                'hook'     => IntervalJob::HOOK,
                'args'     => [ $id ],
                'group'    => 'yaymatik',
                'status'   => 'pending',
                'per_page' => -1,
            ],
            'ids'
        );
        $ok( count( $found ) === (int) $args[2], "{$args[2]} pending tick action(s) for workflow {$id} (found " . count( $found ) . ')' );
        break;

    case 'deactivate':
    case 'activate':
    case 'delete':
        $done = WorkflowStore::{$args[0]}( (int) $args[1] );
        $ok( true === $done, "{$args[0]} workflow {$args[1]}" );
        break;

    case 'cleanup':
        foreach ( WorkflowStore::all() as $flow ) {
            if ( 0 === strpos( $flow['name'], 'check-interval' ) ) {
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
