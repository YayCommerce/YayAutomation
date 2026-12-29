<?php
namespace YayMatik\Workflow\Core\Coupon;

use YayMatik\Workflow\Core\Data\Type;

defined( 'ABSPATH' ) || exit;

/** The outputs of a step that gives a coupon: its code, amount, expiry and email box. */
final class CouponOutputs {

    public const PERCENT       = 'percent';
    public const FREE_SHIPPING = 'free_shipping';

    public static function outputs(): array {
        return [
            'code'       => [
                'label' => __( 'Coupon code', 'yaymatik-automation-for-woocommerce' ),
                'type'  => Type::string(),
            ],
            'amount'     => [
                'label' => __( 'Coupon amount', 'yaymatik-automation-for-woocommerce' ),
                'type'  => Type::string(),
            ],
            'expires_at' => [
                'label'   => __( 'Coupon expiry date', 'yaymatik-automation-for-woocommerce' ),
                'type'    => Type::date(),
                'display' => fn( array $outputs, bool $html ) => self::text( self::expiry_text( (string) ( $outputs['expires_at'] ?? '' ) ), $html ),
            ],
            'box'        => [
                'label'   => __( 'Coupon box', 'yaymatik-automation-for-woocommerce' ),
                'type'    => Type::string(),
                'block'   => true,
                'display' => [ self::class, 'box' ],
            ],
        ];
    }

    /**
     * Ready-made coupon block for emails, its values escaped; empty when the step gave no coupon.
     *
     * @param array $outputs
     * @param bool  $html
     */
    public static function box( array $outputs, bool $html ): string {
        $code = (string) ( $outputs['code'] ?? '' );
        if ( '' === $code ) {
            return '';
        }
        $amount = (string) ( $outputs['amount'] ?? '' );
        $value  = self::free_shipping_text() === $amount
            ? $amount
            /* translators: %s: discount, e.g. "10%" or "$5.00" */
            : sprintf( __( '%s off', 'yaymatik-automation-for-woocommerce' ), $amount );
        $date = self::expiry_text( (string) ( $outputs['expires_at'] ?? '' ) );
        /* translators: %s: date */
        $expiry = '' === $date ? '' : sprintf( __( 'Expires %s', 'yaymatik-automation-for-woocommerce' ), $date );

        if ( ! $html ) {
            return implode( "\n", array_filter( [ $value, $code, $expiry ] ) );
        }

        $color = sanitize_hex_color( (string) get_option( 'woocommerce_email_base_color', '' ) );
        $color = $color ? $color : '#7f54b3';
        $box   = '<table role="presentation" cellspacing="0" cellpadding="0" border="0" style="width:100%;margin:0 0 16px;border:2px dashed ' . esc_attr( $color ) . ';">'
            . '<tr><td style="padding:20px;text-align:center;">'
            . '<p style="margin:0 0 6px;font-size:15px;">' . esc_html( $value ) . '</p>'
            . '<p style="margin:0;font-size:24px;font-weight:bold;letter-spacing:2px;">' . esc_html( $code ) . '</p>';
        if ( '' !== $expiry ) {
            $box .= '<p style="margin:6px 0 0;font-size:13px;">' . esc_html( $expiry ) . '</p>';
        }
        return $box . '</td></tr></table>';
    }

    /**
     * "10%", "$5.00" or "Free shipping", as plain text.
     *
     * @param string $type
     * @param float  $amount
     */
    public static function amount_text( string $type, float $amount ): string {
        if ( self::FREE_SHIPPING === $type ) {
            return self::free_shipping_text();
        }
        if ( self::PERCENT === $type ) {
            return ( floor( $amount ) == $amount ? (string) (int) $amount : (string) $amount ) . '%'; // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- 10.0 prints as 10.
        }
        return html_entity_decode( wp_strip_all_tags( wc_price( $amount ) ), ENT_QUOTES, 'UTF-8' );
    }

    /**
     * A `Y-m-d` expiry in the site's date format; empty for no expiry.
     *
     * @param string $date `Y-m-d` or ''.
     */
    public static function expiry_text( string $date ): string {
        $time = '' === $date ? false : strtotime( $date . ' 12:00:00 UTC' );
        return false === $time ? '' : date_i18n( (string) get_option( 'date_format', 'F j, Y' ), $time );
    }

    private static function free_shipping_text(): string {
        return __( 'Free shipping', 'yaymatik-automation-for-woocommerce' );
    }

    /**
     * @param string $text
     * @param bool   $html
     */
    private static function text( string $text, bool $html ): string {
        return $html ? esc_html( $text ) : $text;
    }
}
