<?php
namespace YayMatik\Workflow\DataItems;

use YayMatik\Workflow\Core\Cart\CartLine;
use YayMatik\Workflow\Core\Data\DataItem;
use YayMatik\Workflow\Core\Data\Type;

defined( 'ABSPATH' ) || exit;

/** One line of a saved cart (`CartLine`), reached through `cart.line_items`; no trigger supplies it. */
final class CartItemData extends DataItem {

    public const ID = 'cart_item';

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return __( 'Cart item', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'One line of a cart: the product name, quantity and line total.', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'package';
    }

    public function standalone(): bool {
        return false;
    }

    protected function define(): array {
        return [
            'name'     => [
                'label' => __( 'Item name', 'yaymatik-automation-for-woocommerce' ),
                'type'  => self::TYPE_STRING,
                'value' => fn( CartLine $line ) => $line->name(),
            ],
            'quantity' => [
                'label' => __( 'Item quantity', 'yaymatik-automation-for-woocommerce' ),
                'type'  => self::TYPE_NUMBER,
                'value' => fn( CartLine $line ) => $line->quantity(),
            ],
            'total'    => [
                'label'      => __( 'Item total', 'yaymatik-automation-for-woocommerce' ),
                'type'       => self::TYPE_NUMBER,
                'value_type' => Type::money(),
                'value'      => fn( CartLine $line ) => $line->total(),
                'display'    => fn( CartLine $line, bool $html ) => $line->total_text( $html ),
            ],
        ];
    }
}
