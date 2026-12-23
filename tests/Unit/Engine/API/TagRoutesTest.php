<?php
namespace YayMatik\Tests\Unit\Engine\API;

use PHPUnit\Framework\TestCase;
use YayMatik\Engine\API\TagRoutes;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Workflow\Core\Tags\TagUsage;

/** The Tags page's routes: admins only, a page with counts, 409 on a taken name, delete in one transaction. */
final class TagRoutesTest extends TestCase {

    /** @var FakeWpdb */
    private $db;

    protected function setUp(): void {
        $this->db = new FakeWpdb();
        // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the store reads the global.
        $GLOBALS['wpdb']                  = $this->db;
        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '18' ];
    }

    protected function tearDown(): void {
        // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the bootstrap's empty one.
        $GLOBALS['wpdb']                  = new FakeWpdb();
        $GLOBALS['yaymatik_test_options'] = [];
        unset( $GLOBALS['yaymatik_test_caps'] );
    }

    public function test_every_route_needs_the_settings_capability_so_a_shop_manager_gets_403(): void {
        TagRoutes::get_instance()->register_routes();
        $handlers = array_merge( $GLOBALS['yaymatik_test_routes']['yaymatik/v1/tags'], $GLOBALS['yaymatik_test_routes']['yaymatik/v1/tags/(?P<key>[a-z0-9][a-z0-9-]{0,99})'] );

        $this->assertCount( 4, $handlers );
        foreach ( $handlers as $handler ) {
            $GLOBALS['yaymatik_test_caps'] = [ 'manage_woocommerce', 'edit_shop_orders' ];
            $this->assertFalse( call_user_func( $handler['permission_callback'] ), $handler['methods'] );
            $GLOBALS['yaymatik_test_caps'] = [ 'manage_options' ];
            $this->assertTrue( call_user_func( $handler['permission_callback'] ), $handler['methods'] );
        }
    }

    public function test_a_page_has_each_tags_links_by_kind_from_one_grouped_query(): void {
        $this->db->results = [
            [
                [
                    'id'      => '1',
                    'tag_key' => 'vip',
                    'name'    => 'VIP',
                ],
                [
                    'id'      => '2',
                    'tag_key' => 'rush',
                    'name'    => 'Rush',
                ],
            ],
            [
                [
                    'tag_id'      => '1',
                    'object_type' => 'customer',
                    'links'       => '3',
                ],
                [
                    'tag_id'      => '2',
                    'object_type' => 'order',
                    'links'       => '5',
                ],
            ],
            [],
        ];
        $page              = TagRoutes::get_instance()->page(
            new \WP_REST_Request(
                [
                    'term' => '',
                    'page' => 1,
                ]
            )
        );

        $this->assertSame( [ 3, 0 ], array_column( $page['items'], 'customers' ) );
        $this->assertSame( [ 0, 5 ], array_column( $page['items'], 'orders' ) );
        $this->assertFalse( $page['hasMore'] );
        $grouped = array_values( array_filter( array_column( $this->db->calls, 1 ), fn( $sql ) => is_string( $sql ) && false !== strpos( $sql, 'GROUP BY' ) ) );
        $this->assertSame( [ 'SELECT tag_id, object_type, COUNT(*) AS links FROM `wp_yaymatik_tag_links` WHERE tag_id IN (1,2) GROUP BY tag_id, object_type' ], $grouped );
    }

    public function test_a_rename_to_a_taken_name_is_409(): void {
        $this->db->results = [
            [
                'id'      => '1',
                'tag_key' => 'vip',
                'name'    => 'VIP',
            ],
            [
                'id'      => '2',
                'tag_key' => 'gold',
                'name'    => 'Gold',
            ],
        ];
        $error             = TagRoutes::get_instance()->rename(
            new \WP_REST_Request(
                [
                    'key'  => 'vip',
                    'name' => 'GOLD',
                ]
            )
        );

        $this->assertSame( 409, $error->get_error_data()['status'] );
        $this->assertSame( 'A tag with this name exists.', $error->get_error_message() );
    }

    public function test_delete_removes_the_links_with_the_tag_and_a_failure_is_500(): void {
        $tag               = [
            'id'      => '1',
            'tag_key' => 'vip',
            'name'    => 'VIP',
        ];
        $this->db->results = [ $tag, 1, 4, 1, 1 ];
        $this->assertSame( [ 'deleted' => true ], TagRoutes::get_instance()->delete( new \WP_REST_Request( [ 'key' => 'vip' ] ) ) );
        $this->assertContains( 'DELETE FROM `wp_yaymatik_tag_links` WHERE tag_id = 1', array_column( $this->db->calls, 1 ) );

        $this->db->results = [ $tag, 1, false ];
        $this->assertSame( 500, TagRoutes::get_instance()->delete( new \WP_REST_Request( [ 'key' => 'vip' ] ) )->get_error_data()['status'] );
    }

    public function test_before_the_tables_are_installed_the_page_says_so(): void {
        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '17' ];
        $error                            = TagRoutes::get_instance()->page(
            new \WP_REST_Request(
                [
                    'term' => '',
                    'page' => 1,
                ]
            )
        );

        $this->assertSame( 503, $error->get_error_data()['status'] );
        $this->assertSame( 'Tags are being set up; reload in a minute.', $error->get_error_message() );
    }

    public function test_usage_reads_tag_steps_and_tag_rules_at_any_depth(): void {
        $rule  = fn( string $field, array $value ) => [
            'field'     => $field,
            'operator'  => 'matches_any',
            'value'     => $value,
            'valueType' => 'value',
        ];
        $node  = fn( string $block, array $config ) => [
            'data' => [
                'block'  => $block,
                'config' => $config,
            ],
        ];
        $graph = [
            'nodes' => [
                $node( 'customer_tag_added', [ 'tag' => 'trigger-tag' ] ),
                $node(
                    'add_order_tag',
                    [
                        'tag'  => 'rush',
                        'name' => 'Rush',
                    ]
                ),
                $node(
                    'condition',
                    [
                        'match' => 'all',
                        'rules' => [
                            $rule( 'order.customer.tags', [ 'vip' ] ),
                            [
                                'match' => 'any',
                                'rules' => [ $rule( 'order.tags', [ 'nested' ] ) ],
                            ],
                        ],
                    ]
                ),
                $node( 'switch', [ 'cases' => [ [ 'rules' => [ $rule( 'customer.tags', [ 'in-switch' ] ) ] ] ] ] ),
                $node( 'get_customers', [ 'query' => [ 'rules' => [ $rule( 'customer.tags', [ 'in-filter' ] ) ] ] ] ),
                $node( 'condition', [ 'rules' => [ $rule( 'order.product_ids', [ '12' ] ) ] ] ),
                $node( 'add_customer_tag', [ 'tag' => '' ] ),
            ],
        ];

        $this->assertEqualsCanonicalizing( [ 'trigger-tag', 'rush', 'vip', 'nested', 'in-switch', 'in-filter' ], TagUsage::keys( $graph ) );
    }
}
