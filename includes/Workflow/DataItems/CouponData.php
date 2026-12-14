<?php
namespace YayMatik\Workflow\DataItems;

use YayMatik\Workflow\Core\Data\DataItem;

defined( 'ABSPATH' ) || exit;

/** A coupon (\WC_Coupon), read from a Get coupons list; no trigger supplies it. */
final class CouponData extends DataItem {

    public const ID = 'coupon';

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return __( 'Coupon', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'One coupon of the store: its code, discount, expiry and use.', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'ticket';
    }

    public function standalone(): bool {
        return false;
    }

    /** Discount type slug => label; empty without WooCommerce. */
    public static function discount_types(): array {
        return function_exists( 'wc_get_coupon_types' ) ? wc_get_coupon_types() : [];
    }

    protected function define(): array {
        return [
            'code'          => [
                'label' => __( 'Coupon code', 'yaymatik-automation-for-woocommerce' ),
                'type'  => self::TYPE_STRING,
                'query' => [ 'column' => 'code' ],
                'value' => fn( \WC_Coupon $coupon ) => $coupon->get_code(),
            ],
            'discount_type' => [
                'label'   => __( 'Discount type', 'yaymatik-automation-for-woocommerce' ),
                'type'    => self::TYPE_ENUM,
                'query'   => [ 'meta' => 'discount_type' ],
                'value'   => fn( \WC_Coupon $coupon ) => $coupon->get_discount_type( 'edit' ),
                'options' => [ self::class, 'discount_types' ],
            ],
            'amount'        => [
                'label' => __( 'Coupon amount', 'yaymatik-automation-for-woocommerce' ),
                'type'  => self::TYPE_NUMBER,
                'query' => [
                    'meta'    => 'coupon_amount',
                    'default' => 0,
                ],
                'value' => fn( \WC_Coupon $coupon ) => (float) $coupon->get_amount( 'edit' ),
            ],
            'expiry_date'   => [
                'label'     => __( 'Coupon expiry date', 'yaymatik-automation-for-woocommerce' ),
                'type'      => self::TYPE_DATE,
                'query'     => [
                    'meta' => 'date_expires',
                    'kind' => 'unix',
                ],
                'value'     => fn( \WC_Coupon $coupon ) => $coupon->get_date_expires( 'edit' ) ? $coupon->get_date_expires( 'edit' )->date( 'Y-m-d' ) : '',
                'timestamp' => fn( \WC_Coupon $coupon ) => $coupon->get_date_expires( 'edit' ) ? $coupon->get_date_expires( 'edit' )->getTimestamp() : null,
                'display'   => fn( \WC_Coupon $coupon, bool $html ) => self::text( wc_format_datetime( $coupon->get_date_expires( 'edit' ) ), $html ),
            ],
            'usage_count'   => [
                'label' => __( 'Times used', 'yaymatik-automation-for-woocommerce' ),
                'type'  => self::TYPE_NUMBER,
                'query' => [
                    'meta'    => 'usage_count',
                    'default' => 0,
                ],
                'value' => fn( \WC_Coupon $coupon ) => (float) $coupon->get_usage_count( 'edit' ),
            ],
            'usage_limit'   => [
                'label' => __( 'Usage limit', 'yaymatik-automation-for-woocommerce' ),
                'help'  => __( '0 means no limit.', 'yaymatik-automation-for-woocommerce' ),
                'type'  => self::TYPE_NUMBER,
                'query' => [
                    'meta'    => 'usage_limit',
                    'default' => 0,
                ],
                'value' => fn( \WC_Coupon $coupon ) => (float) $coupon->get_usage_limit( 'edit' ),
            ],
            'free_shipping' => [
                'label' => __( 'Coupon gives free shipping', 'yaymatik-automation-for-woocommerce' ),
                'type'  => self::TYPE_BOOLEAN,
                'query' => [
                    'meta' => 'free_shipping',
                    'kind' => 'bool',
                ],
                'value' => fn( \WC_Coupon $coupon ) => (bool) $coupon->get_free_shipping( 'edit' ),
            ],
        ];
    }

    public function sample(): array {
        return [
            'code'          => 'SAMPLE10',
            'discount_type' => 'percent',
            'amount'        => 10.0,
            'expiry_date'   => [
                'value' => wp_date( 'Y-m-d' ),
                'text'  => wp_date( (string) get_option( 'date_format', 'F j, Y' ) ),
            ],
            'usage_count'   => 0.0,
            'usage_limit'   => 100.0,
            'free_shipping' => false,
        ];
    }
}
