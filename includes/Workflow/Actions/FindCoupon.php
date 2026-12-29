<?php
namespace YayMatik\Workflow\Actions;

use YayMatik\Workflow\Core\Coupon\CouponOutputs;
use YayMatik\Workflow\Core\Coupon\CouponWriter;
use YayMatik\Workflow\Core\Coupon\WcCouponWriter;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Steps\Action;
use YayMatik\Workflow\Core\Steps\Field;
use YayMatik\Workflow\Core\Steps\StepResult;

defined( 'ABSPATH' ) || exit;

/** An existing WooCommerce coupon, by its code, for later steps. */
class FindCoupon extends Action {

    public const ID = 'find_coupon';

    /** @var CouponWriter */
    private $coupons;

    /** @var callable fn(): int Unix time. */
    private $now;

    /** @var \DateTimeZone|null Null = the store's. */
    private $timezone;

    /**
     * @param CouponWriter|null  $coupons  Null = WooCommerce.
     * @param callable|null      $now      fn(): int; null = `time()`.
     * @param \DateTimeZone|null $timezone Null = `wp_timezone()`.
     */
    public function __construct( ?CouponWriter $coupons = null, ?callable $now = null, ?\DateTimeZone $timezone = null ) {
        $this->coupons  = $coupons ?? new WcCouponWriter();
        $this->now      = $now ?? 'time';
        $this->timezone = $timezone;
    }

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return __( 'Find coupon', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'Use one of your coupons in a later email.', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'ticket-percent';
    }

    public function category(): string {
        return self::CATEGORY_COUPON;
    }

    public function requires(): array {
        return [];
    }

    public function fields(): array {
        return [
            Field::text( 'coupon', __( 'Coupon', 'yaymatik-automation-for-woocommerce' ) )
                /* translators: {{ step }}: step name; keep {{ … }} as it is. */
                ->required( __( '{{ step }} needs a coupon.', 'yaymatik-automation-for-woocommerce' ) ),
        ];
    }

    public function summary(): string {
        return '{{ config.coupon }}';
    }

    public function outputs( array $config ): array {
        return CouponOutputs::outputs();
    }

    /**
     * @param mixed $config
     */
    public function sanitize( $config ): array {
        $sanitized = parent::sanitize( $config );
        $code      = is_array( $config ) && is_string( $config['coupon'] ?? null ) ? $config['coupon'] : '';
        // As WooCommerce saves a code: sanitize_text_field() would drop a `%de` from `25%deal`.
        $sanitized['coupon'] = wc_format_coupon_code( Field::single_line( $code ) );
        return $sanitized;
    }

    public function has_effects(): bool {
        return false;
    }

    public function run( Scope $scope, array $config ): StepResult {
        $code   = (string) $config['coupon'];
        $coupon = $this->coupons->lookup( $code );
        $shown  = self::shown( $code );
        if ( null === $coupon ) {
            /* translators: %s: coupon code */
            return StepResult::failed( sprintf( __( 'The coupon “%s” no longer exists.', 'yaymatik-automation-for-woocommerce' ), $shown ) );
        }
        if ( ! $coupon['published'] ) {
            /* translators: %s: coupon code */
            return StepResult::failed( sprintf( __( 'The coupon “%s” is no longer published.', 'yaymatik-automation-for-woocommerce' ), $shown ) );
        }
        if ( null !== $coupon['expires'] && $coupon['expires'] < ( $this->now )() ) {
            /* translators: 1: coupon code, 2: date */
            return StepResult::failed( sprintf( __( 'The coupon “%1$s” expired on %2$s.', 'yaymatik-automation-for-woocommerce' ), $shown, CouponOutputs::expiry_text( $this->day( $coupon['expires'] ) ) ) );
        }
        if ( $coupon['usage_limit'] > 0 && $coupon['usage_count'] >= $coupon['usage_limit'] ) {
            /* translators: %s: coupon code */
            return StepResult::failed( sprintf( __( 'The coupon “%s” has been used up.', 'yaymatik-automation-for-woocommerce' ), $shown ) );
        }
        $free = $coupon['free_shipping'] && 0.0 === $coupon['amount'];
        return StepResult::ok(
            [
                'code'       => self::shown( $coupon['code'] ),
                'amount'     => CouponOutputs::amount_text( $free ? CouponOutputs::FREE_SHIPPING : $coupon['discount_type'], $coupon['amount'] ),
                // Its last whole day, as Generate coupon's: an expiry set in WooCommerce ends at 00:00 of its date.
                'expires_at' => null === $coupon['expires'] ? '' : $this->day( $coupon['expires'] - 1 ),
            ]
        );
    }

    /**
     * A stored code as the customer types it.
     *
     * @param string $code
     */
    private static function shown( string $code ): string {
        // WooCommerce stores a code lower-cased by `wc_strtolower()`, non-ASCII letters too, and its `&` as `&amp;`.
        return wc_strtoupper( html_entity_decode( $code, ENT_QUOTES, 'UTF-8' ) );
    }

    /**
     * The `Y-m-d` of this moment in the store's time zone.
     *
     * @param int $time
     */
    private function day( int $time ): string {
        return ( new \DateTimeImmutable( '@' . $time ) )->setTimezone( $this->timezone ?? wp_timezone() )->format( 'Y-m-d' );
    }

    /**
     * The saved code, or the sample code before one is chosen; no coupon is read.
     *
     * @param array $config
     */
    public function sample_outputs( array $config ): array {
        $code = (string) ( $config['coupon'] ?? '' );
        return [
            'code'       => '' === $code ? GenerateCoupon::SAMPLE_CODE : self::shown( $code ),
            'amount'     => CouponOutputs::amount_text( CouponOutputs::PERCENT, 10.0 ),
            'expires_at' => '',
        ];
    }
}
