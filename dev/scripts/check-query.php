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
use YayMatik\Workflow\Core\Query\CustomerEntity;
use YayMatik\Workflow\Core\Query\PostEntity;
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
// What the run made, removed at the end or when it dies half way.
$made_orders = [];
$made_users  = [];
$made_posts  = [];
$sweep       = function () use ( &$made_orders, &$made_users, &$made_posts ) {
    foreach ( $made_orders as $id ) {
        $item = wc_get_order( $id );
        if ( $item ) {
            $item->delete( true );
        }
    }
    foreach ( $made_users as $id ) {
        wp_delete_user( $id );
    }
    foreach ( $made_posts as $id ) {
        wp_delete_post( $id, true );
    }
    $made_orders = [];
    $made_users  = [];
    $made_posts  = [];
};
register_shutdown_function( $sweep );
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
    $made_orders[]            = $order->get_id();
    $spec[ $order->get_id() ] = $row + [ 'i' => $i ];
    $ids[ $i ]                = $order->get_id();
}
// Rows that are not orders of the shop: they must never match.
$trashed = wc_create_order();
$trashed->set_total( 500 );
$trashed->set_status( 'processing' );
$trashed->save();
$trashed->delete( false );
$noise[]       = $trashed->get_id();
$made_orders[] = $trashed->get_id();
$draft         = wc_create_order();
$draft->set_total( 500 );
$draft->set_status( 'checkout-draft' );
$draft->save();
$noise[]       = $draft->get_id();
$made_orders[] = $draft->get_id();
$refund        = wc_create_refund(
    [
        'order_id' => $ids[0],
        'amount'   => 1,
    ]
);
if ( $refund instanceof WC_Order_Refund ) {
    $noise[]       = $refund->get_id();
    $made_orders[] = $refund->get_id();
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
    'status is processing'                      => [ [ $rule( 'status', 'is', 'processing' ) ], 'all', fn( $r ) => 'processing' === $r['status'] ],
    'total over 100 in two statuses'            => [ [ $rule( 'total', 'greater_than', '100' ), $rule( 'status', 'is_any_of', [ 'completed', 'processing' ] ) ], 'all', fn( $r ) => $r['total'] > 100 && in_array( $r['status'], [ 'completed', 'processing' ], true ) ],
    'billing VN or a guest'                     => [ [ $rule( 'billing_country', 'is', 'VN' ), $rule( 'is_guest', 'is_true' ) ], 'any', fn( $r ) => 'VN' === $r['billing'] || $r['guest'] ],
    'shipping not US'                           => [ [ $rule( 'shipping_country', 'is_not', 'US' ) ], 'all', fn( $r ) => 'US' !== $r['ship'] ],
    'created in the last 5 days'                => [ [ $rule( 'created_date', 'in_last', '5', [ 'unit' => 'days' ] ) ], 'all', fn( $r ) => $r['created'] >= $now - 5 * DAY_IN_SECONDS && $r['created'] <= $now ],
    'paid date set'                             => [ [ $rule( 'paid_date', 'is_set' ) ], 'all', fn( $r ) => in_array( $r['status'], [ 'processing', 'completed' ], true ) ],
    'completed before a day'                    => [ [ $rule( 'completed_date', 'before', $day ) ], 'all', fn( $r ) => 'completed' === $r['status'] && $r['created'] < $day_at ],
    'paid after a day'                          => [ [ $rule( 'paid_date', 'after', $day ) ], 'all', fn( $r ) => in_array( $r['status'], [ 'processing', 'completed' ], true ) && $r['created'] >= $day_at + DAY_IN_SECONDS ],
    'note contains "note 1"'                    => [ [ $rule( 'customer_note', 'contains', 'note 1' ) ], 'all', fn( $r ) => false !== strpos( $r['note'], 'note 1' ) ],
    'note is empty'                             => [ [ $rule( 'customer_note', 'is_empty' ) ], 'all', fn( $r ) => '' === $r['note'] ],
    'cod and not completed'                     => [ [ $rule( 'payment_method', 'is', 'cod' ), $rule( 'status', 'is_not', 'completed' ) ], 'all', fn( $r ) => 'cod' === $r['method'] && 'completed' !== $r['status'] ],
    'total between 50 and 120 (a group is Pro)' => [ [ $rule( 'total', 'greater_or_equal', '50' ), $rule( 'total', 'less_than', '120' ) ], 'all', fn( $r ) => $r['total'] >= 50 && $r['total'] < 120 ],
    'no rules'                                  => [ [], 'all', fn() => true ],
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
    $want                           = array_keys( array_filter( $spec, $expect ) );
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

$all  = wc_get_orders(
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


// Orders in another currency: the total is read in the store's currency by the filter and by `sum` alike.
$store_cur = get_woocommerce_currency();
$other     = 'EUR' === $store_cur ? 'GBP' : 'EUR';
$currency  = [
    'woocs rate 0.5'                     => [
        $other,
        [
            '_woocs_order_rate'          => '0.5',
            '_woocs_order_base_currency' => $store_cur,
        ],
        200.0,
    ],
    'yaycurrency rate 0.8'               => [ $other, [ 'yay_currency_order_rate' => '0.8' ], 125.0 ],
    'a rate of 0'                        => [ $other, [ 'yay_currency_order_rate' => '0' ], 100.0 ],
    'a rate that is no number'           => [
        $other,
        [
            '_woocs_order_rate'          => 'abc',
            '_woocs_order_base_currency' => $store_cur,
        ],
        100.0,
    ],
    'a store-currency order with a rate' => [ $store_cur, [ 'yay_currency_order_rate' => '2' ], 100.0 ],
    'woocs order in its own base'        => [
        $store_cur,
        [
            '_woocs_order_rate'          => '0.5',
            '_woocs_order_base_currency' => $store_cur,
        ],
        100.0,
    ],
    'no rate'                            => [ $other, [], 100.0 ],
    'a curcy order (serialized rate)'    => [ $other, [ 'wmc_order_info' => [ $other => [ 'rate' => '0.5' ] ] ], 100.0 ],
];
$cur_ids   = [];
$expected  = [];
foreach ( $currency as $name => $row ) {
    $order = wc_create_order();
    $order->set_currency( $row[0] );
    $order->set_total( 100 );
    $order->set_customer_note( 'currency-fixture' );
    foreach ( $row[1] as $key => $value ) {
        $order->update_meta_data( $key, $value );
    }
    $order->set_status( 'processing' );
    $order->save();
    $made_orders[]                = $order->get_id();
    $cur_ids[ $name ]             = $order->get_id();
    $expected[ $order->get_id() ] = $row[2];
}
$only      = $rule( 'customer_note', 'contains', 'currency-fixture' );
$cur_query = [
    'rules'  => [ $only ],
    'as_of'  => $now,
    'max_id' => (int) $runner->value( ...$compiler->max_id() ),
];
$ok( (float) $runner->value( ...$compiler->sum( $cur_query, 'total' ) ) === array_sum( $expected ), 'Currency: the total of the fixture orders is ' . array_sum( $expected ) . ' in ' . $store_cur . ' (read ' . $runner->value( ...$compiler->sum( $cur_query, 'total' ) ) . ')' );
foreach ( $expected as $order_id => $amount ) {
    $name = (string) array_search( $order_id, $cur_ids, true );
    foreach ( [
        'greater_or_equal' => $amount - 0.5,
        'less_or_equal'    => $amount + 0.5,
    ] as $operator => $bound ) {
        $one = [
            'rules'  => [ $only, $rule( 'total', $operator, (string) $bound ) ],
            'as_of'  => $now,
            'max_id' => $cur_query['max_id'],
        ];
        $hit = in_array( $order_id, array_map( 'intval', $runner->col( ...$compiler->ids( $one, null, 100 ) ) ), true );
        $ok( $hit, "Currency ({$name}): the filter reads the order as {$amount} ({$operator} {$bound})" );
    }
    $between = [
        'rules'  => [ $only, $rule( 'total', 'greater_than', (string) ( $amount + 0.5 ) ) ],
        'as_of'  => $now,
        'max_id' => $cur_query['max_id'],
    ];
    $miss    = in_array( $order_id, array_map( 'intval', $runner->col( ...$compiler->ids( $between, null, 100 ) ) ), true );
    $ok( ! $miss, "Currency ({$name}): the filter does not read it above {$amount}" );
}

// Accounts, products and coupons do not depend on the order store: read once.
if ( 'posts' === $mode ) {
    $others = function ( string $label, $entity, string $item, array $cases, array $spec, array $noise_ids, callable $all_ids ) use ( $ok, $runner, $now ) {
        $compiler = new Compiler( $entity, [ FieldSource::entity( $item ), 'field' ], wp_timezone() );
        // A guest is its first order (`order:12`): negative here, so it never reads as an account.
        $row_id = fn( $ref ) => ( 0 === strpos( $ref->id(), 'order:' ) ? -1 : 1 ) * (int) substr( strrchr( ':' . $ref->id(), ':' ), 1 );
        foreach ( $cases as $name => $case ) {
            list( $rules, $match, $expect ) = $case;
            $query                          = [
                'match'  => $match,
                'rules'  => $rules,
                'as_of'  => $now,
                'max_id' => (int) $runner->value( ...$compiler->max_id() ),
            ];
            $found                          = [];
            $source                         = new QuerySource( $entity, $compiler, $runner, $query );
            $cursor                         = null;
            $steps                          = 0;
            do {
                $page   = $source->page( $cursor, 3 );
                $found  = array_merge( $found, array_map( $row_id, $page['items'] ) );
                $cursor = $page['cursor'];
                ++$steps;
            } while ( null !== $cursor && $steps < 500 );
            $want = array_keys( array_filter( $spec, $expect ) );
            $mine = array_values( array_intersect( $found, array_keys( $spec ) ) );
            sort( $want );
            sort( $mine );
            $count = (int) $runner->value( ...$compiler->count( $query ) );
            $ok( $mine === $want, "{$label}: {$name}: the expected " . count( $want ) . ' (' . wp_json_encode( array_values( array_map( fn( $id ) => $spec[ $id ]['i'], $mine ) ) ) . ')' );
            $ok( count( $found ) === $count && ! array_intersect( $found, $noise_ids ), "{$label}: {$name}: count {$count} equals the rows, no row that is not one of these" );
        }
        $all    = $all_ids();
        $mine   = [];
        $source = new QuerySource( $entity, $compiler, $runner, [ 'as_of' => $now ] );
        $cursor = null;
        do {
            $page   = $source->page( $cursor, 7 );
            $mine   = array_merge( $mine, array_map( $row_id, $page['items'] ) );
            $cursor = $page['cursor'];
        } while ( null !== $cursor );
        $mine = array_values( array_filter( $mine, fn( int $id ) => $id > 0 ) );
        sort( $all );
        sort( $mine );
        $ok( array_map( 'intval', $all ) === $mine, "{$label}: no rules: the same rows as WordPress, guests aside (" . count( $mine ) . ')' );
    };
    $rule   = fn( string $field, string $operator, $value = '', array $more = [] ) => $more + [
        'field'     => $field,
        'operator'  => $operator,
        'value'     => $value,
        'valueType' => 'value',
    ];

    // Customers.
    $people = [];
    $users  = [];
    for ( $i = 0; $i < 10; $i++ ) {
        $id = wp_insert_user(
            [
                'user_login' => "cq_user_{$i}",
                'user_pass'  => wp_generate_password(),
                'user_email' => "cq{$i}@shop.test",
                'first_name' => "Name{$i}",
                'role'       => 'customer',
            ]
        );
        if ( 1 === $i % 2 ) {
            update_user_meta( $id, 'billing_email', "bill{$i}@billing.test" );
        }
        if ( 0 === $i % 3 ) {
            update_user_meta( $id, 'billing_first_name', 'Zed' );
        }
        update_user_meta( $id, 'billing_country', [ 'US', 'VN' ][ $i % 2 ] );
        if ( $i < 5 ) {
            update_user_meta( $id, 'billing_phone', "555-010{$i}" );
        }
        $people[ $id ] = [
            'i'     => $i,
            'email' => 1 === $i % 2 ? "bill{$i}@billing.test" : "cq{$i}@shop.test",
            'first' => 0 === $i % 3 ? 'Zed' : "Name{$i}",
            'ctry'  => [ 'US', 'VN' ][ $i % 2 ],
            'phone' => $i < 5 ? "555-010{$i}" : '',
        ];
        $users[]       = $id;
        $made_users[]  = $id;
    }
    $subscriber = wp_insert_user(
        [
            'user_login' => 'cq_subscriber',
            'user_pass'  => wp_generate_password(),
            'user_email' => 'cq-sub@shop.test',
            'role'       => 'subscriber',
        ]
    );
    update_user_meta( $subscriber, 'billing_country', 'VN' );
    $users[]      = $subscriber;
    $made_users[] = $subscriber;
    $others(
        'customers',
        CustomerEntity::current(),
        'customer',
        [
            'email ends with @shop.test (billing email first)' => [ [ $rule( 'customer.email', 'ends_with', '@shop.test' ) ], 'all', fn( $p ) => '@shop.test' === substr( $p['email'], -10 ) ],
            'first name is Zed (billing first)' => [ [ $rule( 'customer.first_name', 'equal', 'zed' ) ], 'all', fn( $p ) => 'Zed' === $p['first'] ],
            'first name contains Name'          => [ [ $rule( 'customer.first_name', 'contains', 'Name' ) ], 'all', fn( $p ) => false !== strpos( $p['first'], 'Name' ) ],
            'country VN'                        => [ [ $rule( 'customer.billing_country', 'is', 'VN' ) ], 'all', fn( $p ) => 'VN' === $p['ctry'] ],
            'phone is empty'                    => [ [ $rule( 'customer.phone', 'is_empty' ) ], 'all', fn( $p ) => '' === $p['phone'] ],
            'US or has a phone'                 => [ [ $rule( 'customer.billing_country', 'is', 'US' ), $rule( 'customer.phone', 'is_not_empty' ) ], 'any', fn( $p ) => 'US' === $p['ctry'] || '' !== $p['phone'] ],
        ],
        $people,
        [ $subscriber, 1 ],
        fn() => get_users(
            [
                'role'   => 'customer',
                'fields' => 'ID',
            ]
        )
    );

    // Products.
    $catalog = [];
    $made    = [];
    for ( $i = 0; $i < 12; $i++ ) {
        $product = new WC_Product_Simple();
        $product->set_name( "CQ Product {$i}" );
        $product->set_sku( $i < 9 ? "CQSKU-{$i}" : '' );
        $product->set_regular_price( (string) ( 5 + 3 * $i ) );
        $product->set_status( $i < 10 ? 'publish' : 'draft' );
        $product->set_manage_stock( 0 === $i % 2 );
        if ( 0 === $i % 2 ) {
            $product->set_stock_quantity( $i * 2 );
        } else {
            $product->set_stock_status( 'outofstock' );
        }
        $id             = $product->save();
        $catalog[ $id ] = [
            'i'      => $i,
            'name'   => "CQ Product {$i}",
            'sku'    => $i < 9 ? "CQSKU-{$i}" : '',
            'price'  => 5 + 3 * $i,
            'status' => $i < 10 ? 'publish' : 'draft',
            'stock'  => 0 === $i % 2 ? $i * 2 : null,
            'out'    => 0 !== $i % 2 || ( 0 === $i % 2 && 0 === $i * 2 ),
        ];
        $made[]         = $id;
        $made_posts[]   = $id;
    }
    // A variable product has one `_price` row per distinct variation price; the lookup table has one row. Expected values are value()'s.
    $fields   = ( new \YayMatik\Workflow\DataItems\ProductData() )->fields();
    $record   = function ( int $id, string $label ) use ( $fields, &$catalog, &$made, &$made_posts ) {
        $product        = wc_get_product( $id );
        $catalog[ $id ] = [
            'i'      => $label,
            'name'   => $fields['name']['value']( $product ),
            'sku'    => $fields['sku']['value']( $product ),
            'price'  => $fields['price']['value']( $product ),
            'status' => $fields['status']['value']( $product ),
            'stock'  => $fields['stock_quantity']['value']( $product ),
            'out'    => 'outofstock' === $fields['stock_status']['value']( $product ),
        ];
        $made[]         = $id;
        $made_posts[]   = $id;
    };
    $variable = new WC_Product_Variable();
    $variable->set_name( 'CQ Variable' );
    $variable->set_sku( 'CQVAR' );
    $variable->set_attributes(
        [
            ( function () {
                $attribute = new WC_Product_Attribute();
                $attribute->set_name( 'size' );
                $attribute->set_options( [ 's', 'l' ] );
                $attribute->set_visible( true );
                $attribute->set_variation( true );
                return $attribute;
            } )(),
        ]
    );
    $variable_id = $variable->save();
    foreach ( [
        's' => '5',
        'l' => '50',
    ] as $size => $price ) {
        $variation = new WC_Product_Variation();
        $variation->set_parent_id( $variable_id );
        $variation->set_attributes( [ 'size' => $size ] );
        $variation->set_regular_price( $price );
        $variation->set_stock_status( 'instock' );
        $variation->save();
    }
    WC_Product_Variable::sync( $variable_id );
    $simple = new WC_Product_Simple();
    $simple->set_name( 'CQ Simple 20' );
    $simple->set_sku( 'CQSIMPLE20' );
    $simple->set_regular_price( '20' );
    $simple_id = $simple->save();
    $no_price  = new WC_Product_Simple();
    $no_price->set_name( 'CQ No price' );
    $no_price->set_sku( 'CQNOPRICE' );
    $no_price_id = $no_price->save();
    $grouped     = new WC_Product_Grouped();
    $grouped->set_name( 'CQ Grouped' );
    $grouped->set_sku( 'CQGROUP' );
    $grouped->set_children( [ $simple_id, $variable_id ] );
    $grouped_id = $grouped->save();
    foreach ( [
        'variable 5 and 50' => $variable_id,
        'simple 20'         => $simple_id,
        'no price'          => $no_price_id,
        'grouped'           => $grouped_id,
    ] as $label => $id ) {
        $record( $id, $label );
    }
    $ok( 5.0 === (float) $catalog[ $variable_id ]['price'] && 20.0 === (float) $catalog[ $simple_id ]['price'] && null === $catalog[ $no_price_id ]['price'], 'Products: value() of price is 5 for the variable, 20 for the simple, none without a price (' . wp_json_encode( array_column( array_slice( $catalog, -4, 4, true ), 'price' ) ) . ')' );
    $gone = new WC_Product_Simple();
    $gone->set_name( 'CQ trashed' );
    $gone->set_regular_price( '99' );
    $gone->save();
    $made_posts[] = $gone->get_id();
    $gone->delete( false );
    $others(
        'products',
        PostEntity::products(),
        'product',
        [
            'price over 20 and published'  => [ [ $rule( 'product.price', 'greater_than', '20' ), $rule( 'product.status', 'is', 'publish' ) ], 'all', fn( $p ) => $p['price'] > 20 && 'publish' === $p['status'] ],
            'sku starts with CQSKU-1'      => [ [ $rule( 'product.sku', 'starts_with', 'CQSKU-1' ) ], 'all', fn( $p ) => 0 === strpos( $p['sku'], 'CQSKU-1' ) ],
            'sku is empty'                 => [ [ $rule( 'product.sku', 'is_empty' ) ], 'all', fn( $p ) => '' === $p['sku'] ],
            'stock over 10'                => [ [ $rule( 'product.stock_quantity', 'greater_than', '10' ) ], 'all', fn( $p ) => null !== $p['stock'] && $p['stock'] > 10 ],
            'stock equal 0 (managed only)' => [ [ $rule( 'product.stock_quantity', 'equal', '0' ) ], 'all', fn( $p ) => null !== $p['stock'] && 0 === $p['stock'] ],
            'out of stock'                 => [ [ $rule( 'product.stock_status', 'is', 'outofstock' ) ], 'all', fn( $p ) => $p['out'] ],
            'price over 10 (value())'      => [ [ $rule( 'product.price', 'greater_than', '10' ) ], 'all', fn( $p ) => null !== $p['price'] && $p['price'] > 10 ],
            'price under 10 (value())'     => [ [ $rule( 'product.price', 'less_than', '10' ) ], 'all', fn( $p ) => null !== $p['price'] && $p['price'] < 10 ],
            'sku is CQVAR'                 => [ [ $rule( 'product.sku', 'equal', 'CQVAR' ) ], 'all', fn( $p ) => 'CQVAR' === $p['sku'] ],
            'in stock (value())'           => [ [ $rule( 'product.stock_status', 'is', 'instock' ) ], 'all', fn( $p ) => ! $p['out'] ],
            'name contains Product 1'      => [ [ $rule( 'product.name', 'contains', 'Product 1' ) ], 'all', fn( $p ) => false !== strpos( $p['name'], 'Product 1' ) ],
            'a draft'                      => [ [ $rule( 'product.status', 'is_any_of', [ 'draft', 'pending' ] ) ], 'all', fn( $p ) => 'draft' === $p['status'] ],
        ],
        $catalog,
        [ $made_posts[ count( $made_posts ) - 1 ] ],
        fn() => wc_get_products(
            [
                'status' => [ 'publish', 'draft', 'pending', 'private' ],
                'limit'  => -1,
                'return' => 'ids',
            ]
        )
    );

    // Coupons.
    $codes      = [];
    $coupon_ids = [];
    for ( $i = 0; $i < 8; $i++ ) {
        $coupon = new WC_Coupon();
        $coupon->set_code( "cqcoupon{$i}" );
        $coupon->set_discount_type( [ 'percent', 'fixed_cart' ][ $i % 2 ] );
        $coupon->set_amount( (string) ( 5 * $i ) );
        $coupon->set_usage_limit( 0 === $i % 3 ? 0 : 10 );
        $coupon->set_usage_count( $i );
        $coupon->set_free_shipping( 0 === $i % 4 );
        $expires = 1 === $i % 2 ? $now + ( $i - 4 ) * DAY_IN_SECONDS : null;
        if ( $expires ) {
            $coupon->set_date_expires( $expires );
        }
        $id           = $coupon->save();
        $codes[ $id ] = [
            'i'       => $i,
            'type'    => [ 'percent', 'fixed_cart' ][ $i % 2 ],
            'amount'  => 5 * $i,
            'limit'   => 0 === $i % 3 ? 0 : 10,
            'used'    => $i,
            'free'    => 0 === $i % 4,
            'expires' => $expires,
        ];
        $coupon_ids[] = $id;
        $made_posts[] = $id;
    }
    $today = ( new DateTimeImmutable( wp_date( 'Y-m-d' ), wp_timezone() ) )->getTimestamp();
    $others(
        'coupons',
        PostEntity::coupons(),
        'coupon',
        [
            'amount 20 or more'                      => [ [ $rule( 'coupon.amount', 'greater_or_equal', '20' ) ], 'all', fn( $c ) => $c['amount'] >= 20 ],
            'no usage limit (0)'                     => [ [ $rule( 'coupon.usage_limit', 'equal', '0' ) ], 'all', fn( $c ) => 0 === $c['limit'] ],
            'fixed cart'                             => [ [ $rule( 'coupon.discount_type', 'is', 'fixed_cart' ) ], 'all', fn( $c ) => 'fixed_cart' === $c['type'] ],
            'has an expiry'                          => [ [ $rule( 'coupon.expiry_date', 'is_set' ) ], 'all', fn( $c ) => null !== $c['expires'] ],
            'expired before today'                   => [ [ $rule( 'coupon.expiry_date', 'before', wp_date( 'Y-m-d' ) ) ], 'all', fn( $c ) => null !== $c['expires'] && $c['expires'] < $today ],
            'free shipping and used 4 times or more' => [ [ $rule( 'coupon.free_shipping', 'is_true' ), $rule( 'coupon.usage_count', 'greater_or_equal', '4' ) ], 'all', fn( $c ) => $c['free'] && $c['used'] >= 4 ],
            'code starts with cqcoupon1 or 2'        => [ [ $rule( 'coupon.code', 'ends_with', '1' ), $rule( 'coupon.code', 'ends_with', '2' ) ], 'any', fn( $c ) => in_array( $c['i'], [ 1, 2 ], true ) ],
        ],
        $codes,
        [],
        fn() => get_posts(
            [
                'post_type'      => 'shop_coupon',
                'post_status'    => [ 'publish', 'draft', 'pending', 'private', 'future' ],
                'posts_per_page' => -1,
                'fields'         => 'ids',
            ]
        )
    );
}

$sweep();
echo $fails ? "{$fails} failed.\n" : "All passed.\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
