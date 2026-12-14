<?php
namespace YayMatik\Workflow\Actions;

defined( 'ABSPATH' ) || exit;

/** Get products: the products that match. */
class GetProducts extends GetData {

    public const ID = 'get_products';

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return __( 'Get products', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'Find the products that match filters, to count them or go through them.', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'package';
    }

    protected function list_key(): string {
        return 'products';
    }

    protected function list_label(): string {
        return __( 'Products', 'yaymatik-automation-for-woocommerce' );
    }
}
