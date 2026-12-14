<?php
namespace YayMatik\Tests\Unit\Core\Query;

use PHPUnit\Framework\TestCase;
use YayMatik\Workflow\Core\Query\Compiler;
use YayMatik\Workflow\Core\Query\OrderEntity;
use YayMatik\Workflow\DataItems\OrderData;

/** The total of an order in another currency: one expression for the `order.total` filter and the `total` output. */
final class OrderTotalCurrencyTest extends TestCase {

    private const TABLES = [
        'orders'      => 'wp_wc_orders',
        'addresses'   => 'wp_wc_order_addresses',
        'operational' => 'wp_wc_order_operational_data',
        'meta'        => 'wp_wc_orders_meta',
        'posts'       => 'wp_posts',
        'postmeta'    => 'wp_postmeta',
    ];

    private function compiler( bool $hpos ): Compiler {
        $entity = new OrderEntity( $hpos, self::TABLES, [ 'wc-processing' ], 'USD', fn() => false );
        $fields = (array) ( new OrderData() )->fields();
        return new Compiler( $entity, fn( string $key ) => 0 === strpos( $key, 'order.' ) ? ( $fields[ substr( $key, 6 ) ] ?? null ) : null, new \DateTimeZone( 'UTC' ) );
    }

    private static function filter(): array {
        return [
            'rules' => [
                [
                    'field'     => 'order.total',
                    'operator'  => 'greater_than',
                    'value'     => '10',
                    'valueType' => 'value',
                ],
            ],
        ];
    }

    /**
     * The CASE expression of a statement.
     *
     * @param string $sql
     */
    private static function expression( string $sql ): string {
        preg_match( '/\(CASE .*? END\)/', $sql, $found );
        return $found[0] ?? '';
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
    public function test_the_filter_and_the_sum_read_the_same_expression( bool $hpos ): void {
        $compiler       = $this->compiler( $hpos );
        list( $filter ) = $compiler->count( self::filter() );
        list( $sum )    = $compiler->sum( self::filter(), 'total' );

        $this->assertNotSame( '', self::expression( $filter ) );
        $this->assertSame( self::expression( $filter ), self::expression( $sum ) );
    }

    /**
     * @dataProvider stores
     *
     * @param bool $hpos
     */
    public function test_each_rate_divides_and_only_known_keys_are_read( bool $hpos ): void {
        list( $sql, $params ) = $this->compiler( $hpos )->sum( self::filter(), 'total' );

        $this->assertContains( '_woocs_order_rate', $params );
        $this->assertContains( '_woocs_order_base_currency', $params );
        $this->assertContains( 'yay_currency_order_rate', $params );
        $this->assertNotContains( 'wmc_order_info', $params, 'CURCY keeps a serialized rate: its orders count as stored' );
        $this->assertSame( 2, substr_count( self::expression( $sql ), ' / CAST(NULLIF(' ), 'one division per source' );
        $this->assertStringContainsString( 'ELSE ', $sql, 'no rate, a rate of 0 or a store-currency order: as stored' );
        $this->assertStringNotContainsString( "'USD'", $sql, 'the store currency is a value, not SQL text' );
        $this->assertContains( 'USD', $params );
    }

    public function test_a_rate_that_is_not_above_zero_is_never_a_divisor(): void {
        list( $sql ) = $this->compiler( true )->sum( self::filter(), 'total' );

        $this->assertSame( 2, preg_match_all( '/WHEN CAST\(NULLIF\(m\d\.meta_value, \'\'\) AS DECIMAL\(26,8\)\) > 0 /', self::expression( $sql ) ) );
    }
}
