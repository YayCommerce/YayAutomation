<?php
namespace YayMatik\Tests\Unit\Core\Runtime;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeClock;
use YayMatik\Tests\Support\FakeDueItems;
use YayMatik\Tests\Support\FakeGraphSource;
use YayMatik\Tests\Support\FakeQueue;
use YayMatik\Tests\Support\FakeRunRepository;
use YayMatik\Tests\Support\FakeWorkflows;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Workflow\Core\Runtime\Dispatcher;
use YayMatik\Workflow\Core\Runtime\DueFollow;
use YayMatik\Workflow\Core\Runtime\DueSweep;
use YayMatik\Workflow\Core\Runtime\DueTiming;
use YayMatik\Workflow\Core\Runtime\Queue;
use YayMatik\Workflow\Core\Storage\DueRunStore;
use YayMatik\Workflow\Core\Storage\TriggerClaimStore;
use YayMatik\Workflow\Extension\Register\ExtensionTrigger;
use YayMatik\Workflow\Extension\Register\Extensions;
use YayMatik\Workflow\Extension\Run\DueList;

/** The daily sweep of due-date triggers: which days it reads, the runs and claims it makes, and where a chain stops. */
final class DueSweepTest extends TestCase {

    /** Sunday 2027-03-07 08:00 in Berlin (CET). */
    private const NOW = 1804402800;

    /** @var FakeDueItems */
    private $plugin;

    /** @var ExtensionTrigger[] */
    private $triggers = [];

    /** @var FakeClock */
    private $clock;

    /** @var FakeRunRepository */
    private $runs;

    /** @var FakeQueue */
    private $queue;

    /** @var FakeWorkflows */
    private $workflows;

    /** @var array[] [ at, hook, args ] per job queued. */
    private $jobs = [];

    /** @var Dispatcher */
    private $dispatcher;

    /** @var DueSweep */
    private $sweep;

    protected function setUp(): void {
        $GLOBALS['yaymatik_test_options'] = [
            'timezone_string'                       => 'Europe/Berlin',
            'yaymatik_db_version'                   => '21',
            // Yesterday's chain finished: no catch-up unless a test asks.
            DueSweep::SWEPT . FakeDueItems::TRIGGER => '2027-03-06',
            DueSweep::SWEPT . 'acme_points_expire'  => '2027-03-06',
        ];
        $GLOBALS['wpdb']                  = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress here.
        $this->plugin                     = new FakeDueItems();
        $this->triggers                   = [ FakeDueItems::TRIGGER => $this->plugin->trigger() ];
        $this->clock                      = new FakeClock();
        $this->clock->now                 = self::NOW;
        $this->runs                       = new FakeRunRepository();
        $this->queue                      = new FakeQueue();
        $this->workflows                  = new FakeWorkflows();
        $this->jobs                       = [];
        $this->workflow(
            9,
            [
                'when' => 'before',
                'days' => 3,
            ]
        );
        $this->dispatcher = new Dispatcher( $this->runs, $this->queue, $this->workflows, function () {}, fn() => null, fn() => [] );
        $this->sweep      = new DueSweep(
            $this->workflows,
            $this->clock,
            $this->dispatcher,
            fn( string $id ) => $this->triggers[ $id ] ?? null,
            function ( int $at, string $hook, array $args ) {
                $this->jobs[] = [ $at, $hook, $args ];
            },
            new DueFollow( $this->runs, new FakeGraphSource(), $this->queue, $this->clock, fn( string $id ) => $this->triggers[ $id ] ?? null )
        );
    }

    protected function tearDown(): void {
        unset( $GLOBALS['yaymatik_test_options'] );
        $GLOBALS['wpdb'] = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the bootstrap's empty one.
    }

    /**
     * An active workflow on the due-date trigger, live as version `$id`.
     *
     * @param int    $id
     * @param array  $due
     * @param string $activated GMT.
     * @param string $trigger
     */
    private function workflow( int $id, array $due, string $activated = '2027-03-01T10:00:00+00:00', string $trigger = FakeDueItems::TRIGGER ): void {
        $this->workflows->workflows[ $id ] = [
            'id'          => (string) $id,
            'status'      => 'active',
            'activatedAt' => $activated,
            'graph'       => [
                'nodes' => [
                    [
                        'id'   => 't',
                        'kind' => 'trigger',
                        'data' => [
                            'block'  => $trigger,
                            'config' => [],
                            'due'    => $due,
                        ],
                    ],
                ],
                'edges' => [],
            ],
        ];
        $this->workflows->versions[ $id ]  = $id;
    }

    /**
     * Items due on `$day`, ids from `$from`.
     *
     * @param int    $count
     * @param string $day
     * @param int    $from
     */
    private function items( int $count, string $day, int $from = 1 ): void {
        for ( $id = $from; $id < $from + $count; $id++ ) {
            $this->plugin->items[ (string) $id ] = [ 'due' => $day ];
        }
    }

    /**
     * The run day the trigger is marked swept to: its option, or the conditional update that moves it.
     *
     * @param string $trigger_id
     */
    private function swept( string $trigger_id ): string {
        $swept = (string) get_option( DueSweep::SWEPT . $trigger_id );
        foreach ( $GLOBALS['wpdb']->calls as $call ) {
            if ( preg_match( "/SET option_value = '([0-9-]+)' WHERE option_name = '" . DueSweep::SWEPT . $trigger_id . "' AND option_value < '[0-9-]+'/", (string) $call[1], $m ) && $m[1] > $swept ) {
                $swept = $m[1];
            }
        }
        return $swept;
    }

    /** @return array[] The page jobs queued. */
    private function pages(): array {
        return array_values( array_filter( $this->jobs, fn( array $job ) => DueSweep::PAGE_HOOK === $job[1] ) );
    }

    /**
     * Runs a queued page job.
     *
     * @param array $job
     */
    private function run_page( array $job ): void {
        $this->sweep->page( ...$job[2] );
    }

    public function test_the_sweep_queues_tomorrows_sweep_at_eight_and_one_page_per_trigger(): void {
        $this->items( 1, '2027-03-10' );
        $this->sweep->sweep();

        $this->assertSame( [ strtotime( '2027-03-08 07:00:00 UTC' ), DueSweep::HOOK, [] ], $this->jobs[0] );
        $this->assertSame( [ [ self::NOW, DueSweep::PAGE_HOOK, [ FakeDueItems::TRIGGER, '2027-03-07', '2027-03-10', '', '' ] ] ], $this->pages() );
    }

    public function test_before_eight_the_next_sweep_is_today(): void {
        $this->clock->now = self::NOW - 3600;
        $this->sweep->schedule_next();

        $this->assertSame( self::NOW, $this->jobs[0][0] );
    }

    public function test_a_sweep_that_runs_before_eight_sweeps_the_day_before(): void {
        $this->items( 1, '2027-03-10' );
        $this->items( 1, '2027-03-11', 2 );
        // 00:30 on Monday 2027-03-08 in Berlin: Sunday's 08:00 is the last one passed.
        $this->clock->now = self::NOW + 16 * HOUR_IN_SECONDS + 30 * MINUTE_IN_SECONDS;
        $this->sweep->sweep();

        $this->assertSame( [ [ $this->clock->now, DueSweep::PAGE_HOOK, [ FakeDueItems::TRIGGER, '2027-03-07', '2027-03-10', '', '' ] ] ], $this->pages() );
        $this->assertSame( strtotime( '2027-03-08 07:00:00 UTC' ), $this->jobs[0][0], 'the 08:00 job still comes today' );
        $this->run_page( $this->pages()[0] );
        $this->assertSame( [ '1' ], array_column( array_column( array_column( $this->runs->runs, 'scope' ), 'trigger' ), DueTiming::ITEM ) );
        $this->assertSame( '2027-03-07', $this->swept( FakeDueItems::TRIGGER ) );

        // The fake database doesn't run the marker's conditional update.
        update_option( DueSweep::SWEPT . FakeDueItems::TRIGGER, $this->swept( FakeDueItems::TRIGGER ) );
        $this->jobs       = [];
        $this->clock->now = self::NOW + DAY_IN_SECONDS;
        $this->sweep->sweep();
        $this->assertSame( [ FakeDueItems::TRIGGER, '2027-03-08', '2027-03-11', '', '' ], $this->pages()[0][2], 'the 08:00 job sweeps the new day' );
    }

    public function test_a_sweep_before_eight_takes_the_day_befores_activations_catch_up_and_past_days(): void {
        // Activated after Sunday's 08:00: its first fire day is Monday, which the 00:30 job doesn't sweep.
        $this->workflow(
            10,
            [
                'when' => 'before',
                'days' => 5,
            ],
            '2027-03-07T09:00:00+00:00'
        );
        $this->workflow( 11, [ 'when' => 'on' ] );
        update_option( DueSweep::SWEPT . FakeDueItems::TRIGGER, '2027-03-05' );
        $this->clock->now = self::NOW + 16 * HOUR_IN_SECONDS + 30 * MINUTE_IN_SECONDS;

        // Sunday and its missed Saturday: before 3 due 03-09 and 03-10; on 03-06 and 03-07 are already past at 00:30 Monday.
        $this->assertSame( [ '2027-03-09', '2027-03-10' ], $this->sweep->due_days( $this->triggers[ FakeDueItems::TRIGGER ], '2027-03-07' ) );
    }

    public function test_a_page_starts_one_run_per_item_with_a_claim_that_expires(): void {
        $this->items( 2, '2027-03-10' );
        $this->sweep->sweep();
        $this->run_page( $this->pages()[0] );

        $this->assertCount( 2, $this->runs->runs );
        $key   = TriggerClaimStore::due_key( FakeDueItems::TRIGGER, '1', '2027-03-10' );
        $scope = $this->runs->runs[1]['scope']['trigger'];
        $this->assertSame( '1', $scope[ DueTiming::ITEM ] );
        $this->assertSame( $key, $scope[ DueTiming::CLAIM_KEY ] );
        $this->assertSame( '2027-03-10', $scope['due_date'] );
        $this->assertSame( '2027-03-12', $this->runs->expires[ "9|{$key}" ] );
        $this->assertCount( 2, $this->queue->jobs );
        $this->assertSame( '2027-03-07', $this->swept( FakeDueItems::TRIGGER ) );
    }

    public function test_a_full_page_queues_the_next_after_its_last_item_two_minutes_later(): void {
        $this->items( 201, '2027-03-10' );
        $this->sweep->sweep();
        $this->run_page( $this->pages()[0] );

        $this->assertCount( 200, $this->runs->runs );
        $this->assertSame( [ self::NOW + 120, DueSweep::PAGE_HOOK, [ FakeDueItems::TRIGGER, '2027-03-07', '2027-03-10', '2027-03-10', '200' ] ], $this->pages()[1] );
        $this->assertSame( '2027-03-06', $this->swept( FakeDueItems::TRIGGER ), 'not swept before the last page' );

        $this->run_page( $this->pages()[1] );
        $this->assertCount( 201, $this->runs->runs );
        $this->assertSame( '2027-03-07', $this->swept( FakeDueItems::TRIGGER ) );
    }

    public function test_the_next_due_day_follows_when_one_day_ends(): void {
        $this->workflow( 10, [ 'when' => 'on' ] );
        $this->items( 1, '2027-03-07' );
        $this->items( 1, '2027-03-10', 50 );
        $this->sweep->sweep();
        $this->assertSame( '2027-03-07', $this->pages()[0][2][2] );

        $this->run_page( $this->pages()[0] );
        $this->assertSame( [ FakeDueItems::TRIGGER, '2027-03-07', '2027-03-10', '', '' ], $this->pages()[1][2] );
        $this->run_page( $this->pages()[1] );

        $this->assertSame( [ 10, 9 ], array_column( $this->runs->runs, 'workflow_id' ) );
    }

    public function test_an_item_already_claimed_starts_no_second_run(): void {
        $this->items( 1, '2027-03-10' );
        $this->sweep->page( FakeDueItems::TRIGGER, '2027-03-07', '2027-03-10' );
        $this->sweep->page( FakeDueItems::TRIGGER, '2027-03-07', '2027-03-10' );

        $this->assertCount( 1, $this->runs->runs );
    }

    public function test_a_refused_start_gives_its_claim_back(): void {
        $this->items( 1, '2027-03-10' );
        unset( $this->workflows->versions[9] );
        $this->sweep->page( FakeDueItems::TRIGGER, '2027-03-07', '2027-03-10' );

        $this->assertSame( [], $this->runs->runs );
        $this->assertSame( [], $this->runs->claims );
        $this->assertSame( [], $this->runs->links, 'a refused start leaves no link' );
    }

    public function test_a_started_run_is_linked_to_its_item_and_due_day_before_its_job_is_queued(): void {
        $runs       = $this->runs;
        $queue      = new class( $runs ) implements Queue {
            /** @var array Run id => whether it was linked when its job was queued. */
            public $linked = [];
            /** @var FakeRunRepository */
            private $runs;
            /**
             * @param FakeRunRepository $runs
             */
            public function __construct( FakeRunRepository $runs ) {
                $this->runs = $runs;
            }
            public function available(): bool {
                return true;
            }
            public function enqueue( int $run_id, ?int $at = null ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- interface signature.
                $this->linked[ $run_id ] = isset( $this->runs->links[ $run_id ] );
                return true;
            }
            public function reschedule( int $run_id, int $at ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- interface signature.
                return true;
            }
            public function recover( int $run_id ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- interface signature.
                return true;
            }
        };
        $dispatcher = new Dispatcher( $this->runs, $queue, $this->workflows, function () {}, fn() => null, fn() => [] );
        $this->items( 2, '2027-03-10' );
        $page = ( new DueList( $this->clock ) )->page( $this->triggers[ FakeDueItems::TRIGGER ], '2027-03-10', null );
        $dispatcher->due( $this->triggers[ FakeDueItems::TRIGGER ], $page['items'], '2027-03-10', '2027-03-07', false, self::NOW, new DueFollow( $this->runs, new FakeGraphSource(), $queue, $this->clock, fn() => null ) );
        $dispatcher->flush();

        $this->assertSame(
            [
                1 => true,
                2 => true,
            ],
            $queue->linked
        );
        $this->assertSame( [ 9, DueRunStore::hash( FakeDueItems::TRIGGER, '2' ), '2027-03-10' ], $this->runs->links[2] );
    }

    public function test_activating_never_fires_for_a_sweep_that_came_before(): void {
        $trigger = $this->triggers[ FakeDueItems::TRIGGER ];
        $this->workflow(
            9,
            [
                'when' => 'before',
                'days' => 3,
            ],
            '2027-03-07T06:55:00+00:00'
        );
        $this->assertSame( [ '2027-03-10' ], $this->sweep->due_days( $trigger, '2027-03-07' ), 'activated 07:55, before the sweep' );

        $this->workflow(
            9,
            [
                'when' => 'before',
                'days' => 3,
            ],
            '2027-03-07T09:00:00+00:00'
        );
        $this->dispatcher->flush();
        $this->assertSame( [], $this->sweep->due_days( $trigger, '2027-03-07' ), 'activated 10:00, after it' );
        $this->assertSame( [ '2027-03-11' ], $this->sweep->due_days( $trigger, '2027-03-08' ), 'starts with the next sweep' );

        $this->items( 1, '2027-03-10' );
        $this->sweep->page( FakeDueItems::TRIGGER, '2027-03-07', '2027-03-10' );
        $this->assertSame( [], $this->runs->runs );
    }

    public function test_a_late_sweep_catches_up_on_yesterday_without_an_on_day_already_past(): void {
        update_option( DueSweep::SWEPT . FakeDueItems::TRIGGER, '2027-03-05' );
        $this->workflow( 10, [ 'when' => 'on' ] );
        $this->workflow(
            11,
            [
                'when' => 'after',
                'days' => 2,
            ]
        );
        $trigger = $this->triggers[ FakeDueItems::TRIGGER ];

        $this->assertSame( [ '2027-03-04', '2027-03-05', '2027-03-07', '2027-03-09', '2027-03-10' ], $this->sweep->due_days( $trigger, '2027-03-07' ) );

        update_option( DueSweep::SWEPT . FakeDueItems::TRIGGER, '2027-03-06' );
        $this->assertSame( [ '2027-03-05', '2027-03-07', '2027-03-10' ], $this->sweep->due_days( $trigger, '2027-03-07' ) );
    }

    public function test_a_caught_up_page_starts_yesterdays_before_run_while_the_item_is_ahead(): void {
        update_option( DueSweep::SWEPT . FakeDueItems::TRIGGER, '2027-03-05' );
        $this->items( 1, '2027-03-09' );
        $this->sweep->page( FakeDueItems::TRIGGER, '2027-03-07', '2027-03-09' );

        $this->assertCount( 1, $this->runs->runs );
        $this->assertSame( '2027-03-11', current( $this->runs->expires ) );
    }

    public function test_a_failing_list_keeps_the_day_unswept_and_not_another_triggers_chain(): void {
        $this->triggers['acme_points_expire'] = self::other_trigger();
        $this->workflow( 12, [ 'when' => 'on' ], '2027-03-01T10:00:00+00:00', 'acme_points_expire' );
        $this->items( 1, '2027-03-10' );
        $this->plugin->list_throws = new \RuntimeException( 'API down' );
        $this->sweep->sweep();

        $this->assertCount( 2, $this->pages() );
        foreach ( $this->pages() as $job ) {
            $this->run_page( $job );
        }
        $this->assertSame( '2027-03-06', $this->swept( FakeDueItems::TRIGGER ) );
        $this->assertSame( '2027-03-07', $this->swept( 'acme_points_expire' ) );
        $this->assertCount( 1, $this->runs->runs );
    }

    public function test_a_page_whose_live_runs_cant_be_read_starts_nothing_and_leaves_the_day_unswept(): void {
        $this->items( 1, '2027-03-10' );
        $this->runs->live_fails = true;
        $this->sweep->page( FakeDueItems::TRIGGER, '2027-03-07', '2027-03-10' );

        $this->assertSame( [], $this->runs->runs );
        $this->assertSame( [], $this->runs->claims );
        $this->assertSame( [], $this->pages() );
        $this->assertSame( '2027-03-06', $this->swept( FakeDueItems::TRIGGER ) );
    }

    public function test_a_page_with_no_cursor_to_go_on_from_starts_its_items_and_leaves_the_day_unswept(): void {
        $this->plugin->list = function () {
            $items = [];
            for ( $id = 1; $id < DueList::LIMIT; $id++ ) {
                $items[] = [
                    'id'      => (string) $id,
                    'due'     => '2027-03-10',
                    'payload' => [ 'user_id' => 5 ],
                ];
            }
            $items[] = [ 'payload' => [ 'user_id' => 5 ] ];
            return $items;
        };
        $this->sweep->sweep();
        $this->run_page( $this->pages()[0] );

        $this->assertCount( DueList::LIMIT - 1, $this->runs->runs );
        $this->assertCount( 1, $this->pages(), 'no next page' );
        $this->assertSame( '2027-03-06', $this->swept( FakeDueItems::TRIGGER ), 'unfinished: tomorrow catches up' );

        $this->run_page( $this->pages()[0] );
        $this->assertCount( DueList::LIMIT - 1, $this->runs->runs, 'the same page again starts no second run' );
    }

    public function test_a_workflow_turned_off_between_pages_starts_nothing_more(): void {
        $this->items( 201, '2027-03-10' );
        $this->sweep->sweep();
        $this->run_page( $this->pages()[0] );
        $this->workflows->deactivate( 9 );
        $this->run_page( $this->pages()[1] );

        $this->assertCount( 200, $this->runs->runs );
    }

    public function test_a_chain_from_before_yesterday_stops(): void {
        $this->items( 1, '2027-03-10' );
        $this->sweep->page( FakeDueItems::TRIGGER, '2027-03-05', '2027-03-08' );

        $this->assertSame( [], $this->plugin->lists );
        $this->assertSame( [], $this->runs->runs );
    }

    public function test_before_db_20_the_sweep_reads_nothing(): void {
        $GLOBALS['yaymatik_test_options']['yaymatik_db_version'] = '19';
        $this->items( 1, '2027-03-10' );
        $this->sweep->sweep();
        $this->sweep->page( FakeDueItems::TRIGGER, '2027-03-07', '2027-03-10' );

        $this->assertSame( [], $this->pages() );
        $this->assertSame( [], $this->runs->runs );
        $this->assertSame( DueSweep::HOOK, $this->jobs[0][1], 'tomorrow is still queued' );
    }

    public function test_swept_only_moves_forward(): void {
        update_option( DueSweep::SWEPT . 'x', '2027-03-07' );
        DueSweep::mark_swept( 'x', '2027-03-06' );

        $sql = $GLOBALS['wpdb']->calls[0][1];
        $this->assertStringContainsString( "UPDATE `wp_options` SET option_value = '2027-03-06' WHERE option_name = 'yaymatik_due_swept_x' AND option_value < '2027-03-06'", $sql );
    }

    public function test_an_on_time_already_past_when_its_page_is_read_is_skipped(): void {
        $this->triggers[ FakeDueItems::TRIGGER ] = $this->plugin->trigger( 'datetime' );
        $this->workflow( 9, [ 'when' => 'on' ] );
        $this->plugin->items = [
            '1' => [ 'due' => '2027-03-07 06:30:00' ],
            '2' => [ 'due' => '2027-03-07 10:00:00' ],
        ];
        $this->sweep->page( FakeDueItems::TRIGGER, '2027-03-07', '2027-03-07' );

        $this->assertSame( [ '2' ], array_column( array_column( array_column( $this->runs->runs, 'scope' ), 'trigger' ), DueTiming::ITEM ) );
        $this->assertCount( 1, $this->runs->claims, 'the past one isn\'t claimed' );
    }

    public function test_an_update_between_pages_finishes_the_day_passed_then_reads_the_next_one_still_needed(): void {
        $this->items( 201, '2027-03-10' );
        $this->plugin->items['500'] = [ 'due' => '2027-03-12' ];
        $this->plugin->items['600'] = [ 'due' => '2027-03-09' ];
        $this->sweep->sweep();
        $this->run_page( $this->pages()[0] );
        $this->assertCount( 200, $this->runs->runs );

        $this->workflow(
            9,
            [
                'when' => 'before',
                'days' => 5,
            ]
        );
        $this->run_page( $this->pages()[1] );
        $this->assertCount( 200, $this->runs->runs, 'item 201 now fires on 2027-03-05' );
        $this->assertSame( [ FakeDueItems::TRIGGER, '2027-03-07', '2027-03-12', '', '' ], $this->pages()[2][2] );

        $this->run_page( $this->pages()[2] );
        $this->assertCount( 201, $this->runs->runs );
        $this->assertSame( '500', end( $this->runs->runs )['scope']['trigger'][ DueTiming::ITEM ] );
        $this->assertNotContains( '2027-03-09', array_column( $this->plugin->lists, 'from' ), 'a day behind the chain isn\'t read' );
    }

    public function test_two_workflows_on_one_trigger_each_claim_the_item(): void {
        $this->workflow(
            10,
            [
                'when' => 'before',
                'days' => 3,
            ]
        );
        $this->items( 1, '2027-03-10' );
        $this->sweep->page( FakeDueItems::TRIGGER, '2027-03-07', '2027-03-10' );

        $this->assertSame( [ 9, 10 ], array_column( $this->runs->runs, 'workflow_id' ) );
        $this->assertCount( 2, $this->runs->claims );
    }

    public function test_a_chain_past_midnight_starts_no_on_run_for_a_day_already_over(): void {
        $this->workflow( 9, [ 'when' => 'on' ] );
        $this->items( 1, '2027-03-06' );
        $trigger = $this->triggers[ FakeDueItems::TRIGGER ];

        $this->assertSame( [], $this->sweep->due_days( $trigger, '2027-03-06' ), 'yesterday\'s chain, read after midnight' );
        $this->sweep->page( FakeDueItems::TRIGGER, '2027-03-06', '2027-03-06' );
        $this->assertSame( [], $this->runs->runs );
    }

    /** A second due-date trigger of the module, with an item due on 2027-03-07. */
    private static function other_trigger(): ExtensionTrigger {
        $module = Extensions::collect(
            [],
            function ( $registrar ) {
                $registrar->module(
                    [
                        'id'    => 'acme',
                        'label' => 'Acme Rewards',
                    ]
                )->trigger(
                    'acme_points_expire',
                    [
                        'label'       => 'Points expire',
                        'description' => 'Starts on the day points expire.',
                        'provides'    => [ 'customer' ],
                        'due'         => [
                            'label' => 'Points expiry',
                            'type'  => 'date',
                            'list'  => fn() => [
                                [
                                    'id'      => 'p1',
                                    'due'     => '2027-03-07',
                                    'payload' => [ 'user_id' => 6 ],
                                ],
                            ],
                            'find'  => fn() => null,
                        ],
                    ]
                );
            }
        )[0];
        return $module->triggers()[0];
    }
}
