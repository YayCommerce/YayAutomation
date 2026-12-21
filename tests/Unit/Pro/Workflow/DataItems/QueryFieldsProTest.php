<?php
namespace YayMatik\Tests\Unit\Pro\Workflow\DataItems;

use PHPUnit\Framework\TestCase;
use YayMatik\Pro\Workflow\DataItems\CustomerProData;
use YayMatik\Pro\Workflow\DataItems\OrderProData;
use YayMatik\Workflow\Core\Query\Compiler;
use YayMatik\Workflow\Core\Query\CustomerEntity;
use YayMatik\Workflow\Core\Query\InvalidQuery;
use YayMatik\Workflow\Core\Query\OrderEntity;

/** YayMatik Pro's own fields filter a Get data list: the account's registered date and custom fields. */
final class QueryFieldsProTest extends TestCase {

    private function customers(): Compiler {
        $fields = ( new CustomerProData() )->fields();
        return new Compiler( new CustomerEntity( 'wp_users', 'wp_usermeta', 'wp_capabilities', fn() => 'utf8mb4_unicode_520_ci' ), fn( string $key ) => $fields[ substr( $key, 9 ) ] ?? null, new \DateTimeZone( 'UTC' ) );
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
        $this->assertStringContainsString( 'b.user_registered >= %s', $sql );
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
