<?php
/**
 * Get data's query layer on a real site: fixture orders (statuses, totals, countries, dates, notes, a guest, plus a
 * trashed order, a draft and a refund that must never match) read by the compiler and by wc_get_orders. Run
 * through check-query.sh once per order store; the argument is the store's name. Prints PASS / FAIL lines.
 *
 * @package YayMatik
 */

// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.DB.DirectDatabaseQuery

use YayMatik\Workflow\Core\Data\FieldSource;
use YayMatik\Workflow\Core\Query\Compiler;
use YayMatik\Workflow\Core\Query\OrderEntity;
use YayMatik\Workflow\Core\Query\OrderTables;
use YayMatik\Workflow\Core\Query\QuerySource;
use YayMatik\Workflow\Core\Query\WpdbRunner;

$mode  = (string) ( $args[0] ?? '' );
$fails = 0;
$ok    = function ( bool $pass, string $what ) use ( &$fails, $mode ) {
    echo ( $pass ? 'PASS ' : 'FAIL ' ), "[{$mode}] ", $what, "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    $fails += $pass ? 0 : 1;
};
add_filter( 'pre_wp_mail', '__return_true' );
wp_set_current_user( 1 );

$ok( OrderTables::hpos() === ( 0 === strpos( $mode, 'hpos' ) ), 'The site reads orders from ' . ( OrderTables::hpos() ? 'HPOS' : 'posts' ) );

$now      = time();
$statuses = [ 'processing', 'completed', 'on-hold', 'cancelled', 'pending' ];
$spec     = [];
$ids      = [];
$noise    = [];
for ( $i = 0; $i < 30; $i++ ) {
    $created = $now - $i * DAY_IN_SECONDS - HOUR_IN_SECONDS;
    $row     = [
        'status'  => $statuses[ $i % 5 ],
        'total'   => 10 + 7.5 * $i,
        'billing' => [ 'US', 'VN', 'DE' ][ $i % 3 ],
        'ship'    => [ 'DE', 'US', 'VN' ][ $i % 3 ],
        'method'  => [ 'bacs', 'cod' ][ $i % 2 ],
        'note'    => 0 === $i % 2 ? "note {$i}" : '',
        'guest'   => 0 === $i % 3,
        'created' => $created,
    ];
    $order   = wc_create_order( [ 'customer_id' => $row['guest'] ? 0 : 1 ] );
    $order->set_billing_country( $row['billing'] );
    $order->set_shipping_country( $row['ship'] );
    $order->set_payment_method( $row['method'] );
    $order->set_customer_note( $row['note'] );
    $order->set_total( $row['total'] );
    $order->set_date_created( $created );
    if ( in_array( $row['status'], [ 'processing', 'completed' ], true ) ) {
        $order->set_date_paid( $created );
    }
    if ( 'completed' === $row['status'] ) {
        $order->set_date_completed( $created );
    }
    $order->set_status( $row['status'] );
    $order->save();
    if ( 'completed' === $row['status'] ) {
        // WooCommerce stamps the date a status changes to completed: set after.
        $order->set_date_completed( $created );
        $order->save();
    }
    $spec[ $order->get_id() ] = $row + [ 'i' => $i ];
    $ids[ $i ]                = $order->get_id();
}
// Rows that are not orders of the shop: they must never match.
$trashed = wc_create_order();
$trashed->set_total( 500 );
$trashed->set_status( 'processing' );
$trashed->save();
$trashed->delete( false );
$noise[] = $trashed->get_id();
$draft   = wc_create_order();
$draft->set_total( 500 );
$draft->set_status( 'checkout-draft' );
$draft->save();
$noise[] = $draft->get_id();
$refund  = wc_create_refund(
    [
        'order_id' => $ids[0],
        'amount'   => 1,
    ]
);
if ( $refund instanceof WC_Order_Refund ) {
    $noise[] = $refund->get_id();
}

$fields   = FieldSource::entity( 'order' );
$compiler = new Compiler( OrderEntity::current(), [ $fields, 'field' ], wp_timezone() );
$runner   = new WpdbRunner();
$rule     = fn( string $field, string $operator, $value = '', array $more = [] ) => $more + [
    'field'     => "order.{$field}",
    'operator'  => $operator,
    'value'     => $value,
    'valueType' => 'value',
];
$day      = wp_date( 'Y-m-d', $now - 10 * DAY_IN_SECONDS );
$day_at   = ( new DateTimeImmutable( $day, wp_timezone() ) )->getTimestamp();
$cases    = [
    'status is processing'                       => [ [ $rule( 'status', 'is', 'processing' ) ], 'all', fn( $r ) => 'processing' === $r['status'] ],
    'total over 100 in two statuses'             => [ [ $rule( 'total', 'greater_than', '100' ), $rule( 'status', 'is_any_of', [ 'completed', 'processing' ] ) ], 'all', fn( $r ) => $r['total'] > 100 && in_array( $r['status'], [ 'completed', 'processing' ], true ) ],
    'billing VN or a guest'                      => [ [ $rule( 'billing_country', 'is', 'VN' ), $rule( 'is_guest', 'is_true' ) ], 'any', fn( $r ) => 'VN' === $r['billing'] || $r['guest'] ],
    'shipping not US'                            => [ [ $rule( 'shipping_country', 'is_not', 'US' ) ], 'all', fn( $r ) => 'US' !== $r['ship'] ],
    'created in the last 5 days'                 => [ [ $rule( 'created_date', 'in_last', '5', [ 'unit' => 'days' ] ) ], 'all', fn( $r ) => $r['created'] >= $now - 5 * DAY_IN_SECONDS && $r['created'] <= $now ],
    'paid date set'                              => [ [ $rule( 'paid_date', 'is_set' ) ], 'all', fn( $r ) => in_array( $r['status'], [ 'processing', 'completed' ], true ) ],
    'completed before a day'                     => [ [ $rule( 'completed_date', 'before', $day ) ], 'all', fn( $r ) => 'completed' === $r['status'] && $r['created'] < $day_at ],
    'paid after a day'                           => [ [ $rule( 'paid_date', 'after', $day ) ], 'all', fn( $r ) => in_array( $r['status'], [ 'processing', 'completed' ], true ) && $r['created'] >= $day_at + DAY_IN_SECONDS ],
    'note contains "note 1"'                     => [ [ $rule( 'customer_note', 'contains', 'note 1' ) ], 'all', fn( $r ) => false !== strpos( $r['note'], 'note 1' ) ],
    'note is empty'                              => [ [ $rule( 'customer_note', 'is_empty' ) ], 'all', fn( $r ) => '' === $r['note'] ],
    'cod and not completed'                      => [ [ $rule( 'payment_method', 'is', 'cod' ), $rule( 'status', 'is_not', 'completed' ) ], 'all', fn( $r ) => 'cod' === $r['method'] && 'completed' !== $r['status'] ],
    'total between 50 and 120 (a group is Pro)'  => [ [ $rule( 'total', 'greater_or_equal', '50' ), $rule( 'total', 'less_than', '120' ) ], 'all', fn( $r ) => $r['total'] >= 50 && $r['total'] < 120 ],
    'no rules'                                   => [ [], 'all', fn() => true ],
];

$pages = function ( array $query, string $sort ) use ( $compiler, $runner ): array {
    $source = new QuerySource( OrderEntity::current(), $compiler, $runner, $query + [ 'sort' => $sort ] );
    $found  = [];
    $cursor = null;
    $steps  = 0;
    do {
        $page   = $source->page( $cursor, 4 );
        $found  = array_merge( $found, array_map( fn( $ref ) => (int) $ref->id(), $page['items'] ) );
        $cursor = $page['cursor'];
        ++$steps;
    } while ( null !== $cursor && $steps < 500 );
    return $found;
};

foreach ( $cases as $name => $case ) {
    list( $rules, $match, $expect ) = $case;
    $query                          = [
        'match'  => $match,
        'rules'  => $rules,
        'as_of'  => $now,
        'max_id' => (int) $runner->value( ...$compiler->max_id() ),
    ];
    $want = array_keys( array_filter( $spec, $expect ) );
    sort( $want );
    $desc = $pages( $query, 'desc' );
    $asc  = $pages( $query, 'asc' );
    $mine = array_values( array_intersect( $desc, array_keys( $spec ) ) );
    sort( $mine );
    $ok( $mine === $want, "{$name}: the fixture orders read are the expected " . count( $want ) . ' (' . wp_json_encode( array_values( array_map( fn( $id ) => $spec[ $id ]['i'], $mine ) ) ) . ')' );
    $sorted = $desc;
    rsort( $sorted );
    $ok( $desc === $sorted && count( $desc ) === count( array_unique( $desc ) ), "{$name}: pages of 4 follow ids down, none twice" );
    $reverse = array_reverse( $asc );
    $ok( $reverse === $desc, "{$name}: oldest first reads the same rows" );
    $count = (int) $runner->value( ...$compiler->count( $query ) );
    $ok( count( $desc ) === $count, "{$name}: count is {$count}, the pages hold " . count( $desc ) );
    $capped = (int) $runner->value( ...$compiler->capped_count( $query, 1001 ) );
    $ok( min( $count, 1001 ) === $capped, "{$name}: the capped count is {$capped}" );
    $leaked = array_intersect( $desc, $noise );
    $ok( ! $leaked, "{$name}: no trashed, draft or refund row" . ( $leaked ? ' (' . implode( ', ', array_map( fn( $id ) => $id . ' ' . ( wc_get_order( $id ) ? wc_get_order( $id )->get_status() . ' ' . wc_get_order( $id )->get_type() : 'gone' ), $leaked ) ) . ')' : '' ) );
}

$all = wc_get_orders(
    [
        'type'   => 'shop_order',
        'status' => array_diff( array_keys( wc_get_order_statuses() ), [ 'wc-checkout-draft' ] ),
        'limit'  => -1,
        'return' => 'ids',
    ]
);
$mine = $pages( [ 'as_of' => $now ], 'desc' );
sort( $all );
sort( $mine );
$ok( array_map( 'intval', $all ) === $mine, 'No rules: the same orders as wc_get_orders (' . count( $mine ) . ')' );
$processing = wc_get_orders(
    [
        'status' => 'processing',
        'limit'  => -1,
        'return' => 'ids',
    ]
);
$mine       = $pages(
    [
        'rules' => [ $rule( 'status', 'is', 'processing' ) ],
        'as_of' => $now,
    ],
    'desc'
);
sort( $processing );
sort( $mine );
$ok( array_map( 'intval', $processing ) === $mine, 'Processing: the same orders as wc_get_orders (' . count( $mine ) . ')' );

foreach ( array_merge( array_keys( $spec ), $noise ) as $id ) {
    $item = wc_get_order( $id );
    if ( $item ) {
        $item->delete( true );
    }
}
echo $fails ? "{$fails} failed.\n" : "All passed.\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
