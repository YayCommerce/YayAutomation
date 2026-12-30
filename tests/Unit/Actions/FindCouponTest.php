<?php
namespace YayMatik\Tests\Unit\Actions;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeCouponWriter;
use YayMatik\Workflow\Actions\FindCoupon;
use YayMatik\Workflow\Core\Coupon\CouponOutputs;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Steps\StepResult;

require_once dirname( __DIR__, 2 ) . '/Support/woocommerce-stubs.php';

/** Find coupon with the coupon storage faked: the four failures, the outputs, and no coupon written. */
final class FindCouponTest extends TestCase {

    /** 2026-10-16 22:30 UTC. */
    private const NOW = 1792189800;

    /** @var FakeCouponWriter */
    private $coupons;

    protected function setUp(): void {
        $this->coupons = new FakeCouponWriter();
    }

    private function step( string $timezone = 'UTC' ): FindCoupon {
        return new FindCoupon( $this->coupons, fn() => self::NOW, new \DateTimeZone( $timezone ) );
    }

    /**
     * A published coupon with these values.
     *
     * @param string $code
     * @param array  $values
     */
    private function coupon( string $code, array $values = [] ): void {
        $this->coupons->coupons[ $code ] = $values + [
            'published'     => true,
            'code'          => $code,
            'discount_type' => 'percent',
            'amount'        => 10.0,
            'free_shipping' => false,
            'expires'       => null,
            'usage_limit'   => 0,
            'usage_count'   => 0,
        ];
    }

    /**
     * @param string $code
     * @param string $timezone
     */
    private function run_step( string $code, string $timezone = 'UTC' ): StepResult {
        return $this->step( $timezone )->run( new Scope( [] ), $this->step()->sanitize( [ 'coupon' => $code ] ) );
    }

    public function test_it_needs_a_coupon_and_reads_without_effects(): void {
        $error = $this->step()->validate( $this->step()->sanitize( [] ) );

        $this->assertInstanceOf( \WP_Error::class, $error );
        $this->assertSame( 'Find coupon needs a coupon.', $error->get_error_message() );
        $this->assertTrue( $this->step()->validate( $this->step()->sanitize( [ 'coupon' => 'save10' ] ) ) );
        $this->assertSame( [ 'coupon' => '25%deal' ], $this->step()->sanitize( [ 'coupon' => " 25%DEAL\n" ] ), 'kept as WooCommerce saves a code' );
        $this->assertSame( [ 'coupon' => '' ], $this->step()->sanitize( [ 'coupon' => [ 'x' ] ] ) );
        $this->assertFalse( $this->step()->has_effects(), 'a test run reads the real coupon' );
        $this->assertSame( [ 'code', 'amount', 'expires_at', 'box' ], array_keys( $this->step()->outputs( [] ) ) );
    }

    public function test_a_published_coupon_gives_its_code_amount_and_expiry_and_nothing_is_written(): void {
        $this->coupon( 'save10', [ 'expires' => self::NOW + 30 * DAY_IN_SECONDS ] );

        $result = $this->run_step( 'save10' );

        $this->assertTrue( $result->is_ok() );
        $this->assertSame(
            [
                'code'       => 'SAVE10',
                'amount'     => '10%',
                'expires_at' => '2026-11-15',
            ],
            $result->outputs()
        );
        $this->assertSame( [ 'save10' ], $this->coupons->looked_up );
        $this->assertSame( [], $this->coupons->created, 'it never makes a coupon' );
        $this->assertSame( [], $this->coupons->checked );
    }

    public function test_each_amount_type(): void {
        $this->coupon(
            'cart',
            [
                'discount_type' => 'fixed_cart',
                'amount'        => 5.0,
            ]
        );
        $this->coupon(
            'item',
            [
                'discount_type' => 'fixed_product',
                'amount'        => 5.0,
            ]
        );
        $this->coupon(
            'ship',
            [
                'discount_type' => 'fixed_cart',
                'amount'        => 0.0,
                'free_shipping' => true,
            ]
        );
        $this->coupon(
            'both',
            [
                'amount'        => 15.0,
                'free_shipping' => true,
            ]
        );
        $this->coupon( 'half', [ 'amount' => 12.5 ] );

        $this->assertSame( '$5.00', $this->run_step( 'cart' )->outputs()['amount'] );
        $this->assertSame( '$5.00', $this->run_step( 'item' )->outputs()['amount'] );
        $this->assertSame( 'Free shipping', $this->run_step( 'ship' )->outputs()['amount'] );
        $this->assertSame( '15%', $this->run_step( 'both' )->outputs()['amount'], 'an amount and free shipping show the amount' );
        $this->assertSame( '12.5%', $this->run_step( 'half' )->outputs()['amount'] );
    }

    public function test_the_expiry_is_the_last_whole_day_in_the_store_timezone(): void {
        // 2026-11-15 03:00 UTC is still the 14th in Los Angeles.
        $this->coupon( 'late', [ 'expires' => 1794711600 ] );
        // WooCommerce ends a coupon set to expire on November 15 at 00:00 that day: the 14th is its last day.
        $this->coupon( 'midnight', [ 'expires' => 1794700800 ] );
        // Generate coupon's end of day.
        $this->coupon( 'made', [ 'expires' => 1794787199 ] );

        $this->assertSame( '2026-11-15', $this->run_step( 'late' )->outputs()['expires_at'] );
        $this->assertSame( '2026-11-14', $this->run_step( 'late', 'America/Los_Angeles' )->outputs()['expires_at'] );
        $this->assertSame( '2026-11-14', $this->run_step( 'midnight' )->outputs()['expires_at'] );
        $this->assertSame( '2026-11-15', $this->run_step( 'made' )->outputs()['expires_at'] );
    }

    public function test_the_code_is_upper_cased_past_ascii(): void {
        $this->coupon( 'straße', [ 'code' => 'straße' ] );
        $this->coupon( 'café', [ 'code' => 'café' ] );

        $this->assertSame( 'STRASSE', $this->run_step( 'straße' )->outputs()['code'] );
        $this->assertSame( 'CAFÉ', $this->run_step( 'café' )->outputs()['code'] );
    }

    public function test_an_ampersand_reads_as_typed(): void {
        $this->coupon( 'b&amp;b10', [ 'code' => 'b&amp;b10' ] );

        $this->assertSame( 'B&B10', $this->run_step( 'b&amp;b10' )->outputs()['code'] );
        $this->assertSame( 'The coupon “R&R” no longer exists.', $this->run_step( 'r&amp;r' )->message() );
        $this->assertSame( 'B&B10', $this->step()->sample_outputs( [ 'coupon' => 'b&amp;b10' ] )['code'] );
    }

    public function test_a_missing_coupon_fails_without_a_retry(): void {
        $result = $this->run_step( 'gone' );

        $this->assertTrue( $result->is_failed() );
        $this->assertFalse( $result->retry() );
        $this->assertSame( 'The coupon “GONE” no longer exists.', $result->message() );
    }

    public function test_an_unpublished_coupon_is_not_read_as_missing(): void {
        $this->coupons->coupons['draft'] = [ 'published' => false ];

        $result = $this->run_step( 'draft' );

        $this->assertTrue( $result->is_failed() );
        $this->assertFalse( $result->retry() );
        $this->assertSame( 'The coupon “DRAFT” is no longer published.', $result->message() );
    }

    public function test_an_expired_coupon_fails_with_its_date(): void {
        $this->coupon( 'old', [ 'expires' => self::NOW - 1 ] );
        $this->coupon( 'today', [ 'expires' => self::NOW ] );

        $result = $this->run_step( 'old' );

        $this->assertTrue( $result->is_failed() );
        $this->assertFalse( $result->retry() );
        $this->assertSame( 'The coupon “OLD” expired on October 16, 2026.', $result->message() );
        $this->assertTrue( $this->run_step( 'today' )->is_ok(), 'it ends after its last second' );
    }

    public function test_a_used_up_coupon_fails_and_no_limit_never_runs_out(): void {
        $this->coupon(
            'used',
            [
                'usage_limit' => 2,
                'usage_count' => 2,
            ]
        );
        $this->coupon(
            'left',
            [
                'usage_limit' => 2,
                'usage_count' => 1,
            ]
        );
        $this->coupon(
            'free',
            [
                'usage_limit' => 0,
                'usage_count' => 40,
            ]
        );

        $result = $this->run_step( 'used' );

        $this->assertTrue( $result->is_failed() );
        $this->assertFalse( $result->retry() );
        $this->assertSame( 'The coupon “USED” has been used up.', $result->message() );
        $this->assertTrue( $this->run_step( 'left' )->is_ok() );
        $this->assertTrue( $this->run_step( 'free' )->is_ok() );
    }

    public function test_the_box_is_generate_coupons(): void {
        $this->coupon( 'save10', [ 'expires' => self::NOW + 30 * DAY_IN_SECONDS ] );
        $outputs = $this->run_step( 'save10' )->outputs();

        $this->assertSame( [ CouponOutputs::class, 'box' ], $this->step()->outputs( [] )['box']['display'] );
        $this->assertSame( "10% off\nSAVE10\nExpires November 15, 2026", CouponOutputs::box( $outputs, false ) );
    }

    public function test_the_sample_is_the_saved_code_and_reads_no_coupon(): void {
        $this->assertSame(
            [
                'code'       => 'SAVE10',
                'amount'     => '10%',
                'expires_at' => '',
            ],
            $this->step()->sample_outputs( [ 'coupon' => 'save10' ] )
        );
        $this->assertSame( 'YMSAMPLE', $this->step()->sample_outputs( [ 'coupon' => '' ] )['code'] );
        $this->assertSame( [], $this->coupons->looked_up );
    }
}
