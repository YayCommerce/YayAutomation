<?php
namespace YayMatik\Tests\Unit\Core\Cart;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Workflow\Core\Cart\CartLine;
use YayMatik\Workflow\Core\Cart\CartSnapshot;
use YayMatik\Workflow\Core\Cart\SavedCart;
use YayMatik\Workflow\Core\Data\Ref;

/** A cart's lines as For each items: by WooCommerce's cart item key, in cart order. */
final class CartLineTest extends TestCase {

    private static function cart( array $lines ): SavedCart {
        return new SavedCart(
            [
                'id'       => 4,
                'items'    => (string) wp_json_encode( $lines ),
                'currency' => 'USD',
            ]
        );
    }

    public function test_lines_are_refs_by_cart_item_key_in_cart_order(): void {
        $cart = self::cart(
            [
                [
                    'key'          => 'zz9',
                    'product_id'   => 12,
                    'variation_id' => 0,
                    'name'         => 'Mug',
                ],
                [
                    'key'          => 'aa1',
                    'product_id'   => 12,
                    'variation_id' => 0,
                    'name'         => 'Mug (engraved)',
                ],
            ]
        );

        $this->assertSame( [ 'cart_item:4:zz9', 'cart_item:4:aa1' ], array_map( fn( Ref $ref ) => $ref->key(), CartLine::refs( $cart ) ), 'two lines of one product stay apart, unsorted' );
    }

    public function test_a_line_saved_without_a_key_gets_one_from_its_product_variation_attributes_and_place(): void {
        $line = [
            'product_id'   => 12,
            'variation_id' => 13,
            'variation'    => [ 'color' => 'red' ],
        ];

        $this->assertSame( md5( CartSnapshot::line_key( $line ) ) . '-1', CartLine::key( $line, 1 ) );
        $this->assertNotSame( CartLine::key( $line, 0 ), CartLine::key( $line, 1 ), 'two such lines of one product stay apart' );
        $this->assertSame( 'abc', CartLine::key( [ 'key' => 'abc' ] + $line, 1 ) );
    }

    public function test_a_line_is_read_live_from_the_saved_cart_and_gone_with_it(): void {
        global $wpdb;
        $saved = $wpdb;
        $wpdb  = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the store reads the global.
        $row   = [
            'id'       => 4,
            'currency' => 'USD',
            'items'    => (string) wp_json_encode(
                [
                    [
                        'key'        => 'zz9',
                        'name'       => 'Mug &amp; spoon',
                        'quantity'   => 2,
                        'line_total' => 18.5,
                    ],
                ]
            ),
        ];
        try {
            $wpdb->results = [ $row, $row, null ];
            $line           = CartLine::find( '4:zz9' );
            $this->assertSame( [ 'Mug & spoon', 2.0, 18.5 ], [ $line->name(), $line->quantity(), $line->total() ] );
            $this->assertNull( CartLine::find( '4:aa1' ), 'the line was removed' );
            $this->assertNull( CartLine::find( '4:zz9' ), 'the cart is gone' );
        } finally {
            $wpdb = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the bootstrap's.
        }
    }
}
