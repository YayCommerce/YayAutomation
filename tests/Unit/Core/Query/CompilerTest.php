<?php
namespace YayMatik\Tests\Unit\Core\Query;

use PHPUnit\Framework\TestCase;
use YayMatik\Workflow\Core\Data\DataItem;
use YayMatik\Workflow\Core\Query\Compiler;
use YayMatik\Workflow\Core\Query\InvalidQuery;
use YayMatik\Workflow\Core\Query\OrderEntity;
use YayMatik\Workflow\DataItems\OrderData;

/** The filters of Get data become SQL with placeholders only, from the entity's own columns. */
final class CompilerTest extends TestCase {

    protected function setUp(): void {
        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '18' ];
    }

    protected function tearDown(): void {
        $GLOBALS['yaymatik_test_options'] = [];
    }


    private const TABLES = [
        'orders'      => 'wp_wc_orders',
        'addresses'   => 'wp_wc_order_addresses',
        'operational' => 'wp_wc_order_operational_data',
        'meta'        => 'wp_wc_orders_meta',
        'posts'       => 'wp_posts',
        'postmeta'    => 'wp_postmeta',
    ];

    private function compiler( bool $hpos, string $zone = 'UTC', ?callable $blocked = null ): Compiler {
        $entity = new OrderEntity( $hpos, self::TABLES, [ 'wc-processing', 'wc-completed' ], 'USD', $blocked ?? fn( string $key ) => 0 === strpos( $key, '_yaymatik_' ) );
        $fields = (array) ( new OrderData() )->fields();
        return new Compiler(
            $entity,
            fn( string $key ) => 0 === strpos( $key, 'order.' ) ? ( $fields[ substr( $key, 6 ) ] ?? null ) : null,
            new \DateTimeZone( $zone )
        );
    }

    private function rule( string $field, string $operator, $value = '', array $more = [] ): array {
        return $more + [
            'field'     => $field,
            'operator'  => $operator,
            'value'     => $value,
            'valueType' => 'value',
        ];
    }

    public function stores(): array {
        return [
            'hpos'  => [ true ],
            'posts' => [ false ],
        ];
    }

    /**
     * @dataProvider stores
     *
     * @param bool $hpos
     */
    public function test_a_value_never_reaches_the_sql_text( bool $hpos ): void {
        $fields = ( new OrderData() )->fields();
        $count  = 0;
        foreach ( $fields as $key => $field ) {
            if ( empty( $field['query'] ) ) {
                continue;
            }
            $operators = [
                DataItem::TYPE_STRING  => [ 'equal', 'not_equal', 'contains', 'not_contains', 'starts_with', 'ends_with', 'is_empty', 'is_not_empty' ],
                DataItem::TYPE_ENUM    => [ 'is', 'is_not', 'is_any_of' ],
                DataItem::TYPE_NUMBER  => [ 'equal', 'not_equal', 'greater_than', 'greater_or_equal', 'less_than', 'less_or_equal' ],
                DataItem::TYPE_DATE    => [ 'before', 'after', 'in_last', 'not_in_last', 'is_set', 'is_not_set' ],
                DataItem::TYPE_BOOLEAN => [ 'is_true', 'is_false' ],
                DataItem::TYPE_LIST    => [ 'matches_any', 'matches_all', 'matches_none' ],
            ][ $field['type'] ];
            foreach ( $operators as $operator ) {
                $value = 'zz9sentinel';
                if ( DataItem::TYPE_NUMBER === $field['type'] ) {
                    $value = '123.5';
                } elseif ( DataItem::TYPE_DATE === $field['type'] ) {
                    $value = in_array( $operator, [ 'in_last', 'not_in_last' ], true ) ? '3' : '2026-03-04';
                } elseif ( 'is_any_of' === $operator || DataItem::TYPE_LIST === $field['type'] ) {
                    $value = [ 'zz9sentinel' ];
                }
                $rule                 = $this->rule( "order.{$key}", $operator, $value, [ 'unit' => 'days' ] );
                list( $sql, $params ) = $this->compiler( $hpos )->ids(
                    [
                        'rules'  => [ $rule ],
                        'as_of'  => 1800000000,
                        'max_id' => 500,
                    ],
                    null,
                    11
                );
                $this->assertStringNotContainsString( 'zz9sentinel', $sql, "{$key} {$operator}" );
                $this->assertStringNotContainsString( '2026-03', $sql, "{$key} {$operator}" );
                $this->assertSame( substr_count( $sql, '%' ), preg_match_all( '/%[sdi]/', $sql ), "{$key} {$operator}: only placeholders" );
                $this->assertSame( preg_match_all( '/%[sdi]/', $sql ), count( $params ), "{$key} {$operator}: one value each" );
                ++$count;
            }
        }
        $this->assertGreaterThan( 40, $count );
    }

    public function test_the_same_rule_with_other_values_gives_the_same_sql(): void {
        $a = $this->compiler( true )->ids( [ 'rules' => [ $this->rule( 'order.total', 'greater_than', '10' ) ] ], null, 5 );
        $b = $this->compiler( true )->ids( [ 'rules' => [ $this->rule( 'order.total', 'greater_than', '99999' ) ] ], null, 5 );
        $this->assertSame( $a[0], $b[0] );
        $this->assertNotSame( $a[1], $b[1] );
    }

    /**
     * @dataProvider stores
     *
     * @param bool $hpos
     */
    public function test_a_page_is_keyset_bounded_and_never_offset( bool $hpos ): void {
        $id                   = $hpos ? 'b.id' : 'b.ID';
        list( $sql, $params ) = $this->compiler( $hpos )->ids( [ 'rules' => [ $this->rule( 'order.status', 'is', 'processing' ) ] ], '40', 11 );
        $this->assertStringNotContainsString( 'OFFSET', $sql );
        $this->assertStringEndsWith( "ORDER BY {$id} DESC LIMIT %d", $sql );
        $this->assertStringContainsString( "AND {$id} < %d", $sql );
        $this->assertSame( 11, end( $params ) );
        $this->assertSame( 40, $params[ count( $params ) - 2 ] );
        $this->assertContains( 'wc-processing', $params );

        list( $sql, ) = $this->compiler( $hpos )->ids( [ 'sort' => 'asc' ], '40', 11 );
        $this->assertStringContainsString( "AND {$id} > %d ORDER BY {$id} ASC LIMIT %d", $sql );
    }

    public function test_the_two_stores_read_their_own_tables(): void {
        $hpos  = $this->compiler( true )->ids( [ 'rules' => [ $this->rule( 'order.billing_country', 'is', 'US' ) ] ], null, 5 );
        $posts = $this->compiler( false )->ids( [ 'rules' => [ $this->rule( 'order.billing_country', 'is', 'US' ) ] ], null, 5 );
        $this->assertSame( 'wp_wc_orders', $hpos[1][0] );
        $this->assertContains( 'wp_wc_order_addresses', $hpos[1] );
        $this->assertStringContainsString( "b.type = 'shop_order'", $hpos[0] );
        $this->assertSame( 'wp_posts', $posts[1][0] );
        $this->assertContains( 'wp_postmeta', $posts[1] );
        $this->assertContains( '_billing_country', $posts[1] );
        $this->assertStringContainsString( "b.post_type = 'shop_order'", $posts[0] );
    }

    public function test_only_registered_order_statuses_are_in_the_base_predicate(): void {
        list( , $params ) = $this->compiler( true )->count( [] );
        $this->assertSame( [ 'wp_wc_orders', 'wc-processing', 'wc-completed' ], $params );
    }

    public function test_a_status_slug_is_stored_with_its_prefix(): void {
        list( , $params ) = $this->compiler( false )->count( [ 'rules' => [ $this->rule( 'order.status', 'is_any_of', [ 'on-hold', 'refunded' ] ) ] ] );
        $this->assertContains( 'wc-on-hold', $params );
        $this->assertContains( 'wc-refunded', $params );
    }

    /**
     * @dataProvider refused
     *
     * @param array  $rule
     * @param string $message
     */
    public function test_a_rule_the_whitelist_refuses( array $rule, string $message ): void {
        $this->expectException( InvalidQuery::class );
        $this->expectExceptionMessage( $message );
        $this->compiler( true )->ids( [ 'rules' => [ $rule ] ], null, 5 );
    }

    public function refused(): array {
        $rule = fn( string $field, string $operator, $value = 'x', array $more = [] ) => $more + [
            'field'     => $field,
            'operator'  => $operator,
            'value'     => $value,
            'valueType' => 'value',
        ];
        return [
            'a field with no declaration' => [ $rule( 'order.subtotal', 'greater_than', '1' ), 'This data can’t filter the list' ],
            'a relation'                  => [ $rule( 'order.customer', 'equal' ), 'This data can’t filter the list' ],
            'a list of items'             => [ $rule( 'order.product_ids', 'matches_any', [ '1' ] ), 'This data can’t filter the list' ],
            'a made-up field'             => [ $rule( 'order.id; DROP TABLE x', 'equal' ), 'This data can’t filter the list' ],
            'another entity'              => [ $rule( 'customer.email', 'equal' ), 'This data can’t filter the list' ],
            'a made-up operator'          => [ $rule( 'order.total', 'sounds_like', '1' ), 'Choose a comparison' ],
            'an operator of another type' => [ $rule( 'order.total', 'contains', '1' ), 'Choose a comparison' ],
            'another field as the value'  => [ $rule( 'order.total', 'greater_than', 'order.subtotal', [ 'valueType' => 'variable' ] ), 'fixed value' ],
            'text as a number'            => [ $rule( 'order.total', 'greater_than', '1; DROP' ), 'Enter a number' ],
            'a bad date'                  => [ $rule( 'order.created_date', 'before', '2026-02-30' ), 'Enter a date' ],
            'a bad amount'                => [ $rule( 'order.created_date', 'in_last', '0', [ 'unit' => 'days' ] ), 'whole number' ],
            'a bad unit'                  => [ $rule( 'order.created_date', 'in_last', '3', [ 'unit' => 'years' ] ), 'whole number' ],
            'an empty list'               => [ $rule( 'order.status', 'is_any_of', [] ), 'between 1 and 50' ],
            'a list of 51'                => [ $rule( 'order.status', 'is_any_of', array_map( 'strval', range( 1, 51 ) ) ), 'between 1 and 50' ],
        ];
    }

    public function test_eleven_rules_are_too_many_and_ten_are_not(): void {
        $rules = array_fill( 0, 10, $this->rule( 'order.total', 'greater_than', '1' ) );
        $this->compiler( true )->validate( [ 'rules' => $rules ] );
        $this->expectException( InvalidQuery::class );
        $this->expectExceptionMessage( '10 rules or fewer' );
        $this->compiler( true )->validate( [ 'rules' => array_merge( $rules, [ $rules[0] ] ) ] );
    }

    public function test_a_group_nests_one_level(): void {
        $group                = [
            'match' => 'any',
            'rules' => [ $this->rule( 'order.payment_method', 'is', 'cod' ), $this->rule( 'order.is_guest', 'is_true' ) ],
        ];
        list( $sql, $params ) = $this->compiler( true )->count( [ 'rules' => [ $group, $this->rule( 'order.status', 'is', 'completed' ) ] ] );
        $this->assertStringContainsString( '( ( b.payment_method = %s OR COALESCE((b.customer_id = 0), 0) ) AND b.status = %s )', $sql );
        $this->assertSame( [ 'wp_wc_orders', 'wc-processing', 'wc-completed', 'cod', 'wc-completed' ], $params );

        $this->expectException( InvalidQuery::class );
        $this->compiler( true )->validate(
            [
                'rules' => [
                    [
                        'match' => 'all',
                        'rules' => [ $group ],
                    ],
                ],
            ]
        );
    }

    public function test_a_text_rule_escapes_like_wildcards(): void {
        list( , $params ) = $this->compiler( true )->count( [ 'rules' => [ $this->rule( 'order.customer_note', 'contains', '50%_off' ) ] ] );
        $this->assertSame( '%50\%\_off%', end( $params ) );
    }

    public function test_missing_text_matches_the_negative_rules_as_the_run_does(): void {
        list( $sql ) = $this->compiler( true )->count( [ 'rules' => [ $this->rule( 'order.customer_note', 'not_equal', 'a' ) ] ] );
        $this->assertStringContainsString( '(b.customer_note IS NULL OR b.customer_note <> %s)', $sql );
        list( $sql ) = $this->compiler( true )->count( [ 'rules' => [ $this->rule( 'order.customer_note', 'not_contains', '' ) ] ] );
        $this->assertStringContainsString( '1=0', $sql );
    }

    public function test_a_day_starts_in_the_store_time_zone(): void {
        // UTC+13: 2026-03-04 00:00 there is 2026-03-03 11:00 GMT.
        list( , $params ) = $this->compiler( true, 'Pacific/Auckland' )->count( [ 'rules' => [ $this->rule( 'order.created_date', 'before', '2026-03-04' ) ] ] );
        $this->assertSame( '2026-03-03 11:00:00', end( $params ) );
        // UTC-11: the same day starts at 11:00 GMT; `after` means from the next day's start.
        list( , $params ) = $this->compiler( true, 'Pacific/Pago_Pago' )->count( [ 'rules' => [ $this->rule( 'order.created_date', 'after', '2026-03-04' ) ] ] );
        $this->assertSame( '2026-03-05 11:00:00', end( $params ) );
    }

    public function test_a_posts_date_in_meta_is_a_unix_time(): void {
        list( $sql, $params ) = $this->compiler( false )->count( [ 'rules' => [ $this->rule( 'order.paid_date', 'before', '2026-03-04' ) ] ] );
        $this->assertStringContainsString( '_date_paid', implode( ' ', $params ) );
        $this->assertSame( gmmktime( 0, 0, 0, 3, 4, 2026 ), end( $params ) );
        $this->assertStringContainsString( "CAST(NULLIF(m1.meta_value, '') AS UNSIGNED) < %d", $sql );
    }

    public function test_a_relative_date_reads_from_as_of_not_from_now(): void {
        $query            = [
            'rules' => [ $this->rule( 'order.created_date', 'in_last', '2', [ 'unit' => 'days' ] ) ],
            'as_of' => 1800000000,
        ];
        list( , $first )  = $this->compiler( true )->count( $query );
        list( , $second ) = $this->compiler( true )->count( $query );
        $this->assertSame( $first, $second );
        $this->assertSame( [ gmdate( 'Y-m-d H:i:s', 1800000000 - 172800 ), gmdate( 'Y-m-d H:i:s', 1800000000 ) ], array_slice( $first, 3 ) );
    }

    public function test_the_frozen_bound_is_in_every_page_and_the_count(): void {
        $query = [
            'rules'  => [],
            'max_id' => 321,
        ];
        $this->assertContains( 321, $this->compiler( true )->count( $query )[1] );
        $this->assertContains( 321, $this->compiler( true )->ids( $query, null, 5 )[1] );
    }

    public function test_the_preview_count_stops_at_its_cap(): void {
        list( $sql, $params ) = $this->compiler( true )->capped_count( [ 'rules' => [ $this->rule( 'order.total', 'greater_than', '1' ) ] ], 1001 );
        $this->assertStringStartsWith( 'SELECT COUNT(*) FROM ( SELECT DISTINCT b.id FROM %i b', $sql );
        $this->assertStringEndsWith( 'LIMIT %d ) t', $sql );
        $this->assertSame( 1001, end( $params ) );
    }

    public function test_a_custom_field_key_is_checked_and_a_meta_join_deduplicates_rows(): void {
        $fields               = ( new OrderData() )->fields();
        $fields['meta']       = [
            'type'        => DataItem::TYPE_META,
            'conditional' => true,
            'query'       => [ 'meta' => true ],
        ];
        $compiler             = new Compiler(
            new OrderEntity( false, self::TABLES, [ 'wc-processing' ], 'USD', fn( string $key ) => 0 === strpos( $key, '_yaymatik_' ) ),
            fn( string $key ) => 0 === strpos( $key, 'order.' ) ? ( $fields[ substr( $key, 6 ) ] ?? null ) : null,
            new \DateTimeZone( 'UTC' )
        );
        list( $sql, $params ) = $compiler->ids( [ 'rules' => [ $this->rule( 'order.meta', 'greater_than', '5', [ 'key' => '_vip_level' ] ) ] ], null, 5 );
        $this->assertStringStartsWith( 'SELECT DISTINCT b.ID', $sql );
        $this->assertContains( '_vip_level', $params );
        $this->assertStringContainsString( "REGEXP '^-?[0-9]+([.][0-9]+)?$'", $sql );

        foreach ( [ '', '_yaymatik_x', str_repeat( 'a', 192 ) ] as $key ) {
            try {
                $compiler->validate( [ 'rules' => [ $this->rule( 'order.meta', 'equal', '1', [ 'key' => $key ] ) ] ] );
                $this->fail( "key '{$key}' was accepted" );
            } catch ( InvalidQuery $e ) {
                $this->assertStringContainsString( 'protected', $e->getMessage() );
            }
        }
    }
}
