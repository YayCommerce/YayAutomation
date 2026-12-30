<?php
/**
 * Data continuity when YayMatik's files are replaced (wp-cli on the throwaway site check-upgrade.sh makes), one phase per call:
 *   seed                   settings and three workflows (order paid and review posted active, one inactive), on the old build
 *   events order|review|rest a paid order, an approved review, then runs the queue (a run waits, the review claim is held),
 *                          adds a tracked cart and an unsubscribe
 *   due-seed               only from a DB 20 build, with acme-rewards active: a due-date workflow (Wait 1 day, then an email), one
 *                          run the old build took to its Wait, one queued run with no job, both claimed with an expiry
 *   due-verify             after the replace, before verify: `due_runs` made and empty, both runs and claims as they were
 *   claims-seed / claims-wait  on the old build: an Order status changed workflow and an order through it; Pro also a milestone (count 2)
 *                          with one person claimed under both keys and an account claimed with an on-hold order, and a Customer
 *                          inactive → Wait 1 day → note run, which claims-wait takes to its Wait
 *   claims-verify          after the replace: both new settings read as off; the order through Order status changed starts again;
 *                          the milestone people start nothing, as a guest or an account; the waiting run completes after a newer order
 *   due-link               the queued run's start check links it; the run DB 20 took to its Wait stays unlinked
 *   snapshot <file>        every `yaymatik%` option, row count + checksum of each YayMatik table, YayMatik user meta
 *   verify <file> <edition> compares with the snapshot (`lite` or `pro`); the review again is refused by its claim
 *   finish                 the waiting run's time is up: it must complete, through its second condition
 *   starts / started <n>   a new paid order; the active workflow must have started one more run
 *   pro <template.json>    resume time set, the login template validates and activates
 *   opens                  each 1.0 workflow opens with the issues 1.0 gave it and saves without reading as edited
 *   controls <edition>     a new workflow: Set variable, then a Switch on the total (big: emails, with an A/B split on Pro;
 *                          else Stop "Low total"), active; three paid orders, one to the unsubscribed address
 *   controls-check <edition> after the queue: each run took its path, Stop ended its run, the unsubscribe still blocks
 *   loop <edition>         a new workflow: For each order item → Set variable, Switch on the item's quantity (≥ 2: [Pro: A/B
 *                          split →] order note; else Wait 1 minute), then the count and a staff email; an order of 3 items
 *   loop-wait              after the queue: the run waits in item 2, with items 1 and 2 stored under their paths
 *   loop-finish <edition>  the wait is up: the run completes through item 3, notes for items 1 and 3, the count is 3
 *   query / query-wait     120 on-hold orders, then a new workflow (Order created → Get orders → For each; item 2 waits): one more order
 *                          starts exactly one run, which waits in item 2
 *   query-finish           after a second update of the same zip: the wait is up, the run completes, every item once, the count
 *   query-pro <edition>    a group and a customer custom-field filter are valid in Pro and refused in Lite
 *   legacy / legacy-check  1.0-shaped workflows: Condition rules on order fields that now declare a query, and Generate coupon
 *   actions / actions-check  order steps in a loop over three orders (Pro: also Update order meta) act on each item, a 1.0 Order created workflow
 *                          without a loop still notes the trigger's order
 *   limit / limit-check    item limit 10 and an order of 12 items: the loop stops at 10 with its note, the run completes
 *   manual                 the 1.0 paid workflow test-runs on its order without moving its stats; a new Manual workflow runs now
 *   template               the inactive 1.0 workflow opens with settings.template null, activates, and its similar list is [];
 *                          deactivated again
 *   interval / interval-check  an active Interval workflow has exactly one pending tick action; after the plugin was deactivated and
 *                          activated again, still exactly one; the workflow is deleted at the end of the check
 *   steps-seed             on the old build: Order note added → Wait 1 day → note, with one run at its Wait; Order paid → Generate
 *                          coupon → a note with its box, with one completed run
 *   steps-verify           after the replace: the waiting run completes, a new note starts a run whose trigger holds the note, and
 *                          a new paid order gives the same coupon outputs and the same box
 * Prints PASS / FAIL lines. Run through check-upgrade.sh.
 *
 * @package YayMatik
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.WP.AlternativeFunctions

use YayMatik\Workflow\Core\Definition\GraphSchema;
use YayMatik\Workflow\Core\Definition\Validator;
use YayMatik\Workflow\Core\Runtime\ActionSchedulerQueue;
use YayMatik\Workflow\Core\Runtime\Runtime;
use YayMatik\Workflow\Core\Storage\CartStore;
use YayMatik\Workflow\Core\Storage\RunStore;
use YayMatik\Workflow\Core\Storage\Schema;
use YayMatik\Workflow\Core\Storage\Settings;
use YayMatik\Workflow\Core\Storage\TriggerClaimStore;
use YayMatik\Workflow\Core\Storage\ConsentStore;
use YayMatik\Workflow\Core\Storage\WorkflowStore;

global $wpdb;
$phase  = $args[0] ?? '';
$tables = [ Schema::WORKFLOWS, Schema::WORKFLOW_VERSIONS, Schema::RUNS, Schema::RUN_STEPS, Schema::UNSUBSCRIBES, Schema::CARTS, Schema::TRIGGER_CLAIMS, Schema::RUN_EMAILS ];

// Keys the new build may write on its first requests, and why; anything else that changed is a failure.
$expected = [
    // Pro adds its daily inactive sweep, so the daily job list changed: Cleanup records it and checks the jobs at once.
    'yaymatik_cleanup_jobs',
    'yaymatik_cleanup_checked_at',
    // Pro's cart tracking state, written on its first licensed boot (D8).
    'yaymatik_cart_tracking_resumed_at',
    'yaymatik_cart_tracking_licensed',
    'yaymatik_cart_tracking_paused',
    // dbDelta adds `run_steps.handle`, `path` and their indexes, `workflows.settings` and `runs.mode`, and DB 10 drops `KEY run_id`; the rows are checked below.
    'yaymatik_db_version',
    $wpdb->prefix . 'yaymatik_runs',
    $wpdb->prefix . 'yaymatik_run_steps',
    $wpdb->prefix . 'yaymatik_workflows',
    // DB 14 adds the consent columns and swaps `email` for `email_channel`; the rows are checked below.
    $wpdb->prefix . 'yaymatik_unsubscribes',
    // DB 20 adds `trigger_claims.expires_on` and its key; the rows are checked below.
    $wpdb->prefix . 'yaymatik_trigger_claims',
];

$fails = 0;
$ok    = function ( bool $pass, string $what ) use ( &$fails ) {
    echo ( $pass ? 'PASS ' : 'FAIL ' ), $what, "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    $fails += $pass ? 0 : 1;
};

/**
 * The trigger, a condition (total ≥ 10), a Wait of `$days` days on its Yes path, the same condition again, then an email to the customer.
 *
 * @param string $trigger
 * @param int    $days
 */
$graph = function ( string $trigger, int $days ): array {
    $node  = fn( string $id, string $kind, int $y, string $block, array $config ) => [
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
    $total = [
        'match' => 'all',
        'rules' => [
            [
                'field'    => 'order.total',
                'operator' => 'greater_or_equal',
                'value'    => '10',
            ],
        ],
    ];
    return [
        'nodes' => [
            $node( 'trigger', 'trigger', 0, $trigger, [] ),
            $node( 'before', 'condition', 50, 'condition', $total ),
            $node(
                'wait',
                'action',
                100,
                'wait',
                [
                    'delay' => [
                        'value' => $days,
                        'unit'  => 'days',
                    ],
                ]
            ),
            $node( 'after', 'condition', 150, 'condition', $total ),
            $node(
                'email',
                'action',
                200,
                'send_email',
                [
                    'to'      => '{{ customer.email }}',
                    'subject' => 'Thanks from {{ site.name }}',
                    'heading' => 'Thanks',
                    'message' => '<p>Hi {{ customer.first_name | default: "there" }},</p><p>Thanks.</p>',
                ]
            ),
        ],
        'edges' => [
            [
                'id'     => 'e1',
                'source' => 'trigger',
                'target' => 'before',
            ],
            [
                'id'           => 'e2',
                'source'       => 'before',
                'target'       => 'wait',
                'sourceHandle' => 'then',
            ],
            [
                'id'     => 'e3',
                'source' => 'wait',
                'target' => 'after',
            ],
            [
                'id'           => 'e4',
                'source'       => 'after',
                'target'       => 'email',
                'sourceHandle' => 'then',
            ],
        ],
    ];
};

/**
 * An active workflow: the trigger, then each step in a line; its id, 0 when it couldn't be made or turned on.
 *
 * @param string  $name
 * @param string  $block
 * @param array   $config
 * @param array[] $steps [ id, block, config ] each.
 */
$line_flow = function ( string $name, string $block, array $config, array $steps ) use ( $ok ): int {
    $nodes = [
        [
            'id'       => 'trigger',
            'kind'     => 'trigger',
            'type'     => 'trigger',
            'position' => [
                'x' => 0,
                'y' => 0,
            ],
            'data'     => [
                'block'  => $block,
                'config' => $config,
            ],
        ],
    ];
    $edges = [];
    $last  = 'trigger';
    foreach ( $steps as $i => list( $id, $step, $settings ) ) {
        $nodes[] = [
            'id'       => $id,
            'kind'     => 'action',
            'type'     => 'action',
            'position' => [
                'x' => 0,
                'y' => 100 * ( $i + 1 ),
            ],
            'data'     => [
                'block'  => $step,
                'config' => $settings,
            ],
        ];
        $edges[] = [
            'id'     => "e-{$id}",
            'source' => $last,
            'target' => $id,
        ];
        $last    = $id;
    }
    $created = WorkflowStore::create(
        $name,
        [
            'nodes' => $nodes,
            'edges' => $edges,
        ]
    );
    $done    = is_array( $created ) ? WorkflowStore::activate( (int) $created['id'] ) : $created;
    $ok( true === $done, "{$name}: made and active" . ( is_wp_error( $done ) ? ': ' . $done->get_error_message() : '' ) );
    return true === $done ? (int) $created['id'] : 0;
};

$paid_order = function ( string $email, float $total = 30 ): int {
    $order = new WC_Order();
    $order->set_billing_email( $email );
    $order->set_billing_first_name( 'Upgrade' );
    $order->set_total( $total );
    $order->save();
    $order->update_status( 'processing' );
    return $order->get_id();
};

/**
 * Order paid → Set variable (the total, as money) → Switch: total ≥ 50 → [Pro: A/B split, each path →] staff email with the
 * variable → customer email; Otherwise → Stop "Low total".
 *
 * @param string $edition
 */
$controls_graph = function ( string $edition ): array {
    $node  = fn( string $id, string $kind, string $block, array $config ) => [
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
    $edge  = fn( string $source, string $target, ?string $handle = null ) => [
        'id'     => "{$source}-{$target}",
        'source' => $source,
        'target' => $target,
    ] + ( $handle ? [ 'sourceHandle' => $handle ] : [] );
    $mails = fn( string $suffix ) => [
        $node(
            "staff{$suffix}",
            'action',
            'send_internal_email',
            [
                'subject' => 'Big order',
                'message' => 'Total {{ steps.total.value }}',
            ]
        ),
        $node(
            "customer{$suffix}",
            'action',
            'send_email',
            [
                'to'      => '{{ customer.email }}',
                'subject' => 'Thanks',
                'heading' => 'Thanks',
                'message' => '<p>Thanks.</p>',
            ]
        ),
    ];
    $nodes = [
        $node( 'trigger', 'trigger', 'order_paid', [] ),
        $node(
            'total',
            'action',
            'set_variable',
            [
                'name'  => 'Total',
                'type'  => 'money',
                'value' => '{{ order.total }}',
            ]
        ),
        $node(
            'size',
            'condition',
            'switch',
            [
                'cases' => [
                    [
                        'id'    => 'big',
                        'label' => 'Big',
                        'match' => 'all',
                        'rules' => [
                            [
                                'field'    => 'order.total',
                                'operator' => 'greater_or_equal',
                                'value'    => '50',
                            ],
                        ],
                    ],
                ],
            ]
        ),
        $node( 'stop', 'action', 'stop', [ 'reason' => 'Low total' ] ),
    ];
    $edges = [ $edge( 'trigger', 'total' ), $edge( 'total', 'size' ), $edge( 'size', 'stop', 'default' ) ];
    if ( 'pro' === $edition ) {
        $nodes[] = $node(
            'split',
            'condition',
            'ab_split',
            [
                'variants' => [
                    [
                        'id'     => 'a',
                        'label'  => 'A',
                        'weight' => 50,
                    ],
                    [
                        'id'     => 'b',
                        'label'  => 'B',
                        'weight' => 50,
                    ],
                ],
            ]
        );
        $nodes   = array_merge( $nodes, $mails( '-a' ), $mails( '-b' ) );
        $edges[] = $edge( 'size', 'split', 'big' );
        foreach ( [ 'a', 'b' ] as $path ) {
            $edges[] = $edge( 'split', "staff-{$path}", $path );
            $edges[] = $edge( "staff-{$path}", "customer-{$path}" );
        }
    } else {
        $nodes   = array_merge( $nodes, $mails( '' ) );
        $edges[] = $edge( 'size', 'staff', 'big' );
        $edges[] = $edge( 'staff', 'customer' );
    }
    return [
        'nodes' => $nodes,
        'edges' => $edges,
    ];
};

/**
 * Order created → For each order item → body: Set variable (the item's total) → Switch: quantity ≥ 2 → [Pro: A/B split, each
 * path →] note "{{ loop.index }}: {{ loop.item.name }}"; Otherwise → Wait 1 minute. After the last item: Set variable (the
 * loop's count) → staff email with it.
 *
 * @param string $edition
 */
$loop_graph = function ( string $edition ): array {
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
        'id'     => "{$source}-{$target}",
        'source' => $source,
        'target' => $target,
    ] + ( $handle ? [ 'sourceHandle' => $handle ] : [] );
    $note  = fn( string $id ) => $node( $id, 'action', 'add_order_note', [ 'note' => '{{ loop.index }}: {{ loop.item.name }}' ], 'loop' );
    $nodes = [
        $node( 'trigger', 'trigger', 'order_created', [] ),
        $node( 'loop', 'action', 'for_each', [ 'source' => 'order.items' ] ),
        $node(
            'line',
            'action',
            'set_variable',
            [
                'name'  => 'Line total',
                'type'  => 'money',
                'value' => '{{ loop.item.total }}',
            ],
            'loop'
        ),
        $node(
            'size',
            'condition',
            'switch',
            [
                'cases' => [
                    [
                        'id'    => 'many',
                        'label' => 'Many',
                        'match' => 'all',
                        'rules' => [
                            [
                                'field'    => 'loop.item.quantity',
                                'operator' => 'greater_or_equal',
                                'value'    => '2',
                            ],
                        ],
                    ],
                ],
            ],
            'loop'
        ),
        $node(
            'wait',
            'action',
            'wait',
            [
                'delay' => [
                    'value' => 1,
                    'unit'  => 'minutes',
                ],
            ],
            'loop'
        ),
        $node(
            'count',
            'action',
            'set_variable',
            [
                'name'  => 'Items',
                'type'  => 'number',
                'value' => '{{ steps.loop.count }}',
            ]
        ),
        $node(
            'mail',
            'action',
            'send_internal_email',
            [
                'subject' => 'Loop done',
                'message' => 'Items {{ steps.count.value }}',
            ]
        ),
    ];
    $edges = [
        $edge( 'trigger', 'loop' ),
        $edge( 'loop', 'line', 'body' ),
        $edge( 'line', 'size' ),
        $edge( 'size', 'wait', 'default' ),
        $edge( 'loop', 'count', 'done' ),
        $edge( 'count', 'mail' ),
    ];
    if ( 'pro' === $edition ) {
        $nodes[] = $node(
            'split',
            'condition',
            'ab_split',
            [
                'variants' => [
                    [
                        'id'     => 'a',
                        'label'  => 'A',
                        'weight' => 50,
                    ],
                    [
                        'id'     => 'b',
                        'label'  => 'B',
                        'weight' => 50,
                    ],
                ],
            ],
            'loop'
        );
        $nodes[] = $note( 'note-a' );
        $nodes[] = $note( 'note-b' );
        $edges[] = $edge( 'size', 'split', 'many' );
        $edges[] = $edge( 'split', 'note-a', 'a' );
        $edges[] = $edge( 'split', 'note-b', 'b' );
    } else {
        $nodes[] = $note( 'note' );
        $edges[] = $edge( 'size', 'note', 'many' );
    }
    return [
        'nodes' => $nodes,
        'edges' => $edges,
    ];
};

/**
 * A pending order of one line per quantity, products "Loop 1", "Loop 2", … at 10 each.
 *
 * @param int[] $quantities
 */
$items_order = function ( array $quantities ): int {
    $order = new WC_Order();
    $order->set_billing_email( 'loop@upgrade.test' );
    foreach ( array_values( $quantities ) as $i => $quantity ) {
        $product = new WC_Product_Simple();
        $product->set_name( 'Loop ' . ( $i + 1 ) );
        $product->set_regular_price( '10' );
        $product->set_status( 'publish' );
        $product->save();
        $order->add_product( $product, $quantity );
    }
    $order->calculate_totals();
    return $order->save();
};

/**
 * A run's step rows as `step@path:status[:handle]`, in the order they ran.
 *
 * @param int $run_id
 */
$rows_of = function ( int $run_id ) use ( $wpdb ): string {
    $rows = $wpdb->get_results( $wpdb->prepare( 'SELECT step_id, path, status, handle FROM ' . Schema::table( Schema::RUN_STEPS ) . ' WHERE run_id = %d ORDER BY id', $run_id ), ARRAY_A );
    return implode( ' ', array_map( fn( $row ) => "{$row['step_id']}@" . ( $row['path'] ?? '-' ) . ":{$row['status']}" . ( $row['handle'] ? ":{$row['handle']}" : '' ), $rows ) );
};

/**
 * Output of a run's row for a step in one item ('' outside loops).
 *
 * @param int    $run_id
 * @param string $step_id
 * @param string $path
 */
$output_of = function ( int $run_id, string $step_id, string $path ) use ( $wpdb ): array {
    $where = '' === $path ? 'path IS NULL' : $wpdb->prepare( 'path = %s', $path );
    $json  = $wpdb->get_var( $wpdb->prepare( 'SELECT output FROM ' . Schema::table( Schema::RUN_STEPS ) . " WHERE run_id = %d AND step_id = %s AND {$where} ORDER BY id DESC LIMIT 1", $run_id, $step_id ) );
    return (array) json_decode( (string) $json, true );
};

$run_queue = function () {
    WP_CLI::runcommand( 'action-scheduler run --hooks=' . ActionSchedulerQueue::HOOK . ' --force --quiet', [ 'return' => true ] );
};

$interval_pending = fn() => count(
    as_get_scheduled_actions(
        [
            'hook'     => 'yaymatik_interval_tick',
            'group'    => 'yaymatik',
            'status'   => 'pending',
            'per_page' => -1,
        ],
        'ids'
    )
);

$runs_of = fn( int $workflow_id ) => array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . RunStore::table() . ' WHERE workflow_id = %d ORDER BY id', $workflow_id ) ) );

/** A fingerprint of every step row (status included), to see that an upgrade left them as they were. */
$steps_hash = fn(): string => md5( (string) wp_json_encode( $wpdb->get_results( 'SELECT id, run_id, step_id, iteration, status, handle, path, attempt FROM ' . Schema::table( Schema::RUN_STEPS ) . ' ORDER BY id', ARRAY_A ) ) );
/** A run's rows as `step@iteration:handle:path`, in the order they ran: where the run went, without its status. */
$step_sigs = fn( int $run_id ): array => array_map( fn( $row ) => "{$row['step_id']}@{$row['iteration']}:" . ( $row['handle'] ?? '-' ) . ':' . ( $row['path'] ?? '-' ), (array) $wpdb->get_results( $wpdb->prepare( 'SELECT step_id, iteration, handle, path FROM ' . Schema::table( Schema::RUN_STEPS ) . ' WHERE run_id = %d ORDER BY id', $run_id ), ARRAY_A ) );

$run_of_order = function ( int $workflow_id, int $order_id ) use ( $runs_of ): ?array {
    foreach ( $runs_of( $workflow_id ) as $run_id ) {
        $run = RunStore::find( $run_id );
        if ( "order:{$order_id}" === $run['subject'] ) {
            return $run;
        }
    }
    return null;
};


/**
 * Order created → Get orders (on hold, total ≥ 10) → For each → body: Condition on the item number (2: Wait 1 minute, then a note;
 * otherwise a note) → after the loop a note with the count.
 */
$query_graph = function (): array {
    $node = fn( string $id, string $kind, string $block, array $config, ?string $container = null ) => [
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
    $edge = fn( string $source, string $target, ?string $handle = null ) => [
        'id'     => "{$source}-{$target}",
        'source' => $source,
        'target' => $target,
    ] + ( $handle ? [ 'sourceHandle' => $handle ] : [] );
    $note = fn( string $id, string $text ) => $node( $id, 'action', 'add_order_note', [ 'note' => $text ], 'loop' );
    return [
        'nodes' => [
            $node( 'trigger', 'trigger', 'order_created', [] ),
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
                            'value'     => 'on-hold',
                            'valueType' => 'value',
                        ],
                        [
                            'field'     => 'order.total',
                            'operator'  => 'greater_or_equal',
                            'value'     => '10',
                            'valueType' => 'value',
                        ],
                    ],
                    'sort'  => 'desc',
                ]
            ),
            $node( 'loop', 'action', 'for_each', [ 'source' => 'steps.get.orders' ] ),
            $node(
                'second',
                'condition',
                'condition',
                [
                    'match' => 'all',
                    'rules' => [
                        [
                            'field'     => 'loop.index',
                            'operator'  => 'equal',
                            'value'     => '2',
                            'valueType' => 'value',
                        ],
                    ],
                ],
                'loop'
            ),
            $node(
                'wait',
                'action',
                'wait',
                [
                    'delay' => [
                        'value' => 1,
                        'unit'  => 'minutes',
                    ],
                ],
                'loop'
            ),
            $note( 'late', 'Q {{ loop.index }}' ),
            $note( 'now', 'Q {{ loop.index }}' ),
            $node( 'count', 'action', 'add_order_note', [ 'note' => 'Q count {{ steps.get.count }}' ] ),
        ],
        'edges' => [
            $edge( 'trigger', 'get' ),
            $edge( 'get', 'loop' ),
            $edge( 'loop', 'second', 'body' ),
            $edge( 'second', 'wait', 'then' ),
            $edge( 'wait', 'late' ),
            $edge( 'second', 'now', 'otherwise' ),
            $edge( 'loop', 'count', 'done' ),
        ],
    ];
};

/** What the catalog of the new build has in it that the old one hadn't: nothing the old one had may be gone or changed. */
$gains = function ( $before, $after, string $path = '' ) use ( &$gains ): array {
    if ( ! is_array( $before ) || ! is_array( $after ) ) {
        return $before === $after ? [] : [ $path ];
    }
    $by_name = function ( array $entries ): array {
        $named = [];
        foreach ( $entries as $item ) {
            $name = is_array( $item ) ? ( $item['key'] ?? $item['id'] ?? null ) : null;
            if ( ! is_string( $name ) ) {
                return $entries;
            }
            $named[ $name ] = $item;
        }
        return $named;
    };
    if ( array_is_list( $before ) && array_is_list( $after ) && $before ) {
        $before = $by_name( $before );
        $after  = $by_name( $after );
    }
    $problems = [];
    foreach ( $before as $key => $value ) {
        if ( ! array_key_exists( $key, $after ) ) {
            $problems[] = "{$path}/{$key} (gone)";
            continue;
        }
        $problems = array_merge( $problems, $gains( $value, $after[ $key ], "{$path}/{$key}" ) );
    }
    return $problems;
};

/**
 * A 1.0 workflow made as 1.0 saved it: Order paid → Condition (order.total, order.status, order.billing_country) → a note on Yes
 * and another on No; the second one: Order paid → Generate coupon → a note with its code.
 *
 * @param string $kind `rules` or `coupon`.
 */
$legacy_graph = function ( string $kind ): array {
    $node = fn( string $id, string $kind, string $block, array $config ) => [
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
    $edge = fn( string $source, string $target, ?string $handle = null ) => [
        'id'     => "{$source}-{$target}",
        'source' => $source,
        'target' => $target,
    ] + ( $handle ? [ 'sourceHandle' => $handle ] : [] );
    if ( 'coupon' === $kind ) {
        return [
            'nodes' => [
                $node( 'trigger', 'trigger', 'order_paid', [] ),
                $node(
                    'coupon',
                    'action',
                    'generate_coupon',
                    [
                        'discount_type' => 'percent',
                        'amount'        => 10,
                        'expiry_days'   => 30,
                        'code_prefix'   => 'UPG',
                    ]
                ),
                $node( 'note', 'action', 'add_order_note', [ 'note' => 'Coupon {{ steps.coupon.code }}' ] ),
            ],
            'edges' => [ $edge( 'trigger', 'coupon' ), $edge( 'coupon', 'note' ) ],
        ];
    }
    return [
        'nodes' => [
            $node( 'trigger', 'trigger', 'order_paid', [] ),
            $node(
                'check',
                'condition',
                'condition',
                [
                    'match' => 'all',
                    'rules' => [
                        [
                            'field'    => 'order.total',
                            'operator' => 'greater_or_equal',
                            'value'    => '10',
                        ],
                        [
                            'field'    => 'order.status',
                            'operator' => 'is',
                            'value'    => 'processing',
                        ],
                        [
                            'field'    => 'order.billing_country',
                            'operator' => 'is',
                            'value'    => 'US',
                        ],
                    ],
                ]
            ),
            $node( 'yes', 'action', 'add_order_note', [ 'note' => 'legacy-yes' ] ),
            $node( 'no', 'action', 'add_order_note', [ 'note' => 'legacy-no' ] ),
        ],
        'edges' => [ $edge( 'trigger', 'check' ), $edge( 'check', 'yes', 'then' ), $edge( 'check', 'no', 'otherwise' ) ],
    ];
};

$snapshot = function () use ( $wpdb, $tables ): array {
    $options = [];
    foreach ( $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE 'yaymatik%' ORDER BY option_name", ARRAY_A ) as $row ) {
        $options[ $row['option_name'] ] = $row['option_value'];
    }
    $rows = [];
    foreach ( $tables as $name ) {
        $table          = Schema::table( $name );
        $rows[ $table ] = [
            'count'    => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ),
            'checksum' => (string) $wpdb->get_row( "CHECKSUM TABLE {$table}", ARRAY_A )['Checksum'],
        ];
    }
    $meta = [];
    foreach ( $wpdb->get_results( "SELECT user_id, meta_key, meta_value FROM {$wpdb->usermeta} WHERE meta_key LIKE 'yaymatik%' OR meta_key LIKE '\\_yaymatik%' ORDER BY umeta_id", ARRAY_A ) as $row ) {
        $meta[ $row['user_id'] . '|' . $row['meta_key'] ] = $row['meta_value'];
    }
    return [
        'options' => $options,
        'tables'  => $rows,
        'meta'    => $meta,
    ];
};

// The due-date rows this check made, kept outside `yaymatik%` options so the snapshot doesn't see the key.
const CHECK_UPGRADE_DUE = 'check_upgrade_due';
$due_rows               = function () use ( $wpdb ): array {
    $due = (array) get_option( CHECK_UPGRADE_DUE, [] );
    $ids = array_map( 'intval', [ $due['waiting'] ?? 0, $due['queued'] ?? 0 ] );
    return [
        'runs'   => $wpdb->get_results( 'SELECT id, status, position, scope, wait_until FROM ' . RunStore::table() . ' WHERE id IN (' . implode( ',', $ids ) . ') ORDER BY id', ARRAY_A ),
        'claims' => $wpdb->get_results( $wpdb->prepare( 'SELECT workflow_id, subject, claimed_at, expires_on FROM ' . Schema::table( Schema::TRIGGER_CLAIMS ) . ' WHERE workflow_id = %d ORDER BY id', (int) ( $due['flow'] ?? 0 ) ), ARRAY_A ),
    ];
};

switch ( $phase ) {
    case 'seed':
        foreach ( WC()->mailer()->get_emails() as $wc_email ) {
            add_filter( 'woocommerce_email_enabled_' . $wc_email->id, '__return_false' );
        }
        $saved = Settings::update(
            [
                'cart_tracking'       => true,
                'capture_guest_email' => false,
                'cart_retention_days' => 30,
                'run_retention_days'  => 45,
                'unsubscribe_text'    => 'Stop these emails',
            ]
        );
        $ok( ! is_wp_error( $saved ), 'Seed: settings saved' . ( is_wp_error( $saved ) ? ': ' . $saved->get_error_message() : '' ) );

        $flows = [];
        foreach ( [
            'paid'     => [ 'order_paid', true ],
            'review'   => [ 'review_posted', true ],
            'inactive' => [ 'order_paid', false ],
        ] as $key => list( $trigger, $active ) ) {
            $created = WorkflowStore::create( "upgrade {$key}", $graph( $trigger, 2 ) );
            $done    = is_array( $created ) && $active ? WorkflowStore::activate( (int) $created['id'] ) : true;
            $ok( is_array( $created ) && true === $done, "Seed: workflow {$key}" . ( is_wp_error( $done ) ? ': ' . $done->get_error_message() : '' ) );
            $flows[ $key ] = is_array( $created ) ? (int) $created['id'] : 0;
        }
        // Pro 1.0's Wait until: the paid order of `events order` starts a run that waits for it.
        if ( \YayMatik\Workflow\Core\Steps\StepRegistry::get( 'wait_until' ) ) {
            $until = $graph( 'order_paid', 2 );
            foreach ( $until['nodes'] as $i => $step ) {
                if ( 'wait' === $step['id'] ) {
                    $until['nodes'][ $i ]['data'] = [
                        'block'  => 'wait_until',
                        'config' => [
                            'time'     => '09:00',
                            'weekdays' => [],
                        ],
                    ];
                }
            }
            $created = WorkflowStore::create( 'upgrade until', $until );
            $done    = is_array( $created ) ? WorkflowStore::activate( (int) $created['id'] ) : null;
            $ok( true === $done, 'Seed: workflow until (Wait until)' . ( is_wp_error( $done ) ? ': ' . $done->get_error_message() : '' ) );
            $flows['until'] = is_array( $created ) ? (int) $created['id'] : 0;
        }
        update_option( 'yaymatik_upgrade_check', $flows, false );
        // What 1.0 itself says about them: activating through the store skips the REST checks (the review flow reads order data).
        $issues_at_seed = [];
        foreach ( $flows as $key => $flow_id ) {
            $workflow               = WorkflowStore::find( $flow_id );
            $issues_at_seed[ $key ] = Validator::errors(
                [
                    'name'  => $workflow['name'],
                    'graph' => GraphSchema::prepare( $workflow['graph'] ),
                ]
            );
        }
        update_option( 'yaymatik_upgrade_issues', $issues_at_seed, false );
        break;

    case 'events':
        // Separate wp-cli calls: the Dispatcher starts runs at the end of the process that collected the event.
        $what = $args[1] ?? '';
        if ( 'order' === $what ) {
            echo 'ORDER ', $paid_order( 'waiting@upgrade.test' ), "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        } elseif ( 'review' === $what ) {
            $product = new WC_Product_Simple();
            $product->set_name( 'Upgrade product' );
            $product->set_regular_price( '10' );
            $product->set_status( 'publish' );
            $product_id = $product->save();
            $review_id  = wp_insert_comment(
                [
                    'comment_post_ID'      => $product_id,
                    'comment_author'       => 'Reviewer',
                    'comment_author_email' => 'reviewer@upgrade.test',
                    'comment_content'      => 'Good.',
                    'comment_type'         => 'review',
                    'comment_approved'     => 1,
                ]
            );
            update_option( 'yaymatik_upgrade_review', (int) $review_id, false );
        } elseif ( 'rest' === $what ) {
            $run_queue();
            CartStore::upsert(
                't_upgrade',
                [
                    'email'            => 'cart@upgrade.test',
                    'first_name'       => 'Cart',
                    'items'            => (string) wp_json_encode( [] ),
                    'total'            => 12.5,
                    'currency'         => 'USD',
                    'last_activity_at' => current_time( 'mysql', true ),
                ]
            );
            // A plain insert, as 1.0's UnsubscribeStore::add() wrote it: that class is gone from a DB 19 build, and a DB 19 table
            // fills in the channel, status and source a 1.0 row reads as.
            $wpdb->insert(
                Schema::table( Schema::UNSUBSCRIBES ),
                [
                    'email'      => 'gone@upgrade.test',
                    'created_at' => current_time( 'mysql', true ),
                ]
            );
            $flows   = get_option( 'yaymatik_upgrade_check' );
            $waiting = array_filter( array_map( [ RunStore::class, 'find' ], $runs_of( (int) $flows['paid'] ) ), fn( $run ) => RunStore::STATUS_WAITING === $run['status'] );
            $ok( 1 === count( $waiting ), 'Seed: one run waits on its Wait step' );
            $claims = Schema::table( Schema::TRIGGER_CLAIMS );
            $ok( 1 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$claims} WHERE workflow_id = %d", $flows['review'] ) ), 'Seed: the review claim is held' );
            // A Customer inactive claim (a user, claimed long ago, with its cooldown) and a milestone claim (a hashed guest), as Pro writes them.
            $held = [
                'user:1' => '2026-01-05 08:00:00',
                'email:' . hash( 'sha256', 'milestone@upgrade.test' ) => '2026-02-10 09:30:00',
            ];
            foreach ( $held as $subject => $at ) {
                $ok(
                    1 === $wpdb->insert(
                        $claims,
                        [
                            'workflow_id' => $flows['inactive'],
                            'subject'     => $subject,
                            'claimed_at'  => $at,
                        ]
                    ),
                    "Seed: claim {$subject} held"
                );
            }
        }
        break;

    case 'due-seed':
        $trigger = 'acme_rewards_reward_expires';
        $node    = fn( string $id, string $kind, int $y, string $block, $config, array $extra = [] ) => [
            'id'       => $id,
            'kind'     => $kind,
            'position' => [
                'x' => 0,
                'y' => $y,
            ],
            'data'     => [
                'block'  => $block,
                'config' => $config,
            ] + $extra,
        ];
        $flow    = WorkflowStore::create(
            'Upgrade check: reward expires',
            [
                'nodes' => [
                    $node(
                        'trigger',
                        'trigger',
                        0,
                        $trigger,
                        (object) [],
                        [
                            'due' => [
                                'when' => 'before',
                                'days' => 3,
                            ],
                        ]
                    ),
                    $node(
                        'wait',
                        'action',
                        100,
                        'wait',
                        [
                            'delay' => [
                                'value' => 1,
                                'unit'  => 'days',
                            ],
                        ]
                    ),
                    $node(
                        'email',
                        'action',
                        200,
                        'send_email',
                        [
                            'to'      => 'due@upgrade.test',
                            'subject' => 'Expires {{ trigger.due_date }}',
                            'heading' => 'Hi',
                            'message' => '<p>due</p>',
                        ]
                    ),
                ],
                'edges' => [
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
                ],
            ]
        );
        $flow    = is_array( $flow ) ? (int) $flow['id'] : 0;
        $ok( $flow && true === WorkflowStore::activate( $flow ), 'Due: a Reward expires workflow activates on the DB 20 build' );
        $version = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(id) FROM ' . Schema::table( Schema::WORKFLOW_VERSIONS ) . ' WHERE workflow_id = %d', $flow ) );
        $due     = [ 'flow' => $flow ];
        // Rows as the DB 20 sweep writes them: a claim with its expiry, then a queued run whose trigger scope names the item.
        foreach ( [ 'waiting', 'queued' ] as $which ) {
            // A customer: `find` refuses an item with no one to send to, and the start check would wait on its backoff.
            $reward = Acme_Rewards::instance()->give_expiring( 1, '2031-01-10' );
            $key    = \YayMatik\Workflow\Core\Storage\TriggerClaimStore::due_key( $trigger, (string) $reward, '2031-01-10' );
            \YayMatik\Workflow\Core\Storage\TriggerClaimStore::claim( $flow, $key, 0, '2031-01-12' );
            $wpdb->insert(
                RunStore::table(),
                [
                    'workflow_id' => $flow,
                    'version_id'  => $version,
                    'trigger_id'  => $trigger,
                    'status'      => RunStore::STATUS_QUEUED,
                    'scope'       => (string) wp_json_encode(
                        [
                            'trigger' => [
                                'due_item'  => (string) $reward,
                                'due_date'  => '2031-01-10',
                                'claim_key' => $key,
                            ],
                        ]
                    ),
                    'started_at'  => current_time( 'mysql', true ),
                ]
            );
            $due[ $which ] = (int) $wpdb->insert_id;
            $wpdb->update( RunStore::table(), [ 'root_run_id' => $due[ $which ] ], [ 'id' => $due[ $which ] ] );
        }
        update_option( CHECK_UPGRADE_DUE, $due, false );
        as_enqueue_async_action( ActionSchedulerQueue::HOOK, [ $due['waiting'] ], ActionSchedulerQueue::GROUP );
        $run_queue();
        $waiting = RunStore::find( $due['waiting'] );
        $ok( RunStore::STATUS_WAITING === ( $waiting['status'] ?? '' ) && [ 'wait' ] === ( $waiting['position']['queue'] ?? null ) && ! isset( $waiting['position']['check'] ), 'Due: the DB 20 build takes one run to its Wait (' . ( $waiting['status'] ?? 'no run' ) . ', ' . wp_json_encode( $waiting['position'] ?? null ) . ')' );
        $queued = RunStore::find( $due['queued'] );
        $steps  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Schema::table( Schema::RUN_STEPS ) . ' WHERE run_id = %d', $due['queued'] ) );
        $ok( RunStore::STATUS_QUEUED === ( $queued['status'] ?? '' ) && 0 === $steps, "Due: the other run is still queued on the DB 20 build, no step run ({$queued['status']}, {$steps} step rows)" );
        $ok( 2 === count( $due_rows()['claims'] ), 'Due: both runs hold a claim that expires 2031-01-12' );
        update_option( CHECK_UPGRADE_DUE, $due + [ 'before' => $due_rows() ], false );
        break;

    case 'due-verify':
        $links = Schema::table( Schema::DUE_RUNS );
        $ok( $links === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $links ) ) ) && 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$links}" ), "{$links}: made, empty" );
        $due = (array) get_option( CHECK_UPGRADE_DUE, [] );
        $now = $due_rows();
        $ok( $due['before']['runs'] === $now['runs'], 'Due: the waiting and the queued run are as DB 20 left them (status, place, scope, wait)' );
        $ok( $due['before']['claims'] === $now['claims'] && [ '2031-01-12', '2031-01-12' ] === array_column( $now['claims'], 'expires_on' ), 'Due: their claims are kept, with their expiry' );
        break;

    case 'due-link':
        $due     = (array) get_option( CHECK_UPGRADE_DUE, [] );
        $link_of = fn( int $run_id ) => $wpdb->get_var( $wpdb->prepare( 'SELECT due_on FROM %i WHERE run_id = %d', Schema::table( Schema::DUE_RUNS ), $run_id ) );
        as_enqueue_async_action( ActionSchedulerQueue::HOOK, [ (int) $due['queued'] ], ActionSchedulerQueue::GROUP );
        $run_queue();
        $queued = RunStore::find( (int) $due['queued'] );
        $ok( RunStore::STATUS_WAITING === ( $queued['status'] ?? '' ) && [ 'wait' ] === ( $queued['position']['queue'] ?? null ) && '2031-01-10' === $link_of( (int) $due['queued'] ), 'Due: the queued DB 20 run starts on the new build, its start check links it to 2031-01-10, and it waits on its Wait (' . ( $queued['status'] ?? 'no run' ) . ', ' . wp_json_encode( $queued['position'] ?? null ) . ', ' . ( $link_of( (int) $due['queued'] ) ?? 'no link' ) . ')' );
        $ok( null === $link_of( (int) $due['waiting'] ) && RunStore::STATUS_WAITING === ( RunStore::find( (int) $due['waiting'] )['status'] ?? '' ), 'Due: the run DB 20 took to its Wait stays unlinked and waiting' );
        break;

    case 'snapshot':
        $workflows = Schema::table( Schema::WORKFLOWS );
        $source_db = (int) get_option( 'yaymatik_db_version' );
        $paid_run  = $source_db >= 10 ? ( $runs_of( (int) ( get_option( 'yaymatik_upgrade_check' )['paid'] ?? 0 ) )[0] ?? 0 ) : 0;
        $counts    = [
            'claim_rows'  => $wpdb->get_results( 'SELECT workflow_id, subject, claimed_at FROM ' . Schema::table( Schema::TRIGGER_CLAIMS ) . " WHERE subject NOT LIKE 'due:%' ORDER BY id", ARRAY_A ),
            'drafts'      => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$workflows} WHERE draft_version_id <> 0" ),
            'versions'    => (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Schema::table( Schema::WORKFLOW_VERSIONS ) ),
            // The DB version the site was on: a DB 8 source holds 1.0 rows, a DB 10 one holds what develop wrote.
            'source_db'   => $source_db,
            'steps_hash'  => $source_db >= 10 ? $steps_hash() : '',
            'waiting_pos' => $paid_run ? RunStore::find( $paid_run )['position'] : null,
            'paid_sigs'   => $paid_run ? $step_sigs( $paid_run ) : [],
        ];
        file_put_contents( $args[1], (string) wp_json_encode( $snapshot() + [ 'catalog' => \YayMatik\Workflow\Core\Definition\Catalog::to_client() ] + $counts, JSON_PRETTY_PRINT ) );
        break;

    case 'verify':
        $before  = json_decode( (string) file_get_contents( $args[1] ), true );
        $edition = $args[2] ?? 'lite';
        $after   = $snapshot();
        $changed = [];
        foreach ( [ 'options', 'tables', 'meta' ] as $part ) {
            foreach ( array_unique( array_merge( array_keys( $before[ $part ] ), array_keys( $after[ $part ] ) ) ) as $key ) {
                if ( ( $before[ $part ][ $key ] ?? null ) !== ( $after[ $part ][ $key ] ?? null ) ) {
                    $changed[] = "{$part}:{$key}";
                }
            }
        }
        $unexpected = array_values( array_filter( $changed, fn( string $key ) => ! in_array( substr( $key, strpos( $key, ':' ) + 1 ), $expected, true ) ) );
        echo 'CHANGED ', implode( ', ', $changed ), "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        $ok( ! $unexpected, 'Snapshot: equal apart from the expected keys' . ( $unexpected ? ' (unexpected: ' . implode( ', ', $unexpected ) . ')' : '' ) );
        $ok( '21' === get_option( 'yaymatik_db_version' ), 'yaymatik_db_version is 21 (' . get_option( 'yaymatik_db_version' ) . ')' );
        foreach ( [ Schema::TAGS, Schema::TAG_LINKS ] as $name ) {
            $table = Schema::table( $name );
            $ok( $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) && 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ), "{$table}: made, empty" );
        }
        $claims = Schema::table( Schema::TRIGGER_CLAIMS );
        $ok( null !== $wpdb->get_row( "SHOW COLUMNS FROM {$claims} LIKE 'expires_on'" ) && 1 === count( (array) $wpdb->get_results( "SHOW INDEX FROM {$claims} WHERE Key_name = 'expires_on'" ) ), 'trigger_claims: the expires_on column and its key' );
        // Due-date claims (from a DB 20 build) have an expiry: `due-verify` checks them.
        $claim_rows = $wpdb->get_results( "SELECT workflow_id, subject, claimed_at FROM {$claims} WHERE subject NOT LIKE 'due:%' ORDER BY id", ARRAY_A );
        $ok( count( $before['claim_rows'] ) >= 3 && $before['claim_rows'] === $claim_rows, 'trigger_claims: the review, Customer inactive and milestone claims are unchanged (' . count( $claim_rows ) . ')' );
        $ok( 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$claims} WHERE expires_on IS NOT NULL AND subject NOT LIKE 'due:%'" ), 'trigger_claims: every earlier claim but a due date\'s has no expiry' );
        \YayMatik\Workflow\Core\Storage\TriggerClaimStore::delete_expired( '2099-01-01', 500 );
        $ok( $claim_rows === $wpdb->get_results( "SELECT workflow_id, subject, claimed_at FROM {$claims} WHERE subject NOT LIKE 'due:%' ORDER BY id", ARRAY_A ), 'trigger_claims: the expiry cleanup leaves claims without an expiry' );
        $unsubs = Schema::table( Schema::UNSUBSCRIBES );
        $ok( $before['tables'][ $unsubs ]['count'] === $after['tables'][ $unsubs ]['count'], 'unsubscribes: no row added or lost' );
        $ok( 2 === count( (array) $wpdb->get_results( "SHOW INDEX FROM {$unsubs} WHERE Key_name = 'email_channel'" ) ) && ! $wpdb->get_results( "SHOW INDEX FROM {$unsubs} WHERE Key_name = 'email'" ), 'unsubscribes: unique key on email and channel; the old `email` key is gone' );
        $gone = $wpdb->get_row( $wpdb->prepare( "SELECT channel, status, source, updated_at FROM {$unsubs} WHERE email = %s", 'gone@upgrade.test' ), ARRAY_A );
        $ok(
            [
                'channel'    => 'email',
                'status'     => ConsentStore::UNSUBSCRIBED,
                'source'     => '',
                'updated_at' => null,
            ] === $gone,
            'unsubscribes: the 1.0 row reads email / unsubscribed (' . wp_json_encode( $gone ) . ')'
        );
        $second = $wpdb->insert(
            $unsubs,
            [
                'email'      => 'gone@upgrade.test',
                'channel'    => 'sms',
                'created_at' => current_time( 'mysql', true ),
            ]
        );
        $ok( 1 === $second, 'unsubscribes: a second channel for the same address can be stored' );
        $wpdb->delete(
            $unsubs,
            [
                'email'   => 'gone@upgrade.test',
                'channel' => 'sms',
            ]
        );
        $ok( ! Settings::get( 'marketing_opt_in' ) && ! \YayMatik\Workflow\Core\Consent\OptIn::on(), 'Opt-in mode is off after the update' );
        $runs_table  = RunStore::table();
        $mode_column = $wpdb->get_row( "SHOW COLUMNS FROM {$runs_table} LIKE 'mode'", ARRAY_A );
        $ok( $mode_column && RunStore::MODE_LIVE === $mode_column['Default'], 'runs: the mode column exists, default live' );
        $ok( 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$runs_table} WHERE mode <> %s", RunStore::MODE_LIVE ) ), 'runs: every row from before the update is live' );
        $ok( $before['tables'][ $runs_table ]['count'] === $after['tables'][ $runs_table ]['count'], 'runs: no row added or lost' );
        $flows_table = Schema::table( Schema::WORKFLOWS );
        $ok( null !== $wpdb->get_row( "SHOW COLUMNS FROM {$flows_table} LIKE 'settings'" ), 'workflows: the settings column exists' );
        $ok( 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$flows_table} WHERE settings IS NOT NULL" ), 'workflows: no row has settings yet' );
        $ok( $before['drafts'] === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$flows_table} WHERE draft_version_id <> 0" ), 'workflows: the upgrade made no draft (' . $before['drafts'] . ')' );
        $ok( $before['versions'] === (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Schema::table( Schema::WORKFLOW_VERSIONS ) ), 'workflows: the upgrade made no version (' . $before['versions'] . ')' );
        $no_limit = array_filter(
            WorkflowStore::all(),
            fn( $flow ) => [
                'runLimit'      => [
                    'perHour' => null,
                    'perDay'  => null,
                ],
                'replaces'      => [],
                'transactional' => false,
                'template'      => null,
            ] !== $flow['settings']
        );
        $ok( ! $no_limit, 'workflows: every 1.0 workflow reads as no run limit, replaces no feature, is not transactional-only and has no template id' );
        // A Lite→Pro update turns the Pro steps the Lite catalog listed as inactive or missing into live ones; a field's help is copy.
        $lost_paths = array_values( array_filter( $gains( $before['catalog'], json_decode( (string) wp_json_encode( \YayMatik\Workflow\Core\Definition\Catalog::to_client() ), true ) ), fn( string $path ) => ! preg_match( '#^/(inactiveSteps|proMissing)/|/help$#', $path ) ) );
        $ok( ! $lost_paths, 'Catalog: the new build only adds to the 1.0 catalog' . ( $lost_paths ? ' (changed: ' . implode( ', ', array_slice( $lost_paths, 0, 8 ) ) . ')' : '' ) );
        $steps = Schema::table( Schema::RUN_STEPS );
        $ok( $before['tables'][ $steps ]['count'] === $after['tables'][ $steps ]['count'], 'run_steps: no row added or lost' );
        // 1.0 (DB 8) rows have no handle, iteration 0 and no path; a DB 10 site wrote its own, which the upgrade must leave alone.
        if ( $before['source_db'] >= 10 ) {
            $ok( $steps_hash() === $before['steps_hash'], 'run_steps: the rows the DB ' . $before['source_db'] . ' site wrote are unchanged by the upgrade' );
        } else {
            $ok( 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$steps} WHERE handle IS NOT NULL OR iteration <> 0 OR path IS NOT NULL" ), 'run_steps: 1.0 rows have no handle, iteration 0 and no path' );
        }
        $ok( 3 === count( (array) $wpdb->get_results( "SHOW INDEX FROM {$steps} WHERE Key_name = 'step'" ) ), 'run_steps: index on run, step and iteration' );
        $ok( 2 === count( (array) $wpdb->get_results( "SHOW INDEX FROM {$steps} WHERE Key_name = 'item'" ) ) && null !== $wpdb->get_row( "SHOW COLUMNS FROM {$steps} LIKE 'path'" ), 'run_steps: the path column and its index on run and path' );
        $ok( ! $wpdb->get_results( "SHOW INDEX FROM {$steps} WHERE Key_name = 'run_id'" ), 'run_steps: KEY run_id is gone' );
        $waiting = RunStore::find( $runs_of( (int) get_option( 'yaymatik_upgrade_check' )['paid'] )[0] );
        $kept    = $before['source_db'] >= 10 ? $before['waiting_pos'] : [ 'queue' => [ 'wait' ] ];
        $ok( $kept === $waiting['position'], 'The waiting run keeps its ' . ( $before['source_db'] >= 10 ? 'DB ' . $before['source_db'] : '1.0' ) . ' position (' . wp_json_encode( $waiting['position'] ) . ')' );

        $flows = get_option( 'yaymatik_upgrade_check' );
        // The review again: unapproved, then approved, is a new event for the held claim.
        $review_runs = count( $runs_of( (int) $flows['review'] ) );
        wp_set_comment_status( (int) get_option( 'yaymatik_upgrade_review' ), 'hold' );
        wp_set_comment_status( (int) get_option( 'yaymatik_upgrade_review' ), 'approve' );
        do_action( 'shutdown' );
        $ok( count( $runs_of( (int) $flows['review'] ) ) === $review_runs, 'A new event for the held claim is refused' );
        // The same workflow still takes another review: the event above did reach it.
        $review = get_comment( (int) get_option( 'yaymatik_upgrade_review' ) );
        wp_insert_comment(
            [
                'comment_post_ID'      => (int) $review->comment_post_ID,
                'comment_author'       => 'Second reviewer',
                'comment_author_email' => 'second@upgrade.test',
                'comment_content'      => 'Also good.',
                'comment_type'         => 'review',
                'comment_approved'     => 1,
            ]
        );
        do_action( 'shutdown' );
        $ok( count( $runs_of( (int) $flows['review'] ) ) === $review_runs + 1, '… while a new review on the same workflow starts a run' );
        break;

    case 'finish':
        $source = json_decode( (string) file_get_contents( $args[1] ), true );
        // The waiting run's time is up: it goes on to its email.
        $flows = get_option( 'yaymatik_upgrade_check' );
        $past  = gmdate( 'Y-m-d H:i:s', time() - MINUTE_IN_SECONDS );
        $wpdb->query( $wpdb->prepare( 'UPDATE ' . RunStore::table() . ' SET wait_until = %s WHERE workflow_id = %d AND wait_until IS NOT NULL', $past, $flows['paid'] ) );
        $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}actionscheduler_actions SET scheduled_date_gmt = %s, scheduled_date_local = %s WHERE hook = %s AND status = 'pending'", $past, $past, ActionSchedulerQueue::HOOK ) );
        $run_queue();
        $first = RunStore::find( $runs_of( (int) $flows['paid'] )[0] );
        $ok( RunStore::STATUS_COMPLETED === $first['status'], "The waiting run finishes after its due action runs ({$first['status']})" );
        $rows = $wpdb->get_results( $wpdb->prepare( 'SELECT step_id, iteration, status, handle FROM ' . Schema::table( Schema::RUN_STEPS ) . ' WHERE run_id = %d ORDER BY id', $first['id'] ), ARRAY_A );
        $seen = implode( ' ', array_map( fn( $row ) => "{$row['step_id']}@{$row['iteration']}:{$row['status']}:" . ( $row['handle'] ?? '-' ), $rows ) );
        if ( $source['source_db'] >= 10 ) {
            $sigs = $step_sigs( (int) $first['id'] );
            $ok( array_slice( $sigs, 0, count( $source['paid_sigs'] ) ) === $source['paid_sigs'], "… the rows written before the upgrade are as they were, the rest follow ({$seen})" );
        } else {
            $ok( 'before@0:completed:- wait@0:completed:- after@0:completed:then email@0:completed:-' === $seen, "… one row per step, its condition after the wait on Yes ({$seen})" );
        }
        if ( ! empty( $flows['until'] ) ) {
            $wpdb->query( $wpdb->prepare( 'UPDATE ' . RunStore::table() . ' SET wait_until = %s WHERE workflow_id = %d AND wait_until IS NOT NULL', $past, $flows['until'] ) );
            $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}actionscheduler_actions SET scheduled_date_gmt = %s, scheduled_date_local = %s WHERE hook = %s AND status = 'pending'", $past, $past, ActionSchedulerQueue::HOOK ) );
            $run_queue();
            $until_run = RunStore::find( $runs_of( (int) $flows['until'] )[0] ?? 0 );
            $ok( $until_run && RunStore::STATUS_COMPLETED === $until_run['status'], 'The 1.0 Wait until run finishes after its time is up (' . ( $until_run['status'] ?? 'no run' ) . ')' );
        }
        break;

    case 'starts':
        $flows = get_option( 'yaymatik_upgrade_check' );
        echo 'BEFORE ', count( $runs_of( (int) $flows['paid'] ) ), "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        $paid_order( 'after@upgrade.test' );
        break;

    case 'started':
        $flows = get_option( 'yaymatik_upgrade_check' );
        $ok( count( $runs_of( (int) $flows['paid'] ) ) === (int) $args[1] + 1, 'The active workflow still starts runs' );
        break;

    case 'pro':
        $resumed = (int) get_option( 'yaymatik_cart_tracking_resumed_at' );
        $ok( $resumed > time() - HOUR_IN_SECONDS, 'Pro: yaymatik_cart_tracking_resumed_at is set' );
        $template = json_decode( (string) file_get_contents( $args[1] ), true );
        $created  = WorkflowStore::create( 'upgrade login template', $template );
        $done     = is_array( $created ) ? WorkflowStore::activate( (int) $created['id'] ) : null;
        $ok( true === $done, 'Pro: the login template validates and activates' . ( is_wp_error( $done ) ? ': ' . $done->get_error_message() : '' ) );
        break;

    case 'opens':
        $issues_at_seed = get_option( 'yaymatik_upgrade_issues' );
        foreach ( get_option( 'yaymatik_upgrade_check' ) as $key => $flow_id ) {
            $workflow = WorkflowStore::find( (int) $flow_id );
            $prepared = GraphSchema::prepare( $workflow['graph'] );
            $issues   = is_wp_error( $prepared ) ? [] : Validator::errors(
                [
                    'name'  => $workflow['name'],
                    'graph' => $prepared,
                ]
            );
            // 1.1 words a missing-data issue with where the data could come from: the issue, its field and its step are what must stay.
            $strip = fn( array $found ) => array_map( fn( $issue ) => array_diff_key( (array) $issue, [ 'message' => 1 ] ), $found );
            $same  = $strip( $issues ) === $strip( $issues_at_seed[ $key ] );
            $ok( ! is_wp_error( $prepared ) && $same, "1.0 workflow {$key} opens with the issues 1.0 gave it (" . count( $issues ) . ')' . ( $same ? '' : ': ' . wp_json_encode( $issues ) ) );
            $ok( ! is_wp_error( $prepared ) && GraphSchema::same( $workflow['graph'], $prepared ), "… and saving it as opened is no edit ({$key})" );
        }
        break;

    case 'controls':
        $created = WorkflowStore::create( 'upgrade controls', $controls_graph( $args[1] ?? 'lite' ) );
        $done    = is_array( $created ) ? WorkflowStore::activate( (int) $created['id'] ) : $created;
        $ok( true === $done, 'Controls: Set variable → Switch → emails / Stop validates and activates' . ( is_wp_error( $done ) ? ': ' . $done->get_error_message() . ' ' . wp_json_encode( $done->get_error_data() ) : '' ) );
        $orders = [
            'big'   => $paid_order( 'big@upgrade.test', 120 ),
            'small' => $paid_order( 'small@upgrade.test', 20 ),
            'gone'  => $paid_order( 'gone@upgrade.test', 80 ),
        ];
        update_option(
            'yaymatik_upgrade_controls',
            [
                'workflow' => is_array( $created ) ? (int) $created['id'] : 0,
                'orders'   => $orders,
            ],
            false
        );
        break;

    case 'controls-check':
        $run_queue();
        $controls = get_option( 'yaymatik_upgrade_controls' );
        $edition  = $args[1] ?? 'lite';
        $ok( ConsentStore::UNSUBSCRIBED === ConsentStore::status( 'gone@upgrade.test' ), 'The 1.0 unsubscribe is still there' );
        $by_order = [];
        foreach ( $runs_of( (int) $controls['workflow'] ) as $run_id ) {
            $run = RunStore::find( $run_id );
            $by_order[ (int) explode( ':', (string) $run['subject'] )[1] ] = $run;
        }
        foreach ( $controls['orders'] as $key => $order_id ) {
            $run  = $by_order[ $order_id ] ?? null;
            $rows = $run ? $wpdb->get_results( $wpdb->prepare( 'SELECT step_id, status, handle, output FROM ' . Schema::table( Schema::RUN_STEPS ) . ' WHERE run_id = %d ORDER BY id', $run['id'] ), ARRAY_A ) : [];
            $seen = implode( ' ', array_map( fn( $row ) => "{$row['step_id']}:{$row['status']}" . ( $row['handle'] ? ":{$row['handle']}" : '' ), $rows ) );
            $ok( $run && RunStore::STATUS_COMPLETED === $run['status'], "Controls {$key}: the run completes (" . ( $run['status'] ?? 'no run' ) . ')' );
            $value = $rows ? json_decode( (string) $rows[0]['output'], true )['value'] ?? null : null;
            $total = (float) wc_get_order( $order_id )->get_total();
            $ok( 'total:completed' === ( $seen ? explode( ' ', $seen )[0] : '' ) && is_numeric( $value ) && (float) $value === $total, "Controls {$key}: Set variable keeps the order total as a number (" . wp_json_encode( $value ) . ')' );
            if ( 'small' === $key ) {
                $ok( 'total:completed size:completed:default stop:completed' === $seen, "Controls small: Otherwise, then Stop ({$seen})" );
                $ok( 'Low total' === $run['error'], 'Controls small: Stop\'s reason is the run\'s note (' . wp_json_encode( $run['error'] ) . ')' );
                continue;
            }
            $taken = '';
            if ( 'pro' === $edition ) {
                $split = $controls_graph( 'pro' )['nodes'][4]['data']['config']['variants'];
                $taken = \YayMatik\Pro\Workflow\Conditions\AbSplit::pick( $split, (string) $run['id'], 'split', '' );
            }
            $customer = 'gone' === $key ? 'skipped' : 'completed';
            $expected = 'pro' === $edition
                ? "total:completed size:completed:big split:completed:{$taken} staff-{$taken}:completed customer-{$taken}:{$customer}"
                : "total:completed size:completed:big staff:completed customer:{$customer}";
            $ok( $expected === $seen, "Controls {$key}: the Big case" . ( 'pro' === $edition ? ", the hashed A/B path {$taken}" : '' ) . ", the customer email {$customer} ({$seen})" );
        }
        break;

    case 'loop':
        $created = WorkflowStore::create( 'upgrade loop', $loop_graph( $args[1] ?? 'lite' ) );
        $done    = is_array( $created ) ? WorkflowStore::activate( (int) $created['id'] ) : $created;
        $ok( true === $done, 'Loop: For each with Set variable, Switch, note and Wait in its body validates and activates' . ( is_wp_error( $done ) ? ': ' . $done->get_error_message() . ' ' . wp_json_encode( $done->get_error_data() ) : '' ) );
        update_option(
            'yaymatik_upgrade_loop',
            [
                'workflow' => is_array( $created ) ? (int) $created['id'] : 0,
                'order'    => $items_order( [ 2, 1, 3 ] ),
            ],
            false
        );
        break;

    case 'loop-wait':
        $run_queue();
        $loop = get_option( 'yaymatik_upgrade_loop' );
        $run  = $run_of_order( (int) $loop['workflow'], (int) $loop['order'] );
        $ok( $run && RunStore::STATUS_WAITING === $run['status'], 'Loop: the run waits (' . ( $run['status'] ?? 'no run' ) . ')' );
        $frames = (array) ( $run['position']['frames'] ?? [] );
        $ok( 1 === count( $frames ) && 'loop' === ( $frames[0]['step'] ?? '' ) && 2 === (int) ( $frames[0]['index'] ?? 0 ), 'Loop: … in item 2 (' . wp_json_encode( $frames ) . ')' );
        $seen = $run ? $rows_of( (int) $run['id'] ) : '';
        $ok( (bool) preg_match( '/^loop@-:running line@1:completed size@1:completed:many( split@1:completed:[ab])? note(-[ab])?@1:completed line@2:completed size@2:completed:default wait@2:waiting$/', $seen ), "Loop: items 1 and 2 under their paths ({$seen})" );
        break;

    case 'loop-finish':
        $loop = get_option( 'yaymatik_upgrade_loop' );
        $past = gmdate( 'Y-m-d H:i:s', time() - MINUTE_IN_SECONDS );
        $wpdb->query( $wpdb->prepare( 'UPDATE ' . RunStore::table() . ' SET wait_until = %s WHERE workflow_id = %d AND wait_until IS NOT NULL', $past, $loop['workflow'] ) );
        $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}actionscheduler_actions SET scheduled_date_gmt = %s, scheduled_date_local = %s WHERE hook = %s AND status = 'pending'", $past, $past, ActionSchedulerQueue::HOOK ) );
        $run_queue();
        $run = $run_of_order( (int) $loop['workflow'], (int) $loop['order'] );
        $ok( $run && RunStore::STATUS_COMPLETED === $run['status'], 'Loop: the run completes after the wait (' . ( $run['status'] ?? 'no run' ) . ')' );
        $run_id = $run ? (int) $run['id'] : 0;
        $seen   = $rows_of( $run_id );
        $ok( (bool) preg_match( '/^loop@-:completed:done line@1:completed size@1:completed:many( split@1:completed:[ab])? note(-[ab])?@1:completed line@2:completed size@2:completed:default wait@2:completed line@3:completed size@3:completed:many( split@3:completed:[ab])? note(-[ab])?@3:completed count@-:completed mail@-:completed$/', $seen ), "Loop: item 2 resumes in item 2, then item 3, then the steps after the loop ({$seen})" );
        $line_totals = array_map( fn( string $item ) => $output_of( $run_id, 'line', $item )['value'] ?? null, [ '1', '2', '3' ] );
        $ok( [ 20, 10, 30 ] === array_map( 'intval', $line_totals ), 'Loop: Set variable keeps each item\'s total (' . wp_json_encode( $line_totals ) . ')' );
        $ok( 3 === (int) ( $output_of( $run_id, 'loop', '' )['count'] ?? 0 ) && 3 === (int) ( $output_of( $run_id, 'count', '' )['value'] ?? 0 ), 'Loop: the count after the loop is 3' );
        $notes = array_map( fn( $note ) => $note->content, wc_get_order_notes( [ 'order_id' => (int) $loop['order'] ] ) );
        $ours  = array_values( array_filter( $notes, fn( string $note ) => (bool) preg_match( '/^\d: Loop \d$/', $note ) ) );
        sort( $ours );
        $ok( [ '1: Loop 1', '3: Loop 3' ] === $ours, 'Loop: notes for items 1 and 3 (' . wp_json_encode( $ours ) . ')' );
        if ( 'pro' === ( $args[1] ?? 'lite' ) ) {
            $variants = $loop_graph( 'pro' )['nodes'][7]['data']['config']['variants'];
            foreach ( [ '1', '3' ] as $item ) {
                $handle = $wpdb->get_var( $wpdb->prepare( 'SELECT handle FROM ' . Schema::table( Schema::RUN_STEPS ) . " WHERE run_id = %d AND step_id = 'split' AND path = %s", $run_id, $item ) );
                $picked = \YayMatik\Pro\Workflow\Conditions\AbSplit::pick( $variants, (string) $run_id, 'split', $item );
                $ok( $picked === $handle, "Loop: the A/B split in item {$item} takes the path hashed with it ({$handle}, expected {$picked})" );
            }
        }
        break;


    case 'query':
        for ( $i = 0; $i < 120; $i++ ) {
            $fixture = new WC_Order();
            $fixture->set_billing_email( "query{$i}@upgrade.test" );
            $fixture->set_total( 10 + $i );
            $fixture->set_status( 'on-hold' );
            $fixture->save();
        }
        $created = WorkflowStore::create( 'upgrade query', $query_graph() );
        $done    = is_array( $created ) ? WorkflowStore::activate( (int) $created['id'] ) : $created;
        $ok( true === $done, 'Query: Get orders → For each with a Wait in item 2 validates and activates' . ( is_wp_error( $done ) ? ': ' . $done->get_error_message() . ' ' . wp_json_encode( $done->get_error_data() ) : '' ) );
        $workflow = is_array( $created ) ? (int) $created['id'] : 0;
        $ok( 0 === count( $runs_of( $workflow ) ), 'Query: activating started no run' );
        // One more order: it is on hold too, so it is in the list it starts.
        $extra = new WC_Order();
        $extra->set_billing_email( 'extra@upgrade.test' );
        $extra->set_total( 10 );
        $extra->set_status( 'on-hold' );
        $extra->save();
        do_action( 'shutdown' );
        $ok( 1 === count( $runs_of( $workflow ) ), 'Query: one more order starts exactly one run (' . count( $runs_of( $workflow ) ) . ')' );
        $matching = array_filter(
            wc_get_orders(
                [
                    'status' => 'on-hold',
                    'limit'  => -1,
                    'return' => 'objects',
                ]
            ),
            fn( $order ) => (float) $order->get_total() >= 10
        );
        update_option(
            'yaymatik_upgrade_query',
            [
                'workflow' => $workflow,
                'order'    => $extra->get_id(),
                'matching' => count( $matching ),
                'ids'      => array_values( array_map( fn( $order ) => $order->get_id(), $matching ) ),
            ],
            false
        );
        $ok( count( $matching ) >= 121, 'Query: ' . count( $matching ) . ' orders match' );
        break;

    case 'query-wait':
        $run_queue();
        $query = get_option( 'yaymatik_upgrade_query' );
        $run   = $run_of_order( (int) $query['workflow'], (int) $query['order'] );
        $ok( $run && RunStore::STATUS_WAITING === $run['status'], 'Query: the run waits (' . ( $run['status'] ?? 'no run' ) . ')' );
        $frames = (array) ( $run['position']['frames'] ?? [] );
        $ok( 1 === count( $frames ) && 'loop' === ( $frames[0]['step'] ?? '' ) && 2 === (int) ( $frames[0]['index'] ?? 0 ), 'Query: … in item 2 (' . wp_json_encode( $frames ) . ')' );
        $got = $run ? $output_of( (int) $run['id'], 'get', '' ) : [];
        $ok( (int) ( $got['count'] ?? -1 ) === (int) $query['matching'], 'Query: count is the number of matching orders (' . ( $got['count'] ?? 'none' ) . ' of ' . $query['matching'] . ')' );
        $ok( isset( $got['orders']['max_id'] ) && ! isset( $got['orders']['items'] ), 'Query: the list is stored as a query, not as rows' );
        $waits = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Schema::table( Schema::RUN_STEPS ) . " WHERE run_id = %d AND step_id = 'wait'", $run['id'] ?? 0 ) );
        $ok( 1 === $waits, 'Query: only item 2 waits (' . $waits . ' wait rows)' );
        break;

    case 'query-finish':
        $query = get_option( 'yaymatik_upgrade_query' );
        $past  = gmdate( 'Y-m-d H:i:s', time() - MINUTE_IN_SECONDS );
        $wpdb->query( $wpdb->prepare( 'UPDATE ' . RunStore::table() . ' SET wait_until = %s WHERE workflow_id = %d AND wait_until IS NOT NULL', $past, $query['workflow'] ) );
        $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}actionscheduler_actions SET scheduled_date_gmt = %s, scheduled_date_local = %s WHERE hook = %s AND status = 'pending'", $past, $past, ActionSchedulerQueue::HOOK ) );
        $run = null;
        for ( $slice = 0; $slice < 40; $slice++ ) {
            $run_queue();
            $run = $run_of_order( (int) $query['workflow'], (int) $query['order'] );
            if ( ! $run || RunStore::STATUS_COMPLETED === $run['status'] || RunStore::STATUS_FAILED === $run['status'] ) {
                break;
            }
        }
        $ok( $run && RunStore::STATUS_COMPLETED === $run['status'], 'Query: the run completes after the second update (' . ( $run['status'] ?? 'no run' ) . ', ' . ( $slice + 1 ) . ' queue runs)' );
        $notes = array_map( fn( $note ) => $note->content, wc_get_order_notes( [ 'order_id' => (int) $query['order'] ] ) );
        // The loop acts on each item: its note is on the order of that item, not on the trigger's.
        $items = [];
        foreach ( $query['ids'] as $order_id ) {
            foreach ( wc_get_order_notes( [ 'order_id' => (int) $order_id ] ) as $note ) {
                if ( preg_match( '/^Q (\d+)$/', $note->content, $found ) ) {
                    $items[] = (int) $found[1];
                }
            }
        }
        sort( $items );
        $loop = $run ? $output_of( (int) $run['id'], 'loop', '' ) : [];
        $ok( (int) ( $loop['count'] ?? -1 ) === (int) $query['matching'], 'Query: the loop count is the COUNT (' . ( $loop['count'] ?? 'none' ) . ' of ' . $query['matching'] . ')' );
        $ok( range( 1, (int) $query['matching'] ) === $items, 'Query: a note for every item, each once, on that item\'s order (' . count( $items ) . ' notes)' );
        $ok( in_array( 'Q count ' . $query['matching'], $notes, true ), 'Query: the count after the loop, on the trigger\'s order' );
        $seen = $run ? $rows_of( (int) $run['id'] ) : '';
        $ok( 1 === preg_match_all( '/ wait@2:completed/', $seen ), 'Query: the wait of item 2 resumed in item 2' );
        if ( ! empty( $query['workflow'] ) ) {
            WorkflowStore::deactivate( (int) $query['workflow'] );
        }
        break;

    case 'query-pro':
        $edition = $args[1] ?? 'lite';
        $config  = [
            'match' => 'all',
            'rules' => [
                [
                    'field'     => 'customer.meta',
                    'key'       => 'vip',
                    'operator'  => 'equal',
                    'value'     => 'yes',
                    'valueType' => 'value',
                ],
            ],
        ];
        $step    = \YayMatik\Workflow\Core\Steps\StepRegistry::get( 'get_customers' );
        $valid   = $step ? $step->validate( $step->sanitize( $config ) ) : null;
        if ( 'pro' === $edition ) {
            $ok( true === $valid, 'Query Pro: a custom-field filter on customers is valid' . ( is_wp_error( $valid ) ? ': ' . $valid->get_error_message() : '' ) );
            $grouped          = $config;
            $grouped['rules'] = [
                [
                    'match' => 'any',
                    'rules' => [ $config['rules'][0], $config['rules'][0] ],
                ],
            ];
            $valid            = $step->validate( $step->sanitize( $grouped ) );
            $ok( true === $valid, 'Query Pro: a group of filters is valid' . ( is_wp_error( $valid ) ? ': ' . $valid->get_error_message() : '' ) );
        } else {
            $ok( is_wp_error( $valid ), 'Query Lite: a custom-field filter on customers is refused' );
        }
        break;

    case 'legacy':
        $made = [];
        foreach ( [ 'rules', 'coupon' ] as $kind ) {
            $graph    = $legacy_graph( $kind );
            $prepared = GraphSchema::prepare( $graph );
            $issues   = is_wp_error( $prepared ) ? [ $prepared->get_error_message() ] : Validator::errors(
                [
                    'name'  => "legacy {$kind}",
                    'graph' => $prepared,
                ]
            );
            $ok( ! $issues, "Legacy {$kind}: the 1.0 shape validates" . ( $issues ? ': ' . wp_json_encode( $issues ) : '' ) );
            $created = WorkflowStore::create( "upgrade legacy {$kind}", $graph );
            $done    = is_array( $created ) ? WorkflowStore::activate( (int) $created['id'] ) : $created;
            $ok( true === $done, "Legacy {$kind}: activates" . ( is_wp_error( $done ) ? ': ' . $done->get_error_message() : '' ) );
            $made[ $kind ] = is_array( $created ) ? (int) $created['id'] : 0;
        }
        $orders = [];
        foreach ( [
            'yes'     => [ 'US', 30 ],
            'no-land' => [ 'VN', 30 ],
            'no-low'  => [ 'US', 5 ],
        ] as $name => $row ) {
            $fixture = new WC_Order();
            $fixture->set_billing_email( "legacy-{$name}@upgrade.test" );
            $fixture->set_billing_country( $row[0] );
            $fixture->set_total( $row[1] );
            $fixture->save();
            $fixture->update_status( 'processing' );
            $orders[ $name ] = $fixture->get_id();
        }
        update_option(
            'yaymatik_upgrade_legacy',
            [
                'workflows' => $made,
                'orders'    => $orders,
            ],
            false
        );
        break;

    case 'legacy-check':
        $run_queue();
        $legacy  = get_option( 'yaymatik_upgrade_legacy' );
        $notes   = fn( int $order_id ) => array_map( fn( $note ) => $note->content, wc_get_order_notes( [ 'order_id' => $order_id ] ) );
        $path_of = fn( string $name ) => array_values( array_intersect( $notes( $legacy['orders'][ $name ] ), [ 'legacy-yes', 'legacy-no' ] ) );
        $ok( [ 'legacy-yes' ] === $path_of( 'yes' ), 'Legacy rules: a US processing order of 30 takes Yes (' . wp_json_encode( $path_of( 'yes' ) ) . ')' );
        $ok( [ 'legacy-no' ] === $path_of( 'no-land' ), 'Legacy rules: a VN order takes No (' . wp_json_encode( $path_of( 'no-land' ) ) . ')' );
        $ok( [ 'legacy-no' ] === $path_of( 'no-low' ), 'Legacy rules: an order of 5 takes No (' . wp_json_encode( $path_of( 'no-low' ) ) . ')' );
        $run = $run_of_order( (int) $legacy['workflows']['coupon'], (int) $legacy['orders']['yes'] );
        $got = $run ? $output_of( (int) $run['id'], 'coupon', '' ) : [];
        $ok( $run && RunStore::STATUS_COMPLETED === $run['status'], 'Legacy coupon: the run completes (' . ( $run['status'] ?? 'no run' ) . ')' );
        $ok( [ 'amount', 'code', 'expires_at' ] === array_values( array_intersect( [ 'amount', 'code', 'expires_at' ], array_keys( $got ) ) ) && 3 === count( $got ), 'Legacy coupon: the same stored outputs (' . implode( ',', array_keys( $got ) ) . ')' );
        $ok( ! empty( $got['code'] ) && 0 === strpos( (string) $got['code'], 'UPG' ) && wc_get_coupon_id_by_code( (string) $got['code'] ) > 0, 'Legacy coupon: the coupon exists (' . ( $got['code'] ?? '' ) . ')' );
        $ok( in_array( 'Coupon ' . ( $got['code'] ?? '' ), $notes( $legacy['orders']['yes'] ), true ), 'Legacy coupon: the later step reads its code' );
        foreach ( $legacy['workflows'] as $workflow_id ) {
            WorkflowStore::deactivate( (int) $workflow_id );
        }
        break;

    case 'limit':
        $saved = Settings::update( [ 'loop_item_limit' => 10 ] );
        $ok( ! is_wp_error( $saved ), 'Limit: item limit set to 10' );
        $loop          = get_option( 'yaymatik_upgrade_loop' );
        $loop['limit'] = $items_order( array_fill( 0, 12, 2 ) );
        update_option( 'yaymatik_upgrade_loop', $loop, false );
        break;

    case 'limit-check':
        $run_queue();
        $loop = get_option( 'yaymatik_upgrade_loop' );
        $run  = $run_of_order( (int) $loop['workflow'], (int) $loop['limit'] );
        $ok( $run && RunStore::STATUS_COMPLETED === $run['status'], 'Limit: the run of a 12-item order completes (' . ( $run['status'] ?? 'no run' ) . ')' );
        $row = $run ? $wpdb->get_row( $wpdb->prepare( 'SELECT status, handle, error, output FROM ' . Schema::table( Schema::RUN_STEPS ) . " WHERE run_id = %d AND step_id = 'loop'", $run['id'] ), ARRAY_A ) : null;
        $ok( $row && 10 === (int) ( json_decode( (string) $row['output'], true )['count'] ?? 0 ), 'Limit: the loop stops at 10 items (' . ( $row['output'] ?? '' ) . ')' );
        $ok( $row && false !== strpos( (string) $row['error'], '10 items' ) && 'done' === $row['handle'], 'Limit: the loop row has the note and goes on by done (' . wp_json_encode( [ $row['error'] ?? null, $row['handle'] ?? null ] ) . ')' );
        $ok( 10 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT path) FROM ' . Schema::table( Schema::RUN_STEPS ) . ' WHERE run_id = %d AND path IS NOT NULL', $run['id'] ?? 0 ) ), 'Limit: 10 items have rows' );
        break;

    case 'actions':
        $edition = $args[1] ?? 'lite';
        $node    = fn( string $id, string $kind, string $block, array $config, ?string $container = null ) => [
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
        $edge    = fn( string $source, string $target, ?string $handle = null ) => [
            'id'     => "{$source}-{$target}",
            'source' => $source,
            'target' => $target,
        ] + ( $handle ? [ 'sourceHandle' => $handle ] : [] );
        $fixture = [];
        foreach ( [ 'ann', 'bao', 'cy' ] as $name ) {
            $made = new WC_Order();
            $made->set_billing_email( "actions-{$name}@upgrade.test" );
            $made->set_total( '7773.31' );
            $made->set_status( 'on-hold' );
            $made->save();
            $fixture[] = $made->get_id();
        }
        do_action( 'shutdown' );
        // A 1.0 workflow, no loop: Order created → Add order note.
        $plain = WorkflowStore::create(
            'upgrade actions plain',
            [
                'nodes' => [
                    $node( 'trigger', 'trigger', 'order_created', [] ),
                    $node( 'note', 'action', 'add_order_note', [ 'note' => 'Actions plain' ] ),
                ],
                'edges' => [ $edge( 'trigger', 'note' ) ],
            ]
        );
        $body  = [ $node( 'note', 'action', 'add_order_note', [ 'note' => 'Actions loop {{ order.number }}' ], 'loop' ) ];
        $edges = [ $edge( 'trigger', 'get' ), $edge( 'get', 'loop' ), $edge( 'loop', 'note', 'body' ) ];
        if ( 'pro' === $edition ) {
            $body[]  = $node(
                'meta',
                'action',
                'update_order_meta',
                [
                    'key'   => 'upgrade_loop',
                    'value' => '{{ order.number }}',
                ],
                'loop'
            );
            $edges[] = $edge( 'note', 'meta' );
        }
        $looper = WorkflowStore::create(
            'upgrade actions loop',
            [
                'nodes' => array_merge(
                    [
                        $node( 'trigger', 'trigger', 'interval', ( new \YayMatik\Workflow\Triggers\Interval() )->sanitize( [ 'time' => '09:00' ] ) ),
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
                                        'value'     => '7773.31',
                                        'valueType' => 'value',
                                    ],
                                ],
                                'sort'  => 'desc',
                            ]
                        ),
                        $node( 'loop', 'action', 'for_each', [ 'source' => 'steps.get.orders' ] ),
                    ],
                    $body
                ),
                'edges' => $edges,
            ]
        );
        $done   = [ is_array( $plain ) ? WorkflowStore::activate( (int) $plain['id'] ) : $plain, is_array( $looper ) ? WorkflowStore::activate( (int) $looper['id'] ) : $looper ];
        $ok( [ true, true ] === $done, 'Actions: an order step in a loop over orders activates' . ( is_wp_error( $done[1] ) ? ': ' . $done[1]->get_error_message() . ' ' . wp_json_encode( $done[1]->get_error_data() ) : '' ) );
        // The trigger's order: a new one, created after both workflows are on.
        $trigger = new WC_Order();
        $trigger->set_billing_email( 'actions-trigger@upgrade.test' );
        $trigger->set_total( 1 );
        $trigger->set_status( 'pending' );
        $trigger->save();
        do_action( 'shutdown' );
        $wpdb->query( $wpdb->prepare( 'UPDATE ' . $wpdb->prefix . 'yaymatik_workflows SET activated_at = activated_at - INTERVAL 2 DAY WHERE id = %d', $looper['id'] ?? 0 ) );
        do_action( 'yaymatik_interval_tick', (int) ( $looper['id'] ?? 0 ) );
        update_option(
            'yaymatik_upgrade_actions',
            [
                'plain'   => (int) ( $plain['id'] ?? 0 ),
                'looper'  => (int) ( $looper['id'] ?? 0 ),
                'fixture' => $fixture,
                'trigger' => $trigger->get_id(),
            ],
            false
        );
        break;

    case 'actions-check':
        $edition = $args[1] ?? 'lite';
        $run_queue();
        $got   = get_option( 'yaymatik_upgrade_actions' );
        $notes = fn( int $order_id ) => array_map( fn( $note ) => $note->content, wc_get_order_notes( [ 'order_id' => $order_id ] ) );
        $ok( in_array( 'Actions plain', $notes( (int) $got['trigger'] ), true ), 'Actions: a 1.0 order workflow still notes the trigger\'s order' );
        $runs  = $runs_of( (int) $got['looper'] );
        $ok( 1 === count( $runs ) && RunStore::STATUS_COMPLETED === ( RunStore::find( $runs[0] )['status'] ?? '' ), 'Actions: the tick\'s run completes (' . ( RunStore::find( $runs[0] ?? 0 )['status'] ?? 'no run' ) . ')' );
        foreach ( $got['fixture'] as $order_id ) {
            $found = wc_get_order( $order_id );
            $ok( in_array( 'Actions loop ' . $found->get_order_number(), $notes( $order_id ), true ), "Actions: order {$order_id} has its own note" );
            if ( 'pro' === $edition ) {
                $ok( (string) $found->get_order_number() === (string) $found->get_meta( 'upgrade_loop' ), "Actions: order {$order_id} has its own meta" );
            }
        }
        $ok( ! array_filter( $notes( (int) $got['trigger'] ), fn( $note ) => 0 === strpos( $note, 'Actions loop' ) ), 'Actions: the trigger\'s order got no loop note' );
        WorkflowStore::deactivate( (int) $got['plain'] );
        WorkflowStore::deactivate( (int) $got['looper'] );
        break;

    case 'interval':
        $created = WorkflowStore::create(
            'upgrade interval',
            [
                'nodes' => [
                    [
                        'id'       => 'trigger',
                        'kind'     => 'trigger',
                        'type'     => 'trigger',
                        'position' => [
                            'x' => 0,
                            'y' => 0,
                        ],
                        'data'     => [
                            'block'  => 'interval',
                            'config' => ( new \YayMatik\Workflow\Triggers\Interval() )->sanitize( [ 'time' => '09:00' ] ),
                        ],
                    ],
                    [
                        'id'       => 'wait',
                        'kind'     => 'action',
                        'type'     => 'action',
                        'position' => [
                            'x' => 0,
                            'y' => 100,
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
                    ],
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
        $done    = is_array( $created ) ? WorkflowStore::activate( (int) $created['id'] ) : null;
        $ok( true === $done, 'Interval: a workflow activates' . ( is_wp_error( $done ) ? ': ' . $done->get_error_message() : '' ) );
        update_option( 'yaymatik_upgrade_interval', is_array( $created ) ? (int) $created['id'] : 0, false );
        $ok( 1 === $interval_pending(), 'Interval: activating it schedules exactly one tick action (' . $interval_pending() . ')' );
        break;

    case 'runlimit':
        // A limit equal to the 1.0 paid workflow's runs of the last hour: the next order is refused. The run starts at the end of this
        // process, so `runlimit-check` reads the result.
        $flow  = (int) get_option( 'yaymatik_upgrade_check' )['paid'];
        $count = RunStore::started_since( $flow, HOUR_IN_SECONDS, 100000 );
        $saved = WorkflowStore::save_run_limit(
            $flow,
            [
                'perHour' => $count,
                'perDay'  => null,
            ]
        );
        $ok( true === $saved && $count > 0, "Run limit: {$count} per hour saved on a 1.0 workflow" );
        update_option( 'yaymatik_upgrade_runlimit', $count, false );
        $paid_order( 'limited@upgrade.test' );
        break;

    case 'runlimit-check':
        $flow = (int) get_option( 'yaymatik_upgrade_check' )['paid'];
        $ok( count( $runs_of( $flow ) ) === (int) get_option( 'yaymatik_upgrade_runlimit' ), 'Run limit: the next start of the 1.0 workflow was refused (' . count( $runs_of( $flow ) ) . ' runs)' );
        $workflow = WorkflowStore::find( $flow );
        $ok( 'active' === $workflow['status'] && null === $workflow['draft'], 'Run limit: it stays active, and saving the limit made no draft' );
        $ok( 1 === ( \YayMatik\Workflow\Core\Runtime\RefusedStarts::of( $workflow )['count'] ?? 0 ), 'Run limit: one refusal counted' );
        WorkflowStore::save_run_limit(
            $flow,
            [
                'perHour' => null,
                'perDay'  => null,
            ]
        );
        break;

    case 'interval-check':
        $flow_id = (int) get_option( 'yaymatik_upgrade_interval' );
        $ok( 1 === $interval_pending(), 'Interval: after the plugin was deactivated and activated again, exactly one tick action (' . $interval_pending() . ')' );
        if ( $flow_id ) {
            WorkflowStore::deactivate( $flow_id );
            WorkflowStore::delete( $flow_id );
        }
        $ok( 0 === $interval_pending(), 'Interval: deleting it leaves none (' . $interval_pending() . ')' );
        break;

    case 'call':
        $node      = fn( string $id, string $kind, string $block, array $config ) => [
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
        $child     = WorkflowStore::create(
            'upgrade child',
            [
                'nodes' => [
                    $node(
                        't',
                        'trigger',
                        'called_by',
                        [
                            'inputs' => [
                                [
                                    'label'    => 'Qty',
                                    'key'      => 'qty',
                                    'type'     => 'number',
                                    'required' => true,
                                ],
                            ],
                        ]
                    ),
                    $node(
                        'seen',
                        'action',
                        'set_variable',
                        [
                            'name'  => 'seen',
                            'value' => '{{ trigger.qty }}',
                        ]
                    ),
                ],
                'edges' => [
                    [
                        'id'           => 'e1',
                        'source'       => 't',
                        'target'       => 'seen',
                        'sourceHandle' => null,
                    ],
                ],
            ]
        );
        $child_id  = is_array( $child ) ? (int) $child['id'] : 0;
        $caller    = WorkflowStore::create(
            'upgrade caller',
            [
                'nodes' => [
                    $node( 't', 'trigger', 'order_paid', [] ),
                    $node(
                        'call',
                        'action',
                        'call_workflow',
                        [
                            'workflow' => (string) $child_id,
                            'inputs'   => [ 'qty' => '{{ order.total }}' ],
                        ]
                    ),
                ],
                'edges' => [
                    [
                        'id'           => 'e1',
                        'source'       => 't',
                        'target'       => 'call',
                        'sourceHandle' => null,
                    ],
                ],
            ]
        );
        $caller_id = is_array( $caller ) ? (int) $caller['id'] : 0;
        $ok( $child_id && $caller_id && true === WorkflowStore::activate( $child_id ) && true === WorkflowStore::activate( $caller_id ), 'Call: a Called by workflow and its caller activate' );
        update_option(
            'yaymatik_upgrade_call',
            [
                'child'  => $child_id,
                'caller' => $caller_id,
            ],
            false
        );
        $paid_order( 'call@upgrade.test', 42.5 );
        break;

    case 'manual':
        // A test run of the 1.0 paid workflow on its own order, and a Manual workflow saved after the update.
        wp_set_current_user( 1 );
        $rest    = function ( string $route, array $body = [] ) {
            $request = new WP_REST_Request( 'POST', '/yaymatik/v1/' . $route );
            $request->set_header( 'content-type', 'application/json' );
            $request->set_body( (string) wp_json_encode( (object) $body ) );
            return rest_do_request( $request );
        };
        $paid    = (int) get_option( 'yaymatik_upgrade_check' )['paid'];
        $first   = RunStore::find( $runs_of( $paid )[0] );
        $paid_id = (int) substr( (string) $first['subject'], 6 );
        $stats   = RunStore::stats( [ $paid ] );
        $tested  = $rest( "workflows/{$paid}/test-run", [ 'subject' => $paid_id ] );
        $run     = $tested->get_data()['run'] ?? [];
        $ok( 200 === $tested->get_status() && 'test' === ( $run['mode'] ?? '' ) && RunStore::STATUS_COMPLETED === ( $run['status'] ?? '' ), 'Test run: the 1.0 paid workflow tests to the end in the request (' . ( $run['status'] ?? $tested->get_status() ) . ')' );
        $ok( RunStore::stats( [ $paid ] ) === $stats, 'Test run: the overview stats of the paid workflow are unchanged' );
        $manual    = WorkflowStore::create(
            'upgrade manual',
            [
                'nodes' => [
                    [
                        'id'       => 't',
                        'kind'     => 'trigger',
                        'position' => [
                            'x' => 0,
                            'y' => 0,
                        ],
                        'data'     => [
                            'block'  => 'manual',
                            'config' => (object) [],
                        ],
                    ],
                ],
                'edges' => [],
            ]
        );
        $manual_id = is_array( $manual ) ? (int) $manual['id'] : 0;
        $ok( $manual_id && true === WorkflowStore::activate( $manual_id ), 'Run now: a Manual workflow activates' );
        $started = $rest( "workflows/{$manual_id}/run-now" );
        $run_id  = (int) ( $started->get_data()['id'] ?? 0 );
        $run_queue();
        $ok( 200 === $started->get_status() && RunStore::STATUS_COMPLETED === ( RunStore::find( $run_id )['status'] ?? '' ), 'Run now: the run is queued and completes' );
        $ids = array_filter( [ (int) ( $run['id'] ?? 0 ), $run_id ] );
        if ( $ids ) {
            $wpdb->query( 'DELETE FROM ' . Schema::table( Schema::RUN_STEPS ) . ' WHERE run_id IN (' . implode( ',', $ids ) . ')' );
            $wpdb->query( 'DELETE FROM ' . RunStore::table() . ' WHERE id IN (' . implode( ',', $ids ) . ')' );
        }
        WorkflowStore::deactivate( $manual_id );
        WorkflowStore::delete( $manual_id );
        break;

    case 'template':
        // The inactive 1.0 workflow has no template id: it opens, activates beside the active one on the same trigger, and Activate
        // names nothing. Deactivated again, so the later phases see it off.
        wp_set_current_user( 1 );
        $flow   = (int) get_option( 'yaymatik_upgrade_check' )['inactive'];
        $opened = rest_do_request( new WP_REST_Request( 'GET', "/yaymatik/v1/workflows/{$flow}" ) );
        $ok( 200 === $opened->get_status() && array_key_exists( 'template', $opened->get_data()['settings'] ) && null === $opened->get_data()['settings']['template'], 'Template: a 1.0 workflow opens with settings.template null' );
        $done = rest_do_request( new WP_REST_Request( 'POST', "/yaymatik/v1/workflows/{$flow}/activate" ) );
        $ok( 200 === $done->get_status() && 'active' === WorkflowStore::find( $flow )['status'], 'Template: it activates (' . $done->get_status() . ')' );
        $similar = rest_do_request( new WP_REST_Request( 'GET', "/yaymatik/v1/workflows/{$flow}/similar" ) );
        $ok( 200 === $similar->get_status() && [] === $similar->get_data(), 'Template: its similar list is [] (' . wp_json_encode( $similar->get_data() ) . ')' );
        if ( 200 === $done->get_status() ) {
            WorkflowStore::deactivate( $flow );
        }
        break;

    case 'claims-seed':
        $note         = fn( string $text ) => [
            'note',
            'add_order_note',
            [
                'note' => $text,
                'type' => 'private',
            ],
        ];
        $seeded       = [
            'status' => $line_flow(
                'upgrade claims status',
                'order_status_changed',
                [
                    'from' => [ 'processing' ],
                    'to'   => [ 'completed' ],
                ],
                [ $note( 'claims status' ) ]
            ),
        ];
        $status_order = wc_get_order( $paid_order( 'claims-status@upgrade.test' ) );
        $status_order->update_status( 'completed' );
        $seeded['order'] = $status_order->get_id();
        if ( class_exists( '\YayMatik\Pro\Workflow\Core\Runtime\InactiveSweep' ) ) {
            // As 1.0 left a guest who later ordered from an account: claimed under both keys.
            $seeded['both'] = wp_create_user( 'claims_both', 'claims-both-pass-1', 'claims-both@upgrade.test' );
            // Only the account's own claim, and an order of any status billed to its email: the guest side must find it.
            $seeded['account'] = wp_create_user( 'claims_account', 'claims-account-pass-1', 'claims-account@upgrade.test' );
            $held              = new WC_Order();
            $held->set_customer_id( $seeded['account'] );
            $held->set_billing_email( 'claims-account@upgrade.test' );
            $held->set_status( 'on-hold' );
            $held->save();
            $seeded['milestone'] = $line_flow( 'upgrade claims milestone', 'customer_order_count_reaches', [ 'count' => 2 ], [ $note( 'claims milestone' ) ] );
            foreach ( [ "user:{$seeded['both']}", TriggerClaimStore::email_key( 'claims-both@upgrade.test' ), "user:{$seeded['account']}" ] as $key ) {
                TriggerClaimStore::claim( $seeded['milestone'], $key );
            }
            $seeded['inactive'] = $line_flow(
                'upgrade claims inactive',
                'customer_inactive',
                [ 'days' => 90 ],
                [
                    [
                        'wait',
                        'wait',
                        [
                            'delay' => [
                                'value' => 1,
                                'unit'  => 'days',
                            ],
                        ],
                    ],
                    $note( 'claims inactive' ),
                ]
            );
            $old                = new WC_Order();
            $old->set_billing_email( 'claims-inactive@upgrade.test' );
            $old->set_status( 'completed' );
            $old->set_date_created( time() - 91 * DAY_IN_SECONDS );
            $old->save();
            $seeded['old'] = $old->get_id();
            \YayMatik\Pro\Workflow\Core\Runtime\InactiveSweep::batch( 90, 1 );
        }
        update_option( 'yaymatik_upgrade_claims', $seeded, false );
        break;

    case 'claims-wait':
        $run_queue();
        $seeded = get_option( 'yaymatik_upgrade_claims' );
        $ran    = $runs_of( (int) $seeded['status'] );
        $ok( 1 === count( $ran ) && RunStore::STATUS_COMPLETED === RunStore::find( $ran[0] )['status'], 'Claims: the order went through Order status changed once on the old build' );
        if ( ! empty( $seeded['inactive'] ) ) {
            $waiting = $runs_of( (int) $seeded['inactive'] );
            $ok( 1 === count( $waiting ) && RunStore::STATUS_WAITING === RunStore::find( $waiting[0] )['status'], 'Claims: the Customer inactive run waits on the old build' );
        }
        break;

    case 'claims-verify':
        wp_set_current_user( 1 );
        $seeded  = get_option( 'yaymatik_upgrade_claims' );
        $config  = function ( int $flow ): ?array {
            $got = rest_do_request( new WP_REST_Request( 'GET', "/yaymatik/v1/workflows/{$flow}" ) );
            return 200 === $got->get_status() ? GraphSchema::trigger( $got->get_data()['graph']['nodes'] ?? [] )['data']['config'] ?? null : null;
        };
        $setting = $config( (int) $seeded['status'] );
        $ok( false === ( $setting['once_per_order'] ?? null ), 'Claims: the 1.0 Order status changed workflow reads once_per_order as off' );
        $status_order = wc_get_order( (int) $seeded['order'] );
        $status_order->update_status( 'processing' );
        $status_order->update_status( 'completed' );
        Runtime::dispatcher()->flush();
        $ok( 2 === count( $runs_of( (int) $seeded['status'] ) ), 'Claims: the order reaching Completed again starts again, the setting read as off' );
        $flows = [ $seeded['status'] ];
        if ( ! empty( $seeded['milestone'] ) ) {
            $setting = $config( (int) $seeded['inactive'] );
            $ok( false === ( $setting['stop_on_order'] ?? null ), 'Claims: the 1.0 Customer inactive workflow reads stop_on_order as off' );
            $pay = function ( int $user_id, string $email ) {
                $paid = new WC_Order();
                $paid->set_customer_id( $user_id );
                $paid->set_billing_email( $email );
                $paid->set_total( 30 );
                $paid->save();
                $paid->update_status( 'processing' );
                Runtime::dispatcher()->flush();
            };
            foreach ( [
                [ 0, 'claims-both@upgrade.test', 'a guest' ],
                [ (int) $seeded['both'], 'claims-both@upgrade.test', 'the account' ],
                [ 0, 'claims-account@upgrade.test', 'a guest with the email of an account claimed on 1.0' ],
            ] as list( $user_id, $email, $who ) ) {
                $pay( $user_id, $email );
                $pay( $user_id, $email );
                $ok( [] === $runs_of( (int) $seeded['milestone'] ), "Claims: milestone, {$who} reaching 2 paid orders starts nothing" );
            }
            $newer = $paid_order( 'claims-inactive@upgrade.test' );
            $run   = $runs_of( (int) $seeded['inactive'] )[0] ?? 0;
            $wpdb->update( RunStore::table(), [ 'wait_until' => gmdate( 'Y-m-d H:i:s', time() - MINUTE_IN_SECONDS ) ], [ 'id' => $run ] );
            as_unschedule_all_actions( ActionSchedulerQueue::HOOK, [ $run ], ActionSchedulerQueue::GROUP );
            Runtime::worker()->run( $run );
            $ended = RunStore::find( $run );
            $ok( $ended && RunStore::STATUS_COMPLETED === $ended['status'], "Claims: the 1.0 Customer inactive run completes after the customer's order #{$newer}, the setting read as off (" . ( $ended['status'] ?? 'no run' ) . ')' );
            $flows = array_merge( $flows, [ $seeded['milestone'], $seeded['inactive'] ] );
        }
        foreach ( $flows as $flow ) {
            WorkflowStore::deactivate( (int) $flow );
        }
        break;

    case 'call-check':
        $run_queue();
        $run_queue();
        $call   = get_option( 'yaymatik_upgrade_call' );
        $caller = $runs_of( (int) $call['caller'] );
        $child  = $runs_of( (int) $call['child'] );
        $ok( 1 === count( $caller ) && RunStore::STATUS_COMPLETED === ( RunStore::find( $caller[0] )['status'] ?? '' ), 'Call: the caller run completes' );
        $kid = $child ? RunStore::find( $child[0] ) : null;
        $ok( 1 === count( $child ) && $kid && 0 === strpos( (string) $kid['subject'], 'call:' ) && ( $caller[0] ?? 0 ) === (int) $kid['parent_run_id'], 'Call: one child run, on a call: subject, with the caller as parent' );
        $ok( $kid && RunStore::STATUS_COMPLETED === $kid['status'] && 42.5 === (float) ( $kid['scope']['trigger']['qty'] ?? 0 ), 'Call: the child completes with the typed input (' . wp_json_encode( $kid['scope']['trigger'] ?? null ) . ')' );
        $ok( '21' === get_option( 'yaymatik_db_version' ), 'Call: yaymatik_db_version is still 21' );
        foreach ( [ (int) $call['caller'], (int) $call['child'] ] as $flow_id ) {
            WorkflowStore::deactivate( $flow_id );
            WorkflowStore::delete( $flow_id );
        }
        break;

    case 'steps-seed':
        $note_flow   = $line_flow(
            'upgrade steps note',
            'order_note_added',
            [ 'contains' => 'upgrade-steps' ],
            [
                [
                    'wait',
                    'wait',
                    [
                        'delay' => [
                            'value' => 1,
                            'unit'  => 'days',
                        ],
                    ],
                ],
                [
                    'late',
                    'add_order_note',
                    [
                        'note' => 'steps late',
                        'type' => 'private',
                    ],
                ],
            ]
        );
        $coupon_flow = $line_flow(
            'upgrade steps coupon',
            'order_paid',
            [],
            [
                [
                    'coupon',
                    'generate_coupon',
                    [
                        'discount_type' => 'percent',
                        'amount'        => 10,
                        'expiry_days'   => 30,
                        'code_prefix'   => 'STEPS',
                    ],
                ],
                [
                    'box',
                    'add_order_note',
                    [
                        'note' => 'Box: {{ steps.coupon.box }}',
                        'type' => 'private',
                    ],
                ],
            ]
        );
        $noted       = $paid_order( 'steps-note@upgrade.test' );
        wc_get_order( $noted )->add_order_note( 'upgrade-steps first' );
        Runtime::dispatcher()->flush();
        $run_queue();
        $waiting = $runs_of( $note_flow );
        $ok( 1 === count( $waiting ) && RunStore::STATUS_WAITING === ( RunStore::find( $waiting[0] )['status'] ?? '' ), 'Steps: the Order note added run waits on the old build' );
        $coupon_run = $run_of_order( $coupon_flow, $noted );
        // Not `$output_of()`: the old build's step table has no `path` column yet.
        $outputs = $coupon_run ? (array) json_decode( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT output FROM ' . Schema::table( Schema::RUN_STEPS ) . ' WHERE run_id = %d AND step_id = %s', (int) $coupon_run['id'], 'coupon' ) ), true ) : [];
        $ok( $coupon_run && RunStore::STATUS_COMPLETED === $coupon_run['status'] && ! empty( $outputs['code'] ), 'Steps: the Generate coupon run completes on the old build' );
        // The box with its code taken out: the same text after the replace, for another code.
        $boxes = array_values( array_filter( wp_list_pluck( wc_get_order_notes( [ 'order_id' => $noted ] ), 'content' ), fn( $text ) => 0 === strpos( $text, 'Box: ' ) ) );
        update_option(
            'yaymatik_upgrade_steps',
            [
                'note'   => $note_flow,
                'coupon' => $coupon_flow,
                'keys'   => array_keys( $outputs ),
                'box'    => str_replace( (string) ( $outputs['code'] ?? '' ), 'CODE', (string) ( $boxes[0] ?? '' ) ),
            ],
            false
        );
        $ok( '' !== ( $boxes[0] ?? '' ), 'Steps: the later note shows the coupon box on the old build' );
        break;

    case 'steps-verify':
        $seeded = get_option( 'yaymatik_upgrade_steps' );
        $run    = $runs_of( (int) $seeded['note'] )[0] ?? 0;
        $wpdb->update( RunStore::table(), [ 'wait_until' => gmdate( 'Y-m-d H:i:s', time() - MINUTE_IN_SECONDS ) ], [ 'id' => $run ] );
        as_unschedule_all_actions( ActionSchedulerQueue::HOOK, [ $run ], ActionSchedulerQueue::GROUP );
        Runtime::worker()->run( $run );
        $ended = RunStore::find( $run );
        $ok( $ended && RunStore::STATUS_COMPLETED === $ended['status'], 'Steps: the 1.0 Order note added run completes after the replace (' . ( $ended['status'] ?? 'no run' ) . ')' );
        $order_id = $paid_order( 'steps-later@upgrade.test' );
        wc_get_order( $order_id )->add_order_note( 'upgrade-steps second' );
        Runtime::dispatcher()->flush();
        $newer = array_values( array_diff( $runs_of( (int) $seeded['note'] ), [ $run ] ) );
        $ref   = $newer ? ( RunStore::find( $newer[0] )['scope']['trigger']['note']['__ref'] ?? [] ) : [];
        $ok( 1 === count( $newer ) && 'note' === ( $ref['type'] ?? '' ) && (int) ( $ref['id'] ?? 0 ) > 0, 'Steps: a note added after the replace starts a run whose trigger holds the note (' . wp_json_encode( $ref ) . ')' );
        $run_queue();
        $coupon_run = $run_of_order( (int) $seeded['coupon'], $order_id );
        $outputs    = $coupon_run ? $output_of( (int) $coupon_run['id'], 'coupon', '' ) : [];
        $ok( $coupon_run && RunStore::STATUS_COMPLETED === $coupon_run['status'], 'Steps: the 1.0 Generate coupon workflow completes after the replace (' . ( $coupon_run['status'] ?? 'no run' ) . ')' );
        $keys = array_keys( $outputs );
        $ok( $seeded['keys'] === $keys, 'Steps: Generate coupon stores the same outputs (' . implode( ',', $keys ) . ')' );
        $boxes = array_values( array_filter( wp_list_pluck( wc_get_order_notes( [ 'order_id' => $order_id ] ), 'content' ), fn( $text ) => 0 === strpos( $text, 'Box: ' ) ) );
        $box   = str_replace( (string) ( $outputs['code'] ?? '' ), 'CODE', (string) ( $boxes[0] ?? '' ) );
        $ok( '' !== $box && $seeded['box'] === $box, 'Steps: the coupon box reads as on the old build (' . $box . ')' );
        $ok( '21' === get_option( 'yaymatik_db_version' ), 'Steps: yaymatik_db_version is still 21' );
        foreach ( [ (int) $seeded['note'], (int) $seeded['coupon'] ] as $flow_id ) {
            WorkflowStore::deactivate( $flow_id );
        }
        break;

    default:
        WP_CLI::error( "Unknown phase: {$phase}" );
}

if ( $fails ) {
    exit( 1 );
}
