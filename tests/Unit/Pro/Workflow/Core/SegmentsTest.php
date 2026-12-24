<?php
namespace YayMatik\Tests\Unit\Pro\Workflow\Core;

use PHPUnit\Framework\TestCase;
use YayMatik\Pro\Workflow\Core\Segments\SegmentStore;
use YayMatik\Pro\Workflow\Core\Segments\Segments;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Workflow\Core\Definition\Messages;
use YayMatik\Workflow\Core\Query\CustomerEntity;
use YayMatik\Workflow\Core\Query\InvalidQuery;

require_once dirname( __DIR__, 4 ) . '/Support/woocommerce-stubs.php';
require_once dirname( __DIR__, 4 ) . '/Support/order-util-stub.php';

/** A rule on segments reads the segment's rules as a subquery; a segment never reads itself. */
final class SegmentsTest extends TestCase {

    /** @var FakeWpdb */
    private $wpdb;

    protected function setUp(): void {
        $this->wpdb         = new FakeWpdb();
        $GLOBALS['wpdb']    = $this->wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress here.
        $this->wpdb->result = [];
        ( new \ReflectionProperty( SegmentStore::class, 'all' ) )->setValue( null, null );
        ( new \ReflectionProperty( CustomerEntity::class, 'collations' ) )->setValue( null, [ 'wp_wc_orders.billing_email' => 'utf8mb4_unicode_520_ci' ] );
    }

    protected function tearDown(): void {
        ( new \ReflectionProperty( SegmentStore::class, 'all' ) )->setValue( null, null );
        $GLOBALS['wpdb'] = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress here.
        ( new \ReflectionProperty( CustomerEntity::class, 'collations' ) )->setValue( null, [] );
    }

    /**
     * @param int   $id
     * @param array $rules
     */
    private function segments( int $id, array $rules ): void {
        $this->wpdb->result = [
            [
                'id'          => (string) $id,
                'name'        => 'VIP',
                'rules'       => wp_json_encode(
                    [
                        'match' => 'all',
                        'rules' => $rules,
                    ]
                ),
                'template_id' => 'vip',
            ],
        ];
    }

    /**
     * @param string $field
     * @param string $operator
     * @param mixed  $value
     */
    private static function rule( string $field, string $operator, $value ): array {
        return [
            'field'     => $field,
            'operator'  => $operator,
            'value'     => $value,
            'valueType' => 'value',
        ];
    }

    private static function customers(): CustomerEntity {
        $tables = array_fill_keys( [ 'orders', 'addresses', 'operational', 'meta', 'posts', 'postmeta' ], 'x' ) + [
            'users'    => 'wp_users',
            'usermeta' => 'wp_usermeta',
        ];
        return new CustomerEntity( true, $tables, 'wp_capabilities', [ 'wc-processing' ], [ 'wc-processing' ], fn() => 'utf8mb4_unicode_520_ci' );
    }

    public function test_a_segment_is_its_rules_as_a_subquery_and_a_gone_one_matches_no_one(): void {
        $this->segments( 5, [ self::rule( 'customer.total_spent', 'greater_than', '500' ) ] );
        list( $sql, $params ) = Segments::has( '5', self::customers(), 0 );
        $this->assertStringStartsWith( 'b.id IN (SELECT s.id FROM (SELECT b.id FROM (', $sql );
        $this->assertStringContainsString( '(COALESCE(so.spent, 0) + COALESCE(se.spent, 0) - COALESCE(sx.spent, 0)) > CAST(%s AS DECIMAL(26,8))', $sql );
        $this->assertSame( preg_match_all( '/%[sdi]/', $sql ), count( $params ) );
        $this->assertSame( [ '1 = 0', [] ], Segments::has( '6', self::customers(), 0 ) );
    }

    public function test_a_segment_that_reads_itself_is_refused(): void {
        $this->segments( 5, [ self::rule( 'customer.segments', 'matches_any', [ '5' ] ) ] );
        try {
            Segments::has( '5', self::customers(), 0 );
            $this->fail( 'A segment read itself.' );
        } catch ( InvalidQuery $e ) {
            $this->assertSame( esc_html( Messages::get( 'segmentLoop' ) ), $e->getMessage() );
        }
    }

    public function test_saving_rules_that_read_the_segment_being_saved_is_refused(): void {
        $this->segments( 5, [ self::rule( 'customer.total_spent', 'greater_than', '500' ) ] );
        $criteria = [
            'match' => 'all',
            'rules' => [ self::rule( 'customer.segments', 'matches_any', [ '5' ] ) ],
        ];
        $error    = Segments::check( $criteria, 5 );
        $this->assertInstanceOf( \WP_Error::class, $error );
        $this->assertSame( esc_html( Messages::get( 'segmentLoop' ) ), $error->get_error_message() );
        $this->assertSame(
            [
                'match' => 'all',
                'rules' => $criteria['rules'],
            ],
            Segments::check( $criteria, 0 )
        );
    }
}
