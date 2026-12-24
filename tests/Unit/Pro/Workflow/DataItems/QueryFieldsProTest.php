<?php
namespace YayMatik\Tests\Unit\Pro\Workflow\DataItems;

use PHPUnit\Framework\TestCase;
use YayMatik\Pro\Workflow\DataItems\CustomerProData;
use YayMatik\Pro\Workflow\DataItems\OrderProData;
use YayMatik\Workflow\Core\Query\Compiler;
use YayMatik\Workflow\Core\Query\CustomerEntity;
use YayMatik\Workflow\Core\Query\InvalidQuery;
use YayMatik\Workflow\Core\Query\OrderEntity;

/** YayMatik Pro's own fields filter a Get data list: order history, roles, products bought, the account's registered date and custom fields. */
final class QueryFieldsProTest extends TestCase {

    private function customers( bool $hpos = true ): Compiler {
        $fields = ( new CustomerProData() )->fields();
        $tables = [
            'orders'      => 'wp_wc_orders',
            'addresses'   => 'wp_wc_order_addresses',
            'operational' => 'wp_wc_order_operational_data',
            'meta'        => 'wp_wc_orders_meta',
            'posts'       => 'wp_posts',
            'postmeta'    => 'wp_postmeta',
            'users'       => 'wp_users',
            'usermeta'    => 'wp_usermeta',
        ];
        return new Compiler(
            new CustomerEntity( $hpos, $tables, 'wp_capabilities', [ 'wc-processing', 'wc-completed' ], [ 'wc-processing', 'wc-completed' ], fn() => 'utf8mb4_unicode_520_ci' ),
            fn( string $key ) => $fields[ substr( $key, 9 ) ] ?? null,
            new \DateTimeZone( 'UTC' )
        );
    }

    private function rule( string $field, string $operator, string $value, array $more = [] ): array {
        return $more + [
            'field'     => $field,
            'operator'  => $operator,
            'value'     => $value,
            'valueType' => 'value',
        ];
    }

    public function test_the_registered_date_reads_the_account_column(): void {
        list( $sql, $params ) = $this->customers()->count( [ 'rules' => [ $this->rule( 'customer.registered_date', 'after', '2026-01-01' ) ] ] );
        $this->assertStringContainsString( 'LEFT JOIN %i ru ON ru.ID = b.user_id', $sql );
        $this->assertStringContainsString( 'ru.user_registered >= %s', $sql );
        $this->assertSame( '2026-01-02 00:00:00', end( $params ) );
    }

    public function test_a_custom_field_takes_its_key_from_the_rule_and_blocked_keys_are_refused(): void {
        list( $sql, $params ) = $this->customers()->count( [ 'rules' => [ $this->rule( 'customer.meta', 'greater_or_equal', '3', [ 'key' => 'loyalty_level' ] ) ] ] );
        $this->assertContains( 'loyalty_level', $params );
        $this->assertStringContainsString( 'REGEXP', $sql );
        foreach ( [ 'session_tokens', 'wp_capabilities', '_yaymatik_x' ] as $key ) {
            try {
                $this->customers()->count( [ 'rules' => [ $this->rule( 'customer.meta', 'equal', '1', [ 'key' => $key ] ) ] ] );
                $this->fail( "{$key} was read" );
            } catch ( InvalidQuery $e ) {
                $this->assertStringContainsString( 'protected', $e->getMessage() );
            }
        }
    }

    /**
     * @dataProvider stores
     *
     * @param bool $hpos
     */
    public function test_order_history_reads_paid_orders_by_account_then_by_email( bool $hpos ): void {
        $rules                = [
            $this->rule( 'customer.total_spent', 'greater_than', '500' ),
            $this->rule( 'customer.paid_order_count', 'equal', '1' ),
            $this->rule( 'customer.last_order_date', 'not_in_last', '90', [ 'unit' => 'days' ] ),
        ];
        list( $sql, $params ) = $this->customers( $hpos )->count( [ 'rules' => $rules ] );
        // An account's orders, plus those with its email, less those both ways.
        $this->assertStringContainsString( '(COALESCE(so.spent, 0) + COALESCE(se.spent, 0) - COALESCE(sx.spent, 0)) > CAST(%s AS DECIMAL(26,8))', $sql );
        $this->assertStringContainsString( '(COALESCE(so.orders, 0) + COALESCE(se.orders, 0) - COALESCE(sx.orders, 0)) = CAST(%s AS DECIMAL(26,8))', $sql );
        $this->assertStringContainsString( 'GREATEST(COALESCE(so.last_paid, se.last_paid), COALESCE(se.last_paid, so.last_paid)) < %s', $sql );
        // One set of joins for the three: the stats are read once.
        $this->assertSame( 1, substr_count( $sql, ') so ON so.customer_id = b.user_id' ) );
        $this->assertSame( 1, substr_count( $sql, ') se ON se.email = LEFT(b.email, 191)' ) );
        $this->assertSame( 1, substr_count( $sql, ') sx ON sx.email = LEFT(b.email, 191) AND sx.customer_id = b.user_id' ) );
        $this->assertStringContainsString( $hpos ? 'SELECT po.customer_id, po.billing_email AS email' : "LEFT JOIN %i pu ON pu.post_id = po.ID AND pu.meta_key = '_customer_user'", $sql );
        $this->assertStringContainsString( 'shop_order_refund', $sql );
        $this->assertSame( preg_match_all( '/%[sdi]/', $sql ), count( $params ) );
        $this->assertContains( '500', $params );
    }

    public function stores(): array {
        return [
            'hpos'  => [ true ],
            'posts' => [ false ],
        ];
    }

    public function test_roles_and_products_bought_match_any_all_or_none_of_the_values(): void {
        list( $sql, $params ) = $this->customers()->count( [ 'rules' => [ $this->rule( 'customer.role', 'matches_none', '', [ 'value' => [ 'wholesale_a', 'vip' ] ] ) ] ] );
        $this->assertStringContainsString( 'NOT (EXISTS (SELECT 1 FROM %i rc WHERE rc.user_id = b.user_id AND rc.meta_key = %s AND rc.meta_value LIKE %s) OR EXISTS', $sql );
        $this->assertContains( '%s:11:"wholesale\\_a";b:1;%', $params );
        list( $sql, $params ) = $this->customers()->count( [ 'rules' => [ $this->rule( 'customer.purchased_product_ids', 'matches_all', '', [ 'value' => [ '12', '13' ] ] ) ] ] );
        $this->assertSame( 2, substr_count( $sql, "bm.meta_key = '_product_id' WHERE bm.meta_value = %s" ) );
        $this->assertStringContainsString( ') AND b.id IN (', $sql );
        $this->assertSame( preg_match_all( '/%[sdi]/', $sql ), count( $params ) );
        $this->assertSame( '13', end( $params ) );
    }

    public function test_an_order_custom_field_declares_its_key_in_the_rule(): void {
        $this->assertSame( [ 'meta' => true ], ( new OrderProData() )->fields()['meta']['query'] );
        $fields               = ( new OrderProData() )->fields();
        $tables               = array_fill_keys( [ 'addresses', 'operational', 'posts', 'postmeta' ], 'x' );
        $tables['orders']     = 'o';
        $tables['meta']       = 'om';
        $compiler             = new Compiler(
            new OrderEntity( true, $tables, [ 'wc-processing' ], 'USD', fn() => false ),
            fn( string $key ) => $fields[ substr( $key, 6 ) ] ?? null,
            new \DateTimeZone( 'UTC' )
        );
        list( $sql, $params ) = $compiler->count( [ 'rules' => [ $this->rule( 'order.meta', 'contains', 'gift', [ 'key' => '_gift_note' ] ) ] ] );
        $this->assertStringContainsString( 'LEFT JOIN %i m1 ON m1.order_id = b.id AND m1.meta_key = %s', $sql );
        $this->assertContains( 'om', $params );
        $this->assertContains( '_gift_note', $params );
    }
}
