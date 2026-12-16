<?php
namespace YayMatik\Tests\Unit\Core\Runtime;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeCouponWriter;
use YayMatik\Tests\Support\FakeMailer;
use YayMatik\Tests\Support\FakeOrder;
use YayMatik\Workflow\Actions\AddOrderNote;
use YayMatik\Workflow\Actions\GenerateCoupon;
use YayMatik\Workflow\Actions\SendInternalEmail;
use YayMatik\Workflow\Core\Data\Ref;
use YayMatik\Workflow\Core\Data\RefResolver;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Email\DeliveryStatus;
use YayMatik\Workflow\Core\Runtime\StepKey;

require_once dirname( __DIR__, 3 ) . '/Support/woocommerce-stubs.php';
require_once dirname( __DIR__, 3 ) . '/Support/fake-wc.php';

/** What a step does when its row is tried again: the mail, coupon and note a first try made aren't made twice. */
final class SecondTryEffectsTest extends TestCase {

    private const KEY = '12.1795000000';

    /** @var array[] [ key, to ] of each `mark_sent()`. */
    private $marked = [];

    /** @var callable */
    private $mark;

    protected function setUp(): void {
        FakeMailer::$current = new FakeMailer();
        $prop                = new \ReflectionProperty( DeliveryStatus::class, 'mark' );
        $prop->setAccessible( true );
        $this->mark = $prop->getValue();
        $prop->setValue(
            null,
            function ( string $key, $to ): bool {
                $this->marked[] = [ $key, $to ];
                return true;
            }
        );
        unset( $GLOBALS['yaymatik_test_comments_found'], $GLOBALS['yaymatik_test_comment_queries'], $GLOBALS['yaymatik_test_comment_meta'] );
    }

    protected function tearDown(): void {
        $prop = new \ReflectionProperty( DeliveryStatus::class, 'mark' );
        $prop->setAccessible( true );
        $prop->setValue( null, $this->mark );
        $running = new \ReflectionProperty( DeliveryStatus::class, 'running' );
        $running->setAccessible( true );
        $running->setValue( null, [] );
        unset( $GLOBALS['yaymatik_test_comments_found'] );
    }

    /**
     * A scope on a step's row; `$reopened` is the output the row held when this try began, null on a first try.
     *
     * @param array|null $reopened
     * @param string     $path
     * @param array|null $order
     */
    private function scope( ?array $reopened, string $path = '', ?FakeOrder $order = null ): Scope {
        $scope = new Scope(
            [
                'trigger' => [
                    'order'    => new Ref( 'order', 12 ),
                    'customer' => [ 'email' => 'ann@x.com' ],
                ],
            ],
            new RefResolver( [ 'order' => fn() => $order ] )
        );
        $scope->set_current_step( 5, 'n1', self::KEY, $path, $reopened );
        return $scope;
    }

    private function internal(): array {
        $step = new SendInternalEmail();
        return $step->sanitize(
            [
                'recipients' => 'boss@x.com, ops@x.com',
                'subject'    => 'Hi',
                'message'    => 'Body',
            ]
        );
    }

    public function test_a_first_try_sends_and_marks_the_row_with_its_recipients(): void {
        DeliveryStatus::start( self::KEY );
        $result = ( new SendInternalEmail() )->run( $this->scope( null ), $this->internal() );

        $this->assertTrue( $result->is_ok() );
        $this->assertCount( 1, FakeMailer::$current->sent );
        $this->assertSame( [ [ self::KEY, [ 'boss@x.com', 'ops@x.com' ] ] ], $this->marked, 'the list its output carries' );
    }

    public function test_a_second_try_after_a_sent_mark_sends_nothing_and_keeps_the_declared_to(): void {
        $result = ( new SendInternalEmail() )->run( $this->scope( [ 'delivery' => [ 'status' => 'sent' ] ] ), $this->internal() );

        $this->assertTrue( $result->is_ok() );
        $this->assertSame( [ 'to' => [ 'boss@x.com', 'ops@x.com' ] ], $result->outputs() );
        $this->assertSame( [], FakeMailer::$current->sent );
        $this->assertSame( [], $this->marked );
    }

    public function test_a_later_stage_counts_as_sent_a_failed_or_bounced_mark_does_not(): void {
        foreach ( [ 'delivered', 'opened', 'clicked' ] as $status ) {
            ( new SendInternalEmail() )->run( $this->scope( [ 'delivery' => [ 'status' => $status ] ] ), $this->internal() );
        }
        $this->assertSame( [], FakeMailer::$current->sent );

        foreach ( [ 'failed', 'bounced' ] as $status ) {
            ( new SendInternalEmail() )->run( $this->scope( [ 'delivery' => [ 'status' => $status ] ] ), $this->internal() );
        }
        $this->assertCount( 2, FakeMailer::$current->sent );
    }

    public function test_a_second_try_with_no_mark_sends(): void {
        ( new SendInternalEmail() )->run( $this->scope( [] ), $this->internal() );

        $this->assertCount( 1, FakeMailer::$current->sent );
    }

    public function test_the_hook_path_marks_the_running_row_without_a_recipient_and_only_once(): void {
        DeliveryStatus::start( self::KEY );
        $mail = [ 'headers' => [ DeliveryStatus::HEADER => self::KEY ] ];
        DeliveryStatus::on_sent( $mail );
        DeliveryStatus::on_sent( $mail );

        $this->assertSame( [ [ self::KEY, null ] ], $this->marked );
    }

    public function test_a_send_test_and_a_step_not_running_leave_no_mark(): void {
        DeliveryStatus::sent( DeliveryStatus::TEST, 'a@x.com' );
        DeliveryStatus::sent( self::KEY, 'a@x.com' );
        DeliveryStatus::on_sent( [ 'headers' => [ DeliveryStatus::HEADER => self::KEY ] ] );

        $this->assertSame( [], $this->marked );
    }

    public function test_a_second_try_returns_the_coupon_the_first_saved(): void {
        $coupons      = new FakeCouponWriter();
        $coupons->hit = [
            'code'          => 'ym-aaaa',
            'discount_type' => 'percent',
            'amount'        => 10.0,
            'free_shipping' => false,
            'expires'       => 1795000000,
        ];
        $step         = new GenerateCoupon( $coupons, fn() => 1790000000, new \DateTimeZone( 'UTC' ) );
        $config       = $step->sanitize( [ 'code_prefix' => 'YM' ] );
        $result       = $step->run( $this->scope( [] ), $config );

        $this->assertSame(
            [
                'code'       => 'YM-AAAA',
                'amount'     => '10%',
                'expires_at' => '2026-11-18',
            ],
            $result->outputs()
        );
        $this->assertSame( [ [ self::KEY, 5, 'n1', false ] ], $coupons->found );
        $this->assertSame( [], $coupons->created );
    }

    public function test_a_first_try_never_looks_a_coupon_up_and_saves_the_key(): void {
        $coupons = new FakeCouponWriter();
        $step    = new GenerateCoupon( $coupons, fn() => 1790000000, new \DateTimeZone( 'UTC' ) );
        $step->run( $this->scope( null ), $step->sanitize( [ 'code_prefix' => 'YM' ] ) );

        $this->assertSame( [], $coupons->found );
        $this->assertSame( self::KEY, $coupons->created[0]['step_key'] );
    }

    public function test_a_coupon_in_a_loop_is_looked_up_as_in_a_loop_and_a_miss_creates_one(): void {
        $coupons = new FakeCouponWriter();
        $step    = new GenerateCoupon( $coupons, fn() => 1790000000, new \DateTimeZone( 'UTC' ) );
        $step->run( $this->scope( [], '2' ), $step->sanitize( [ 'code_prefix' => 'YM' ] ) );

        $this->assertSame( [ [ self::KEY, 5, 'n1', true ] ], $coupons->found );
        $this->assertCount( 1, $coupons->created, 'item 2 gets its own coupon, not item 1’s' );
    }

    public function test_a_free_shipping_coupon_reads_back_as_free_shipping(): void {
        $coupons      = new FakeCouponWriter();
        $coupons->hit = [
            'code'          => 'YM-FREE',
            'discount_type' => 'fixed_cart',
            'amount'        => 0.0,
            'free_shipping' => true,
            'expires'       => null,
        ];
        $step         = new GenerateCoupon( $coupons, fn() => 1790000000, new \DateTimeZone( 'UTC' ) );
        $result       = $step->run( $this->scope( [] ), $step->sanitize( [ 'discount_type' => 'free_shipping' ] ) );

        $this->assertSame(
            [
                'code'       => 'YM-FREE',
                'amount'     => 'Free shipping',
                'expires_at' => '',
            ],
            $result->outputs()
        );
    }

    public function test_a_note_goes_in_with_the_step_key_and_a_second_try_adds_none(): void {
        $order = new FakeOrder( [ 'id' => 12 ] );
        $step  = new AddOrderNote();
        $step->run( $this->scope( null, '', $order ), $step->sanitize( [ 'note' => 'Hi' ] ) );

        $this->assertCount( 1, $order->notes );
        $this->assertSame( [ '_yaymatik_step_key' => self::KEY ], $order->note_data[0]['comment_meta'], 'in the note’s own data, so a crash while a customer mail goes out keeps it' );
        $this->assertArrayNotHasKey( 'yaymatik_test_comment_meta', $GLOBALS );
        $this->assertSame( [], $GLOBALS['yaymatik_test_filters']['woocommerce_new_order_note_data'] ?? [], 'the filter is gone' );

        $GLOBALS['yaymatik_test_comments_found'] = [ 77 ];
        $step->run( $this->scope( [], '', $order ), $step->sanitize( [ 'note' => 'Hi' ] ) );
        $this->assertCount( 1, $order->notes, 'found by its key: no second note' );
        $query = end( $GLOBALS['yaymatik_test_comment_queries'] );
        $this->assertSame( [ 12, 'order_note', '_yaymatik_step_key', self::KEY ], [ $query['post_id'], $query['type'], $query['meta_key'], $query['meta_value'] ] );
    }

    public function test_the_key_filter_serves_one_note_and_is_gone_after_a_throw(): void {
        $order              = new FakeOrder( [ 'id' => 12 ] );
        $order->note_throws = new \RuntimeException( 'The customer mail crashed.' );
        $step               = new AddOrderNote();
        try {
            $step->run( $this->scope( null, '', $order ), $step->sanitize( [ 'note' => 'Hi' ] ) );
            $this->fail( 'the throw should pass through' );
        } catch ( \RuntimeException $e ) {
            $this->assertSame( [ '_yaymatik_step_key' => self::KEY ], $order->note_data[0]['comment_meta'], 'the note was keyed before the mail went out' );
        }
        $this->assertSame( [], $GLOBALS['yaymatik_test_filters']['woocommerce_new_order_note_data'] ?? [] );

        $other = new FakeOrder( [ 'id' => 12 ] );
        $other->add_order_note( 'From another plugin' );
        $this->assertArrayNotHasKey( 'comment_meta', $other->note_data[0] );
    }

    public function test_a_second_try_with_no_saved_note_adds_it(): void {
        $order = new FakeOrder( [ 'id' => 12 ] );
        $step  = new AddOrderNote();
        $step->run( $this->scope( [], '', $order ), $step->sanitize( [ 'note' => 'Hi' ] ) );

        $this->assertCount( 1, $order->notes );
    }
}
