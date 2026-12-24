<?php
namespace YayMatik\Tests\Unit\Core\Query;

use PHPUnit\Framework\TestCase;
use YayMatik\Workflow\Core\Data\DataItem;
use YayMatik\Workflow\Core\Query\Compiler;
use YayMatik\Workflow\Core\Query\CustomerEntity;
use YayMatik\Workflow\Core\Query\Entity;
use YayMatik\Workflow\Core\Query\InvalidQuery;
use YayMatik\Workflow\Core\Query\PostEntity;
use YayMatik\Workflow\DataItems\CouponData;
use YayMatik\Workflow\DataItems\CustomerData;
use YayMatik\Workflow\DataItems\ProductData;

/** Customers, products and coupons read their declared fields, and only those. */
final class EntitiesTest extends TestCase {

    private const ORDER_TABLES = [
        'orders'      => 'wp_wc_orders',
        'addresses'   => 'wp_wc_order_addresses',
        'operational' => 'wp_wc_order_operational_data',
        'meta'        => 'wp_wc_orders_meta',
        'posts'       => 'wp_posts',
        'postmeta'    => 'wp_postmeta',
        'users'       => 'wp_users',
        'usermeta'    => 'wp_usermeta',
    ];

    protected function setUp(): void {
        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '18' ];
    }

    protected function tearDown(): void {
        $GLOBALS['yaymatik_test_options'] = [];
    }

    private function customers( bool $hpos = true ): CustomerEntity {
        return new CustomerEntity( $hpos, self::ORDER_TABLES, 'wp_2_capabilities', [ 'wc-pending', 'wc-processing', 'wc-completed' ], [ 'wc-processing', 'wc-completed' ], fn() => 'utf8mb4_unicode_520_ci' );
    }

    private function products(): PostEntity {
        return new PostEntity(
            'product',
            'product',
            'wp_posts',
            'wp_postmeta',
            [
                'name'         => [ 'b.post_title', 'string' ],
                'status'       => [ 'b.post_status', 'string' ],
                'created'      => [ 'b.post_date_gmt', 'datetime' ],
                'price'        => [ 'pl.min_price', 'number', true, '_price' ],
                'sku'          => [ 'pl.sku', 'string', true ],
                'stock'        => [ 'pl.stock_quantity', 'number', true ],
                'stock_status' => [ 'pl.stock_status', 'string', true ],
            ],
            'wp_wc_product_meta_lookup'
        );
    }

    private function coupons(): PostEntity {
        return new PostEntity( 'coupon', 'shop_coupon', 'wp_posts', 'wp_postmeta', [ 'code' => [ 'b.post_title', 'string' ] ] );
    }

    private function compiler( Entity $entity, DataItem $item ): Compiler {
        $fields = $item->fields();
        return new Compiler( $entity, fn( string $key ) => 0 === strpos( $key, $item->id() . '.' ) ? ( $fields[ substr( $key, strlen( $item->id() ) + 1 ) ] ?? null ) : null, new \DateTimeZone( 'UTC' ) );
    }

    public function items(): array {
        return [
            'customer' => [ 'customers', new CustomerData() ],
            'product'  => [ 'products', new ProductData() ],
            'coupon'   => [ 'coupons', new CouponData() ],
        ];
    }

    /**
     * @dataProvider items
     *
     * @param string   $entity
     * @param DataItem $item
     */
    public function test_every_declared_field_compiles_for_each_operator( string $entity, DataItem $item ): void {
        $compiler = $this->compiler( $this->$entity(), $item );
        $count    = 0;
        foreach ( $item->fields() as $key => $field ) {
            if ( empty( $field['query'] ) ) {
                continue;
            }
            $operators = [
                DataItem::TYPE_STRING  => [ 'equal', 'contains', 'is_empty' ],
                DataItem::TYPE_ENUM    => [ 'is', 'is_not', 'is_any_of' ],
                DataItem::TYPE_NUMBER  => [ 'equal', 'greater_than', 'less_or_equal' ],
                DataItem::TYPE_DATE    => [ 'before', 'after', 'in_last', 'is_set' ],
                DataItem::TYPE_BOOLEAN => [ 'is_true', 'is_false' ],
                DataItem::TYPE_LIST    => [ 'matches_any', 'matches_all', 'matches_none' ],
            ][ $field['type'] ];
            foreach ( $operators as $operator ) {
                $value                = DataItem::TYPE_NUMBER === $field['type'] ? '5' : ( DataItem::TYPE_DATE === $field['type'] ? ( 'in_last' === $operator ? '2' : '2026-01-02' ) : 'v' );
                $rule                 = [
                    'field'     => "{$item->id()}.{$key}",
                    'operator'  => $operator,
                    'value'     => 'is_any_of' === $operator || DataItem::TYPE_LIST === $field['type'] ? [ 'v' ] : $value,
                    'valueType' => 'value',
                    'unit'      => 'days',
                ];
                list( $sql, $params ) = $compiler->ids( [ 'rules' => [ $rule ] ], null, 5 );
                $this->assertSame( preg_match_all( '/%[sdi]/', $sql ), count( $params ), "{$key} {$operator}" );
                $this->assertStringNotContainsString( 'OFFSET', $sql );
                ++$count;
            }
        }
        $this->assertGreaterThan( 8, $count );
    }

    public function undeclared(): array {
        return [
            'a customer field computed in PHP' => [ 'customers', new CustomerData(), 'customer.full_name' ],
            'a customer field that is a flag'  => [ 'customers', new CustomerData(), 'customer.is_first_order' ],
            'a made-up product field'          => [ 'products', new ProductData(), 'product.nope' ],
            'another entity\'s field'          => [ 'coupons', new CouponData(), 'product.name' ],
        ];
    }

    /**
     * @dataProvider undeclared
     *
     * @param string   $entity
     * @param DataItem $item
     * @param string   $field
     */
    public function test_a_field_with_no_declaration_is_refused( string $entity, DataItem $item, string $field ): void {
        $this->expectException( InvalidQuery::class );
        $this->compiler( $this->$entity(), $item )->validate(
            [
                'rules' => [
                    [
                        'field'     => $field,
                        'operator'  => 'equal',
                        'value'     => 'x',
                        'valueType' => 'value',
                    ],
                ],
            ]
        );
    }

    public function test_customers_are_accounts_with_the_customer_role_and_guests_by_lowercased_email(): void {
        list( $sql, $params ) = $this->compiler( $this->customers(), new CustomerData() )->count( [] );
        $this->assertStringContainsString( 'INNER JOIN %i ac ON ac.user_id = a.ID AND ac.meta_key = %s AND ac.meta_value LIKE %s', $sql );
        $this->assertStringContainsString( "CONVERT( (SELECT MAX(ae.meta_value) FROM %i ae WHERE ae.user_id = a.ID AND ae.meta_key = 'billing_email') USING utf8mb4 ) COLLATE utf8mb4_unicode_520_ci, ''), CONVERT( a.user_email USING utf8mb4 ) COLLATE utf8mb4_unicode_520_ci)) AS email", $sql );
        $this->assertStringContainsString( 'g.customer_id = 0', $sql );
        $this->assertStringContainsString( 'GROUP BY LOWER(e.email) HAVING MIN(e.order_id) > 0', $sql );
        $this->assertContains( 'wp_2_capabilities', $params );
        $this->assertContains( '%"customer";b:1;%', $params );
        $this->assertContains( 'wc-pending', $params );
        $this->assertSame( preg_match_all( '/%[sdi]/', $sql ), count( $params ) );
    }

    public function test_a_guest_with_an_accounts_email_is_that_account(): void {
        foreach ( [ true, false ] as $hpos ) {
            list( $sql ) = $this->compiler( $this->customers( $hpos ), new CustomerData() )->count( [] );
            // Guest orders whose email is an account's, from the account or its billing address, are left to the account: its
            // emails group with them as order 0.
            $this->assertStringContainsString( 'SELECT CONVERT( x.user_email USING utf8mb4 ) COLLATE utf8mb4_unicode_520_ci AS email', $sql );
            $this->assertStringContainsString( "UNION SELECT CONVERT( xe.meta_value USING utf8mb4 ) COLLATE utf8mb4_unicode_520_ci FROM %i xe INNER JOIN %i xb ON xb.user_id = xe.user_id AND xb.meta_key = %s AND xb.meta_value LIKE %s WHERE xe.meta_key = 'billing_email'", $sql );
            $this->assertStringContainsString( 'UNION ALL SELECT 0, ke.email FROM (', $sql );
            $this->assertStringContainsString( $hpos ? 'SELECT g.id AS order_id, g.billing_email AS email' : 'SELECT g.ID AS order_id, ge.meta_value AS email', $sql );
            $this->assertStringContainsString( 'GROUP BY LOWER(e.email) HAVING MIN(e.order_id) > 0', $sql );
        }
    }

    public function test_one_person_narrows_both_halves(): void {
        list( $sql, $params ) = $this->compiler( $this->customers()->only( 0, ' Guest@Shop.Test ' ), new CustomerData() )->count( [] );
        $this->assertStringContainsString( 'WHERE a.ID = %d', $sql );
        $this->assertStringContainsString( 'AND g.billing_email = %s', $sql );
        $this->assertSame( 'guest@shop.test', end( $params ) );
        list( $sql ) = $this->compiler( $this->customers()->only( 7, 'a@shop.test' ), new CustomerData() )->count( [] );
        $this->assertStringContainsString( 'AND 1 = 0', $sql );
    }

    public function test_billing_details_read_the_account_or_the_guests_first_order(): void {
        $rule                 = [
            'field'     => 'customer.first_name',
            'operator'  => 'equal',
            'value'     => 'Zed',
            'valueType' => 'value',
        ];
        list( $sql, $params ) = $this->compiler( $this->customers(), new CustomerData() )->count( [ 'rules' => [ $rule ] ] );
        $this->assertStringContainsString( "CASE WHEN b.user_id > 0 THEN COALESCE(NULLIF(m1.meta_value, ''), m2.meta_value) ELSE ga.first_name END = %s", $sql );
        $this->assertStringContainsString( "LEFT JOIN %i ga ON ga.order_id = b.order_id AND ga.address_type = 'billing'", $sql );
        $this->assertContains( 'billing_first_name', $params );
        $this->assertSame( preg_match_all( '/%[sdi]/', $sql ), count( $params ) );
        list( $sql, $params ) = $this->compiler( $this->customers( false ), new CustomerData() )->count( [ 'rules' => [ $rule ] ] );
        $this->assertStringContainsString( 'ELSE g_first_name.meta_value END = %s', $sql );
        $this->assertContains( '_billing_first_name', $params );
        $this->assertSame( preg_match_all( '/%[sdi]/', $sql ), count( $params ) );
    }

    public function test_has_an_account_is_a_flag_on_the_row(): void {
        $rule        = [
            'field'     => 'customer.has_account',
            'operator'  => 'is_false',
            'value'     => '',
            'valueType' => 'value',
        ];
        list( $sql ) = $this->compiler( $this->customers(), new CustomerData() )->count( [ 'rules' => [ $rule ] ] );
        $this->assertStringContainsString( 'NOT COALESCE((b.user_id > 0), 0)', $sql );
    }

    public function test_a_page_after_a_guest_reads_on_from_its_negative_id(): void {
        list( $sql, $params ) = $this->compiler( $this->customers(), new CustomerData() )->ids( [], '-999999999999990', 5 );
        $this->assertStringContainsString( 'b.id < %d ORDER BY b.id DESC LIMIT %d', $sql );
        $this->assertSame( [ -999999999999990, 5 ], array_slice( $params, -2 ) );
    }

    public function test_products_and_coupons_leave_out_trash_and_drafts_of_the_editor(): void {
        list( $sql, $params ) = $this->compiler( $this->products(), new ProductData() )->count( [] );
        $this->assertStringContainsString( "b.post_type = %s AND b.post_status NOT IN ('trash', 'auto-draft')", $sql );
        $this->assertSame( [ 'wp_posts', 'product' ], $params );
        $this->assertSame( [ 'wp_posts', 'shop_coupon' ], $this->compiler( $this->coupons(), new CouponData() )->count( [] )[1] );
    }

    public function test_a_blank_number_is_not_zero_unless_the_field_says_so(): void {
        $rule        = fn( string $field ) => [
            'field'     => $field,
            'operator'  => 'equal',
            'value'     => '0',
            'valueType' => 'value',
        ];
        list( $sql ) = $this->compiler( $this->products(), new ProductData() )->count( [ 'rules' => [ $rule( 'product.stock_quantity' ) ] ] );
        $this->assertStringContainsString( 'pl.stock_quantity = CAST(%s AS DECIMAL(26,8))', $sql );
        list( $sql ) = $this->compiler( $this->coupons(), new CouponData() )->count( [ 'rules' => [ $rule( 'coupon.usage_limit' ) ] ] );
        $this->assertStringContainsString( "COALESCE(CAST(NULLIF(m1.meta_value, '') AS DECIMAL(26,8)), 0)", $sql );
    }

    public function test_a_coupon_expiry_is_a_unix_time_and_free_shipping_a_flag(): void {
        $expiry               = [
            'field'     => 'coupon.expiry_date',
            'operator'  => 'before',
            'value'     => '2026-03-04',
            'valueType' => 'value',
        ];
        list( $sql, $params ) = $this->compiler( $this->coupons(), new CouponData() )->count( [ 'rules' => [ $expiry ] ] );
        $this->assertContains( 'date_expires', $params );
        $this->assertSame( gmmktime( 0, 0, 0, 3, 4, 2026 ), end( $params ) );
        $this->assertStringContainsString( 'AS UNSIGNED) < %d', $sql );
        $flag        = [
            'field'     => 'coupon.free_shipping',
            'operator'  => 'is_false',
            'valueType' => 'value',
        ];
        list( $sql ) = $this->compiler( $this->coupons(), new CouponData() )->count( [ 'rules' => [ $flag ] ] );
        $this->assertStringContainsString( "NOT COALESCE((m1.meta_value IN ('1', 'yes', 'true', 'on')), 0)", $sql );
    }

    public function test_the_free_customer_has_no_custom_field_or_date_to_filter_by(): void {
        $fields = ( new CustomerData() )->fields();
        $this->assertArrayNotHasKey( 'meta', $fields );
        $this->assertArrayNotHasKey( 'registered_date', $fields );
        $this->assertSame( [ 'email', 'first_name', 'last_name', 'phone', 'billing_country', 'has_account', 'tags' ], array_keys( array_filter( $fields, fn( array $field ) => ! empty( $field['query'] ) ) ) );
    }

    public function test_rows_are_referred_to_as_the_run_loads_them(): void {
        $this->assertSame( 'customer:user:12', $this->customers()->ref( 12 )->key() );
        $this->assertSame( 'customer:order:34', $this->customers()->ref( 34 - CustomerEntity::GUEST_OFFSET )->key() );
        $this->assertSame( 'product:7', $this->products()->ref( 7 )->key() );
        $this->assertSame( 'coupon:9', $this->coupons()->ref( 9 )->key() );
    }
}
