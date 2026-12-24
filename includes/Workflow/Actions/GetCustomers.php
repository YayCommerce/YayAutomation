<?php
namespace YayMatik\Workflow\Actions;

defined( 'ABSPATH' ) || exit;

/** Get customers: the customers, accounts and guests, that match. */
class GetCustomers extends GetData {

    public const ID = 'get_customers';

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return __( 'Get customers', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'Find customers and guests that match rules, to count them or go through them.', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'users';
    }

    protected function list_key(): string {
        return 'customers';
    }

    protected function list_label(): string {
        return __( 'Customers', 'yaymatik-automation-for-woocommerce' );
    }
}
