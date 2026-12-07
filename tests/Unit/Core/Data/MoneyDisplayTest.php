<?php
namespace YayMatik\Tests\Unit\Core\Data;

use PHPUnit\Framework\TestCase;
use YayMatik\Workflow\Core\Cart\SavedCart;
use YayMatik\Workflow\Core\Data\DataItem;
use YayMatik\Workflow\DataItems\CartData;
use YayMatik\Workflow\DataItems\OrderData;
use YayMatik\Workflow\DataItems\OrderItemData;
use YayMatik\Workflow\DataItems\RefundData;
use YayMatik\Workflow\Extension\Register\FieldAdapter;

require_once dirname( __DIR__, 3 ) . '/Support/woocommerce-stubs.php';

/** A money field with no `display` prints as a price; one with its own `display`, and core's, as before. */
final class MoneyDisplayTest extends TestCase {

    /**
     * An extension money field as its data item holds it.
     *
     * @param string $item
     * @param mixed  $value
     * @param array  $more
     */
    private static function field( string $item, $value, array $more = [] ): array {
        $field = FieldAdapter::field(
            'acme',
            $item,
            'acme_saved',
            $more + [
                'label' => 'Saved',
                'type'  => 'money',
                'value' => fn() => $value,
            ]
        );
        return $field + [ 'display' => null ];
    }

    private static function cart( string $currency ): SavedCart {
        return new SavedCart(
            [
                'id'       => 9,
                'user_id'  => 0,
                'email'    => 'cart@example.test',
                'currency' => $currency,
                'total'    => '10',
                'items'    => '[]',
            ]
        );
    }

    public function test_an_extension_money_field_prints_in_its_orders_or_carts_currency_else_the_shops(): void {
        $order = new \WC_Order( [ 'currency' => 'EUR' ] );

        $this->assertSame( '<span class="amount">EUR&#36;12.50</span>', DataItem::display( self::field( 'order', 12.5 ), $order, true ) );
        $this->assertSame( 'EUR$12.50', DataItem::display( self::field( 'order', '12.5' ), $order, false ) );
        $this->assertSame( 'GBP$120.00', DataItem::display( self::field( 'cart', 120 ), self::cart( 'GBP' ), false ) );
        $this->assertSame( 'EUR$9.00', DataItem::display( self::field( 'order_item', 9 ), new \WC_Order_Item_Product( [ 'order' => $order ] ), false ), 'its order\'s' );
        $this->assertSame( 'EUR$4.00', DataItem::display( self::field( 'refund', 4 ), new \WC_Order_Refund( [ 'currency' => 'EUR' ] ), false ) );
        $this->assertSame( '$7.00', DataItem::display( self::field( 'customer', 7 ), $order, false ), 'a customer\'s amount is the shop\'s, even from an order' );
        $this->assertSame( '$7.00', DataItem::display( self::field( 'acme_thing', 7 ), new \WC_Order( [ 'currency' => 'EUR' ] ), false ) );
    }

    public function test_its_own_display_wins_and_a_non_number_prints_as_is(): void {
        $own = self::field( 'order', 12.5, [ 'display' => fn() => 'about 12' ] );

        $this->assertSame( 'about 12', DataItem::display( $own, new \WC_Order( [ 'currency' => 'EUR' ] ), false ) );
        $this->assertSame( 'n/a', DataItem::display( self::field( 'order', 'n/a' ), new \WC_Order( [] ), false ) );
        $this->assertSame( '', DataItem::display( self::field( 'order', null ), new \WC_Order( [] ), false ) );
    }

    public function test_conditions_still_read_the_number(): void {
        $field = self::field( 'order', 12.5 );

        $this->assertSame( DataItem::TYPE_NUMBER, $field['type'] );
        $this->assertSame( 12.5, ( $field['value'] )( new \WC_Order( [ 'currency' => 'EUR' ] ) ) );
    }

    public function test_core_money_fields_print_as_before(): void {
        $order  = new \WC_Order(
            [
                'currency' => 'EUR',
                'total'    => '30.5',
                'subtotal' => '25',
            ]
        );
        $orders = ( new OrderData() )->fields();
        $line   = new \WC_Order_Item_Product(
            [
                'order' => $order,
                'total' => '9',
            ]
        );
        $refund = new \WC_Order_Refund(
            [
                'amount'   => '4',
                'currency' => 'EUR',
            ]
        );

        $this->assertSame(
            [ 'EUR$30.50', '<span class="amount">EUR&#36;25.00</span>', 'GBP$10.00', 'EUR$9.00', 'EUR$4.00' ],
            [
                DataItem::display( $orders['total'], $order, false ),
                DataItem::display( $orders['subtotal'], $order, true ),
                DataItem::display( ( new CartData() )->fields()['total'], self::cart( 'GBP' ), false ),
                DataItem::display( ( new OrderItemData() )->fields()['total'], $line, false ),
                DataItem::display( ( new RefundData() )->fields()['amount'], $refund, false ),
            ]
        );
    }
}
