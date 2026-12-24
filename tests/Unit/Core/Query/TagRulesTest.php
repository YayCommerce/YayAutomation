<?php
namespace YayMatik\Tests\Unit\Core\Query;

use PHPUnit\Framework\TestCase;
use YayMatik\Workflow\Core\Data\DataItem;
use YayMatik\Workflow\Core\Definition\Messages;
use YayMatik\Workflow\Core\Query\Compiler;
use YayMatik\Workflow\Core\Query\CustomerEntity;
use YayMatik\Workflow\Core\Query\Entity;
use YayMatik\Workflow\Core\Query\InvalidQuery;
use YayMatik\Workflow\Core\Query\OrderEntity;
use YayMatik\Workflow\Core\Query\PostEntity;
use YayMatik\Workflow\Core\Tags\TagsNotReady;
use YayMatik\Workflow\DataItems\CustomerData;
use YayMatik\Workflow\DataItems\OrderData;

/** Tag rules in Get data: EXISTS per row, an account read as the run reads it, keys only as placeholders. */
final class TagRulesTest extends TestCase {

    private const TABLES = [
        'orders'      => 'wp_wc_orders',
        'addresses'   => 'wp_wc_order_addresses',
        'operational' => 'wp_wc_order_operational_data',
        'meta'        => 'wp_wc_orders_meta',
        'posts'       => 'wp_posts',
        'postmeta'    => 'wp_postmeta',
        'users'       => 'wp_users',
        'usermeta'    => 'wp_usermeta',
    ];

    private const LINKS = 'EXISTS ( SELECT 1 FROM %i l JOIN %i t ON t.id = l.tag_id WHERE t.tag_key IN (KEYS) AND l.object_type = %s AND ';

    /**
     * @param string $keys The IN list's placeholders.
     */
    private static function links( string $keys ): string {
        return str_replace( 'KEYS', $keys, self::LINKS );
    }

    protected function setUp(): void {
        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '18' ];
    }

    protected function tearDown(): void {
        $GLOBALS['yaymatik_test_options'] = [];
    }

    /**
     * @param string $collation
     */
    private static function customers( string $collation = 'utf8mb4_unicode_520_ci' ): CustomerEntity {
        return new CustomerEntity( true, self::TABLES, 'wp_capabilities', [ 'wc-processing' ], [ 'wc-processing' ], fn() => $collation );
    }

    /**
     * @param bool $hpos
     */
    private static function orders( bool $hpos ): OrderEntity {
        return new OrderEntity( $hpos, self::TABLES, [ 'wc-processing' ], 'USD', fn() => false );
    }

    /**
     * @param Entity   $entity
     * @param DataItem $item
     */
    private static function compiler( Entity $entity, DataItem $item ): Compiler {
        $fields = $item->fields();
        return new Compiler( $entity, fn( string $key ) => $fields[ substr( $key, strlen( $item->id() ) + 1 ) ] ?? null, new \DateTimeZone( 'UTC' ) );
    }

    /**
     * The WHERE of one rule, without the entity's base predicate.
     *
     * @param Compiler $compiler
     * @param string   $field
     * @param string   $operator
     * @param mixed    $value
     * @return array [ sql, params ]
     */
    private static function where( Compiler $compiler, string $field, string $operator, $value ): array {
        list( $sql, $params ) = $compiler->count(
            [
                'rules' => [
                    [
                        'field'     => $field,
                        'operator'  => $operator,
                        'value'     => $value,
                        'valueType' => 'value',
                    ],
                ],
            ]
        );
        return [ $sql, $params ];
    }

    public function test_an_order_rule_is_one_exists_on_its_own_links_on_each_store(): void {
        foreach ( [
            'hpos'  => [ true, 'b.id' ],
            'posts' => [ false, 'b.ID' ],
        ] as $store => list( $hpos, $id ) ) {
            list( $sql, $params ) = self::where( self::compiler( self::orders( $hpos ), new OrderData() ), 'order.tags', 'matches_any', [ 'rush', 'vip' ] );
            $this->assertStringContainsString( '( ' . self::links( '%s,%s' ) . "l.object_id = {$id} AND l.email = '' ) )", $sql, $store );
            $this->assertStringNotContainsString( 'JOIN %i l', explode( 'WHERE', $sql, 2 )[0], "{$store}: no join, so no DISTINCT is needed" );
            $this->assertContains( 'rush', $params );
            $this->assertStringNotContainsString( 'rush', $sql );
        }
    }

    public function test_a_customer_reads_its_account_links_or_its_account_or_guest_email(): void {
        list( $sql, $params ) = self::where( self::compiler( self::customers(), new CustomerData() ), 'customer.tags', 'matches_any', [ 'vip' ] );
        $own                  = self::links( '%s' ) . "l.object_id = b.user_id AND l.email = '' )";
        $email                = self::links( '%s' ) . 'l.object_id = 0 AND l.email = CONVERT( b.tag_email USING utf8mb4 ) COLLATE utf8mb4_unicode_520_ci )';
        $this->assertStringContainsString( "( {$own} OR {$email} )", $sql );
        $this->assertStringContainsString( 'LOWER(CONVERT( a.user_email USING utf8mb4 ) COLLATE utf8mb4_unicode_520_ci) AS tag_email', $sql, 'an account: its account email, never its billing email' );
        $this->assertStringContainsString( 'g.billing_email AS email', $sql, 'a guest: its billing email' );
        $this->assertStringContainsString( 'LOWER(e.email) AS tag_email', $sql );
        list( $posts ) = self::where( self::compiler( new CustomerEntity( false, self::TABLES, 'wp_capabilities', [ 'wc-processing' ], [ 'wc-processing' ], fn() => 'utf8mb4_unicode_520_ci' ), new CustomerData() ), 'customer.tags', 'matches_any', [ 'vip' ] );
        $this->assertStringContainsString( 'ge.meta_value AS email', $posts, 'a guest on the posts store: its billing email' );
        $this->assertSame( [ 'wp_yaymatik_tag_links', 'wp_yaymatik_tags', 'vip', 'customer', 'wp_yaymatik_tag_links', 'wp_yaymatik_tags', 'vip', 'customer' ], array_slice( $params, -8 ) );
    }

    public function test_all_is_one_exists_per_key_and_none_is_not_any(): void {
        $compiler    = self::compiler( self::orders( true ), new OrderData() );
        list( $all ) = self::where( $compiler, 'order.tags', 'matches_all', [ 'a', 'b' ] );
        $this->assertSame( 2, substr_count( $all, 'EXISTS' ) );
        $this->assertStringContainsString( ' ) AND ( EXISTS', $all );

        list( $none ) = self::where( $compiler, 'order.tags', 'matches_none', [ 'a', 'b' ] );
        $this->assertStringContainsString( 'NOT ( EXISTS', $none );
        $this->assertSame( 1, substr_count( $none, 'EXISTS' ) );

        list( $none ) = self::where( self::compiler( self::customers(), new CustomerData() ), 'customer.tags', 'matches_none', [ 'a' ] );
        $this->assertStringContainsString( 'NOT ( EXISTS', $none, 'an account with email links only is read too' );
        $this->assertSame( 2, substr_count( $none, 'EXISTS' ) );
    }

    public function test_rules_are_capped(): void {
        $compiler = self::compiler( self::orders( true ), new OrderData() );
        $keys     = fn( int $n ) => array_map( fn( int $i ) => "k{$i}", range( 1, $n ) );
        self::where( $compiler, 'order.tags', 'matches_any', $keys( 50 ) );
        self::where( $compiler, 'order.tags', 'matches_all', $keys( 10 ) );
        foreach ( [
            [ 'matches_any', 51 ],
            [ 'matches_none', 51 ],
            [ 'matches_all', 11 ],
            [ 'matches_any', 0 ],
        ] as list( $operator, $count ) ) {
            try {
                self::where( $compiler, 'order.tags', $operator, $count ? $keys( $count ) : [] );
                $this->fail( "{$operator} {$count} passed" );
            } catch ( InvalidQuery $e ) {
                $this->assertSame( Messages::get( 'queryList' ), $e->getMessage(), "{$operator} {$count}" );
            }
        }
    }

    public function test_an_entity_without_tags_refuses_a_tag_rule(): void {
        $field    = DataItem::with_defaults(
            [
                'label' => 'Tags',
                'type'  => DataItem::TYPE_LIST,
                'value' => fn() => [],
                'query' => [ 'tags' => 'order' ],
            ]
        );
        $compiler = new Compiler( new PostEntity( 'product', 'product', 'wp_posts', 'wp_postmeta', [] ), fn() => $field, new \DateTimeZone( 'UTC' ) );
        $this->expectExceptionMessage( Messages::get( 'queryField' ) );
        self::where( $compiler, 'product.tags', 'matches_any', [ 'vip' ] );
    }

    public function test_all_or_none_on_a_plain_list_column_is_refused(): void {
        $field       = DataItem::with_defaults(
            [
                'label' => 'Status',
                'type'  => DataItem::TYPE_LIST,
                'value' => fn() => [],
                'query' => [ 'column' => 'status' ],
            ]
        );
        $compiler    = new Compiler( self::orders( true ), fn() => $field, new \DateTimeZone( 'UTC' ) );
        list( $sql ) = self::where( $compiler, 'order.x', 'matches_any', [ 'wc-processing' ] );
        $this->assertStringContainsString( 'b.status IN (%s)', $sql );
        foreach ( [ 'matches_all', 'matches_none' ] as $operator ) {
            try {
                self::where( $compiler, 'order.x', $operator, [ 'wc-processing' ] );
                $this->fail( $operator );
            } catch ( InvalidQuery $e ) {
                $this->assertSame( Messages::get( 'ruleComparison' ), $e->getMessage() );
            }
        }
    }

    public function test_a_collation_that_isnt_a_plain_name_never_reaches_the_sql(): void {
        foreach ( [ 'utf8mb4_bin; DROP TABLE x', 'utf8mb4', '', 'UTF8MB4_BIN' ] as $collation ) {
            try {
                self::where( self::compiler( self::customers( $collation ), new CustomerData() ), 'customer.tags', 'matches_any', [ 'vip' ] );
                $this->fail( $collation );
            } catch ( \RuntimeException $e ) {
                $this->assertStringContainsString( 'Unexpected collation', $e->getMessage() );
            }
        }
        list( $sql ) = self::where( self::compiler( self::customers( 'utf8mb4_uca1400_ai_ci' ), new CustomerData() ), 'customer.tags', 'matches_any', [ 'vip' ] );
        $this->assertStringContainsString( 'USING utf8mb4 ) COLLATE utf8mb4_uca1400_ai_ci', $sql, 'the charset is the name’s first part' );
    }

    public function test_the_collation_is_read_only_when_a_customer_tag_rule_is_compiled(): void {
        $reads    = 0;
        $entity   = new CustomerEntity(
            true,
            self::TABLES,
            'wp_capabilities',
            [ 'wc-processing' ],
            [ 'wc-processing' ],
            function ( string $table ) use ( &$reads ) {
                $reads += 'wp_yaymatik_tag_links' === $table ? 1 : 0;
                return 'utf8mb4_unicode_ci';
            }
        );
        $compiler = self::compiler( $entity, new CustomerData() );
        self::where( $compiler, 'customer.email', 'equal', 'a@x.test' );
        $this->assertSame( 0, $reads );
        self::where( $compiler, 'customer.tags', 'matches_any', [ 'vip' ] );
        $this->assertSame( 1, $reads );
    }

    public function test_a_tag_rule_before_the_tables_are_installed_fails_the_step(): void {
        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '17' ];
        $this->expectException( TagsNotReady::class );
        self::where( self::compiler( self::orders( true ), new OrderData() ), 'order.tags', 'matches_none', [ 'vip' ] );
    }

    public function test_a_customer_tag_rule_before_the_tables_are_installed_fails_the_step_before_reading_the_collation(): void {
        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '17' ];
        $this->expectException( TagsNotReady::class );
        $entity = new CustomerEntity(
            true,
            self::TABLES,
            'wp_capabilities',
            [ 'wc-processing' ],
            [ 'wc-processing' ],
            function () {
                throw new \RuntimeException( 'no links table' );
            }
        );
        self::where( self::compiler( $entity, new CustomerData() ), 'customer.tags', 'matches_any', [ 'vip' ] );
    }
}
