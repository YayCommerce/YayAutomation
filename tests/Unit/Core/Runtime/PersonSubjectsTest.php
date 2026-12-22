<?php
namespace YayMatik\Tests\Unit\Core\Runtime;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Workflow\Core\Runtime\PersonSubjects;

require_once dirname( __DIR__, 3 ) . '/Support/woocommerce-stubs.php';

/** Whose subjects a person's email finds: strictly for export and erase, wider only to stop waiting runs. */
final class PersonSubjectsTest extends TestCase {

    protected function setUp(): void {
        // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress here.
        $GLOBALS['wpdb']                       = new FakeWpdb();
        $GLOBALS['yaymatik_test_order_ids']    = [ 31 ];
        $GLOBALS['yaymatik_test_users']        = [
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
}
