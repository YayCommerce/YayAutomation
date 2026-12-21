<?php
namespace YayMatik\Tests\Unit\Engine\API;

use PHPUnit\Framework\TestCase;
use YayMatik\Engine\API\SearchRoutes;
use YayMatik\Tests\Support\FakeWpdb;

/** /search/tags: pages of names by term, and saved keys by include[]. */
final class SearchRoutesTest extends TestCase {

    /** @var FakeWpdb */
    private $db;

    protected function setUp(): void {
        $this->db = new FakeWpdb();
        // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the store reads the global.
        $GLOBALS['wpdb']                  = $this->db;
        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '13' ];
    }

    protected function tearDown(): void {
        // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the bootstrap's empty one.
        $GLOBALS['wpdb']                  = new FakeWpdb();
        $GLOBALS['yaymatik_test_options'] = [];
    }

    /**
     * @param array $params
     */
    private function search( array $params ) {
        return SearchRoutes::get_instance()->search( new \WP_REST_Request( $params + [ 'type' => 'tags' ] ) );
    }

    /**
     * @param int $count
     */
    private static function rows( int $count ): array {
        return array_map(
            fn( int $i ) => [
                'id'      => (string) $i,
                'tag_key' => "t{$i}",
                'name'    => "T{$i}",
            ],
            range( 1, $count )
        );
    }

    public function test_a_page_is_20_names_with_the_key_as_value_and_a_21st_says_there_is_more(): void {
        $this->db->results = [ self::rows( 21 ) ];
        $page              = $this->search(
            [
                'term'    => 'v_p',
                'page'    => 2,
                'include' => [],
            ]
        );

        $this->assertCount( 20, $page['items'] );
        $this->assertSame(
            [
                'value' => 't1',
                'label' => 'T1',
            ],
            $page['items'][0]
        );
        $this->assertTrue( $page['hasMore'] );
        $this->assertSame( "SELECT id, tag_key, name FROM `wp_yaymatik_tags` WHERE name LIKE '%v\\\\_p%' ORDER BY name, id LIMIT 21 OFFSET 20", $this->db->last_sql() );
    }

    public function test_saved_keys_get_their_names_and_a_deleted_one_is_left_out(): void {
        $this->db->results = [ self::rows( 1 ) ];
        $page              = $this->search(
            [
                'term'    => '',
                'page'    => 1,
                'include' => [ 't1', 'gone' ],
            ]
        );

        $this->assertSame( [ 't1' ], array_column( $page['items'], 'value' ) );
        $this->assertFalse( $page['hasMore'] );
        $this->assertSame( "SELECT id, tag_key, name FROM `wp_yaymatik_tags` WHERE tag_key IN ('t1','gone')", $this->db->last_sql() );
    }

    public function test_before_the_tables_are_installed_it_says_so(): void {
        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '12' ];
        $error                            = $this->search(
            [
                'term'    => '',
                'page'    => 1,
                'include' => [],
            ]
        );

        $this->assertSame( 503, $error->get_error_data()['status'] );
        $this->assertSame( [], $this->db->calls );
    }
}
