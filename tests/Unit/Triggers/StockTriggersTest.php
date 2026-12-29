<?php
namespace YayMatik\Tests\Unit\Triggers;

use PHPUnit\Framework\TestCase;
use YayMatik\Workflow\Core\Data\Ref;
use YayMatik\Workflow\Core\Data\StockChanges;
use YayMatik\Workflow\DataItems\ProductData;
use YayMatik\Workflow\Triggers\ProductBackInStock;
use YayMatik\Workflow\Triggers\ProductLowStock;
use YayMatik\Workflow\Triggers\ProductOutOfStock;
use YayMatik\Workflow\Triggers\StockTrigger;

require_once dirname( __DIR__, 2 ) . '/Support/woocommerce-stubs.php';

/** The stock recorder's rules, the three crossings and who they start for. */
final class StockTriggersTest extends TestCase {

    private const HOOKS = [
        'woocommerce_before_product_object_save',
        'woocommerce_after_product_object_save',
        'woocommerce_product_before_set_stock',
        'woocommerce_variation_before_set_stock',
        'woocommerce_product_set_stock',
        'woocommerce_variation_set_stock',
        'woocommerce_product_set_stock_status',
        'woocommerce_variation_set_stock_status',
    ];

    /** @var array[] Trigger id => events it emitted. */
    private $emitted = [];

    protected function setUp(): void {
        foreach ( [ 'listeners', 'statuses', 'quantities' ] as $property ) {
            $reflection = new \ReflectionProperty( StockChanges::class, $property );
            $reflection->setAccessible( true );
            $reflection->setValue( null, [] );
        }
        foreach ( self::HOOKS as $hook ) {
            unset( $GLOBALS['yaymatik_test_filters'][ $hook ] );
        }
        $GLOBALS['yaymatik_test_post_meta'] = [ 5 => [ '_stock_status' => 'instock' ] ];
        foreach ( [ new ProductLowStock(), new ProductOutOfStock(), new ProductBackInStock() ] as $trigger ) {
            $this->emitted[ $trigger->id() ] = [];
            $trigger->listen(
                function ( array $event ) use ( $trigger ) {
                    $this->emitted[ $trigger->id() ][] = $event;
                }
            );
        }
    }

    protected function tearDown(): void {
        foreach ( self::HOOKS as $hook ) {
            unset( $GLOBALS['yaymatik_test_filters'][ $hook ] );
        }
        unset( $GLOBALS['yaymatik_test_post_meta'], $GLOBALS['yaymatik_test_products'], $GLOBALS['yaymatik_test_post_statuses'], $GLOBALS['yaymatik_test_options'] );
    }

    private static function product( array $data = [] ): \WC_Product {
        return new \WC_Product(
            $data + [
                'id'               => 5,
                'parent_id'        => 0,
                'status'           => 'publish',
                'manage_stock'     => true,
                'stock_quantity'   => 5,
                'low_stock_amount' => 3,
                'changes'          => [],
                'data'             => [
                    'stock_status'   => 'instock',
                    'stock_quantity' => 5,
                ],
            ]
        );
    }

    /**
     * An order line: the product still holds the old quantity before, the new one after; the save between changes no quantity.
     *
     * @param int   $from
     * @param int   $to
     * @param array $data
     */
    private function order( int $from, int $to, array $data = [] ): void {
        do_action( 'woocommerce_product_before_set_stock', self::product( [ 'stock_quantity' => $from ] + $data ) );
        do_action( 'woocommerce_before_product_object_save', self::product( [ 'stock_quantity' => $to ] + $data ) );
        do_action( 'woocommerce_after_product_object_save', self::product( [ 'stock_quantity' => $to ] + $data ) );
        do_action( 'woocommerce_product_set_stock', self::product( [ 'stock_quantity' => $to ] + $data ) );
    }

    /**
     * An admin or code edit: the save sees the change; the before-hook fires after the save with the new value.
     *
     * @param int   $from
     * @param int   $to
     * @param array $data
     */
    private function edit( int $from, int $to, array $data = [] ): void {
        $saved = self::product(
            [
                'changes' => [ 'stock_quantity' => $to ],
                'data'    => [
                    'stock_status'   => 'instock',
                    'stock_quantity' => $from,
                ],
            ] + $data
        );
        do_action( 'woocommerce_before_product_object_save', $saved );
        do_action( 'woocommerce_product_before_set_stock', self::product( [ 'stock_quantity' => $to ] + $data ) );
        do_action( 'woocommerce_product_set_stock', self::product( [ 'stock_quantity' => $to ] + $data ) );
        do_action( 'woocommerce_after_product_object_save', $saved );
    }

    /**
     * A save that changes the stock status, then WooCommerce's status hook.
     *
     * @param string $from
     * @param string $to
     * @param array  $data
     */
    private function status( string $from, string $to, array $data = [] ): void {
        $product = self::product(
            [
                'changes' => [ 'stock_status' => $to ],
                'data'    => [
                    'stock_status'   => $from,
                    'stock_quantity' => 0,
                ],
            ] + $data
        );
        do_action( 'woocommerce_before_product_object_save', $product );
        do_action( 'woocommerce_product_set_stock_status', $product->get_id(), $to, $product );
        do_action( 'woocommerce_after_product_object_save', $product );
    }

    public function test_an_order_that_crosses_the_low_amount_starts_low_stock(): void {
        $this->order( 4, 3 );

        $this->assertSame(
            [
                [
                    'product_id' => 5,
                    'from_qty'   => 4.0,
                    'to_qty'     => 3.0,
                ],
            ],
            $this->emitted[ ProductLowStock::ID ]
        );
    }

    public function test_an_order_already_below_the_low_amount_starts_nothing(): void {
        $this->order( 3, 2 );

        $this->assertSame( [], $this->emitted[ ProductLowStock::ID ] );
    }

    public function test_an_edit_reads_the_quantity_from_the_save_not_the_before_hook(): void {
        $this->edit( 10, 3 );

        $this->assertSame(
            [
                [
                    'product_id' => 5,
                    'from_qty'   => 10.0,
                    'to_qty'     => 3.0,
                ],
            ],
            $this->emitted[ ProductLowStock::ID ]
        );
    }

    public function test_low_needs_the_quantity_above_the_out_of_stock_amount(): void {
        $this->order( 4, 0 );

        $this->assertSame( [], $this->emitted[ ProductLowStock::ID ], 'low 3, out 0: 0 is out, not low' );

        $GLOBALS['yaymatik_test_options']['woocommerce_notify_no_stock_amount'] = 1;
        $this->order( 4, 1 );
        $this->assertSame( [], $this->emitted[ ProductLowStock::ID ], 'out amount 1' );
    }

    /**
     * @dataProvider crossings
     *
     * @param float|null $from
     * @param float|null $to
     * @param bool       $low
     */
    public function test_the_low_crossing( ?float $from, ?float $to, bool $low ): void {
        $this->assertSame( $low, ProductLowStock::runs_low( $from, $to, 3.0, 0.0 ) );
    }

    public function crossings(): array {
        return [
            '4 → 3'       => [ 4.0, 3.0, true ],
            '10 → 1'      => [ 10.0, 1.0, true ],
            '3 → 2'       => [ 3.0, 2.0, false ],
            '4 → 0'       => [ 4.0, 0.0, false ],
            '2 → 5'       => [ 2.0, 5.0, false ],
            'none → 1'    => [ null, 1.0, false ],
            '4 → none'    => [ 4.0, null, false ],
            '3.5 → 3'     => [ 3.5, 3.0, true ],
            '4 → -1 (bo)' => [ 4.0, -1.0, false ],
        ];
    }

    public function test_a_product_that_does_not_manage_its_stock_is_never_low(): void {
        $this->order( 4, 3, [ 'manage_stock' => false ] );
        $this->order( 4, 3, [ 'manage_stock' => 'parent' ] );

        $this->assertSame( [], $this->emitted[ ProductLowStock::ID ] );
    }

    public function test_out_and_back(): void {
        $this->status( 'instock', 'outofstock' );
        $this->status( 'outofstock', 'instock' );

        $this->assertSame(
            [
                [
                    'product_id'  => 5,
                    'from_status' => 'instock',
                    'to_status'   => 'outofstock',
                ],
            ],
            $this->emitted[ ProductOutOfStock::ID ]
        );
        $this->assertSame(
            [
                [
                    'product_id'  => 5,
                    'from_status' => 'outofstock',
                    'to_status'   => 'instock',
                ],
            ],
            $this->emitted[ ProductBackInStock::ID ]
        );
    }

    public function test_on_backorder_is_neither_out_nor_back(): void {
        $this->status( 'instock', 'onbackorder' );
        $this->status( 'outofstock', 'onbackorder' );

        $this->assertSame( [], $this->emitted[ ProductOutOfStock::ID ] );
        $this->assertSame( [], $this->emitted[ ProductBackInStock::ID ] );

        $this->status( 'onbackorder', 'outofstock' );
        $this->assertCount( 1, $this->emitted[ ProductOutOfStock::ID ] );
    }

    public function test_a_new_product_by_code_has_no_before_value(): void {
        $this->status( 'instock', 'instock', [ 'id' => 0 ] );
        do_action( 'woocommerce_product_set_stock_status', 7, 'instock', self::product( [ 'id' => 7 ] ) );

        $this->assertSame( [], $this->emitted[ ProductBackInStock::ID ] );
        $this->assertSame( [], $this->emitted[ ProductOutOfStock::ID ] );
    }

    public function test_a_product_with_an_id_but_no_stored_stock_status_is_new(): void {
        $this->status( 'instock', 'outofstock', [ 'id' => 8 ] );

        $this->assertSame( [], $this->emitted[ ProductOutOfStock::ID ] );
    }

    public function test_a_save_that_changes_no_stock_records_nothing(): void {
        do_action( 'woocommerce_before_product_object_save', self::product( [ 'changes' => [ 'stock_status' => 'outofstock' ] ] ) );
        do_action( 'woocommerce_before_product_object_save', self::product( [ 'changes' => [ 'name' => 'Renamed' ] ] ) );
        do_action( 'woocommerce_product_set_stock_status', 5, 'outofstock', self::product() );
        do_action( 'woocommerce_product_set_stock', self::product( [ 'stock_quantity' => 3 ] ) );

        $this->assertSame( [], $this->emitted[ ProductOutOfStock::ID ], 'the rename dropped the status the first save recorded' );
        $this->assertSame( [], $this->emitted[ ProductLowStock::ID ], 'no quantity recorded' );
    }

    public function test_a_save_whose_write_changed_nothing_leaves_no_quantity_for_a_later_order(): void {
        $unchanged = self::product(
            [
                'changes' => [ 'stock_quantity' => 3 ],
                'data'    => [
                    'stock_status'   => 'instock',
                    'stock_quantity' => 5,
                ],
            ]
        );
        do_action( 'woocommerce_before_product_object_save', $unchanged );
        do_action( 'woocommerce_after_product_object_save', $unchanged );
        $this->order( 4, 3 );

        $this->assertSame( 4.0, $this->emitted[ ProductLowStock::ID ][0]['from_qty'] ?? null, 'the order’s own before value, not the stale 5' );
    }

    public function test_a_variable_product_that_does_not_manage_stock_follows_its_variations(): void {
        $variable = [
            'type'         => 'variable',
            'manage_stock' => false,
        ];
        $this->status( 'instock', 'outofstock', $variable );
        $this->status( 'outofstock', 'instock', $variable );

        $this->assertSame( [], $this->emitted[ ProductOutOfStock::ID ] );
        $this->assertSame( [], $this->emitted[ ProductBackInStock::ID ] );

        $this->status( 'instock', 'outofstock', [ 'type' => 'variable' ] );
        $this->assertCount( 1, $this->emitted[ ProductOutOfStock::ID ], 'a variable product managing its own stock' );
    }

    public function test_a_variation_hooks_its_own_actions(): void {
        $GLOBALS['yaymatik_test_post_meta'][9] = [ '_stock_status' => 'instock' ];
        $variation                             = self::product(
            [
                'id'        => 9,
                'parent_id' => 4,
                'type'      => 'variation',
                'changes'   => [ 'stock_status' => 'outofstock' ],
            ]
        );
        do_action( 'woocommerce_before_product_object_save', $variation );
        do_action( 'woocommerce_variation_set_stock_status', 9, 'outofstock', $variation );

        $this->assertSame( 9, $this->emitted[ ProductOutOfStock::ID ][0]['product_id'] );
    }

    public function test_starts_only_for_a_published_or_private_product(): void {
        $trigger                                = new ProductOutOfStock();
        $GLOBALS['yaymatik_test_products']      = [
            5  => self::product(),
            6  => self::product(
                [
                    'id'     => 6,
                    'status' => 'draft',
                ]
            ),
            7  => self::product(
                [
                    'id'     => 7,
                    'status' => 'private',
                ]
            ),
            9  => self::product(
                [
                    'id'        => 9,
                    'parent_id' => 4,
                    'type'      => 'variation',
                ]
            ),
            10 => self::product(
                [
                    'id'        => 10,
                    'parent_id' => 3,
                    'type'      => 'variation',
                ]
            ),
            12 => self::product(
                [
                    'id'        => 12,
                    'parent_id' => 4,
                    'type'      => 'variation',
                    'status'    => 'private',
                ]
            ),
            13 => self::product(
                [
                    'id'        => 13,
                    'parent_id' => 55,
                    'status'    => 'private',
                ]
            ),
        ];
        $GLOBALS['yaymatik_test_post_statuses'] = [
            4 => 'publish',
            3 => 'draft',
        ];

        $this->assertEquals( [ 'product' => new Ref( 'product', 5 ) ], $trigger->refs( [ 'product_id' => 5 ] ) );
        $this->assertNull( $trigger->refs( [ 'product_id' => 6 ] ), 'draft' );
        $this->assertNull( $trigger->context( [ 'product_id' => 6 ] ), 'draft' );
        $this->assertNotNull( $trigger->context( [ 'product_id' => 7 ] ), 'private' );
        $this->assertEquals( [ 'product' => new Ref( 'product', 9 ) ], $trigger->refs( [ 'product_id' => 9 ] ), 'a variation of a published parent' );
        $this->assertNull( $trigger->refs( [ 'product_id' => 10 ] ), 'a variation of a draft parent' );
        $this->assertNull( $trigger->refs( [ 'product_id' => 12 ] ), 'a disabled variation' );
        $this->assertNotNull( $trigger->refs( [ 'product_id' => 13 ] ), 'a simple product with an old grouped parent is itself' );
        $this->assertSame( 'https://shop.test/wp-admin/post.php?post=13&action=edit', ProductData::admin_url( $GLOBALS['yaymatik_test_products'][13] ) );
        $this->assertNull( $trigger->refs( [ 'product_id' => 11 ] ), 'deleted' );
    }

    public function test_the_three_share_their_shape(): void {
        foreach ( [ new ProductLowStock(), new ProductOutOfStock(), new ProductBackInStock() ] as $trigger ) {
            $this->assertInstanceOf( StockTrigger::class, $trigger );
            $this->assertSame( 'product', $trigger->category() );
            $this->assertSame( [ 'product' ], $trigger->provides() );
            $this->assertSame( [], $trigger->fields() );
            $this->assertSame( 'product:9', $trigger->subject( [ 'product_id' => 9 ] ) );
            $this->assertFalse( $trigger->pauses_at_ceiling() );
            $this->assertNull( $trigger->test_pick() );
        }
    }

    public function test_hooks_once_however_many_triggers_listen(): void {
        $this->assertCount( 1, $GLOBALS['yaymatik_test_filters']['woocommerce_product_set_stock_status'] );
    }
}
