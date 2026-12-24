<?php
/**
 * Segment reads on a big store: seeds accounts, guests and orders into both order stores, then times
 * count, preview, broadcast audience and one customer's segments, with EXPLAIN. Run through bench-segments.sh.
 *   wp eval-file bench-segments.php seed <orders> | run | clean
 *
 * @package YayMatik
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.AlternativeFunctions.rand_mt_rand, WordPress.WP.AlternativeFunctions.rand_seeding_mt_srand

use YayMatik\Pro\Workflow\Core\Broadcasts\Broadcasts;
use YayMatik\Pro\Workflow\Core\Segments\Segments;
use YayMatik\Pro\Workflow\Core\Segments\SegmentStore;
use YayMatik\Pro\Workflow\Core\Segments\SegmentTemplates;
use YayMatik\Workflow\Core\Query\CustomerEntity;
use YayMatik\Workflow\Core\Query\OrderTables;

global $wpdb;
const SEGBENCH_MARK     = 'segbench';
const SEGBENCH_DOMAIN   = '@segbench.test';
const SEGBENCH_ACCOUNTS = 0.4;
// Targets (decision 51): what an owner waits for on screen, and what a broadcast works out in the background.
const SEGBENCH_SCREEN_MS     = 1000;
const SEGBENCH_BACKGROUND_MS = 5000;

$phase        = $args[0] ?? ''; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
$posts_table  = $wpdb->posts;
$meta         = $wpdb->postmeta;
$order_tables = OrderTables::names();

$clean = function () use ( $wpdb, $posts_table, $meta, $order_tables ) {
    $ids = "SELECT ID FROM {$posts_table} WHERE post_name = '" . SEGBENCH_MARK . "'";
    $wpdb->query( "DELETE FROM {$order_tables['addresses']} WHERE order_id IN ({$ids})" );
    $wpdb->query( "DELETE FROM {$order_tables['orders']} WHERE id IN ({$ids})" );
    $wpdb->query( "DELETE m FROM {$meta} m JOIN {$posts_table} p ON p.ID = m.post_id WHERE p.post_name = '" . SEGBENCH_MARK . "'" );
    $wpdb->query( "DELETE FROM {$posts_table} WHERE post_name = '" . SEGBENCH_MARK . "'" );
    $users = "SELECT ID FROM {$wpdb->users} WHERE user_login LIKE '" . SEGBENCH_MARK . "\\_%'";
    $wpdb->query( "DELETE um FROM {$wpdb->usermeta} um JOIN ({$users}) u ON u.ID = um.user_id" );
    $wpdb->query( "DELETE FROM {$wpdb->users} WHERE user_login LIKE '" . SEGBENCH_MARK . "\\_%'" );
    foreach ( SegmentStore::all() as $segment ) {
        if ( 0 === strpos( $segment['name'], SEGBENCH_MARK ) ) {
            SegmentStore::delete( (int) $segment['id'] );
        }
    }
};

/** Inserts rows in chunks of 1,000. */
$insert = function ( string $table, string $columns, array $rows ) use ( $wpdb ) {
    foreach ( array_chunk( $rows, 1000 ) as $chunk ) {
        if ( false === $wpdb->query( "INSERT INTO {$table} ({$columns}) VALUES " . implode( ',', $chunk ) ) ) {
            WP_CLI::error( "Insert into {$table} failed: {$wpdb->last_error}" );
        }
    }
};

if ( 'clean' === $phase ) {
    $clean();
    echo "Removed the seeded rows and segments.\n";
    return;
}

if ( 'seed' === $phase ) {
    $total = (int) ( $args[1] ?? 50000 );
    $clean();
    mt_srand( 51 );
    $people   = (int) round( $total * 0.4 );
    $accounts = (int) round( $people * SEGBENCH_ACCOUNTS );
    $guests   = $people - $accounts;
    $now      = time();
    $caps     = $wpdb->get_blog_prefix() . 'capabilities';

    // Accounts.
    $rows = [];
    for ( $i = 0; $i < $accounts; $i++ ) {
        $rows[] = $wpdb->prepare( "(%s, '', %s, %s, %s, %s)", SEGBENCH_MARK . "_{$i}", SEGBENCH_MARK . "-{$i}", "a{$i}" . SEGBENCH_DOMAIN, gmdate( 'Y-m-d H:i:s', $now - mt_rand( 0, 3 * YEAR_IN_SECONDS ) ), "Account {$i}" );
    }
    $insert( $wpdb->users, 'user_login, user_pass, user_nicename, user_email, user_registered, display_name', $rows );
    $user_ids = array_map( 'intval', $wpdb->get_col( "SELECT ID FROM {$wpdb->users} WHERE user_login LIKE '" . SEGBENCH_MARK . "\\_%' ORDER BY ID" ) );
    $rows     = [];
    foreach ( $user_ids as $n => $item_id ) {
        $rows[] = $wpdb->prepare( '(%d, %s, %s)', $item_id, $caps, 'a:1:{s:8:"customer";b:1;}' );
        $rows[] = $wpdb->prepare( '(%d, %s, %s)', $item_id, 'billing_email', "a{$n}" . SEGBENCH_DOMAIN );
        $rows[] = $wpdb->prepare( '(%d, %s, %s)', $item_id, 'billing_first_name', "Account{$n}" );
    }
    $insert( $wpdb->usermeta, 'user_id, meta_key, meta_value', $rows );

    // Orders: a few people buy often; a guest sometimes checks out with an account's email in other capitals.
    $statuses = array_merge( array_fill( 0, 80, 'wc-completed' ), array_fill( 0, 8, 'wc-processing' ), array_fill( 0, 5, 'wc-cancelled' ), array_fill( 0, 3, 'wc-refunded' ), [ 'wc-pending', 'wc-pending', 'wc-on-hold', 'wc-on-hold' ] );
    $orders   = [];
    for ( $i = 0; $i < $total; $i++ ) {
        $skew = mt_rand() / mt_getrandmax();
        $skew = $skew * $skew;
        if ( mt_rand( 1, 100 ) <= 45 ) {
            $n     = (int) floor( $skew * $accounts );
            $user  = $user_ids[ $n ];
            $email = "a{$n}" . SEGBENCH_DOMAIN;
            if ( mt_rand( 1, 100 ) <= 4 ) {
                $user  = 0;
                $email = strtoupper( "a{$n}" ) . SEGBENCH_DOMAIN;
            }
            $name = "Account{$n}";
        } else {
            $n     = (int) floor( $skew * $guests );
            $user  = 0;
            $email = "g{$n}" . SEGBENCH_DOMAIN;
            $name  = "Guest{$n}";
        }
        $orders[] = [
            'user'   => $user,
            'email'  => $email,
            'name'   => $name,
            'status' => $statuses[ mt_rand( 0, count( $statuses ) - 1 ) ],
            'date'   => gmdate( 'Y-m-d H:i:s', $now - mt_rand( 0, 3 * YEAR_IN_SECONDS ) ),
            'total'  => mt_rand( 1000, 40000 ) / 100,
        ];
    }
    // A partial refund on 3% of completed orders.
    foreach ( $orders as $n => $row ) {
        if ( 'wc-completed' === $row['status'] && 0 === $n % 33 ) {
            $orders[] = [ 'parent' => $n ] + $row;
        }
    }

    $post_rows = [];
    foreach ( $orders as $row ) {
        $kind        = isset( $row['parent'] ) ? 'shop_order_refund' : 'shop_order';
        $state       = isset( $row['parent'] ) ? 'wc-completed' : $row['status'];
        $post_rows[] = $wpdb->prepare( "(1, %s, %s, '', 'Order', '', %s, 'closed', 'closed', '', %s, '', '', %s, %s, '', 0, '', 0, %s, '', 0)", $row['date'], $row['date'], $state, SEGBENCH_MARK, $row['date'], $row['date'], $kind );
    }
    $insert( $posts_table, 'post_author, post_date, post_date_gmt, post_content, post_title, post_excerpt, post_status, comment_status, ping_status, post_password, post_name, to_ping, pinged, post_modified, post_modified_gmt, post_content_filtered, post_parent, guid, menu_order, post_type, post_mime_type, comment_count', $post_rows );
    $ids = array_map( 'intval', $wpdb->get_col( "SELECT ID FROM {$posts_table} WHERE post_name = '" . SEGBENCH_MARK . "' ORDER BY ID" ) );

    $meta_rows  = [];
    $hpos_rows  = [];
    $addresses  = [];
    $parent_ids = [];
    foreach ( $orders as $n => $row ) {
        $item_id = $ids[ $n ];
        $refund  = isset( $row['parent'] );
        $parent  = $refund ? $ids[ $row['parent'] ] : 0;
        $amount  = $refund ? -round( $row['total'] / 4, 2 ) : $row['total'];
        if ( $refund ) {
            $parent_ids[ $item_id ] = $parent;
            $meta_rows[]            = $wpdb->prepare( '(%d, %s, %s)', $item_id, '_order_total', $amount );
            $hpos_rows[]            = $wpdb->prepare( "(%d, 'wc-completed', 'USD', 'shop_order_refund', %f, 0, '', %s, %s, %d)", $item_id, $amount, $row['date'], $row['date'], $parent );
            continue;
        }
        $meta_rows[] = $wpdb->prepare( '(%d, %s, %s)', $item_id, '_billing_email', $row['email'] );
        $meta_rows[] = $wpdb->prepare( '(%d, %s, %s)', $item_id, '_customer_user', $row['user'] );
        $meta_rows[] = $wpdb->prepare( '(%d, %s, %s)', $item_id, '_order_total', $amount );
        $meta_rows[] = $wpdb->prepare( '(%d, %s, %s)', $item_id, '_billing_first_name', $row['name'] );
        $hpos_rows[] = $wpdb->prepare( "(%d, %s, 'USD', 'shop_order', %f, %d, %s, %s, %s, 0)", $item_id, $row['status'], $amount, $row['user'], $row['email'], $row['date'], $row['date'] );
        $addresses[] = $wpdb->prepare( "(%d, 'billing', %s, %s)", $item_id, $row['name'], $row['email'] );
    }
    $insert( $meta, 'post_id, meta_key, meta_value', $meta_rows );
    foreach ( array_chunk( $parent_ids, 1000, true ) as $chunk ) {
        $cases = '';
        foreach ( $chunk as $item_id => $parent ) {
            $cases .= " WHEN {$item_id} THEN {$parent}";
        }
        $wpdb->query( "UPDATE {$posts_table} SET post_parent = CASE ID{$cases} END WHERE ID IN (" . implode( ',', array_keys( $chunk ) ) . ')' );
    }
    $insert( $order_tables['orders'], 'id, status, currency, type, total_amount, customer_id, billing_email, date_created_gmt, date_updated_gmt, parent_order_id', $hpos_rows );
    $insert( $order_tables['addresses'], 'order_id, address_type, first_name, email', $addresses );
    printf( "Seeded %d accounts, %d guest emails, %d orders and %d refunds, in both order stores.\n", $accounts, $guests, $total, count( $parent_ids ) );
    return;
}

if ( 'run' !== $phase ) {
    echo "Usage: wp eval-file bench-segments.php seed <orders> | run | clean\n";
    exit( 1 );
}

$store = OrderTables::hpos() ? 'HPOS' : 'posts';
// Segments as an owner makes them: every template, then two with more to do.
foreach ( SegmentStore::all() as $segment ) {
    if ( 0 === strpos( $segment['name'], SEGBENCH_MARK ) ) {
        SegmentStore::delete( (int) $segment['id'] );
    }
}
$made = [];
foreach ( SegmentTemplates::all() as $template ) {
    $made[ $template['label'] ] = SegmentStore::create(
        SEGBENCH_MARK . ' ' . $template['label'],
        [
            'match' => $template['match'],
            'rules' => $template['rules'],
        ],
        $template['id']
    );
}
$rule  = fn( string $field, string $operator, $value = '', array $heavy = [] ) => $heavy + [
    'field'     => $field,
    'operator'  => $operator,
    'value'     => $value,
    'valueType' => 'value',
];
$vip   = (string) reset( $made );
$heavy = [
    'In VIP, with an account' => [
        'match' => 'all',
        'rules' => [ $rule( 'customer.segments', 'matches_any', [ $vip ] ), $rule( 'customer.has_account', 'is_true' ) ],
    ],
    'Any of five'             => [
        'match' => 'any',
        'rules' => [
            $rule( 'customer.total_spent', 'greater_than', '1000' ),
            $rule( 'customer.paid_order_count', 'greater_than', '5' ),
            $rule( 'customer.last_order_date', 'in_last', '7', [ 'unit' => 'days' ] ),
            $rule( 'customer.email', 'contains', 'g1' ),
            $rule( 'customer.has_account', 'is_true' ),
        ],
    ],
];
foreach ( $heavy as $label => $criteria ) {
    $checked = Segments::check( $criteria );
    if ( is_wp_error( $checked ) ) {
        echo "Refused '{$label}': ", $checked->get_error_message(), "\n";
        continue;
    }
    $made[ $label ] = SegmentStore::create( SEGBENCH_MARK . " {$label}", $checked, '' );
}

/** Median ms of up to 3 runs; one run when the first takes over 10 s. */
$time     = function ( callable $work ) {
    $times = [];
    for ( $i = 0; $i < 3; $i++ ) {
        $start   = microtime( true );
        $result  = $work();
        $times[] = ( microtime( true ) - $start ) * 1000;
        if ( $times[0] > 10000 ) {
            break;
        }
    }
    sort( $times );
    return [ $times[ intdiv( count( $times ), 2 ) ], $result ];
};
$compiler = new ReflectionMethod( Segments::class, 'compiler' );
$query    = new ReflectionMethod( Segments::class, 'query' );
$compiler->setAccessible( true );
$query->setAccessible( true );
/** Tables the count reads in full, with the rows MySQL expects to scan. */
$scans = function ( array $segment ) use ( $wpdb, $compiler, $query ) {
    list( $sql, $params ) = $compiler->invoke( null, CustomerEntity::current() )->count( $query->invoke( null, $segment ) );
    $plan                 = $wpdb->get_results( 'EXPLAIN ' . $wpdb->prepare( $sql, $params ), ARRAY_A );
    $full                 = [];
    foreach ( $plan as $row ) {
        if ( 'ALL' === $row['type'] && (int) $row['rows'] > 5000 && 0 !== strpos( (string) $row['table'], '<' ) ) {
            $full[] = "{$row['table']} ({$row['rows']})";
        }
    }
    return $full ? implode( ', ', array_unique( $full ) ) : '-';
};
$flag  = fn( float $ms, int $limit ) => sprintf( '%7.0f%s', $ms, $ms > $limit ? ' SLOW' : '     ' );

printf( "\n== %s, %s orders in the store\n", $store, number_format( (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$posts_table} WHERE post_type = 'shop_order'" ) ) );
printf( "%-26s %8s %12s %12s %12s  %s\n", 'Segment', 'members', 'count ms', 'preview ms', 'audience ms', 'full scans in count' );
$slow = 0;
foreach ( $made as $label => $item_id ) {
    $segment              = SegmentStore::find( (int) $item_id );
    list( $count_ms, $n ) = $time( fn() => Segments::count( $segment ) );
    list( $preview_ms )   = $time(
        fn() => Segments::preview(
            [
                'match' => $segment['match'],
                'rules' => $segment['rules'],
            ]
        )
    );
    list( $audience_ms )  = $time( fn() => Broadcasts::audience( (int) $item_id ) );
    $slow                += (int) ( $count_ms > SEGBENCH_SCREEN_MS ) + (int) ( $preview_ms > SEGBENCH_SCREEN_MS ) + (int) ( $audience_ms > SEGBENCH_BACKGROUND_MS );
    printf( "%-26s %8s %s %s %s  %s\n", $label, null === $n ? 'error' : number_format( $n ), $flag( $count_ms, SEGBENCH_SCREEN_MS ), $flag( $preview_ms, SEGBENCH_SCREEN_MS ), $flag( $audience_ms, SEGBENCH_BACKGROUND_MS ), $scans( $segment ) );
}

// One customer's segments, as a run reads `customer.segments`: an account, and a guest's order.
$account                 = (int) $wpdb->get_var( "SELECT ID FROM {$wpdb->users} WHERE user_login = '" . SEGBENCH_MARK . "_0'" );
$row                     = (int) $wpdb->get_var( "SELECT post_id FROM {$meta} WHERE meta_key = '_billing_email' AND meta_value = 'g0" . SEGBENCH_DOMAIN . "' LIMIT 1" );
list( $account_ms, $in ) = $time( fn() => Segments::of( new WC_Customer( $account ) ) );
list( $guest_ms, $in_g ) = $time( fn() => Segments::of( wc_get_order( $row ) ) );
printf( "\nOne customer's segments (%d segments): account %.0f ms (in %d), guest %.0f ms (in %d)\n", count( $made ), $account_ms, count( $in ), $guest_ms, count( $in_g ) );
printf( "Peak memory %.0f MB. Targets: count and preview %d ms, audience %d ms. Over target: %d.\n", memory_get_peak_usage( true ) / 1048576, SEGBENCH_SCREEN_MS, SEGBENCH_BACKGROUND_MS, $slow );
