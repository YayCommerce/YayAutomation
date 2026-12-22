<?php
namespace YayMatik\Tests\Unit\Core\Runtime;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeCouponWriter;
use YayMatik\Tests\Support\FakeListContainer;
use YayMatik\Tests\Support\FakeMailer;
use YayMatik\Tests\Support\FakeOrder;
use YayMatik\Tests\Support\LoopRuns;
use YayMatik\Workflow\Actions\AddOrderNote;
use YayMatik\Workflow\Actions\ChangeOrderStatus;
use YayMatik\Workflow\Actions\ForEachItem;
use YayMatik\Workflow\Actions\GenerateCoupon;
use YayMatik\Workflow\Actions\SendEmail;
use YayMatik\Workflow\Core\Email\UnsubscribeLink;
use YayMatik\Workflow\Core\Storage\RunStepStore;

require_once dirname( __DIR__, 3 ) . '/Support/woocommerce-stubs.php';
require_once dirname( __DIR__, 3 ) . '/Support/fake-wc.php';

/** Order and customer actions inside a loop over orders act on each item; the trigger's order is still the trigger's outside it. */
final class LoopActionsRunTest extends TestCase {

    use LoopRuns;

    /** @var FakeCouponWriter */
    private $coupons;

    /** @var string[] Unsubscribed addresses. */
    private $unsubscribed = [];

    protected function setUp(): void {
        $this->set_up_runs();
        FakeMailer::$current = new FakeMailer();
        $this->coupons       = new FakeCouponWriter();
        $this->unsubscribed  = [];
        $this->steps        += [
            'list_of'    => new FakeListContainer(),
            'add_note'   => new AddOrderNote(),
            'set_status' => new ChangeOrderStatus(),
            'coupon'     => new GenerateCoupon( $this->coupons, fn() => 1792189800, new \DateTimeZone( 'UTC' ) ),
            'mail'       => new SendEmail( new UnsubscribeLink( 'secret' ), fn( string $email ) => in_array( $email, $this->unsubscribed, true ) ? 'unsubscribed' : null ),
        ];
        // Orders 11 to 13 are the loop's; 5 is the trigger's (`slice()` builds it).
        foreach ( [
            11 => 'ann',
            12 => 'bao',
            13 => 'cy',
        ] as $id => $name ) {
            $this->orders[ $id ] = new FakeOrder(
                [
                    'id'            => $id,
                    'total'         => 10.0,
                    'billing_email' => "$name@x.com",
                    'status'        => 'processing',
                ]
            );
        }
    }

    protected function tearDown(): void {
        FakeMailer::$current = null;
    }

    /**
     * Trigger → loop over orders `$ids`; the body is a chain of `$body` blocks; after the loop: `after`.
     *
     * @param int[]    $ids
     * @param string[] $body Step id => block.
     */
    private function loop_over_orders( array $ids, array $body ): void {
        $nodes = [
            'loop' => [
                'list_of',
                [
                    'type' => 'order',
                    'ids'  => $ids,
                ],
            ],
        ];
        $edges = [ [ 't', 'loop' ] ];
        $prev  = null;
        foreach ( $body as $id => $block ) {
            $nodes[ $id ] = [ $block[0], $block[1] ?? [], 'loop' ];
            $edges[]      = null === $prev ? [ 'loop', $id, 'body' ] : [ $prev, $id ];
            $prev         = $id;
        }
        $nodes['after'] = [
            'add_note',
            [
                'note' => 'after',
                'type' => 'private',
            ],
        ];
        $edges[]        = [ 'loop', 'after', 'done' ];
        $this->graph( $nodes, $edges );
    }

    public function test_add_order_note_notes_each_item_and_after_the_loop_the_triggers_order(): void {
        $this->loop_over_orders(
            [ 11, 12 ],
            [
                'note' => [
                    'add_note',
                    [
                        'note' => 'Hi {{ customer.email }}',
                        'type' => 'private',
                    ],
                ],
            ]
        );
        $id = $this->new_run();

        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame( [ [ 'Hi ann@x.com', 0 ] ], $this->orders[11]->notes );
        $this->assertSame( [ [ 'Hi bao@x.com', 0 ] ], $this->orders[12]->notes );
        $this->assertSame( [], $this->orders[13]->notes );
        $this->assertSame( 'completed', $this->row( $id, 'after' )['status'] );
    }

    public function test_change_order_status_changes_each_item(): void {
        $this->loop_over_orders( [ 11, 12, 13 ], [ 'st' => [ 'set_status', [ 'status' => 'completed' ] ] ] );
        $id = $this->new_run();

        $this->assertSame( 'completed', $this->slice( $id ) );
        foreach ( [ 11, 12, 13 ] as $order ) {
            $this->assertSame( [ [ 'completed', 'Status changed by a YayMatik workflow.' ] ], $this->orders[ $order ]->status_changes );
        }
        $this->assertSame( [ 'processing', 'processing', 'processing' ], array_map( fn( array $row ) => $row['output']['from'], array_values( array_filter( $this->runs->steps( $id ), fn( array $row ) => 'st' === $row['step_id'] ) ) ) );
    }

    public function test_each_body_row_is_written_with_its_item_whatever_it_ends_as_and_other_rows_without(): void {
        $this->orders[12] = false;
        $this->loop_over_orders(
            [ 11, 12 ],
            [
                'note' => [
                    'add_note',
                    [
                        'note' => 'x',
                        'type' => 'private',
                    ],
                ],
            ]
        );
        $id = $this->new_run();
        $this->slice( $id );

        $items = [];
        foreach ( $this->runs->steps( $id ) as $row ) {
            $items[ $row['step_id'] . '@' . $row['iteration'] . ':' . $row['status'] ] = $row['input'][ RunStepStore::ITEM_KEY ] ?? null;
        }
        $this->assertSame(
            [
                'loop@0:completed'  => null,
                'note@1:completed'  => 'order:11',
                'note@2:skipped'    => 'order:12',
                'after@0:completed' => null,
            ],
            $items
        );
    }

    public function test_a_gone_item_skips_its_step_and_the_loop_goes_on(): void {
        $this->orders[12] = false;
        $this->loop_over_orders(
            [ 11, 12, 13 ],
            [
                'note' => [
                    'add_note',
                    [
                        'note' => 'x',
                        'type' => 'private',
                    ],
                ],
            ]
        );
        $id = $this->new_run();

        $this->assertSame( 'completed', $this->slice( $id ) );
        $statuses = array_column( array_filter( $this->runs->steps( $id ), fn( array $row ) => 'note' === $row['step_id'] ), 'status' );
        $this->assertSame( [ 'completed', 'skipped', 'completed' ], array_values( $statuses ) );
        $this->assertCount( 1, $this->orders[13]->notes );
    }

    public function test_send_email_goes_to_each_items_customer_and_checks_each_recipients_unsubscribe(): void {
        $this->unsubscribed = [ 'bao@x.com' ];
        $this->loop_over_orders(
            [ 11, 12, 13 ],
            [
                'mail' => [
                    'mail',
                    [
                        'to'      => '{{ customer.email }}',
                        'subject' => 'Hi',
                        'heading' => '',
                        'message' => '<p>Hi</p>',
                    ],
                ],
            ]
        );
        $id = $this->new_run();

        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame( [ 'ann@x.com', 'cy@x.com' ], array_column( FakeMailer::$current->sent, 0 ) );
        $rows = array_values( array_filter( $this->runs->steps( $id ), fn( array $row ) => 'mail' === $row['step_id'] ) );
        $this->assertSame( [ 'completed', 'skipped', 'completed' ], array_column( $rows, 'status' ) );
        $this->assertCount( 3, array_unique( array_column( $rows, 'iteration' ) ), 'one row, so one step key, per item' );
    }

    public function test_generate_coupon_limits_each_coupon_to_its_items_customer(): void {
        $this->loop_over_orders( [ 11, 12 ], [ 'cp' => [ 'coupon', [ 'limit_to_customer' => true ] ] ] );
        $id = $this->new_run();

        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame( [ 'ann@x.com', 'bao@x.com' ], array_column( $this->coupons->created, 'email' ) );
        $this->assertCount( 2, array_unique( array_column( $this->coupons->created, 'code' ) ) );
    }

    public function test_a_resumed_run_makes_no_second_coupon_for_an_item_already_done_or_in_progress(): void {
        $this->loop_over_orders( [ 11, 12, 13 ], [ 'cp' => [ 'coupon', [ 'limit_to_customer' => true ] ] ] );
        $id = $this->new_run();
        // A crash left item 1's coupon step finished and item 2's running (its coupon may exist); each pass has its own iteration.
        $done = $this->runs->start_step( $id, 'cp', 1, [], '1' );
        $this->runs->finish_step( $done, 'completed', [ 'code' => 'YM1' ] );
        $this->runs->start_step( $id, 'cp', 2, [], '2' );

        $this->slice( $id );

        $this->assertNotContains( 'ann@x.com', array_column( $this->coupons->created, 'email' ) );
        $this->assertNotContains( 'bao@x.com', array_column( $this->coupons->created, 'email' ) );
        $this->assertSame( 'failed', $this->runs->step( $id, 'cp', 2 )['status'], 'interrupted, never run again' );
    }

    public function test_inside_a_loop_over_order_items_the_triggers_order_is_still_the_triggers(): void {
        $this->order_items( [ 'Hat', 'Scarf' ] );
        $this->graph(
            [
                'loop' => [ 'for_each', [ 'source' => 'order.items' ] ],
                'note' => [
                    'add_note',
                    [
                        'note' => 'n',
                        'type' => 'private',
                    ],
                    'loop',
                ],
            ],
            [ [ 't', 'loop' ], [ 'loop', 'note', 'body' ] ]
        );
        $id = $this->new_run();

        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame( 2, count( $this->runs->steps( $id ) ) - 1 );
        $this->assertSame( [], $this->orders[11]->notes );
    }

    public function test_in_a_nested_loop_over_an_orders_items_order_is_still_the_outer_item(): void {
        $this->orders[11] = new FakeOrder(
            [
                'id'            => 11,
                'billing_email' => 'ann@x.com',
                'total'         => 10.0,
                'line_items'    => [
                    201 => new \WC_Order_Item_Product(
                        [
                            'id'   => 201,
                            'name' => 'Hat',
                        ]
                    ),
                    202 => new \WC_Order_Item_Product(
                        [
                            'id'   => 202,
                            'name' => 'Scarf',
                        ]
                    ),
                ],
            ]
        );
        $this->items      = $this->orders[11]->get_items();
        $this->graph(
            [
                'outer' => [
                    'list_of',
                    [
                        'type' => 'order',
                        'ids'  => [ 11 ],
                    ],
                ],
                'inner' => [ 'for_each', [ 'source' => 'order.items' ], 'outer' ],
                'note'  => [
                    'add_note',
                    [
                        'note' => '{{ loop.item.name }}',
                        'type' => 'private',
                    ],
                    'inner',
                ],
            ],
            [ [ 't', 'outer' ], [ 'outer', 'inner', 'body' ], [ 'inner', 'note', 'body' ] ]
        );
        $id = $this->new_run();

        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame( [ [ 'Hat', 0 ], [ 'Scarf', 0 ] ], $this->orders[11]->notes, 'the inner loop walks the outer order\'s items and the note goes on that order' );
    }
}
