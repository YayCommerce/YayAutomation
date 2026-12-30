<?php
namespace YayMatik\Tests\Unit\Core\Runtime;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeOrder;
use YayMatik\Tests\Support\FakeQueue;
use YayMatik\Tests\Support\FakeRunRepository;
use YayMatik\Tests\Support\FakeWorkflows;
use YayMatik\Workflow\Core\Runtime\Dispatcher;
use YayMatik\Workflow\Triggers\OrderStatusChanged;

require_once dirname( __DIR__, 3 ) . '/Support/woocommerce-stubs.php';

/** A workflow's run limit per hour and per day: a start over it is refused, counted once per workflow, and the workflow stays on. */
final class DispatcherRunLimitTest extends TestCase {

    /** @var FakeRunRepository */
    private $runs;

    /** @var FakeWorkflows */
    private $workflows;

    /** @var FakeQueue */
    private $queue;

    /** @var OrderStatusChanged */
    private $trigger;

    /** @var Dispatcher */
    private $dispatcher;

    protected function setUp(): void {
        $this->runs      = new FakeRunRepository();
        $this->workflows = new FakeWorkflows();
        $this->queue     = new FakeQueue();
        $this->trigger   = new OrderStatusChanged();

        $this->workflows->workflows[1] = [
            'id'          => '1',
            'name'        => 'Limited',
            'status'      => 'active',
            'activatedAt' => '2026-10-01T08:00:00Z',
            'settings'    => self::limit( null, null ),
            'graph'       => [
                'nodes' => [
                    [
                        'id'   => 't',
                        'kind' => 'trigger',
                        'data' => [
                            'block'  => OrderStatusChanged::ID,
                            'config' => $this->trigger->sanitize( [] ),
                        ],
                    ],
                ],
                'edges' => [],
            ],
        ];
        $this->workflows->versions[1]  = 11;
        $this->dispatcher              = $this->dispatcher();
        FakeOrder::$found              = [];
    }

    protected function tearDown(): void {
        FakeOrder::$found = [];
    }

    private function dispatcher(): Dispatcher {
        return new Dispatcher( $this->runs, $this->queue, $this->workflows, function (): void {}, fn() => null, fn() => [ $this->trigger ] );
    }

    private static function limit( ?int $per_hour, ?int $per_day ): array {
        return [
            'runLimit' => [
                'perHour' => $per_hour,
                'perDay'  => $per_day,
            ],
        ];
    }

    private function set_limit( ?int $per_hour, ?int $per_day ): void {
        $this->workflows->workflows[1]['settings'] = self::limit( $per_hour, $per_day );
    }

    private function order( int $id ): array {
        FakeOrder::$found[ $id ] = new FakeOrder(
            [
                'id'   => $id,
                'type' => 'shop_order',
            ]
        );
        return [
            'order_id' => $id,
            'from'     => 'pending',
            'to'       => 'processing',
        ];
    }

    /**
     * Events of orders, flushed.
     *
     * @param int $count
     * @param int $first Id of the first order.
     */
    private function flush_orders( int $count, int $first = 100 ): void {
        for ( $i = 0; $i < $count; $i++ ) {
            $this->dispatcher->collect( $this->trigger, $this->order( $first + $i ) );
        }
        $this->dispatcher->flush();
    }

    /**
     * A run of the workflow, started `$seconds` ago.
     *
     * @param int    $seconds
     * @param string $status
     */
    private function old_run( int $seconds, string $status = 'completed' ): void {
        $id                                    = $this->runs->create_run(
            [
                'workflow_id' => 1,
                'version_id'  => 11,
            ]
        );
        $this->runs->runs[ $id ]['status']     = $status;
        $this->runs->runs[ $id ]['started_at'] = gmdate( 'Y-m-d H:i:s', strtotime( $this->runs->now . ' UTC' ) - $seconds );
    }

    public function test_without_a_limit_nothing_is_counted_and_nothing_refused(): void {
        $this->flush_orders( 5 );

        $this->assertCount( 5, $this->runs->runs );
        $this->assertSame( [], $this->runs->started_queries );
        $this->assertSame( [], $this->runs->refused_starts );
    }

    public function test_a_start_over_the_hourly_limit_is_refused_and_the_workflow_stays_on(): void {
        $this->set_limit( 2, null );
        $this->flush_orders( 3 );

        $this->assertCount( 2, $this->runs->runs );
        $this->assertSame( [], $this->workflows->deactivated );
        $this->assertSame( 'active', $this->workflows->workflows[1]['status'] );
        $this->assertCount( 2, $this->queue->jobs );
    }

    public function test_the_daily_limit_refuses_when_the_hourly_one_still_has_room(): void {
        $this->set_limit( 5, 2 );
        $this->flush_orders( 3 );

        $this->assertCount( 2, $this->runs->runs );
    }

    public function test_the_hourly_limit_refuses_when_the_daily_one_still_has_room(): void {
        $this->set_limit( 1, 50 );
        $this->flush_orders( 2 );

        $this->assertCount( 1, $this->runs->runs );
    }

    public function test_the_windows_slide_a_run_59_minutes_old_counts_one_61_minutes_old_does_not(): void {
        $this->set_limit( 1, null );
        $this->old_run( 59 * 60 );
        $this->flush_orders( 1, 100 );
        $this->assertCount( 1, $this->runs->runs, 'a run 59 minutes old uses the hour' );

        $this->runs->runs = [];
        $this->old_run( 61 * 60 );
        $this->dispatcher = $this->dispatcher();
        $this->flush_orders( 1, 200 );
        $this->assertCount( 2, $this->runs->runs, 'a run 61 minutes old no longer counts' );
    }

    public function test_the_day_is_the_last_24_hours(): void {
        $this->set_limit( null, 1 );
        $this->old_run( 23 * 3600 );
        $this->flush_orders( 1 );
        $this->assertCount( 1, $this->runs->runs );

        $this->runs->runs = [];
        $this->old_run( 25 * 3600 );
        $this->dispatcher = $this->dispatcher();
        $this->flush_orders( 1, 200 );
        $this->assertCount( 2, $this->runs->runs );
    }

    public function test_skipped_rows_are_no_starts(): void {
        $this->set_limit( 1, null );
        $this->old_run( 60, 'skipped' );
        $this->flush_orders( 1 );

        $this->assertCount( 2, $this->runs->runs );
    }

    public function test_the_count_stops_at_the_limit(): void {
        $this->set_limit( 3, 7 );
        $this->flush_orders( 1 );

        $this->assertSame(
            [
                [ 1, 3600, 3 ],
                [ 1, 86400, 7 ],
            ],
            $this->runs->started_queries
        );
    }

    public function test_each_count_is_read_once_per_flush(): void {
        $this->set_limit( 100, 500 );
        $this->flush_orders( 50 );

        $this->assertCount( 2, $this->runs->started_queries );
        $this->assertCount( 50, $this->runs->runs );
    }

    public function test_the_next_flush_counts_again(): void {
        $this->set_limit( 100, 500 );
        $this->flush_orders( 2 );
        $this->flush_orders( 2, 200 );

        $this->assertCount( 4, $this->runs->started_queries );
    }

    public function test_a_limit_changed_between_two_flushes_applies_to_the_next_one(): void {
        $this->set_limit( 5, null );
        $this->flush_orders( 2 );
        $this->set_limit( 3, null );
        $this->flush_orders( 3, 200 );

        $this->assertCount( 3, $this->runs->runs );
    }

    public function test_a_raised_limit_is_read_again_within_the_same_window(): void {
        $this->set_limit( 1, null );
        $this->flush_orders( 2 );
        $this->set_limit( 3, null );
        $this->dispatcher->start_run( $this->workflows->workflows[1], $this->trigger, $this->order( 300 ) );

        $this->assertCount( 2, $this->runs->runs );
    }

    public function test_a_failing_count_starts_the_run(): void {
        $this->set_limit( 1, null );
        $this->old_run( 60 );
        $this->runs->started_fails = true;
        $this->flush_orders( 1 );

        $this->assertCount( 2, $this->runs->runs );
        $this->assertSame( [], $this->runs->refused_starts );
    }

    public function test_the_refusals_of_a_flush_are_written_once_per_workflow(): void {
        $this->set_limit( 1, null );
        $this->flush_orders( 4 );

        $this->assertCount( 1, $this->runs->refused_starts );
        list( $workflow_id, $since, $count ) = $this->runs->refused_starts[0];
        $this->assertSame( [ 1, (int) strtotime( '2026-10-01T08:00:00Z' ), 3 ], [ $workflow_id, $since, $count ] );
    }

    public function test_two_flushes_write_their_own_counts_for_the_counter_to_add_up(): void {
        $this->set_limit( 1, null );
        $this->flush_orders( 3 );
        $this->flush_orders( 2, 200 );

        $this->assertSame( [ 2, 2 ], array_column( $this->runs->refused_starts, 2 ), 'one write per flush, each with its own count' );
    }

    public function test_no_refusal_writes_nothing(): void {
        $this->set_limit( 10, null );
        $this->flush_orders( 2 );

        $this->assertSame( [], $this->runs->refused_starts );
    }

    public function test_start_outside_a_flush_writes_the_count_at_once(): void {
        $this->set_limit( 1, null );
        $this->assertGreaterThan( 0, $this->dispatcher->start( $this->workflows->workflows[1], $this->trigger, $this->order( 100 ) ) );
        $this->assertSame( 0, $this->dispatcher->start( $this->workflows->workflows[1], $this->trigger, $this->order( 101 ) ) );

        $this->assertCount( 1, $this->runs->refused_starts );
        $this->assertSame( 1, $this->runs->refused_starts[0][2] );
    }

    public function test_a_start_that_was_not_going_to_happen_is_not_counted_as_refused(): void {
        $this->set_limit( 1, null );
        $this->old_run( 60 );
        $this->workflows->versions[1] = 0;
        $this->flush_orders( 2 );

        $this->assertSame( [], $this->runs->refused_starts );
        $this->assertSame( [], $this->runs->started_queries );
    }

    public function test_a_refusal_releases_the_claim_of_a_trigger_that_claims_per_workflow(): void {
        $this->set_limit( 1, null );
        $this->old_run( 60 );
        $trigger = new class() extends OrderStatusChanged {
            public function claims_per_workflow( array $config ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- the parent's signature.
                return true;
            }

            public function claim_key( array $args ): string {
                return 'order:' . $args['order_id'];
            }
        };
        $this->dispatcher->collect( $trigger, $this->order( 100 ) );
        $this->dispatcher->flush();

        $this->assertSame( [], $this->runs->claims );
        $this->assertCount( 1, $this->runs->runs );
    }

    public function test_chained_starts_count_and_are_refused_without_a_chained_limit_note(): void {
        $root_id = $this->runs->create_run(
            [
                'workflow_id' => 9,
                'version_id'  => 19,
                'subject'     => 'interval:1',
            ]
        );
        $root    = $this->runs->runs[ $root_id ];
        $this->set_limit( 2, null );
        $ids = [];
        for ( $i = 0; $i < 3; $i++ ) {
            $ids[] = $this->dispatcher->start_run( $this->workflows->workflows[1], $this->trigger, $this->order( 100 + $i ), $root );
        }
        $this->dispatcher->flush();

        $this->assertSame( 0, $ids[2] );
        $this->assertGreaterThan( 0, $ids[1] );
        $this->assertNull( $this->runs->runs[ $root_id ]['error'] );
        $this->assertSame( 1, $this->runs->refused_starts[0][2] );
    }

    public function test_a_trigger_that_marks_its_subject_first_keeps_the_mark_when_the_start_is_refused(): void {
        $this->set_limit( 1, null );
        $this->old_run( 60 );
        // Order paid, Order created and the cart triggers claim in `claim()`, before any start: a refused event is not tried again.
        $trigger = new class() extends OrderStatusChanged {
            /** @var int[] Orders marked. */
            public $marked = [];

            public function claim( array $args ): bool {
                $this->marked[] = $args['order_id'];
                return true;
            }
        };
        $this->dispatcher->collect( $trigger, $this->order( 100 ) );
        $this->dispatcher->flush();

        $this->assertSame( [ 100 ], $trigger->marked );
        $this->assertCount( 1, $this->runs->runs, 'no run for it' );
        $this->assertSame( 1, $this->runs->refused_starts[0][2] );
    }
}
