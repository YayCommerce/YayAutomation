<?php
namespace YayMatik\Tests\Unit\Pro\Workflow\Actions;

use PHPUnit\Framework\TestCase;
use YayMatik\Pro\Workflow\Actions\SendHttpRequest;
use YayMatik\Tests\Support\FakeClock;
use YayMatik\Tests\Support\FakeDueItems;
use YayMatik\Tests\Support\FakeGraphSource;
use YayMatik\Tests\Support\FakeQueue;
use YayMatik\Tests\Support\FakeRunRepository;
use YayMatik\Tests\Support\FakeWorkflows;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Workflow\Actions\Wait;
use YayMatik\Workflow\Core\Data\RefResolver;
use YayMatik\Workflow\Core\Runtime\Dispatcher;
use YayMatik\Workflow\Core\Runtime\DueFollow;
use YayMatik\Workflow\Core\Runtime\Worker;
use YayMatik\Workflow\Core\Storage\RunStepStore;
use YayMatik\Workflow\Core\Storage\RunStore;
use YayMatik\Workflow\Extension\Health\StepIndex;

require_once dirname( __DIR__, 4 ) . '/Support/http-stubs.php';

/** Send HTTP request has effects: in a due run it asks `find` first, so a gone date sends nothing. */
final class DueHttpRequestTest extends TestCase {

    /** Sunday 2027-03-07 08:00 in Berlin (CET). */
    private const NOW = 1804402800;

    /** @var FakeDueItems */
    private $plugin;

    /** @var string[] URLs sent. */
    private $sent = [];

    /** @var FakeClock */
    private $clock;

    /** @var FakeRunRepository */
    private $runs;

    /** @var FakeQueue */
    private $queue;

    /** @var FakeWorkflows */
    private $workflows;

    /** @var FakeGraphSource */
    private $graphs;

    protected function setUp(): void {
        $GLOBALS['yaymatik_test_options'] = [
            'timezone_string'     => 'Europe/Berlin',
            'yaymatik_db_version' => '21',
        ];
        $GLOBALS['wpdb']                  = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress here.
        self::reset_index();
        $this->sent               = [];
        $GLOBALS['yaymatik_http'] = function ( string $url ) {
            $this->sent[] = $url;
            return [
                'response' => [
                    'code'    => 200,
                    'message' => 'OK',
                ],
                'body'     => '{}',
            ];
        };
        $this->plugin             = new FakeDueItems();
        $this->plugin->items['1'] = [ 'due' => '2027-03-10' ];
        $this->clock              = new FakeClock();
        $this->clock->now         = self::NOW;
        $this->runs               = new FakeRunRepository();
        $this->runs->now          = '2027-03-07 07:00:00';
        $this->queue              = new FakeQueue();
        $this->workflows          = new FakeWorkflows();
        $this->graphs             = new FakeGraphSource();
        $this->workflow();
    }

    protected function tearDown(): void {
        unset( $GLOBALS['yaymatik_test_options'], $GLOBALS['yaymatik_http'] );
        $GLOBALS['wpdb'] = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the bootstrap's empty one.
        self::reset_index();
    }

    private static function reset_index(): void {
        $stored = new \ReflectionProperty( StepIndex::class, 'stored' );
        $stored->setAccessible( true );
        $stored->setValue( null, null );
    }

    /** Workflow 9, live as version 3: 3 days before, a Wait of an hour, then Send HTTP request. */
    private function workflow(): void {
        $node                          = fn( string $id, string $kind, string $block, array $config, array $extra = [] ) => [
            'id'   => $id,
            'kind' => $kind,
            'data' => [
                'block'  => $block,
                'config' => $config,
            ] + $extra,
        ];
        $edge                          = fn( string $source, string $target ) => [
            'source'       => $source,
            'target'       => $target,
            'sourceHandle' => null,
        ];
        $graph                         = [
            'nodes' => [
                $node(
                    't',
                    'trigger',
                    FakeDueItems::TRIGGER,
                    [],
                    [
                        'due' => [
                            'when' => 'before',
                            'days' => 3,
                        ],
                    ]
                ),
                $node(
                    'w',
                    'action',
                    'wait',
                    [
                        'delay' => [
                            'value' => 1,
                            'unit'  => 'hours',
                        ],
                    ]
                ),
                $node(
                    'h',
                    'action',
                    SendHttpRequest::ID,
                    ( new SendHttpRequest() )->sanitize(
                        [
                            'url'  => 'https://crm.example.test/api/leads',
                            'body' => SendHttpRequest::BODY_NONE,
                        ]
                    )
                ),
            ],
            'edges' => [ $edge( 't', 'w' ), $edge( 'w', 'h' ) ],
        ];
        $this->workflows->workflows[9] = [
            'id'          => '9',
            'status'      => 'active',
            'activatedAt' => '2027-03-01T10:00:00+00:00',
            'graph'       => $graph,
        ];
        $this->workflows->versions[9]  = 3;
        $this->graphs->graphs[3]       = $graph;
    }

    /** The run today's sweep starts for item 1, worked up to its Wait, then woken. */
    private function waited_run(): int {
        $trigger    = $this->plugin->trigger();
        $dispatcher = new Dispatcher( $this->runs, $this->queue, $this->workflows, function () {}, fn() => null, fn() => [] );
        $item       = [
            'id'   => '1',
            'due'  => '2027-03-10',
            'day'  => '2027-03-10',
            'at'   => null,
            'args' => $trigger->args(
                [
                    'user_id' => 5,
                    'points'  => 100,
                ]
            ),
        ];
        $dispatcher->due( $trigger, [ $item ], '2027-03-10', '2027-03-07', false, self::NOW, new DueFollow( $this->runs, $this->graphs, $this->queue, $this->clock, fn() => null ) );
        $dispatcher->flush();
        $this->assertSame( RunStore::STATUS_WAITING, $this->work( 1 ) );
        $until            = (string) $this->runs->find_run( 1 )['wait_until'];
        $this->clock->now = (int) strtotime( $until . ' UTC' );
        $this->runs->now  = $until;
        return 1;
    }

    /**
     * @param int $id
     */
    private function work( int $id ): ?string {
        $steps  = [
            FakeDueItems::TRIGGER => $this->plugin->trigger(),
            'wait'                => new Wait(),
            SendHttpRequest::ID   => new SendHttpRequest(),
        ];
        $worker = new Worker(
            $this->runs,
            $this->graphs,
            $this->queue,
            $this->workflows,
            fn() => $this->clock,
            fn( string $step ) => $steps[ $step ] ?? null,
            fn() => new RefResolver( [ 'customer' => fn() => new \stdClass() ] )
        );
        return $worker->run( $id );
    }

    public function test_a_gone_item_cancels_the_request_before_it_is_sent(): void {
        $id = $this->waited_run();
        unset( $this->plugin->items['1'] );

        $this->assertSame( RunStore::STATUS_CANCELLED, $this->work( $id ) );
        $this->assertSame( 'Reward expiry is no longer due.', $this->runs->find_run( $id )['error'] );
        $this->assertSame( RunStepStore::STATUS_CANCELLED, array_column( $this->runs->steps( $id ), 'status', 'step_id' )['h'] );
        $this->assertSame( [], $this->sent );
    }

    public function test_an_item_still_due_is_asked_then_sent(): void {
        $id                  = $this->waited_run();
        $this->plugin->finds = [];

        $this->assertSame( RunStore::STATUS_COMPLETED, $this->work( $id ) );
        $this->assertSame( [ '1' ], $this->plugin->finds );
        $this->assertSame( [ 'https://crm.example.test/api/leads' ], $this->sent );
    }
}
