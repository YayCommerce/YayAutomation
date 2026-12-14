<?php
namespace YayMatik\Workflow\Actions;

use YayMatik\Workflow\Core\Data\Type;
use YayMatik\Workflow\Core\Query\Compiler;
use YayMatik\Workflow\Core\Query\Runner;

defined( 'ABSPATH' ) || exit;

/** Get orders: the orders that match, and their total in the store currency. */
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

    protected function totals(): array {
        return [
            'total' => [
                'label' => __( 'Total', 'yaymatik-automation-for-woocommerce' ),
                'type'  => Type::money(),
            ],
        ];
    }

    protected function sums( Compiler $compiler, Runner $runner, array $query ): array {
        list( $sql, $params ) = $compiler->sum( $query, 'total' );
        return [ 'total' => (float) $runner->value( $sql, $params ) ];
    }

    protected function list_key(): string {
        return 'orders';
    }

    protected function list_label(): string {
        return __( 'Orders', 'yaymatik-automation-for-woocommerce' );
    }
}
