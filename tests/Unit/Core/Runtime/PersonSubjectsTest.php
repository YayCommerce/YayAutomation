<?php
namespace YayMatik\Tests\Unit\Core\Runtime;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Workflow\Core\Runtime\PersonSubjects;
use YayMatik\Workflow\Core\Storage\TriggerClaimStore;

require_once dirname( __DIR__, 3 ) . '/Support/woocommerce-stubs.php';

/** Whose subjects a person's email finds: strictly for export and erase, wider only to stop waiting runs; a run's customer for Stop waiting runs. */
final class PersonSubjectsTest extends TestCase {

    protected function setUp(): void {
        // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress here.
        $GLOBALS['wpdb']                    = new FakeWpdb();
        $GLOBALS['yaymatik_test_order_ids'] = [ 31 ];
        $GLOBALS['yaymatik_test_users']     = [
            // A: the address is its login email.
            7 => (object) [
                'ID'         => 7,
                'user_email' => 'ann@x.test',
                'meta'       => [ 'billing_email' => 'ann@x.test' ],
            ],
            // B: someone else's account whose billing email is the address.
            8 => (object) [
                'ID'         => 8,
                'user_email' => 'bea@y.test',
                'meta'       => [ 'billing_email' => 'ann@x.test' ],
            ],
        ];
        $GLOBALS['yaymatik_test_comment_queries'] = [];
    }

    protected function tearDown(): void {
        // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the bootstrap's empty one.
        $GLOBALS['wpdb'] = new FakeWpdb();
        unset( $GLOBALS['yaymatik_test_order_ids'], $GLOBALS['yaymatik_test_users'], $GLOBALS['yaymatik_test_comment_queries'], $GLOBALS['yaymatik_test_order_queries'] );
    }

    /** User ids the review lookups asked about. */
    private static function review_users(): array {
        return array_values( array_filter( array_column( $GLOBALS['yaymatik_test_comment_queries'], 'user_id' ) ) );
    }

    public function test_the_strict_set_never_holds_an_account_found_by_its_billing_email(): void {
        $subjects = PersonSubjects::for_email( 'ann@x.test' );

        $this->assertContains( 'order:31', $subjects );
        $this->assertContains( 'user:7', $subjects );
        $this->assertNotContains( 'user:8', $subjects, 'B is only billed to the address' );
        $this->assertSame( [ 7 ], self::review_users(), 'reviews by A only' );
    }

    public function test_the_waiting_set_adds_accounts_billed_to_the_address(): void {
        $subjects = PersonSubjects::waiting_for_email( 'ann@x.test' );

        $this->assertContains( 'user:7', $subjects );
        $this->assertContains( 'user:8', $subjects, 'B’s waiting runs mail the address' );
        $this->assertSame( [ 7, 8 ], self::review_users() );
    }

    public function test_the_erase_lookup_stays_strict_and_unbounded(): void {
        PersonSubjects::for_email( 'ann@x.test' );

        $this->assertSame( 'ann@x.test', $GLOBALS['yaymatik_test_order_queries'][0]['customer'] );
        $this->assertSame( -1, $GLOBALS['yaymatik_test_order_queries'][0]['limit'] );
        $this->assertArrayNotHasKey( 'number', $GLOBALS['yaymatik_test_comment_queries'][0] );
    }

    public function test_the_stop_lookup_reads_orders_by_email_and_account_and_is_bounded(): void {
        $subjects = PersonSubjects::for_stop( 'ann@x.test', 5 );

        $query = $GLOBALS['yaymatik_test_order_queries'][0];
        $this->assertSame( [ 'ann@x.test', 5 ], $query['customer'], 'an order the account placed under another billing email' );
        $this->assertSame( [ 500, 'date', 'DESC' ], [ $query['limit'], $query['orderby'], $query['order'] ] );
        $this->assertSame( [ 100, 100 ], array_column( $GLOBALS['yaymatik_test_comment_queries'], 'number' ) );
        $this->assertSame( [ 'order:31', 'user:5', TriggerClaimStore::email_key( 'ann@x.test' ) ], $subjects, 'only the account given, never one found by email' );
    }

    public function test_an_account_with_no_email_reads_nothing_by_email(): void {
        $subjects = PersonSubjects::for_stop( '', 5 );

        $this->assertSame( 5, $GLOBALS['yaymatik_test_order_queries'][0]['customer'] );
        $this->assertSame( [ [ 'user_id' => 5 ] ], array_map( fn( array $query ) => array_intersect_key( $query, array_flip( [ 'user_id', 'author_email' ] ) ), $GLOBALS['yaymatik_test_comment_queries'] ) );
        $this->assertSame( [], $GLOBALS['wpdb']->calls, 'no carts by email' );
        $this->assertSame( [ 'order:31', 'user:5' ], $subjects, 'no claim key of an empty email' );
    }

    public function test_a_guest_has_no_account_subject(): void {
        $subjects = PersonSubjects::for_stop( 'ann@x.test', 0 );

        $this->assertSame( 'ann@x.test', $GLOBALS['yaymatik_test_order_queries'][0]['customer'] );
        $this->assertSame( [ 'ann@x.test' ], array_column( $GLOBALS['yaymatik_test_comment_queries'], 'author_email' ) );
        $this->assertSame( [], array_column( $GLOBALS['yaymatik_test_comment_queries'], 'user_id' ) );
        $this->assertNotContains( 'user:0', $subjects );
    }
}
