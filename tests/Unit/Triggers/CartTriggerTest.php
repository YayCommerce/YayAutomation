<?php
namespace YayMatik\Tests\Unit\Triggers;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Workflow\Core\Storage\Settings;
use YayMatik\Workflow\Triggers\CartAbandoned;
use YayMatik\Workflow\Triggers\CheckoutAbandoned;

/** Cart triggers: each listens to its own kind of abandon and starts a cart's one series. */
final class CartTriggerTest extends TestCase {

    /** @var FakeWpdb */
    private $db;

    protected function setUp(): void {
        $this->db = new FakeWpdb();
        // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress here.
        $GLOBALS['wpdb']                  = $this->db;
        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '19' ];
    }

    protected function tearDown(): void {
        unset( $GLOBALS['yaymatik_test_filters']['yaymatik_cart_abandoned'] );
        // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress here.
        $GLOBALS['wpdb'] = new FakeWpdb();
        unset( $GLOBALS['yaymatik_test_options'] );
    }

    public function test_each_trigger_emits_only_its_own_kind(): void {
        $emitted = [];
        ( new CartAbandoned() )->listen(
            function ( array $args ) use ( &$emitted ) {
                $emitted[] = [ 'cart', $args['cart_id'] ];
            }
        );
        ( new CheckoutAbandoned() )->listen(
            function ( array $args ) use ( &$emitted ) {
                $emitted[] = [ 'checkout', $args['cart_id'] ];
            }
        );

        do_action( 'yaymatik_cart_abandoned', 4, 'checkout_abandoned' );
        do_action( 'yaymatik_cart_abandoned', 5, 'cart_abandoned' );

        $this->assertSame( [ [ 'checkout', 4 ], [ 'cart', 5 ] ], $emitted );
    }

    public function test_claim_starts_the_series_only_on_a_cart_without_one(): void {
        $row               = [
            'id'     => '7',
            'email'  => 'ann@x.test',
            'status' => 'abandoned',
        ];
        $this->db->results = [ $row, null, null, 1 ];
        $this->assertTrue( ( new CheckoutAbandoned() )->claim( [ 'cart_id' => 7 ] ) );
        $this->assertMatchesRegularExpression( "/^UPDATE `wp_yaymatik_carts` SET series_at = '[0-9: -]+', abandoned_at = '[0-9: -]+', abandon_trigger = 'checkout_abandoned' WHERE id = 7 AND series_at IS NULL AND status <> 'ordered'$/", $this->db->last_sql() );

        // Another series or an order came first: the UPDATE changes nothing.
        $this->db->results = [ $row, null, null, 0 ];
        $this->assertFalse( ( new CartAbandoned() )->claim( [ 'cart_id' => 7 ] ) );
    }

    public function test_each_refusal_has_its_reason_and_starts_no_series(): void {
        $row     = [
            'id'       => '7',
            'email'    => 'ann@x.test',
            'status'   => 'abandoned',
            'order_id' => '0',
        ];
        $trigger = new CartAbandoned();

        $ordered           = array_merge(
            $row,
            [
                'status'   => 'ordered',
                'order_id' => '31',
            ]
        );
        $this->db->results = [ $ordered ];
        $this->assertSame( 'The shopper placed order #31.', $trigger->skip_reason( [ 'cart_id' => 7 ] ) );

        $this->db->results = [ $row, [ [ 'status' => 'unsubscribed' ] ] ];
        $this->assertSame( 'The shopper unsubscribed from these emails.', $trigger->skip_reason( [ 'cart_id' => 7 ] ) );

        $this->db->results = [ $row, null, '1' ];
        $this->assertSame( 'This shopper already got a reminder series in the last 7 days.', $trigger->skip_reason( [ 'cart_id' => 7 ] ) );

        $this->db->results = [ [ 'series_at' => '2026-01-01 10:00:00' ] + $row ];
        $this->assertSame( 'This cart already got a reminder series.', $trigger->skip_reason( [ 'cart_id' => 7 ] ) );

        $this->db->results = [ null ];
        $this->assertNull( $trigger->skip_reason( [ 'cart_id' => 7 ] ) );

        // I1: a cart in a series never reaches start_series.
        $this->db->calls   = [];
        $this->db->results = [ [ 'series_at' => '2026-01-01 10:00:00' ] + $row ];
        $this->assertFalse( $trigger->claim( [ 'cart_id' => 7 ] ) );
        $this->assertStringNotContainsString( 'series_at = ', implode( "\n", array_column( $this->db->calls, 1 ) ) );

        $this->db->calls   = [];
        $this->db->results = [ $row, null, '1' ];
        $this->assertFalse( $trigger->claim( [ 'cart_id' => 7 ] ) );
        $this->assertStringNotContainsString( 'series_at = ', implode( "\n", array_column( $this->db->calls, 1 ) ) );
    }

    public function test_a_failed_consent_read_refuses_the_claim_with_its_reason_and_starts_no_series(): void {
        $row     = [
            'id'     => '7',
            'email'  => 'ann@x.test',
            'status' => 'abandoned',
        ];
        $trigger = new CartAbandoned();

        $this->db->results = [ $row, false ];
        $this->assertSame( 'Couldn’t check the shopper’s email consent.', $trigger->skip_reason( [ 'cart_id' => 7 ] ) );
        $this->db->results = [ $row, false, $row, false ];
        $this->assertFalse( $trigger->claim( [ 'cart_id' => 7 ] ) );
        $this->assertStringNotContainsString( 'series_at =', implode( "\n", array_column( $this->db->calls, 1 ) ), 'series_at stays empty' );

        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '18' ];
        $this->db->results                = [ $row ];
        $this->assertSame( 'Couldn’t check the shopper’s email consent.', $trigger->skip_reason( [ 'cart_id' => 7 ] ), 'another load is installing' );
    }

    public function test_the_claims_refusal_is_the_reason_given_after_it_even_if_consent_reads_again(): void {
        $row     = [
            'id'     => '7',
            'email'  => 'ann@x.test',
            'status' => 'abandoned',
        ];
        $trigger = new CartAbandoned();
        // The claim's read fails; a second read would work and find nothing to refuse.
        $this->db->results = [ $row, false, $row, [], null ];
        $this->assertFalse( $trigger->claim( [ 'cart_id' => 7 ] ) );
        $this->assertSame( 'Couldn’t check the shopper’s email consent.', $trigger->skip_reason( [ 'cart_id' => 7 ] ) );
        $this->assertNull( $trigger->skip_reason( [ 'cart_id' => 7 ] ), 'read again after that' );

        $this->db->results = [ $row, false ];
        $trigger->claim( [ 'cart_id' => 7 ] );
        $this->db->results = [ null ];
        $this->assertNull( $trigger->skip_reason( [ 'cart_id' => 8 ] ), 'another cart is read' );
    }

    /**
     * Opt-in mode on or off for the next reads.
     *
     * @param bool $on
     */
    private function opt_in( bool $on ): void {
        $GLOBALS['yaymatik_test_options']['yaymatik_settings'] = [ 'marketing_opt_in' => $on ];
        $built = new \ReflectionProperty( Settings::class, 'all' );
        $built->setAccessible( true );
        $built->setValue( null, null );
    }

    public function test_with_opt_in_on_a_shopper_who_never_opted_in_is_skipped_and_gets_no_series(): void {
        $row     = [
            'id'     => '7',
            'email'  => 'guest@x.test',
            'status' => 'abandoned',
        ];
        $trigger = new CartAbandoned();
        $this->opt_in( true );
        try {
            // A guest cart with no earlier order: no record.
            $this->db->results = [ $row, [] ];
            $this->assertFalse( $trigger->claim( [ 'cart_id' => 7 ] ) );
            $this->assertSame( 'The shopper hasn’t opted in to marketing emails.', $trigger->skip_reason( [ 'cart_id' => 7 ] ), 'the Skipped runs say why' );
            $this->assertStringNotContainsString( 'series_at =', implode( "\n", array_column( $this->db->calls, 1 ) ), 'no series, so no coupon and no 7-day block' );

            $this->db->results = [ $row, [ [ 'status' => 'subscribed' ] ], null, 1 ];
            $this->assertTrue( $trigger->claim( [ 'cart_id' => 7 ] ), 'an opted-in shopper starts one' );
        } finally {
            $this->opt_in( false );
        }
    }

    public function test_turning_opt_in_on_stops_a_running_series_of_a_shopper_who_never_opted_in(): void {
        $row               = [
            'id'     => '7',
            'email'  => 'ann@x.test',
            'status' => 'abandoned',
            'items'  => '[{"product_id":1}]',
        ];
        $this->db->results = [ $row, [] ];
        $this->assertNull( ( new CartAbandoned() )->stop_reason( 'cart:7', [], false ), 'mode off: it goes on' );

        $this->opt_in( true );
        try {
            $this->db->results = [ $row, [] ];
            $this->assertSame( 'The shopper hasn’t opted in to marketing emails.', ( new CartAbandoned() )->stop_reason( 'cart:7', [], false ) );
            $this->db->results = [ $row, [ [ 'status' => 'subscribed' ] ] ];
            $this->assertNull( ( new CartAbandoned() )->stop_reason( 'cart:7', [], false ) );
        } finally {
            $this->opt_in( false );
        }
    }

    public function test_a_failed_consent_read_never_stops_a_running_series(): void {
        $row                              = [
            'id'     => '7',
            'email'  => 'ann@x.test',
            'status' => 'abandoned',
            'items'  => '[{"product_id":1}]',
        ];
        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '18' ];
        $this->db->results                = [ $row ];
        $this->assertNull( ( new CartAbandoned() )->stop_reason( 'cart:7', [], false ) );

        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '19' ];
        $this->db->results                = [ $row, false ];
        $this->assertNull( ( new CartAbandoned() )->stop_reason( 'cart:7', [], false ) );

        $this->db->results = [ $row, [ [ 'status' => 'unsubscribed' ] ] ];
        $this->assertSame( 'The shopper unsubscribed from these emails.', ( new CartAbandoned() )->stop_reason( 'cart:7', [], false ) );
    }
}
