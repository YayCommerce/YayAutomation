<?php
namespace YayMatik\Tests\Unit\Pro\Workflow\Triggers;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeOrder;
use YayMatik\Pro\Workflow\Triggers\CustomerInactive;

require_once dirname( __DIR__, 4 ) . '/Support/woocommerce-stubs.php';

/** Customer inactive: refs, claims, days. */
final class CustomerInactiveTest extends TestCase {

    protected function setUp(): void {
        FakeOrder::$found = [
            12 => new FakeOrder(
                [
                    'id'   => 12,
                    'type' => 'shop_order',
                ]
            ),
            13 => new FakeOrder(
                [
                    'id'   => 13,
                    'type' => 'shop_order_refund',
                ]
            ),
        ];
    }

    protected function tearDown(): void {
        FakeOrder::$found = [];
    }

    public function test_customer_inactive_is_about_the_order_and_claims_per_workflow(): void {
        $trigger = new CustomerInactive();

        $this->assertSame( 'order:12', $trigger->subject( [ 'order_id' => 12 ] ) );
        $this->assertSame( 'customer', $trigger->category() );
        $this->assertTrue( $trigger->claims_per_workflow( [] ) );
        $this->assertSame( [ 'order', 'customer' ], array_keys( $trigger->refs( [ 'order_id' => 12 ] ) ), 'days is not offered as a variable; preview has none' );
    }

    public function test_customer_inactive_matches_only_its_days(): void {
        $trigger = new CustomerInactive();
        $context = $trigger->context(
            [
                'order_id' => 12,
                'days'     => 90,
            ]
        );

        $this->assertSame( 90, $context['days'] );
        $this->assertTrue( $trigger->matches( $context, [ 'days' => 90 ] ) );
        $this->assertFalse( $trigger->matches( $context, [ 'days' => 120 ] ) );
    }

    public function test_customer_inactive_saves_whole_days_in_range(): void {
        $trigger = new CustomerInactive();

        $this->assertSame( 91, $trigger->sanitize( [ 'days' => 90.5 ] )['days'] );
        $this->assertSame( 90, $trigger->sanitize( [ 'days' => '90' ] )['days'] );
        $this->assertSame( 90, $trigger->sanitize( [] )['days'], 'the default' );
        $this->assertTrue( $trigger->validate( [ 'days' => 7 ] ) );
        $this->assertTrue( $trigger->validate( [ 'days' => 730 ] ) );
        $this->assertNotTrue( $trigger->validate( [ 'days' => 6 ] ) );
        $this->assertNotTrue( $trigger->validate( [ 'days' => 731 ] ) );
    }

    public function test_a_saved_config_without_the_stop_setting_reads_it_as_off(): void {
        $trigger = new CustomerInactive();

        $this->assertSame(
            [
                'days'          => 90,
                'stop_on_order' => false,
            ],
            $trigger->sanitize( [ 'days' => 90 ] )
        );
        $this->assertFalse( $trigger->sanitize( 'junk' )['stop_on_order'] );
        $this->assertTrue( $trigger->sanitize( [ 'stop_on_order' => true ] )['stop_on_order'] );
        $this->assertFalse( $trigger->sanitize( [ 'stop_on_order' => false ] )['stop_on_order'] );
        $this->assertTrue( $this->fields( $trigger )['stop_on_order']['default'], 'a newly picked trigger starts with it on' );
    }

    /**
     * @param CustomerInactive $trigger
     * @return array[] Key => client field.
     */
    private function fields( CustomerInactive $trigger ): array {
        return array_column( array_map( fn( $field ) => $field->to_array(), $trigger->fields() ), null, 'key' );
    }

    /**
     * A trigger whose "newer order" look-up gives this, recording the orders it was asked about.
     *
     * @param int|\Throwable $newer
     * @param array          $asked
     */
    private function stopping( $newer, array &$asked = [] ): CustomerInactive {
        return new CustomerInactive(
            function ( \WC_Order $order ) use ( $newer, &$asked ) {
                $asked[] = $order->get_id();
                if ( $newer instanceof \Throwable ) {
                    throw $newer;
                }
                return $newer;
            }
        );
    }

    public function test_a_newer_order_ends_a_woken_run_with_the_setting_on(): void {
        FakeOrder::$found[20] = new FakeOrder(
            [
                'id'           => 20,
                'type'         => 'shop_order',
                'order_number' => '20',
            ]
        );
        $asked                = [];

        $this->assertSame( 'The customer placed order #20.', $this->stopping( 20, $asked )->stop_reason( 'order:12', [ 'stop_on_order' => true ], true ) );
        $this->assertSame( [ 12 ], $asked, 'asked about the trigger\'s order' );
    }

    public function test_no_stop_without_the_setting_or_before_a_wake(): void {
        $asked = [];
        $this->assertNull( $this->stopping( 20, $asked )->stop_reason( 'order:12', [ 'days' => 90 ], true ), 'a config saved without the key' );
        $this->assertNull( $this->stopping( 20, $asked )->stop_reason( 'order:12', [ 'stop_on_order' => false ], true ) );
        $this->assertNull( $this->stopping( 20, $asked )->stop_reason( 'order:12', [ 'stop_on_order' => true ], false ), 'a run that never paused' );
        $this->assertSame( [], $asked, 'no order read' );
    }

    public function test_no_stop_without_a_newer_order_a_read_or_a_person(): void {
        $this->assertNull( $this->stopping( 0 )->stop_reason( 'order:12', [ 'stop_on_order' => true ], true ), 'no newer order' );
        $this->assertNull( $this->stopping( new \RuntimeException( 'read failed' ) )->stop_reason( 'order:12', [ 'stop_on_order' => true ], true ), 'a failed read' );
        $this->assertNull( $this->stopping( 20 )->stop_reason( 'order:99', [ 'stop_on_order' => true ], true ), 'the trigger order is gone' );
        FakeOrder::$found[12]->meta['_anonymized'] = 'yes';
        $this->assertNull( $this->stopping( 20 )->stop_reason( 'order:12', [ 'stop_on_order' => true ], true ), 'the trigger order is anonymized' );
    }
}
