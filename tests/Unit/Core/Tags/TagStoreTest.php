<?php
namespace YayMatik\Tests\Unit\Core\Tags;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Workflow\Core\Data\EmailCustomer;
use YayMatik\Workflow\Core\Tags\TagKey;
use YayMatik\Workflow\Core\Tags\TagsNotReady;
use YayMatik\Workflow\Core\Tags\TagStore;

require_once dirname( __DIR__, 3 ) . '/Support/woocommerce-stubs.php';
require_once dirname( __DIR__, 3 ) . '/Support/order-util-stub.php';

/** Find, create and recreate by the suffix rules; whose customer links an account and a guest read; the one writer and its hook. */
final class TagStoreTest extends TestCase {

    private const VIP = [
        'id'      => '1',
        'tag_key' => 'vip',
        'name'    => 'VIP',
    ];

    /** @var FakeWpdb */
    private $db;

    /** @var array[] What the added hook got. */
    private $added = [];

    /** @var array The bootstrap's filters (Pro's modules), back after each test. */
    private $filters = [];

    protected function setUp(): void {
        $this->db = new FakeWpdb();
        // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the store reads the global.
        $GLOBALS['wpdb']                  = $this->db;
        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '18' ];
        $this->filters                    = $GLOBALS['yaymatik_test_filters'] ?? [];
        $GLOBALS['yaymatik_test_filters'] = [
            TagStore::ADDED_HOOK => [
                function ( array $args ) {
                    $this->added[] = $args;
                },
            ],
        ];
        $GLOBALS['yaymatik_test_users']   = [
            5 => (object) [
                'ID'         => 5,
                'user_email' => ' Ann@X.test ',
            ],
        ];
    }

    protected function tearDown(): void {
        // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the bootstrap's empty one.
        $GLOBALS['wpdb']                  = new FakeWpdb();
        $GLOBALS['yaymatik_test_filters'] = $this->filters;
        unset( $GLOBALS['yaymatik_test_options'], $GLOBALS['yaymatik_test_users'], $GLOBALS['yaymatik_test_hpos'] );
    }

    /** The SQL of every query() call (writes and transaction statements). */
    private function writes(): array {
        return array_values( array_map( fn( $call ) => $call[1], array_filter( $this->db->calls, fn( $call ) => 'query' === $call[0] ) ) );
    }

    /** The values of each tags insert. */
    private function inserted(): array {
        $rows = [];
        foreach ( $this->writes() as $sql ) {
            if ( preg_match( "/INSERT IGNORE INTO `wp_yaymatik_tags` \\(tag_key, name_key, name, created_at\\) VALUES \\('([^']*)', '([^']*)', '([^']*)'/u", $sql, $m ) ) {
                $rows[] = [ $m[1], $m[2], $m[3] ];
            }
        }
        return $rows;
    }

    public function test_a_new_name_makes_a_tag_whose_key_is_its_name_key(): void {
        $this->db->results = [ null, [], 1, self::VIP ];

        $this->assertSame( self::VIP, TagStore::find_or_create( ' VIP ' ) );
        $this->assertSame( [ [ 'vip', 'vip', 'VIP' ] ], $this->inserted() );
    }

    public function test_a_name_of_an_existing_tag_finds_it_in_any_spelling(): void {
        foreach ( [ 'vip', ' Vip ', 'VIP' ] as $spelling ) {
            $this->db->results = [ self::VIP ];
            $this->assertSame( self::VIP, TagStore::find_or_create( $spelling ), $spelling );
        }
        $this->assertSame( [], $this->inserted() );
        $this->assertStringContainsString( "WHERE `name_key` = 'vip'", $this->db->last_sql() );
    }

    public function test_a_new_tag_named_like_a_renamed_one_gets_the_next_key(): void {
        // Gold (key vip) was renamed; "VIP" is a free name but its key is taken.
        $this->db->results = [ null, [ 'vip' ], 1, self::VIP ];
        TagStore::find_or_create( 'VIP' );

        $this->assertSame( [ [ 'vip-2', 'vip', 'VIP' ] ], $this->inserted() );
    }

    public function test_a_name_that_differs_from_an_existing_tag_by_a_symbol_makes_a_new_tag(): void {
        // "A+" exists under its own name_key, so the lookup for "A" finds nothing and "A" is made.
        $plus = TagKey::from( 'A+' );
        $this->assertNotSame( 'a', $plus );
        $a                 = [
            'id'      => '2',
            'tag_key' => 'a',
            'name'    => 'A',
        ];
        $this->db->results = [ null, [], 1, $a ];

        $this->assertSame( $a, TagStore::find_or_create( 'A' ) );
        $this->assertSame( [ [ 'a', 'a', 'A' ] ], $this->inserted() );
        $sql = implode( "\n", array_map( fn( $call ) => (string) $call[1], $this->db->calls ) );
        $this->assertStringContainsString( "WHERE `name_key` = 'a'", $sql );
        $this->assertStringNotContainsString( $plus, $sql );
    }

    public function test_a_bad_name_is_refused_before_any_write(): void {
        $this->assertSame( 'yaymatik_tag_name', TagStore::find_or_create( str_repeat( 'x', 101 ) )->get_error_code() );
        $this->assertSame( [], $this->db->calls );
    }

    public function test_rename_to_a_name_another_tag_holds_is_409(): void {
        $this->db->results = [
            self::VIP,
            [
                'id'      => '2',
                'tag_key' => 'gold',
                'name'    => 'Gold',
            ],
        ];
        $error             = TagStore::rename( 'vip', 'gold' );

        $this->assertSame( 409, $error->get_error_data()['status'] );
        $this->assertSame( 'A tag with this name exists.', $error->get_error_message() );
        $this->assertSame( [], array_filter( $this->db->calls, fn( $call ) => 'update' === $call[0] ) );
    }

    public function test_a_rename_that_fails_on_the_database_throws_rather_than_saying_the_name_is_taken(): void {
        $this->db->updated = false;
        $this->db->results = [ self::VIP, null, null ];
        $this->expectException( \RuntimeException::class );
        TagStore::rename( 'vip', 'Gold' );
    }

    public function test_a_key_a_graph_could_not_have_made_is_refused_before_any_write(): void {
        foreach ( [ '', 'VIP', str_repeat( 'a', 101 ), '-vip' ] as $key ) {
            $this->assertSame( 'yaymatik_tag_key', TagStore::ensure( $key, 'VIP' )->get_error_code(), $key );
        }
        $this->assertSame( [], $this->db->calls );
    }

    public function test_a_case_change_of_its_own_name_is_allowed(): void {
        $this->db->results = [ self::VIP, self::VIP, [ 'name' => 'Vip' ] + self::VIP ];
        TagStore::rename( 'vip', 'Vip' );

        $update = array_values( array_filter( $this->db->calls, fn( $call ) => 'update' === $call[0] ) );
        $this->assertSame(
            [
                'name'     => 'Vip',
                'name_key' => 'vip',
            ],
            $update[0][2]
        );
    }

    public function test_a_deleted_tag_is_made_again_with_its_stored_key_and_name(): void {
        $this->db->results = [ null, null, 1, self::VIP ];

        $this->assertSame( self::VIP, TagStore::ensure( 'vip', 'VIP' ) );
        $this->assertSame( [ [ 'vip', 'vip', 'VIP' ] ], $this->inserted() );
    }

    public function test_a_recreated_tag_whose_name_is_held_keeps_its_key_and_takes_a_suffix(): void {
        // Gold (vip) was deleted; a newer "VIP" (vip-2) holds the name; then "VIP (2)" is held too.
        $held              = [ 'id' => '9' ];
        $this->db->results = [ null, $held, null, 1, self::VIP ];
        TagStore::ensure( 'vip', 'VIP' );
        $this->assertSame( [ [ 'vip', TagKey::from( 'VIP (2)' ), 'VIP (2)' ] ], $this->inserted() );

        $this->db          = new FakeWpdb();
        $GLOBALS['wpdb']   = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the store reads the global.
        $this->db->results = [ null, $held, $held, null, 1, self::VIP ];
        TagStore::ensure( 'vip', 'VIP' );
        $this->assertSame( [ [ 'vip', TagKey::from( 'VIP (3)' ), 'VIP (3)' ] ], $this->inserted() );
    }

    public function test_a_suffixed_name_of_100_characters_is_shortened_to_stay_within_100(): void {
        $name              = str_repeat( 'a', 100 );
        $this->db->results = [ null, [ 'id' => '9' ], null, 1, self::VIP ];
        TagStore::ensure( 'aaa', $name );

        $named = $this->inserted()[0][2];
        $this->assertSame( 100, mb_strlen( $named ) );
        $this->assertSame( str_repeat( 'a', 96 ) . ' (2)', $named );
    }

    public function test_two_recreates_of_one_key_at_once_end_with_the_winners_row(): void {
        // The loser's insert is ignored on the key; it reads the winner's row by that key.
        $this->db->results = [ null, null, 0, self::VIP ];

        $this->assertSame( self::VIP, TagStore::ensure( 'vip', 'VIP' ) );
        $this->assertCount( 1, $this->inserted() );
    }

    public function test_two_creates_of_one_name_at_once_end_with_the_winners_row(): void {
        $this->db->results = [ null, [], 0, self::VIP ];

        $this->assertSame( self::VIP, TagStore::find_or_create( 'VIP' ) );
        $this->assertCount( 1, $this->inserted() );
    }

    public function test_a_name_created_while_its_key_is_recreated_finds_that_tag(): void {
        // ensure( vip, "VIP" ) won the race: the name's insert is ignored and the name finds the recreated tag, so one tag.
        $this->db->results = [ null, [], 0, self::VIP ];
        $this->assertSame( self::VIP, TagStore::find_or_create( 'VIP' ) );

        // A recreate whose suffixed name a third request took tries the next suffix.
        $this->db          = new FakeWpdb();
        $GLOBALS['wpdb']   = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the store reads the global.
        $held              = [ 'id' => '9' ];
        $this->db->results = [ null, $held, null, 0, null, $held, $held, null, 1, self::VIP ];
        $this->assertSame( self::VIP, TagStore::ensure( 'vip', 'VIP' ) );
        $this->assertSame( [ [ 'vip', TagKey::from( 'VIP (2)' ), 'VIP (2)' ], [ 'vip', TagKey::from( 'VIP (3)' ), 'VIP (3)' ] ], $this->inserted() );
    }

    public function test_a_create_that_keeps_losing_gives_up_after_ten_tries(): void {
        $this->db->results = array_merge( ...array_fill( 0, 10, [ null, null, 0 ] ) );

        $this->assertSame( 'yaymatik_tag_busy', TagStore::ensure( 'vip', 'VIP' )->get_error_code() );
        $this->assertCount( 10, $this->inserted() );
    }

    public function test_delete_removes_links_and_tag_in_one_transaction(): void {
        $this->db->results = [ self::VIP, 1, 3, 1, 1 ];

        $this->assertTrue( TagStore::delete( 'vip' ) );
        $this->assertSame(
            [ 'START TRANSACTION', 'DELETE FROM `wp_yaymatik_tag_links` WHERE tag_id = 1', 'DELETE FROM `wp_yaymatik_tags` WHERE id = 1', 'COMMIT' ],
            $this->writes()
        );
    }

    public function test_a_failed_delete_rolls_back_and_keeps_the_tag(): void {
        $this->db->results = [ self::VIP, 1, false ];

        $this->assertFalse( TagStore::delete( 'vip' ) );
        $this->assertSame( [ 'START TRANSACTION', 'DELETE FROM `wp_yaymatik_tag_links` WHERE tag_id = 1', 'ROLLBACK' ], $this->writes() );
    }

    public function test_an_account_reads_its_own_links_and_its_account_emails_never_the_orders_billing_email(): void {
        $order = new \WC_Order(
            [
                'customer_id'   => 5,
                'billing_email' => 'typed@x.test',
            ]
        );
        $owner = TagStore::owner( $order );
        $this->assertSame(
            [
                'user_id' => 5,
                'email'   => 'ann@x.test',
            ],
            $owner
        );

        $this->db->result = [
            [
                'tag_key' => 'vip',
                'name'    => 'VIP',
            ],
        ];
        $this->assertSame( [ 'vip' => 'VIP' ], TagStore::customer_tags( $owner ) );
        $sql = $this->db->last_sql();
        $this->assertSame(
            "SELECT DISTINCT t.tag_key, t.name FROM `wp_yaymatik_tag_links` l JOIN `wp_yaymatik_tags` t ON t.id = l.tag_id WHERE l.object_type = 'customer'"
            . " AND ( ( 5 > 0 AND l.object_id = 5 AND l.email = '' ) OR ( 'ann@x.test' <> '' AND l.object_id = 0 AND l.email = 'ann@x.test' ) ) ORDER BY t.name",
            $sql
        );
        $this->assertStringNotContainsString( 'typed@x.test', $sql );
    }

    public function test_a_guest_reads_its_billing_emails_links_only(): void {
        foreach ( [
            'guest order'                          => new \WC_Order( [ 'billing_email' => 'G@x.test' ] ),
            'account holder checking out as guest' => new \WC_Order(
                [
                    'customer_id'   => 0,
                    'billing_email' => 'ann@x.test',
                ]
            ),
            'bounce by address'                    => new EmailCustomer( 'ann@x.test' ),
        ] as $case => $customer ) {
            $owner = TagStore::owner( $customer );
            $this->assertSame( 0, $owner['user_id'], $case );
            TagStore::customer_tags( $owner );
            $this->assertStringNotContainsString( 'l.object_id = 5', $this->db->last_sql(), $case );
            $this->assertStringNotContainsString( 'UNION', $this->db->last_sql(), $case );
        }
    }

    public function test_no_account_and_no_usable_email_is_no_owner(): void {
        $this->assertNull( TagStore::owner( new \WC_Order( [ 'billing_email' => '' ] ) ) );
        $this->assertNull( TagStore::owner( new EmailCustomer( 'not-an-email' ) ) );
        $this->assertNull( TagStore::owner( new EmailCustomer( 'a@' . str_repeat( 'b', 63 ) . '.' . str_repeat( 'c', 63 ) . '.' . str_repeat( 'd', 56 ) . '.test' ) ), 'a valid address of 191 characters' );
        $this->assertSame( 190, strlen( TagStore::owner( new EmailCustomer( 'a@' . str_repeat( 'b', 63 ) . '.' . str_repeat( 'c', 63 ) . '.' . str_repeat( 'd', 55 ) . '.test' ) )['email'] ) );
    }

    public function test_an_account_whose_user_is_gone_or_whose_email_changed_reads_what_it_has_now(): void {
        $this->assertSame(
            [
                'user_id' => 7,
                'email'   => '',
            ],
            TagStore::owner( new \WC_Order( [ 'customer_id' => 7 ] ) )
        );
        TagStore::customer_tags( TagStore::owner( new \WC_Order( [ 'customer_id' => 7 ] ) ) );
        $this->assertStringNotContainsString( 'UNION', $this->db->last_sql() );

        $GLOBALS['yaymatik_test_users'][5]->user_email = 'new@x.test';
        $this->assertSame( 'new@x.test', TagStore::owner( new \WC_Order( [ 'customer_id' => 5 ] ) )['email'] );
    }

    public function test_add_writes_the_account_or_the_email_and_fires_once_per_real_insert(): void {
        $account           = TagStore::owner( new \WC_Order( [ 'customer_id' => 5 ] ) );
        $this->db->results = [ [], 1 ];
        $this->assertTrue( TagStore::add_customer( $account, self::VIP ) );
        $this->assertStringContainsString( "SELECT id, 'customer', 5, '',", $this->db->last_sql() );
        $this->assertStringEndsWith( 'FROM `wp_yaymatik_tags` WHERE id = 1', $this->db->last_sql(), 'a tag deleted since it was read gets no link' );

        $guest             = TagStore::owner( new EmailCustomer( 'g@x.test' ) );
        $this->db->results = [ 1, 0 ];
        $this->assertTrue( TagStore::add_customer( $guest, self::VIP ) );
        $this->assertStringContainsString( "SELECT id, 'customer', 0, 'g@x.test',", $this->db->last_sql() );
        $this->assertFalse( TagStore::add_customer( $guest, self::VIP ), 'the link exists, or another request made it' );

        $this->assertSame(
            [
                [
                    'user_id' => 5,
                    'email'   => '',
                    'tag'     => 'vip',
                    'name'    => 'VIP',
                ],
                [
                    'user_id' => 0,
                    'email'   => 'g@x.test',
                    'tag'     => 'vip',
                    'name'    => 'VIP',
                ],
            ],
            $this->added
        );
    }

    public function test_an_account_that_reads_the_tag_through_its_email_gets_no_second_link(): void {
        $this->db->results = [
            [
                [
                    'tag_key' => 'vip',
                    'name'    => 'VIP',
                ],
            ],
        ];

        $this->assertFalse( TagStore::add_customer( TagStore::owner( new \WC_Order( [ 'customer_id' => 5 ] ) ), self::VIP ) );
        $this->assertSame( [], $this->writes() );
        $this->assertSame( [], $this->added );
    }

    public function test_remove_clears_what_the_read_returns(): void {
        $this->db->results = [ self::VIP, 2 ];
        $this->assertTrue( TagStore::remove_customer( TagStore::owner( new \WC_Order( [ 'customer_id' => 5 ] ) ), 'vip' ) );
        $this->assertSame( "DELETE FROM `wp_yaymatik_tag_links` WHERE tag_id = 1 AND object_type = 'customer' AND ( ( 5 > 0 AND object_id = 5 AND email = '' ) OR ( 'ann@x.test' <> '' AND object_id = 0 AND email = 'ann@x.test' ) )", $this->db->last_sql() );

        $this->db->results = [ self::VIP, 0 ];
        $this->assertFalse( TagStore::remove_customer( TagStore::owner( new EmailCustomer( 'g@x.test' ) ), 'vip' ) );
        $this->assertSame( "DELETE FROM `wp_yaymatik_tag_links` WHERE tag_id = 1 AND object_type = 'customer' AND ( ( 0 > 0 AND object_id = 0 AND email = '' ) OR ( 'g@x.test' <> '' AND object_id = 0 AND email = 'g@x.test' ) )", $this->db->last_sql() );
    }

    public function test_a_failed_write_throws_rather_than_reading_as_no_change(): void {
        $this->db->results = [ false ];
        $this->expectException( \RuntimeException::class );
        TagStore::add_order( 3, self::VIP );
    }

    public function test_not_ready_reads_and_writes_throw_and_delete_hooks_do_nothing(): void {
        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '17' ];
        foreach ( [
            fn() => TagStore::customer_tags( TagStore::owner( new EmailCustomer( 'g@x.test' ) ) ),
            fn() => TagStore::order_tags( 3 ),
            fn() => TagStore::find_or_create( 'VIP' ),
        ] as $i => $read ) {
            try {
                $read();
                $this->fail( "call {$i} did not throw" );
            } catch ( TagsNotReady $e ) {
                $this->assertStringContainsString( 'being set up', $e->getMessage() );
            }
        }
        TagStore::forget_user( 5 );
        TagStore::forget_order( 3 );
        $this->assertSame( [], $this->db->calls );
    }

    public function test_a_deleted_user_loses_its_account_links_only(): void {
        $GLOBALS['yaymatik_test_filters'] = [];
        TagStore::register();
        $this->assertArrayHasKey( 'remove_user_from_blog', $GLOBALS['yaymatik_test_filters'], 'a network delete removes the user from each site through it' );
        TagStore::forget_user( 5 );
        $this->assertSame( "DELETE FROM `wp_yaymatik_tag_links` WHERE object_type = 'customer' AND object_id = 5 AND email = ''", $this->db->last_sql() );
    }

    public function test_a_deleted_post_drops_order_links_only_when_posts_hold_the_orders(): void {
        $order = (object) [ 'post_type' => 'shop_order' ];

        $GLOBALS['yaymatik_test_hpos'] = true;
        TagStore::deleted_post( 3, $order );
        $this->assertSame( [], $this->db->calls, 'HPOS: a backup or placeholder post' );

        $GLOBALS['yaymatik_test_hpos'] = false;
        TagStore::deleted_post( 4, (object) [ 'post_type' => 'post' ] );
        $this->assertSame( [], $this->db->calls, 'not an order' );
        TagStore::deleted_post( 3, $order );
        $this->assertSame( "DELETE FROM `wp_yaymatik_tag_links` WHERE object_type = 'order' AND object_id = 3 AND email = ''", $this->db->last_sql() );
    }
}
