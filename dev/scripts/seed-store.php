<?php
/**
 * A demo coffee and tea shop: categories, products, customers, a year of orders, reviews, a coupon. Every row carries `_yay_demo`; `$yay_mode = 'clean'` removes them. Run through seed-store.sh.
 *
 * @package YayMatik
 */

if ( ! function_exists( 'WC' ) ) {
    WP_CLI::error( 'WooCommerce is not active.' );
}

$yay_mode = $yay_mode ?? 'seed';
const YAY_DEMO = '_yay_demo';

// Store mail must not go out while a year of orders is written.
foreach ( WC()->mailer()->get_emails() as $yay_email ) {
    add_filter( 'woocommerce_email_enabled_' . $yay_email->id, '__return_false' );
}
add_filter( 'pre_wp_mail', '__return_false' );

$yay_demo_orders = wc_get_orders(
    [
        'limit'      => -1,
        'return'     => 'ids',
        'meta_key'   => YAY_DEMO, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- dev script.
        'meta_value' => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- dev script.
    ]
);

if ( 'clean' === $yay_mode ) {
    foreach ( $yay_demo_orders as $yay_id ) {
        wc_get_order( $yay_id )->delete( true );
    }
    $yay_comments = get_comments(
        [
            'meta_key' => YAY_DEMO, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- dev script.
            'fields'   => 'ids',
            'status'   => 'all',
            'type'     => 'review',
        ]
    );
    foreach ( $yay_comments as $yay_id ) {
        wp_delete_comment( $yay_id, true );
    }
    $yay_posts = get_posts(
        [
            'post_type'   => [ 'product', 'shop_coupon' ],
            'post_status' => 'any',
            'numberposts' => -1,
            'fields'      => 'ids',
            'meta_key'    => YAY_DEMO, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- dev script.
        ]
    );
    foreach ( $yay_posts as $yay_id ) {
        wp_delete_post( $yay_id, true );
    }
    require_once ABSPATH . 'wp-admin/includes/user.php';
    $yay_users = get_users(
        [
            'meta_key' => YAY_DEMO, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- dev script.
            'fields'   => 'ID',
        ]
    );
    foreach ( $yay_users as $yay_id ) {
        wp_delete_user( (int) $yay_id );
    }
    foreach ( get_terms( [ 'taxonomy' => 'product_cat', 'hide_empty' => false, 'meta_key' => YAY_DEMO ] ) as $yay_term ) { // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- dev script.
        wp_delete_term( $yay_term->term_id, 'product_cat' );
    }
    WP_CLI::success( sprintf( 'Removed %d orders, %d reviews, %d products and coupons, %d customers.', count( $yay_demo_orders ), count( $yay_comments ), count( $yay_posts ), count( $yay_users ) ) );
    return;
}

if ( $yay_demo_orders ) {
    WP_CLI::error( 'Demo data is already there. Run `./run.sh seed-store <target> clean` first.' );
}

mt_srand( 20261224 );
$yay_now = time();
$yay_day = DAY_IN_SECONDS;

$yay_categories = [];
foreach ( [ 'Coffee', 'Tea', 'Brewing gear', 'Mugs & cups', 'Gift sets' ] as $yay_name ) {
    $yay_term = term_exists( $yay_name, 'product_cat' );
    if ( ! $yay_term ) {
        $yay_term = wp_insert_term( $yay_name, 'product_cat' );
        add_term_meta( $yay_term['term_id'], YAY_DEMO, '1' );
    }
    $yay_categories[ $yay_name ] = (int) $yay_term['term_id'];
}

// Name, category, price (VND), stock (null: not tracked), short description.
$yay_catalog = [
    [ 'Cau Dat Arabica, medium roast 250g', 'Coffee', 185000, 60, 'Bright and sweet, grown at 1,600 m in Lam Dong.' ],
    [ 'Buon Ma Thuot Robusta, dark roast 500g', 'Coffee', 160000, 80, 'Bold and chocolatey, made for phin and condensed milk.' ],
    [ 'Honey process single origin 250g', 'Coffee', 245000, 25, 'Small lot, notes of brown sugar and stone fruit.' ],
    [ 'House espresso blend 1kg', 'Coffee', 420000, 40, 'Arabica and robusta for a thick crema.' ],
    [ 'Colombia decaf 250g', 'Coffee', 210000, 15, 'Swiss water process, all the taste, none of the buzz.' ],
    [ 'Cold brew packs (5 bags)', 'Coffee', 150000, null, 'Drop a bag in water overnight. Done.' ],
    [ 'Thai Nguyen green tea 100g', 'Tea', 120000, null, 'Classic northern green tea, grassy and fresh.' ],
    [ 'Lam Dong oolong 100g', 'Tea', 165000, 30, 'Rolled leaves, floral and creamy.' ],
    [ 'West Lake lotus tea gift tin', 'Tea', 380000, 12, 'Green tea scented with lotus, in a lacquer tin.' ],
    [ 'Jasmine tea 100g', 'Tea', 110000, null, 'Everyday jasmine, gentle and fragrant.' ],
    [ 'Stainless steel phin filter', 'Brewing gear', 85000, 120, 'The Vietnamese drip filter, one cup at a time.' ],
    [ 'Pour-over dripper V60 size 02', 'Brewing gear', 290000, 20, 'Ceramic cone for one to two cups.' ],
    [ 'Gooseneck kettle 1L', 'Brewing gear', 690000, 8, 'Slow, steady pour for pour-over.' ],
    [ 'Ceramic burr hand grinder', 'Brewing gear', 850000, 0, 'Adjustable grind from espresso to French press.' ],
    [ 'Paper filters (100 pack)', 'Brewing gear', 75000, null, 'Unbleached filters for size 02 drippers.' ],
    [ 'French press 600ml', 'Brewing gear', 450000, 14, 'Borosilicate glass and a steel plunger.' ],
    [ 'Bat Trang ceramic mug', 'Mugs & cups', 140000, 45, 'Hand-glazed in Bat Trang village, 300 ml.' ],
    [ 'Double-wall glass cups (set of 2)', 'Mugs & cups', 220000, 18, 'Keeps drinks hot and hands cool.' ],
    [ 'Travel tumbler 450ml', 'Mugs & cups', 320000, 3, 'Leak-proof lid, keeps coffee hot for 6 hours.' ],
    [ 'Coffee lover gift box', 'Gift sets', 890000, 10, 'Two coffees, a phin filter and a Bat Trang mug.' ],
    [ 'Tea ceremony set', 'Gift sets', 1250000, 5, 'Clay teapot, four cups and two teas.' ],
];

$yay_products = [];
foreach ( $yay_catalog as $yay_i => list( $yay_name, $yay_cat, $yay_price, $yay_stock, $yay_short ) ) {
    $yay_product = new WC_Product_Simple();
    $yay_product->set_props(
        [
            'name'              => $yay_name,
            'sku'               => 'DEMO-' . str_pad( (string) ( $yay_i + 1 ), 3, '0', STR_PAD_LEFT ),
            'regular_price'     => (string) $yay_price,
            'status'            => 'publish',
            'short_description' => $yay_short,
            'description'       => $yay_short,
            'category_ids'      => [ $yay_categories[ $yay_cat ] ],
            'manage_stock'      => null !== $yay_stock,
            'stock_quantity'    => $yay_stock,
            'stock_status'      => 0 === $yay_stock ? 'outofstock' : 'instock',
            'weight'            => '0.5',
        ]
    );
    $yay_product->update_meta_data( YAY_DEMO, '1' );
    $yay_product->save();
    $yay_products[] = $yay_product;
}
// A sale, so price-drop and on-sale workflows have something to show.
$yay_products[2]->set_sale_price( '215000' );
$yay_products[2]->save();

$yay_cross = [
    0  => [ 10, 16 ],
    1  => [ 10 ],
    3  => [ 13, 11 ],
    11 => [ 14, 12 ],
    10 => [ 1, 16 ],
];
foreach ( $yay_cross as $yay_from => $yay_to ) {
    $yay_products[ $yay_from ]->set_cross_sell_ids( array_map( fn( $i ) => $yay_products[ $i ]->get_id(), $yay_to ) );
    $yay_products[ $yay_from ]->save();
}

$yay_coupon = new WC_Coupon();
$yay_coupon->set_props(
    [
        'code'          => 'WELCOME10',
        'discount_type' => 'percent',
        'amount'        => 10,
        'description'   => 'First order, 10% off.',
    ]
);
$yay_coupon->update_meta_data( YAY_DEMO, '1' );
$yay_coupon->save();

// Fictional numbers only (US 202-555-01xx, UK 07700 900xxx) and example.com mail, so no text or email can reach a person.
$yay_vn_streets = [ '12 Nguyen Hue', '45 Le Loi', '88 Tran Hung Dao', '7 Hai Ba Trung', '156 Vo Van Tan', '23 Pasteur', '9 Ly Thuong Kiet', '61 Phan Chu Trinh', '102 Bach Dang', '34 Hung Vuong' ];
$yay_vn_cities  = [ [ 'Ho Chi Minh City', 'SG' ], [ 'Hanoi', 'HN' ], [ 'Da Nang', 'DN' ], [ 'Hue', 'TTH' ], [ 'Can Tho', 'CT' ], [ 'Hai Phong', 'HP' ], [ 'Da Lat', 'LD' ] ];
$yay_people     = [
    // First, last, country, persona.
    [ 'Minh', 'Nguyen', 'VN', 'vip' ], [ 'Lan', 'Tran', 'VN', 'vip' ], [ 'Sarah', 'Mitchell', 'US', 'vip' ],
    [ 'Huong', 'Le', 'VN', 'regular' ], [ 'Duc', 'Pham', 'VN', 'regular' ], [ 'Thao', 'Hoang', 'VN', 'regular' ],
    [ 'James', 'Carter', 'GB', 'regular' ], [ 'Linh', 'Vu', 'VN', 'regular' ], [ 'Quang', 'Dang', 'VN', 'regular' ],
    [ 'Emily', 'Nguyen', 'US', 'regular' ], [ 'Tuan', 'Bui', 'VN', 'regular' ], [ 'Mai', 'Do', 'VN', 'regular' ],
    [ 'Hieu', 'Ngo', 'VN', 'regular' ], [ 'Anh', 'Duong', 'VN', 'once' ], [ 'Khoa', 'Ly', 'VN', 'once' ],
    [ 'Olivia', 'Brooks', 'US', 'once' ], [ 'Trang', 'Phan', 'VN', 'once' ], [ 'Long', 'Truong', 'VN', 'once' ],
    [ 'Ngoc', 'Dinh', 'VN', 'once' ], [ 'Daniel', 'Hughes', 'GB', 'once' ], [ 'Vy', 'Huynh', 'VN', 'once' ],
    [ 'Phuc', 'Lam', 'VN', 'once' ], [ 'Chi', 'Mai', 'VN', 'once' ], [ 'Bao', 'Ha', 'VN', 'once' ],
    [ 'Thu', 'Cao', 'VN', 'once' ], [ 'Hai', 'Luong', 'VN', 'lapsed' ], [ 'Yen', 'Ta', 'VN', 'lapsed' ],
    [ 'Michael', 'Reed', 'US', 'lapsed' ], [ 'Nhung', 'Kieu', 'VN', 'lapsed' ], [ 'Son', 'Trinh', 'VN', 'lapsed' ],
    [ 'Hannah', 'Price', 'GB', 'lapsed' ], [ 'Kim', 'Quach', 'VN', 'new' ], [ 'Dung', 'Thai', 'VN', 'new' ],
    [ 'Grace', 'Kim', 'US', 'new' ], [ 'Toan', 'Vo', 'VN', 'new' ], [ 'Hoa', 'Tang', 'VN', 'new' ],
];
$yay_guests     = [
    [ 'Viet', 'Hoang', 'VN' ], [ 'Thanh', 'Nguyen', 'VN' ], [ 'Lucy', 'Evans', 'GB' ], [ 'Nam', 'Pham', 'VN' ],
    [ 'Ha', 'Tran', 'VN' ], [ 'Ryan', 'Cole', 'US' ], [ 'Quynh', 'Le', 'VN' ], [ 'Tam', 'Vu', 'VN' ],
    [ 'Oanh', 'Do', 'VN' ], [ 'Peter', 'Wood', 'US' ], [ 'Hanh', 'Bui', 'VN' ], [ 'Loc', 'Dang', 'VN' ],
];

$yay_phone_n = 0;
$yay_address = function ( string $first, string $last, string $country ) use ( &$yay_phone_n, $yay_vn_streets, $yay_vn_cities ): array {
    ++$yay_phone_n;
    $address = [
        'first_name' => $first,
        'last_name'  => $last,
        'email'      => strtolower( $first . '.' . $last ) . '@example.com',
        'country'    => $country,
    ];
    if ( 'US' === $country ) {
        $places = [ [ '1420 Congress Ave', 'Austin', 'TX', '78701' ], [ '815 SE Hawthorne Blvd', 'Portland', 'OR', '97214' ], [ '220 Pike St', 'Seattle', 'WA', '98101' ] ];
        list( $street, $city, $state, $zip ) = $places[ $yay_phone_n % 3 ];
        return $address + [
            'address_1' => $street,
            'city'      => $city,
            'state'     => $state,
            'postcode'  => $zip,
            'phone'     => sprintf( '+1 202-555-01%02d', $yay_phone_n % 100 ),
        ];
    }
    if ( 'GB' === $country ) {
        $places = [ [ '14 Oldham St', 'Manchester', 'M1 1JQ' ], [ '3 Clifton Rd', 'Bristol', 'BS8 1AF' ] ];
        list( $street, $city, $zip ) = $places[ $yay_phone_n % 2 ];
        return $address + [
            'address_1' => $street,
            'city'      => $city,
            'postcode'  => $zip,
            'phone'     => sprintf( '07700 900%03d', $yay_phone_n ),
        ];
    }
    list( $city, $state ) = $yay_vn_cities[ $yay_phone_n % count( $yay_vn_cities ) ];
    return $address + [
        'address_1' => $yay_vn_streets[ $yay_phone_n % count( $yay_vn_streets ) ],
        'city'      => $city,
        'state'     => $state,
        'phone'     => sprintf( '+1 202-555-01%02d', $yay_phone_n % 100 ),
    ];
};

// Order count and the window of days ago they fall in, per persona.
$yay_personas = [
    'vip'     => [ [ 7, 10 ], [ 3, 360 ] ],
    'regular' => [ [ 2, 4 ], [ 5, 330 ] ],
    'once'    => [ [ 1, 1 ], [ 2, 300 ] ],
    'lapsed'  => [ [ 1, 3 ], [ 160, 400 ] ],
    'new'     => [ [ 0, 0 ], [ 0, 0 ] ],
];

$yay_buyers = [];
foreach ( $yay_people as list( $yay_first, $yay_last, $yay_country, $yay_persona ) ) {
    $yay_billing = $yay_address( $yay_first, $yay_last, $yay_country );
    $yay_user    = get_user_by( 'email', $yay_billing['email'] );
    if ( ! $yay_user ) {
        $yay_user_id = wp_insert_user(
            [
                'user_login'      => strtolower( $yay_first . $yay_last ),
                'user_email'      => $yay_billing['email'],
                'user_pass'       => wp_generate_password( 24 ),
                'first_name'      => $yay_first,
                'last_name'       => $yay_last,
                'display_name'    => $yay_first . ' ' . $yay_last,
                'role'            => 'customer',
                'user_registered' => gmdate( 'Y-m-d H:i:s', $yay_now - mt_rand( 'new' === $yay_persona ? 1 : 420, 'new' === $yay_persona ? 20 : 540 ) * $yay_day ),
            ]
        );
        if ( is_wp_error( $yay_user_id ) ) {
            WP_CLI::error( $yay_user_id );
        }
        update_user_meta( $yay_user_id, YAY_DEMO, '1' );
        $yay_customer = new WC_Customer( $yay_user_id );
        foreach ( $yay_billing as $yay_key => $yay_value ) {
            $yay_customer->{"set_billing_$yay_key"}( $yay_value );
            if ( 'email' !== $yay_key && 'phone' !== $yay_key ) {
                $yay_customer->{"set_shipping_$yay_key"}( $yay_value );
            }
        }
        $yay_customer->save();
        $yay_user = get_user_by( 'id', $yay_user_id );
    }
    $yay_buyers[] = [ $yay_user->ID, $yay_billing, $yay_persona ];
}
foreach ( $yay_guests as list( $yay_first, $yay_last, $yay_country ) ) {
    $yay_buyers[] = [ 0, $yay_address( $yay_first, $yay_last, $yay_country ), 'once' ];
}

$yay_pick_status = function ( int $days_ago ): string {
    if ( $days_ago <= 2 ) {
        return [ 'processing', 'processing', 'on-hold', 'pending' ][ mt_rand( 0, 3 ) ];
    }
    $roll = mt_rand( 1, 100 );
    if ( $roll <= 4 ) {
        return 'refunded';
    }
    if ( $roll <= 9 ) {
        return 'cancelled';
    }
    if ( $roll <= 12 ) {
        return 'failed';
    }
    return $days_ago <= 5 ? 'processing' : 'completed';
};

$yay_orders      = 0;
$yay_bought      = [];
$yay_first_order = [];
foreach ( $yay_buyers as list( $yay_user_id, $yay_billing, $yay_persona ) ) {
    list( list( $yay_min, $yay_max ), list( $yay_from, $yay_to ) ) = $yay_personas[ $yay_persona ];
    $yay_count = mt_rand( $yay_min, $yay_max );
    $yay_days  = [];
    for ( $yay_n = 0; $yay_n < $yay_count; $yay_n++ ) {
        $yay_days[] = mt_rand( $yay_from, $yay_to );
    }
    // A few customers ordered in the last two days, so processing, on-hold and pending orders show.
    if ( $yay_count && mt_rand( 1, 100 ) <= 20 ) {
        $yay_days[] = mt_rand( 0, 2 );
    }
    rsort( $yay_days );
    foreach ( $yay_days as $yay_k => $yay_days_ago ) {
        $yay_created = $yay_now - $yay_days_ago * $yay_day - mt_rand( 0, 12 * HOUR_IN_SECONDS );
        $yay_order   = wc_create_order( [ 'customer_id' => $yay_user_id ] );
        $yay_lines   = mt_rand( 1, 100 ) <= 60 ? 1 : mt_rand( 2, 3 );
        $yay_picked  = (array) array_rand( array_filter( $yay_products, fn( $p ) => $p->is_in_stock() ), $yay_lines );
        foreach ( $yay_picked as $yay_index ) {
            $yay_order->add_product( $yay_products[ $yay_index ], mt_rand( 1, 100 ) <= 80 ? 1 : 2 );
            if ( $yay_user_id ) {
                $yay_bought[ $yay_user_id ][ $yay_index ] = $yay_created;
            }
        }
        $yay_order->set_address( $yay_billing, 'billing' );
        $yay_order->set_address( array_diff_key( $yay_billing, [ 'email' => 0, 'phone' => 0 ] ), 'shipping' );
        $yay_shipping = new WC_Order_Item_Shipping();
        $yay_shipping->set_props(
            [
                'method_title' => 'VN' === $yay_billing['country'] ? 'Standard delivery' : 'International shipping',
                'method_id'    => 'flat_rate',
                'total'        => 'VN' === $yay_billing['country'] ? '30000' : '250000',
            ]
        );
        $yay_order->add_item( $yay_shipping );
        $yay_order->set_payment_method( 'cod' );
        $yay_order->set_payment_method_title( 'Cash on delivery' );
        $yay_order->set_created_via( 'checkout' );
        $yay_order->calculate_totals();
        if ( 0 === $yay_k && mt_rand( 1, 100 ) <= 30 ) {
            $yay_order->apply_coupon( 'WELCOME10' );
        }
        $yay_status = $yay_pick_status( $yay_days_ago );
        $yay_order->set_date_created( $yay_created );
        if ( in_array( $yay_status, [ 'processing', 'completed', 'refunded' ], true ) ) {
            $yay_order->set_date_paid( $yay_created + HOUR_IN_SECONDS );
        }
        if ( in_array( $yay_status, [ 'completed', 'refunded' ], true ) ) {
            $yay_order->set_date_completed( $yay_created + mt_rand( 2, 4 ) * $yay_day );
        }
        $yay_order->set_status( $yay_status );
        $yay_order->update_meta_data( YAY_DEMO, '1' );
        $yay_order->save();
        ++$yay_orders;
    }
}

// Orders above reduced stock; the shop ends with the stock it lists (one sold out, one nearly).
foreach ( $yay_catalog as $yay_i => $yay_row ) {
    if ( null !== $yay_row[3] ) {
        wc_update_product_stock( $yay_products[ $yay_i ], $yay_row[3] );
    }
}

// Rating, text. Mostly happy, with a few bad ones for the review workflows.
$yay_review_texts = [
    5 => [ 'Best coffee I have had this year. Ordering again.', 'Beautiful packaging and arrived in two days.', 'Smooth, sweet, perfect in my phin every morning.', 'My whole office is hooked now.', 'Great quality for the price.', 'Exactly as described, fresh roast date.' ],
    4 => [ 'Really good, a little too dark for me.', 'Nice, but delivery took a few days longer than expected.', 'Good value, would buy again.', 'Lovely, the tin is a nice touch.' ],
    3 => [ 'Okay. Not as fresh as the last bag.', 'Fine for everyday, nothing special.' ],
    2 => [ 'The lid leaks a little. Disappointed.', 'Arrived late and the box was dented.' ],
    1 => [ 'Arrived broken and nobody answered my message.', 'Tasted stale, not what I paid for.' ],
];
$yay_ratings      = [ 5, 5, 5, 5, 5, 5, 5, 5, 5, 5, 5, 4, 4, 4, 4, 4, 4, 3, 3, 3, 2, 2, 1, 1 ];
$yay_reviewers    = array_keys( $yay_bought );
$yay_reviews      = 0;
$yay_touched      = [];
foreach ( $yay_ratings as $yay_r => $yay_rating ) {
    $yay_user_id = $yay_reviewers[ $yay_r % count( $yay_reviewers ) ];
    $yay_index   = array_rand( $yay_bought[ $yay_user_id ] );
    $yay_product = $yay_products[ $yay_index ];
    $yay_user    = get_user_by( 'id', $yay_user_id );
    $yay_texts   = $yay_review_texts[ $yay_rating ];
    $yay_comment = wp_insert_comment(
        [
            'comment_post_ID'      => $yay_product->get_id(),
            'comment_author'       => $yay_user->display_name,
            'comment_author_email' => $yay_user->user_email,
            'comment_content'      => $yay_texts[ $yay_r % count( $yay_texts ) ],
            'comment_type'         => 'review',
            'comment_approved'     => 1,
            'user_id'              => $yay_user_id,
            'comment_date'         => gmdate( 'Y-m-d H:i:s', min( $yay_now, $yay_bought[ $yay_user_id ][ $yay_index ] + mt_rand( 4, 12 ) * $yay_day ) ),
        ]
    );
    add_comment_meta( $yay_comment, 'rating', $yay_rating );
    add_comment_meta( $yay_comment, 'verified', 1 );
    add_comment_meta( $yay_comment, YAY_DEMO, '1' );
    $yay_touched[ $yay_product->get_id() ] = true;
    ++$yay_reviews;
}
foreach ( array_keys( $yay_touched ) as $yay_id ) {
    WC_Comments::clear_transients( $yay_id );
}

WP_CLI::success( sprintf( 'Seeded %d products, %d customers, %d orders over the last year, %d reviews and coupon WELCOME10. Emails end in @example.com; phones are fictional (202-555-01xx, 07700 900xxx).', count( $yay_products ), count( $yay_people ), $yay_orders, $yay_reviews ) );
