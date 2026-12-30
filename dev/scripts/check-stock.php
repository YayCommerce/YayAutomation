<?php
/**
 * The stock triggers on real products and orders, through the real Dispatcher, on this order store; phase `main` or `ceiling`, through check-stock.sh.
 *
 * @package YayMatik
 */

// Runs are counted, never run: this process keeps its `yaymatik_run` jobs out of Action Scheduler, so the site's runner takes none.

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.WP.GlobalVariablesOverride.Prohibited

use Automattic\WooCommerce\Utilities\OrderUtil;
use YayMatik\Workflow\Core\Definition\GraphSchema;
use YayMatik\Workflow\Core\Runtime\ActionSchedulerQueue;
use YayMatik\Workflow\Core\Runtime\Dispatcher;
use YayMatik\Workflow\Core\Runtime\Runtime;
use YayMatik\Workflow\Core\Storage\RunStore;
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

$stock_triggers = [ 'product_low_stock', 'product_out_of_stock', 'product_back_in_stock' ];
$order_triggers = [ 'order_created', 'order_status_changed', 'order_paid', 'order_note_added', 'customer_order_count_reaches', 'customer_total_spend_reaches' ];
$own_flows      = array_merge( ...array_map( [ WorkflowStore::class, 'active_for_trigger' ], array_merge( $stock_triggers, $order_triggers ) ) );
if ( $own_flows ) {
    WP_CLI::error( 'Deactivate this site\'s stock and order workflows first: this check would start them on its products and orders. Ids: ' . implode( ', ', array_column( $own_flows, 'id' ) ) );
}

// In this process only: no WooCommerce emails, no stock notices, no run jobs.
foreach ( WC()->mailer()->get_emails() as $wc_email ) {
    add_filter( 'woocommerce_email_enabled_' . $wc_email->id, '__return_false' );
}
add_filter( 'pre_option_woocommerce_notify_low_stock', fn() => 'no' );
add_filter( 'pre_option_woocommerce_notify_no_stock', fn() => 'no' );
$no_job = fn( $pre, $hook, $job_args, $group ) => ActionSchedulerQueue::HOOK === $hook && ActionSchedulerQueue::GROUP === $group ? 1 : $pre;
add_filter( 'pre_as_enqueue_async_action', $no_job, 10, 4 );
add_filter( 'pre_as_schedule_single_action', fn( $pre, $timestamp, $hook, $job_args, $group ) => $no_job( $pre, $hook, $job_args, $group ), 10, 5 );

$domain   = 'x' . wp_rand( 1000, 9999 ) . '.test';
$flows    = [];
$orders   = [];
$products = [];

$fails = 0;
$ok    = function ( bool $pass, string $what ) use ( &$fails ) {
    echo ( $pass ? 'PASS ' : 'FAIL ' ), $what, "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    $fails += $pass ? 0 : 1;
};

$cleanup = function () use ( $wpdb, &$flows, &$orders, &$products ) {
    foreach ( $flows as $flow_id ) {
        WorkflowStore::deactivate( $flow_id );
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
    foreach ( array_reverse( $products ) as $product_id ) {
        $saved = wc_get_product( $product_id );
        if ( $saved ) {
            $saved->delete( true );
        } else {
            wp_delete_post( $product_id, true );
        }
    }
};
register_shutdown_function( $cleanup );

/** An active "this trigger → Send internal email" workflow; its id. */
$flow = function ( string $trigger ) use ( &$flows, $domain ): int {
    $graph   = GraphSchema::prepare(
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
                        'block'  => $trigger,
                        'config' => [],
                    ],
                ],
                [
                    'id'       => 'mail',
                    'kind'     => 'action',
                    'type'     => 'action',
                    'position' => [
                        'x' => 0,
                        'y' => 100,
                    ],
                    'data'     => [
                        'block'  => 'send_internal_email',
                        'config' => [
                            'recipients' => 'stock@' . $domain,
                            'subject'    => 'check-stock {{ product.name }}',
                            'message'    => '{{ product.stock_quantity }}',
                        ],
                    ],
                ],
            ],
            'edges' => [
                [
                    'id'     => 'e',
                    'source' => 'trigger',
                    'target' => 'mail',
                ],
            ],
        ]
    );
    $created = WorkflowStore::create( 'check-stock', $graph );
    if ( ! is_array( $created ) || true !== WorkflowStore::activate( (int) $created['id'] ) ) {
        WP_CLI::error( 'Could not make an active temporary workflow.' );
    }
    $flows[] = (int) $created['id'];
    return (int) $created['id'];
};

/** A product made by code (id 0 at its first save), published unless told; its id. */
$product = function ( array $props, string $type = WC_Product_Simple::class ) use ( &$products ): int {
    $new = new $type();
    $new->set_props(
        $props + [
            'name'          => 'check-stock ' . wp_rand( 1000, 9999 ),
            'status'        => 'publish',
            'regular_price' => '10',
        ]
    );
    $products[] = $new->save();
    return end( $products );
};

/** Saves these props on a freshly read product, as an admin edit does. */
$edit = function ( int $id, array $props ) {
    $saved = wc_get_product( $id );
    $saved->set_props( $props );
    $saved->save();
};

/** A real order of `$qty` of the product, with its stock reduced as checkout does; its id. */
$buy = function ( int $product_id, int $qty ) use ( &$orders, $domain ): int {
    $new = new WC_Order();
    $new->set_billing_email( 'buyer@' . $domain );
    $new->add_product( wc_get_product( $product_id ), $qty );
    $new->set_status( 'processing' );
    $orders[] = $new->save();
    wc_reduce_stock_levels( end( $orders ) );
    return end( $orders );
};

$last_run = fn() => (int) $wpdb->get_var( 'SELECT COALESCE(MAX(id), 0) FROM ' . RunStore::table() );
/** The subjects of the runs `$event` starts for each trigger, after the end-of-request flush. */
$started = function ( callable $event ) use ( $wpdb, $last_run, &$by_trigger ): array {
    $before = $last_run();
    $event();
    Runtime::dispatcher()->flush();
    $subjects = [];
    foreach ( $by_trigger as $trigger => $flow_id ) {
        $subjects[ $trigger ] = $wpdb->get_col( $wpdb->prepare( 'SELECT subject FROM ' . RunStore::table() . ' WHERE workflow_id = %d AND id > %d ORDER BY id', $flow_id, $before ) );
    }
    return $subjects;
};
/** Runs per trigger in short: `[ low, out, back ]`. */
$counts = fn( array $subjects ) => [ count( $subjects['product_low_stock'] ), count( $subjects['product_out_of_stock'] ), count( $subjects['product_back_in_stock'] ) ];

if ( 'ceiling' === $phase ) {
    $out_flow   = $flow( 'product_out_of_stock' );
    $by_trigger = [];
    $ids        = [];
    for ( $i = 0; $i <= Dispatcher::CEILING; ++$i ) {
        $ids[] = $product(
            [
                'manage_stock'   => true,
                'stock_quantity' => 1,
            ]
        );
    }
    $logged = [];
    add_filter(
        'woocommerce_logger_log_message',
        function ( $message ) use ( &$logged ) {
            $logged[] = (string) $message;
            return $message;
        }
    );
    $before = $last_run();
    foreach ( $ids as $id ) {
        wc_update_product_stock( wc_get_product( $id ), 0, 'set' );
    }
    Runtime::dispatcher()->flush();
    $made = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . RunStore::table() . ' WHERE workflow_id = %d AND id > %d', $out_flow, $before ) );
    $ok( Dispatcher::CEILING === $made, "1,001 crossings in one process start 1,000 runs ({$made})" );
    $ok( 'active' === ( WorkflowStore::find( $out_flow )['status'] ?? '' ), 'the workflow stays on' );
    $line = "Workflow {$out_flow}: 1 stock starts refused over 1000 runs within 60 seconds. The workflow stays on.";
    // The filter runs once per log handler, so one line may come twice.
    $refused = array_values( array_unique( array_filter( $logged, fn( string $message ) => false !== strpos( $message, 'stock starts refused' ) ) ) );
    $ok( [ $line ] === $refused, 'one log line names the refused start' );
    if ( $fails ) {
        WP_CLI::error( "{$fails} check(s) failed." );
    }
    WP_CLI::success( 'All checks passed.' );
    return;
}

$by_trigger = [];
foreach ( $stock_triggers as $trigger ) {
    $by_trigger[ $trigger ] = $flow( $trigger );
}
$low3 = [
    'manage_stock'     => true,
    'low_stock_amount' => 3,
];

// Orders and edits on a simple product.
$simple = $product( $low3 + [ 'stock_quantity' => 5 ] );
$ok( [ 1, 0, 0 ] === $counts( $started( fn() => $buy( $simple, 2 ) ) ), 'an order 5 → 3, low 3: one Low run' );
$ok( [ 0, 0, 0 ] === $counts( $started( fn() => $buy( $simple, 1 ) ) ), 'an order 3 → 2: still low, no run' );
$edit( $simple, [ 'stock_quantity' => 10 ] );
Runtime::dispatcher()->flush();
$ok( [ 1, 0, 0 ] === $counts( $started( fn() => $edit( $simple, [ 'stock_quantity' => 3 ] ) ) ), 'an edit 10 → 3: one Low run' );
$ok( [ 0, 1, 0 ] === $counts( $started( fn() => $edit( $simple, [ 'stock_quantity' => 0 ] ) ) ), 'an edit to 0: one Out run, no Low (0 is the out amount)' );
$ok( [ 0, 0, 1 ] === $counts( $started( fn() => $edit( $simple, [ 'stock_quantity' => 4 ] ) ) ), 'an edit 0 → 4: one Back run' );
$cancelled = 0;
$ok(
    [ 0, 1, 0 ] === $counts(
        $started(
            function () use ( $buy, $simple, &$cancelled ) {
                $cancelled = $buy( $simple, 4 );
            }
        )
    ),
    'an order 4 → 0: one Out run'
);
$ok( [ 0, 0, 1 ] === $counts( $started( fn() => wc_get_order( $cancelled )->update_status( 'cancelled' ) ) ), 'the order cancelled restocks 0 → 4: one Back run' );
$sold_out = $started( fn() => $edit( $simple, [ 'stock_quantity' => 0 ] ) );
$ok( [ 'product:' . $simple ] === $sold_out['product_out_of_stock'], 'the run is about the product' );

// Low by two orders, then by an edit.
$two = $product( $low3 + [ 'stock_quantity' => 4 ] );
$ok( [ 1, 0, 0 ] === $counts( $started( fn() => $buy( $two, 2 ) ) ), '4 → 2 by an order, low 3: one Low run' );
$ok( [ 0, 0, 0 ] === $counts( $started( fn() => $buy( $two, 1 ) ) ), '2 → 1 by an order: no run (woocommerce_low_stock fires here)' );
$edit( $two, [ 'stock_quantity' => 5 ] );
Runtime::dispatcher()->flush();
$ok( [ 1, 0, 0 ] === $counts( $started( fn() => $edit( $two, [ 'stock_quantity' => 2 ] ) ) ), 'an edit 5 → 2: one Low run' );

// A variation managing its own stock; its parent follows its variations.
$variable  = $product( [], WC_Product_Variable::class );
$variation = $product(
    [
        'parent_id'      => $variable,
        'manage_stock'   => true,
        'stock_quantity' => 1,
    ],
    WC_Product_Variation::class
);
// WooCommerce syncs the parent's stock status at shutdown, after `$started()` reads the runs: synced here, the parent's own change is seen.
$and_parent = function ( callable $event ): callable {
    return function () use ( $event ) {
        $event();
        WC_Post_Data::do_deferred_product_sync();
    };
};
WC_Post_Data::do_deferred_product_sync();
$ok( 'instock' === wc_get_product( $variable )->get_stock_status(), 'the parent follows its variation in stock' );
$sold = $started( $and_parent( fn() => $buy( $variation, 1 ) ) );
$ok( 'outofstock' === wc_get_product( $variable )->get_stock_status(), 'the parent follows its last variation out of stock' );
$ok( [ 0, 1, 0 ] === $counts( $sold ) && [ 'product:' . $variation ] === $sold['product_out_of_stock'], 'the last variation sells out: one Out run, about the variation, none about the parent' );
$ok( [ 0, 0, 1 ] === $counts( $started( $and_parent( fn() => $edit( $variation, [ 'stock_quantity' => 3 ] ) ) ) ), 'the variation restocked: one Back run, none about the parent' );

// Parent-managed stock: the variations inherit it.
$managed = $product(
    [
        'manage_stock'   => true,
        'stock_quantity' => 1,
    ],
    WC_Product_Variable::class
);
$child   = $product( [ 'parent_id' => $managed ], WC_Product_Variation::class );
$product( [ 'parent_id' => $managed ], WC_Product_Variation::class );
$sold = $started( fn() => $buy( $child, 1 ) );
$ok( [ 'product:' . $managed ] === $sold['product_out_of_stock'], 'a variation of a parent managing stock sells it out: one Out run, about the parent (' . implode( ', ', $sold['product_out_of_stock'] ) . ')' );

// New products start nothing.
$ok(
    [ 0, 0, 0 ] === $counts(
        $started(
            fn() => $product(
                [
                    'manage_stock'   => true,
                    'stock_quantity' => 0,
                ]
            )
        )
    ),
    'a new product by code with quantity 0: no run'
);
$ok( [ 0, 0, 0 ] === $counts( $started( fn() => $product( [ 'stock_status' => 'outofstock' ] ) ) ), 'a new product by code, Out of stock: no run' );
$ok(
    [ 0, 0, 0 ] === $counts(
        $started(
            fn() => $product(
                [
                    'manage_stock'   => true,
                    'stock_quantity' => 3,
                ]
            )
        )
    ),
    'a new product by code in stock: no run'
);
$admin_new = function ( array $props ) use ( &$products, $edit ) {
    $products[] = wp_insert_post(
        [
            'post_type'   => 'product',
            'post_status' => 'auto-draft',
            'post_title'  => 'Auto Draft',
        ]
    );
    $edit(
        end( $products ),
        $props + [
            'name'          => 'check-stock admin',
            'status'        => 'publish',
            'regular_price' => '10',
        ]
    );
};
$ok(
    [ 0, 0, 0 ] === $counts(
        $started(
            fn() => $admin_new(
                [
                    'manage_stock'   => true,
                    'stock_quantity' => 0,
                ]
            )
        )
    ),
    'Add New Product (post first, then saved by id) with quantity 0: no run'
);
$ok( [ 0, 0, 0 ] === $counts( $started( fn() => $admin_new( [ 'stock_status' => 'outofstock' ] ) ) ), 'Add New Product, Out of stock: no run' );
require_once WC_ABSPATH . 'includes/import/class-wc-product-csv-importer.php';
$csv = get_temp_dir() . 'check-stock-' . wp_rand( 1000, 9999 ) . '.csv';
file_put_contents( $csv, "type,sku,name,published,stock_status,regular_price\nsimple,check-stock-" . wp_rand( 1000, 9999 ) . ",check-stock import,1,0,10\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a temp file.
$imported = [];
$csv_runs = $started(
    function () use ( $csv, &$imported ) {
        $imported = ( new WC_Product_CSV_Importer( $csv, [ 'parse' => true ] ) )->import();
    }
);
wp_delete_file( $csv );
$products = array_merge( $products, array_map( 'intval', $imported['imported'] ?? [] ) );
$ok( 1 === count( $imported['imported'] ?? [] ) && [ 0, 0, 0 ] === $counts( $csv_runs ), 'a CSV import of a new out-of-stock product: no run' );

// A rename records nothing: a change made meanwhile by another process is compared with fresh values.
$renamed = $product(
    [
        'manage_stock'     => true,
        'stock_quantity'   => 2,
        'low_stock_amount' => 1,
    ]
);
$held    = wc_get_product( $renamed );
$held->set_name( 'check-stock renamed' );
$ok( [ 0, 0, 0 ] === $counts( $started( fn() => $held->save() ) ), 'a rename: no run' );
$before = $last_run();
$code   = 'add_filter( "pre_as_enqueue_async_action", fn( $pre, $hook, $a, $group ) => "' . ActionSchedulerQueue::HOOK . '" === $hook && "' . ActionSchedulerQueue::GROUP . '" === $group ? 1 : $pre, 10, 4 ); wc_update_product_stock( wc_get_product( ' . $renamed . ' ), 0, "set" );';
// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- a dev script on the local site.
exec( 'wp --path=' . escapeshellarg( ABSPATH ) . ' eval ' . escapeshellarg( $code ) . ' 2>&1', $other_out, $other_status );
$other = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . RunStore::table() . ' WHERE workflow_id = %d AND id > %d', $by_trigger['product_out_of_stock'], $before ) );
$ok( 0 === $other_status && 1 === $other, 'sold out by another process: one Out run there' );
clean_post_cache( $renamed );
$ok( [ 0, 0, 1 ] === $counts( $started( fn() => wc_update_product_stock( wc_get_product( $renamed ), 5, 'set' ) ) ), 'then restocked here: one Back run, nothing compared with the rename' );

// Drafts start nothing.
$draft = $product(
    [
        'status'         => 'draft',
        'manage_stock'   => true,
        'stock_quantity' => 5,
    ]
);
$ok( [ 0, 0, 0 ] === $counts( $started( fn() => $edit( $draft, [ 'stock_quantity' => 0 ] ) ) ), 'a draft edited to 0: no run' );
$draft_parent = $product( [ 'status' => 'draft' ], WC_Product_Variable::class );
$draft_child  = $product(
    [
        'parent_id'      => $draft_parent,
        'manage_stock'   => true,
        'stock_quantity' => 1,
    ],
    WC_Product_Variation::class
);
$ok( [ 0, 0, 0 ] === $counts( $started( fn() => $edit( $draft_child, [ 'stock_quantity' => 0 ] ) ) ), 'a variation of a draft parent sold out: no run' );
$disabled = $product(
    [
        'parent_id'      => $variable,
        'status'         => 'private',
        'manage_stock'   => true,
        'stock_quantity' => 1,
    ],
    WC_Product_Variation::class
);
$ok( [ 0, 0, 0 ] === $counts( $started( fn() => $edit( $disabled, [ 'stock_quantity' => 0 ] ) ) ), 'a disabled variation sold out: no run' );

// Backorders.
$backorder = $product(
    [
        'manage_stock'   => true,
        'stock_quantity' => 1,
        'backorders'     => 'yes',
    ]
);
$ok( [ 0, 0, 0 ] === $counts( $started( fn() => $edit( $backorder, [ 'stock_quantity' => 0 ] ) ) ), 'backorders on, edited to 0: On backorder, no run' );
$ok( [ 0, 1, 0 ] === $counts( $started( fn() => $edit( $backorder, [ 'backorders' => 'no' ] ) ) ), 'backorders turned off at 0: one Out run' );

// Stock management turned off or on.
$off = $product(
    [
        'manage_stock'   => true,
        'stock_quantity' => 0,
    ]
);
$ok( [ 0, 0, 0 ] === $counts( $started( fn() => $edit( $off, [ 'manage_stock' => false ] ) ) ), 'stock management turned off while out of stock: no run' );
$on = $product( [ 'stock_status' => 'instock' ] );
$ok( [ 0, 0, 0 ] === $counts( $started( fn() => $edit( $on, $low3 + [ 'stock_quantity' => 1 ] ) ) ), 'stock management turned on at a low quantity: no run' );
$both = $product(
    [
        'manage_stock'   => true,
        'stock_quantity' => 0,
    ]
);
$ok(
    [ 0, 0, 1 ] === $counts(
        $started(
            fn() => $edit(
                $both,
                [
                    'manage_stock' => false,
                    'stock_status' => 'instock',
                ]
            )
        )
    ),
    'out of stock, then stock management off and In stock in one save: one Back run'
);

if ( $fails ) {
    WP_CLI::error( "{$fails} check(s) failed." );
}
WP_CLI::success( 'All checks passed.' );
