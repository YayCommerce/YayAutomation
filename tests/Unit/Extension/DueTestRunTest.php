<?php
namespace YayMatik\Tests\Unit\Extension;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeClock;
use YayMatik\Tests\Support\FakeDueItems;
use YayMatik\Tests\Support\FakeQueue;
use YayMatik\Tests\Support\FakeRunRepository;
use YayMatik\Tests\Support\FakeWorkflows;
use YayMatik\Workflow\Core\Runtime\Dispatcher;
use YayMatik\Workflow\Core\Storage\RunStore;
use YayMatik\Workflow\Extension\Run\DueList;
use YayMatik\Workflow\Extension\Run\DueUnavailable;

/** A due-date trigger's test run starts on the first item due within a year, and never claims it. */
final class DueTestRunTest extends TestCase {

    /** @var FakeDueItems */
    private $plugin;

    protected function setUp(): void {
        $GLOBALS['yaymatik_test_options'] = [ 'timezone_string' => 'Europe/Berlin' ];
        $this->plugin                     = new FakeDueItems();
    }

    protected function tearDown(): void {
        unset( $GLOBALS['yaymatik_test_options'] );
    }

    public function test_first_asks_for_a_short_page_from_today_to_a_year_ahead(): void {
        $clock                    = new FakeClock();
        $clock->now               = 1804402800;
        $this->plugin->items['9'] = [ 'due' => '2027-04-01' ];

        $item = ( new DueList( $clock ) )->first( $this->plugin->trigger() );

        $this->assertSame( '9', $item['id'] );
        $this->assertSame(
            [
                'from'     => '2027-03-07',
                'to'       => '2028-03-06',
                'from_utc' => '2027-03-06 23:00:00',
                'to_utc'   => '2028-03-06 23:00:00',
                'after'    => null,
                'limit'    => DueList::TEST_PAGE,
            ],
            $this->plugin->lists[0]
        );
    }

    public function test_first_skips_a_bad_item_for_the_next_good_one(): void {
        $clock              = new FakeClock();
        $clock->now         = 1804402800;
        $this->plugin->list = fn() => [
            [
                'id'      => 'has space',
                'due'     => '2027-03-08',
                'payload' => [ 'user_id' => 5 ],
            ],
            [
                'id'      => '4',
                'due'     => '2027-03-09',
                'payload' => [ 'user_id' => 5 ],
            ],
        ];

        $this->assertSame( '4', ( new DueList( $clock ) )->first( $this->plugin->trigger() )['id'] );
    }

    public function test_a_list_that_fails_is_not_read_as_nothing_due(): void {
        $clock  = new FakeClock();
        $throws = function () {
            throw new \RuntimeException( 'The rewards database is busy.' );
        };
        foreach ( [ $throws, fn() => [ 'a' => [] ] ] as $list ) {
            $this->plugin->list = $list;
            try {
                ( new DueList( $clock ) )->first( $this->plugin->trigger() );
                $this->fail( 'no throw' );
            } catch ( DueUnavailable $e ) {
                $this->assertNotSame( '', $e->getMessage() );
            }
        }
    }

    public function test_the_trigger_offers_a_test_run_on_its_first_item_with_its_due_date(): void {
        $day                      = wp_date( 'Y-m-d', time() + 5 * 86400 );
        $this->plugin->items['9'] = [
            'due'    => $day,
            'points' => 40,
        ];
        $trigger                  = $this->plugin->trigger();

        $this->assertSame( '', $trigger->test_pick() );
        $this->assertSame(
            [
                'due_date' => $day,
                'user_id'  => 5,
                'points'   => 40,
            ],
            $trigger->test_args( 0 )
        );
    }

    public function test_a_test_run_is_refused_when_nothing_is_due_and_never_claims(): void {
        $runs                   = new FakeRunRepository();
        $workflows              = new FakeWorkflows();
        $trigger                = $this->plugin->trigger();
        $workflow               = [
            'id'    => '9',
            'graph' => [
                'nodes' => [
                    [
                        'id'   => 't',
                        'kind' => 'trigger',
                        'data' => [
                            'block'  => FakeDueItems::TRIGGER,
                            'config' => [],
                        ],
                    ],
                ],
                'edges' => [],
            ],
        ];
        $workflows->versions[9] = 3;
        $dispatcher             = new Dispatcher( $runs, new FakeQueue(), $workflows, function () {}, fn() => null, fn() => [ $trigger ] );

        $refusal = '';
        $this->assertSame( 0, $dispatcher->start_test( $workflow, 0, $refusal ) );
        $this->assertSame( 'Nothing is due in the next year.', $refusal );

        $this->plugin->items['9'] = [ 'due' => wp_date( 'Y-m-d', time() + 86400 ) ];
        $id                       = $dispatcher->start_test( $workflow, 0, $refusal );
        $this->assertSame( RunStore::MODE_TEST, $runs->runs[ $id ]['mode'] );
        $this->assertSame( wp_date( 'Y-m-d', time() + 86400 ), $runs->runs[ $id ]['scope']['trigger']['due_date'] );
        $this->assertSame( [], $runs->claims );
        $this->assertSame( [], $runs->links, 'a test run is never linked' );

        $this->plugin->list_throws = new \RuntimeException( 'The rewards database is busy.' );
        $this->assertSame( 0, $dispatcher->start_test( $workflow, 0, $refusal ) );
        $this->assertSame( 'Couldn’t read Reward expiry: The rewards database is busy.', $refusal );
    }
}
