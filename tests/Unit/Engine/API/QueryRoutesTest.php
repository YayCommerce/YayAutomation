<?php
namespace YayMatik\Tests\Unit\Engine\API;

use PHPUnit\Framework\TestCase;
use YayMatik\Engine\API\QueryRoutes;
use YayMatik\Tests\Support\FakeWpdb;

require_once dirname( __DIR__, 3 ) . '/Support/woocommerce-stubs.php';
require_once dirname( __DIR__, 3 ) . '/Support/order-util-stub.php';

/** The preview of a Get data step: who may ask, what it refuses, the rows and the capped count. */
final class QueryRoutesTest extends TestCase {

    /** @var FakeWpdb */
    private $db;

    protected function setUp(): void {
        $this->db        = new FakeWpdb();
        $GLOBALS['wpdb'] = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress here.
    }

    protected function tearDown(): void {
        unset( $GLOBALS['wpdb'], $GLOBALS['yaymatik_test_routes'], $GLOBALS['yaymatik_test_caps'] );
    }

    private function preview( array $body ) {
        return QueryRoutes::get_instance()->preview( new \WP_REST_Request( $body ) );
    }

    private static function config( array $rules = [] ): array {
        return [
            'match' => 'all',
            'rules' => $rules,
            'sort'  => 'desc',
        ];
    }

    public function test_it_needs_the_capability_that_reads_store_orders(): void {
        QueryRoutes::get_instance()->register_routes();
        $route = $GLOBALS['yaymatik_test_routes']['yaymatik/v1/query/preview'];

        $this->assertFalse( call_user_func( $route['permission_callback'] ) );
        $GLOBALS['yaymatik_test_caps'] = [ 'manage_woocommerce' ];
        $this->assertTrue( call_user_func( $route['permission_callback'] ) );
    }

    public function test_a_step_that_is_not_a_get_data_step_is_refused(): void {
        $found = $this->preview(
            [
                'step'   => 'send_email',
                'config' => [],
            ]
        );

        $this->assertInstanceOf( \WP_Error::class, $found );
        $this->assertSame( 400, $found->get_error_data()['status'] );
    }

    public function test_a_filter_on_a_field_that_cannot_be_queried_is_refused(): void {
        $found = $this->preview(
            [
                'step'   => 'get_orders',
                'config' => self::config(
                    [
                        [
                            'field'    => 'order.items_count',
                            'operator' => 'greater_than',
                            'value'    => '1',
                        ],
                    ]
                ),
            ]
        );

        $this->assertInstanceOf( \WP_Error::class, $found );
        $this->assertSame( 400, $found->get_error_data()['status'] );
        $this->assertSame( [], $this->db->calls, 'nothing is read for a refused filter' );
    }

    public function test_it_gives_the_first_rows_and_a_count_capped_past_1000(): void {
        $this->db->results = [ [ '30', '20', '10' ], '1001' ];
        $found             = $this->preview(
            [
                'step'   => 'get_orders',
                'config' => self::config(),
            ]
        );

        $this->assertSame( [ 30, 20, 10 ], array_column( $found['rows'], 'id' ) );
        $this->assertSame( 1001, $found['count'] );
        $this->assertStringContainsString( 'LIMIT 5', $this->db->calls[0][1], 'a constant number of rows' );
        $this->assertStringContainsString( 'LIMIT 1001', $this->db->calls[1][1], 'the count never reads past the cap' );
        $this->assertStringNotContainsString( 'max_id', implode( ' ', array_column( $this->db->calls, 1 ) ) );
    }

    public function test_blank_rules_a_form_leaves_are_not_filters(): void {
        $this->db->results = [ [], '0' ];
        $found             = $this->preview(
            [
                'step'   => 'get_orders',
                'config' => self::config(
                    [
                        [
                            'field'    => '',
                            'operator' => '',
                            'value'    => '',
                        ],
                    ]
                ),
            ]
        );

        $this->assertNotInstanceOf( \WP_Error::class, $found );
    }
}
