<?php
namespace YayMatik\Workflow\Actions;

defined( 'ABSPATH' ) || exit;

/** Get orders: the orders that match. */
class GetOrders extends GetData {

    public const ID = 'get_orders';

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return __( 'Get orders', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'Find the orders that match filters, to count them or go through them.', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'shopping-bag';
    }

    protected function list_key(): string {
        return 'orders';
    }

    protected function list_label(): string {
        return __( 'Orders', 'yaymatik-automation-for-woocommerce' );
    }
}
