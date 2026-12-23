<?php
namespace YayMatik\Tests\Unit\Engine\BEPages;

use PHPUnit\Framework\TestCase;
use YayMatik\Engine\BEPages\OrderTagsBox;
use YayMatik\Tests\Support\FakeOrder;
use YayMatik\Tests\Support\FakeWpdb;

require_once dirname( __DIR__, 3 ) . '/Support/woocommerce-stubs.php';

/** The order box saves a diff, only from its own form, for whoever WooCommerce lets edit the order. */
final class OrderTagsBoxTest extends TestCase {

    /** @var FakeWpdb */
    private $db;

    protected function setUp(): void {
        $this->db = new FakeWpdb();
        // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the store reads the global.
        $GLOBALS['wpdb']                  = $this->db;
        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '18' ];
        $GLOBALS['yaymatik_test_caps']    = [ 'edit_shop_order' ];
        FakeOrder::$found                 = [
            7 => new FakeOrder(
                [
                    'id'   => 7,
                    'type' => 'shop_order',
                ]
            ),
        ];
    }

    protected function tearDown(): void {
        // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the bootstrap's empty one.
        $GLOBALS['wpdb']                  = new FakeWpdb();
        $GLOBALS['yaymatik_test_options'] = [];
        FakeOrder::$found                 = [];
        $_POST                            = [];
        unset( $GLOBALS['yaymatik_test_caps'], $GLOBALS['yaymatik_test_caps_asked'] );
    }

    /**
     * The box's form as posted.
     *
     * @param string[] $shown
     * @param string[] $picked
     * @param array    $more
     */
    private static function post( array $shown, array $picked, array $more = [] ): void {
        $_POST = $more + [
            'yaymatik_order_tags_nonce' => 'nonce:yaymatik_order_tags',
            'yaymatik_order_tags_box'   => '1',
            'yaymatik_order_tags_shown' => implode( ',', $shown ),
        ] + ( $picked ? [ 'yaymatik_order_tags' => $picked ] : [] );
    }

    /** Each write's SQL. */
    private function writes(): array {
        return array_values( array_filter( array_column( $this->db->calls, 1 ), fn( $sql ) => is_string( $sql ) && preg_match( '/^(INSERT|DELETE)/', $sql ) ) );
    }

    /**
     * @param string $key
     */
    private static function tag( string $key ): array {
        return [
            'id'      => 'rush' === $key ? '2' : '1',
            'tag_key' => $key,
            'name'    => ucfirst( $key ),
        ];
    }

    public function test_it_adds_what_was_picked_and_removes_what_was_taken_out_keeping_a_tag_added_meanwhile(): void {
        // Shown: vip, rush. Submitted: vip, fragile. A workflow added `gift` while the page was open: in neither list.
        self::post( [ 'vip', 'rush' ], [ 'vip', 'fragile' ] );
        $this->db->results = [ self::tag( 'fragile' ), 1, self::tag( 'rush' ), 1 ];
        OrderTagsBox::save( 7 );

        $writes = $this->writes();
        $this->assertCount( 2, $writes );
        $this->assertStringStartsWith( 'INSERT IGNORE INTO `wp_yaymatik_tag_links`', $writes[0] );
        $this->assertSame( "DELETE FROM `wp_yaymatik_tag_links` WHERE tag_id = 2 AND object_type = 'order' AND object_id = 7", $writes[1] );
        $this->assertStringNotContainsString( 'gift', implode( ' ', array_column( $this->db->calls, 1 ) ) );
    }

    public function test_removing_the_last_tag_posts_nothing_but_the_marker_makes_it_none(): void {
        self::post( [ 'vip' ], [] );
        $this->db->results = [ self::tag( 'vip' ), 1 ];
        OrderTagsBox::save( 7 );

        $this->assertSame( [ "DELETE FROM `wp_yaymatik_tag_links` WHERE tag_id = 1 AND object_type = 'order' AND object_id = 7" ], $this->writes() );
    }

    public function test_without_the_marker_nothing_is_touched(): void {
        $_POST = [ 'yaymatik_order_tags_nonce' => 'nonce:yaymatik_order_tags' ];
        OrderTagsBox::save( 7 );
        $this->assertSame( [], $this->db->calls );
    }

    public function test_a_missing_or_bad_nonce_saves_nothing(): void {
        self::post( [ 'vip' ], [], [ 'yaymatik_order_tags_nonce' => 'nonce:other' ] );
        OrderTagsBox::save( 7 );
        unset( $_POST['yaymatik_order_tags_nonce'] );
        OrderTagsBox::save( 7 );
        $this->assertSame( [], $this->db->calls );
    }

    public function test_a_user_without_the_order_screens_capability_saves_nothing(): void {
        $GLOBALS['yaymatik_test_caps'] = [ 'read', 'manage_options_without_orders' ];
        self::post( [ 'vip' ], [] );
        OrderTagsBox::save( 7 );
        $this->assertSame( [], $this->db->calls );
    }

    public function test_manage_woocommerce_alone_is_enough_and_the_settings_capability_is_not_needed(): void {
        $GLOBALS['yaymatik_test_caps']       = [ 'manage_woocommerce' ];
        $GLOBALS['yaymatik_test_caps_asked'] = [];
        self::post( [ 'vip' ], [] );
        $this->db->results = [ self::tag( 'vip' ), 1 ];
        OrderTagsBox::save( 7 );
        $this->assertCount( 1, $this->writes() );
        $this->assertNotContains( 'manage_options', $GLOBALS['yaymatik_test_caps_asked'] );
        $this->assertSame( [ 'edit_shop_order', 'manage_woocommerce' ], $GLOBALS['yaymatik_test_caps_asked'] );
    }

    public function test_a_typed_name_is_found_or_made_on_save(): void {
        self::post( [], [ 'new:  Rush   order ' ] );
        $this->db->results = [ null, [], 1, self::tag( 'rush-order' ), 1 ];
        OrderTagsBox::save( 7 );

        $writes = $this->writes();
        $this->assertStringContainsString( "VALUES ('rush-order', 'rush-order', 'Rush order',", $writes[0] );
        $this->assertStringStartsWith( 'INSERT IGNORE INTO `wp_yaymatik_tag_links`', $writes[1] );
    }

    public function test_a_tag_storage_error_is_logged_and_the_order_still_saves(): void {
        self::post( [ 'vip' ], [] );
        $this->db->results = [ self::tag( 'vip' ), false ];
        OrderTagsBox::save( 7 );
        $this->assertCount( 1, $this->writes(), 'tried, failed, no exception out of the hook' );
    }

    public function test_a_value_that_is_not_a_key_or_a_new_name_is_ignored(): void {
        self::post( [ 'VIP; DROP' ], [ '<b>x</b>', 'Not A Key' ] );
        OrderTagsBox::save( 7 );
        $this->assertSame( [], $this->writes() );
    }
}
