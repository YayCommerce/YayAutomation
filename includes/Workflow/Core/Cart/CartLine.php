<?php
namespace YayMatik\Workflow\Core\Cart;

use YayMatik\Workflow\Core\Data\Ref;
use YayMatik\Workflow\DataItems\CartItemData;

defined( 'ABSPATH' ) || exit;

/** One line of a saved cart, found by its WooCommerce cart item key. */
final class CartLine {

    /** @var SavedCart */
    private $cart;

    /** @var array */
    private $line;

    /**
     * @param SavedCart $cart
     * @param array     $line
     */
    private function __construct( SavedCart $cart, array $line ) {
        $this->cart = $cart;
        $this->line = $line;
    }

    /**
     * The cart's lines as refs, in cart order.
     *
     * @param SavedCart $cart
     * @return Ref[]
     */
    public static function refs( SavedCart $cart ): array {
        $lines = $cart->lines();
        return array_map( fn( array $line, int $at ) => new Ref( CartItemData::ID, $cart->id() . ':' . self::key( $line, $at ) ), $lines, array_keys( $lines ) );
    }

    /**
     * The line a ref id names, read from the saved cart now; null when the cart or the line is gone.
     *
     * @param string $id `<cart id>:<cart item key>`.
     */
    public static function find( string $id ): ?self {
        list( $cart_id, $key ) = array_pad( explode( ':', $id, 2 ), 2, '' );
        $cart                  = SavedCart::find( (int) $cart_id );
        foreach ( $cart ? $cart->lines() : [] as $at => $line ) {
            if ( self::key( $line, (int) $at ) === $key ) {
                return new self( $cart, $line );
            }
        }
        return null;
    }

    /**
     * WooCommerce's cart item key. A line saved before keys were kept gets one from its product, variation, attributes and
     * place: two lines of one product with different add-ons look the same without their cart item data.
     *
     * @param array $line
     * @param int   $at   The line's place in the cart.
     */
    public static function key( array $line, int $at ): string {
        return isset( $line['key'] ) && '' !== $line['key'] ? (string) $line['key'] : md5( CartSnapshot::line_key( $line ) ) . '-' . $at;
    }

    public function name(): string {
        return html_entity_decode( (string) ( $this->line['name'] ?? '' ), ENT_QUOTES, 'UTF-8' );
    }

    public function quantity(): float {
        return (float) ( $this->line['quantity'] ?? 0 );
    }

    public function total(): float {
        return (float) ( $this->line['line_total'] ?? 0 );
    }

    /**
     * @param bool $html
     */
    public function total_text( bool $html ): string {
        return $this->cart->price( $this->total(), $html );
    }
}
