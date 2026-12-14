<?php
namespace YayMatik\Workflow\Actions;

defined( 'ABSPATH' ) || exit;

/** Get coupons: the coupons that match. */
class GetCoupons extends GetData {

    public const ID = 'get_coupons';

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return __( 'Get coupons', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'Find the coupons that match filters, to count them or go through them.', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'ticket';
    }

    protected function list_key(): string {
        return 'coupons';
    }

    protected function list_label(): string {
        return __( 'Coupons', 'yaymatik-automation-for-woocommerce' );
    }
}
