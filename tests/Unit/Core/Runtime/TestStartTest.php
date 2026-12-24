<?php
namespace YayMatik\Tests\Unit\Core\Runtime;

use PHPUnit\Framework\TestCase;
use YayMatik\Engine\API\RestAPI;
use YayMatik\Tests\Support\FakeClock;
use YayMatik\Tests\Support\FakeGraphSource;
use YayMatik\Tests\Support\FakeOrder;
use YayMatik\Tests\Support\FakeQueue;
use YayMatik\Tests\Support\FakeRunRepository;
use YayMatik\Tests\Support\FakeStep;
use YayMatik\Tests\Support\FakeTrigger;
use YayMatik\Tests\Support\FakeWorkflows;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Workflow\Core\Data\RefResolver;
use YayMatik\Workflow\Core\Definition\Validator;
use YayMatik\Workflow\Core\Runtime\Dispatcher;
use YayMatik\Workflow\Core\Runtime\RunPresenter;
use YayMatik\Workflow\Core\Runtime\Runtime;
use YayMatik\Workflow\Core\Runtime\TestSubject;
use YayMatik\Workflow\Core\Runtime\Worker;
use YayMatik\Workflow\Core\Steps\StepRegistry;
use YayMatik\Workflow\Core\Steps\StepResult;
use YayMatik\Workflow\Core\Steps\Trigger;
use YayMatik\Workflow\Core\Storage\RunStepStore;
use YayMatik\Workflow\Core\Storage\RunStore;
use YayMatik\Workflow\Triggers\CalledBy;
use YayMatik\Workflow\Triggers\CustomerAccountCreated;
use YayMatik\Workflow\Triggers\Interval;
use YayMatik\Workflow\Triggers\Manual;
use YayMatik\Workflow\Triggers\OrderPaid;
use YayMatik\Workflow\Triggers\OrderRefunded;
use YayMatik\Workflow\Triggers\OrderStatusChanged;

require_once dirname( __DIR__, 3 ) . '/Support/woocommerce-stubs.php';

/** Test runs as `start_test()` makes them and the Worker runs them, Run now's checks, and what each trigger offers. */
final class TestStartTest extends TestCase {

    private const ORDER = 12;

    /** @var FakeRunRepository Fails on any claim, count or limit read while `$strict`. */
    private $runs;

    /** @var FakeQueue */
    private $queue;

    /** @var FakeWorkflows */
    private $workflows;

    /** @var FakeGraphSource */
    private $graphs;

    /** @var array Step type id => step. */
    private $steps;

    /** @var Worker */
    private $worker;

    /** @var Dispatcher */
    private $dispatcher;

    protected function setUp(): void {
        FakeOrder::$found = [ self::ORDER => self::order( 'processing' ) ];
        $this->runs       = new class() extends FakeRunRepository {
            /** @var bool */
            public $strict = true;

            public function claim_subject( int $workflow_id, string $subject, int $cooldown = 0, ?string $expires_on = null ): bool {
                $this->refuse( 'claim_subject' );
                return parent::claim_subject( $workflow_id, $subject, $cooldown, $expires_on );
            }

            public function release_subject( int $workflow_id, string $subject ): void {
                $this->refuse( 'release_subject' );
                parent::release_subject( $workflow_id, $subject );
            }

            public function recent_counts( int $workflow_id, int $seconds ): array {
                $this->refuse( 'recent_counts' );
                return parent::recent_counts( $workflow_id, $seconds );
            }

            public function started_since( int $workflow_id, int $seconds, int $cap ): int {
                $this->refuse( 'started_since' );
                return parent::started_since( $workflow_id, $seconds, $cap );
            }

            /**
             * @param string $what
             * @throws \LogicException While strict.
             */
            private function refuse( string $what ): void {
                if ( $this->strict ) {
                    throw new \LogicException( "A test run read {$what}." );
                }
            }
        };
        $this->queue      = new FakeQueue();
        $this->workflows  = new FakeWorkflows();
        $this->graphs     = new FakeGraphSource();
        $paid             = new class() extends OrderPaid {
            /**
             * @param array $args
             * @throws \LogicException Always: a test never claims.
             */
            public function claim( array $args ): bool {
                throw new \LogicException( 'A test run claimed.' );
            }
        };
        $boom             = new FakeStep(
            'boom',
            function (): StepResult {
                throw new \RuntimeException( 'Boom.' );
            }
        );
        $boom->effects    = false;
        $this->steps      = [
            OrderPaid::ID              => $paid,
            OrderStatusChanged::ID     => new OrderStatusChanged(),
            OrderRefunded::ID          => new OrderRefunded(),
            CustomerAccountCreated::ID => new CustomerAccountCreated(),
            Manual::ID                 => new Manual(),
            Interval::ID               => new Interval(),
            CalledBy::ID               => new CalledBy(),
            'act'                      => new FakeStep( 'act' ),
            'boom'                     => $boom,
        ];
        $this->worker     = new Worker(
            $this->runs,
            $this->graphs,
            $this->queue,
            $this->workflows,
            fn() => new FakeClock(),
            fn( string $id ) => $this->steps[ $id ] ?? null,
            fn() => new RefResolver(
                [
                    'order'    => fn( string $id ) => FakeOrder::$found[ (int) $id ] ?? null,
                    'customer' => fn( string $id ) => FakeOrder::$found[ (int) substr( $id, 6 ) ] ?? null,
                ]
            )
        );
        $this->dispatcher = new Dispatcher(
            $this->runs,
            $this->queue,
            $this->workflows,
            function ( int $run_id ) {
                $this->worker->run( $run_id );
            },
            [ $this->worker, 'current' ],
            fn() => array_values( array_filter( $this->steps, fn( $step ) => $step instanceof Trigger ) )
        );
    }

    protected function tearDown(): void {
        FakeOrder::$found = [];
        unset( $GLOBALS['yaymatik_test_users'], $GLOBALS['yaymatik_test_user_id'], $GLOBALS['yaymatik_test_order_queries'], $GLOBALS['yaymatik_test_order_ids'], $GLOBALS['yaymatik_test_caps'], $GLOBALS['yaymatik_test_routes'] );
    }

    /**
     * Order 12 with this status and type.
     *
     * @param string $status
     * @param string $type
     */
    private static function order( string $status, string $type = 'shop_order' ): FakeOrder {
        return new FakeOrder(
            [
                'id'                 => self::ORDER,
                'type'               => $type,
                'status'             => $status,
                'order_number'       => '12',
                'billing_first_name' => 'Jane',
                'billing_last_name'  => 'Doe',
                'total'              => 45,
                'currency'           => '',
            ]
        );
    }

    /**
     * Trigger `$block` → `$step`.
     *
     * @param string $block
     * @param array  $config
     * @param string $step
     */
    private static function graph( string $block, array $config = [], string $step = 'act' ): array {
        return [
            'nodes' => [
                [
                    'id'   => 't',
                    'kind' => 'trigger',
                    'data' => [
                        'block'  => $block,
                        'config' => $config,
                    ],
                ],
                [
                    'id'   => 'a',
                    'kind' => 'action',
                    'data' => [
                        'block'  => $step,
                        'config' => [],
                    ],
                ],
            ],
            'edges' => [
                [
                    'source'       => 't',
                    'target'       => 'a',
                    'sourceHandle' => null,
                ],
            ],
        ];
    }

    /**
     * Workflow 1, off and never turned on, live version 11.
     *
     * @param array      $graph
     * @param array|null $draft Saved as version 21.
     */
    private function workflow( array $graph, ?array $draft = null ): array {
        $this->workflows->workflows[1] = [
            'id'     => '1',
            'name'   => 'Test me',
            'status' => 'inactive',
            'graph'  => $graph,
            'draft'  => $draft,
        ];
        $this->workflows->versions[1]  = 11;
        $this->graphs->graphs[11]      = $graph;
        if ( $draft ) {
            $this->workflows->drafts[1] = 21;
            $this->graphs->graphs[21]   = $draft;
        }
        return $this->workflows->workflows[1];
    }

    /**
     * Starts a test of `$workflow` on `$picked`: [ run id, refusal, matched ].
     *
     * @param array $workflow
     * @param int   $picked
     */
    private function start( array $workflow, int $picked = self::ORDER ): array {
        $refusal = '';
        $matched = true;
        $run_id  = $this->dispatcher->start_test( $workflow, $picked, $refusal, $matched );
        return [ $run_id, $refusal, $matched ];
    }

    public function test_a_test_pins_the_draft_and_is_a_test_run(): void {
        list( $id ) = $this->start( $this->workflow( self::graph( OrderPaid::ID ), self::graph( OrderPaid::ID, [], 'boom' ) ) );
        $run        = $this->runs->find_run( $id );

        $this->assertSame( [ 21, RunStore::MODE_TEST, 'order:12', OrderPaid::ID, 0 ], [ $run['version_id'], $run['mode'], $run['subject'], $run['trigger_id'], $run['depth'] ] );
        $this->assertSame( [], $this->queue->jobs, 'never queued' );
    }

    public function test_without_a_draft_it_pins_the_live_version(): void {
        list( $id ) = $this->start( $this->workflow( self::graph( OrderPaid::ID ) ) );

        $this->assertSame( 11, $this->runs->find_run( $id )['version_id'] );
    }

    public function test_the_worker_runs_it_to_its_end_without_a_claim_a_count_or_a_limit(): void {
        $workflow             = $this->workflow( self::graph( OrderPaid::ID ) );
        $workflow['settings'] = [ 'runLimit' => [ 'perHour' => 1 ] ];
        list( $id )           = $this->start( $workflow );

        $this->assertSame( RunStore::STATUS_COMPLETED, $this->worker->run( $id ) );
        $this->assertSame( 'effect', $this->runs->steps( $id )[0]['output'][ RunStepStore::TEST_MARK ] ?? null );
        $this->assertSame( [], $this->queue->jobs );
    }

    public function test_a_live_start_of_the_same_workflow_still_reads_its_counts(): void {
        $this->expectExceptionMessage( 'A test run read recent_counts.' );
        $this->dispatcher->start_run( $this->workflow( self::graph( OrderPaid::ID ) ), $this->steps[ OrderPaid::ID ], [ 'order_id' => self::ORDER ] );
    }

    public function test_an_order_deleted_before_it_runs_ends_it_skipped(): void {
        list( $id )       = $this->start( $this->workflow( self::graph( OrderPaid::ID ) ) );
        FakeOrder::$found = [];

        $this->assertSame( RunStore::STATUS_SKIPPED, $this->worker->run( $id ) );
        $this->assertSame( RunStore::STATUS_SKIPPED, $this->runs->find_run( $id )['status'] );
    }

    public function test_a_step_that_throws_ends_it_failed(): void {
        list( $id ) = $this->start( $this->workflow( self::graph( Manual::ID, [], 'boom' ) ), 0 );

        $this->worker->run( $id );
        $this->assertSame( RunStore::STATUS_FAILED, $this->runs->find_run( $id )['status'] );
    }

    public function test_refusals(): void {
        $this->assertSame( 'This trigger can’t start a test run.', $this->start( $this->workflow( self::graph( OrderRefunded::ID ) ) )[1] );
        $this->assertSame( 'This trigger can’t start a test run.', $this->start( $this->workflow( self::graph( 'gone_trigger' ) ) )[1] );
        $this->assertSame( 'No order with this id.', $this->start( $this->workflow( self::graph( OrderPaid::ID ) ), 99 )[1] );
        $this->assertSame( 'No customer with this id.', $this->start( $this->workflow( self::graph( CustomerAccountCreated::ID ) ), 99 )[1] );
        foreach ( [ 'checkout-draft', 'trash' ] as $status ) {
            FakeOrder::$found[ self::ORDER ] = self::order( $status );
            $this->assertSame( 'No order with this id.', $this->start( $this->workflow( self::graph( OrderPaid::ID ) ) )[1], $status );
        }
        $workflow                     = $this->workflow( self::graph( Manual::ID ) );
        $this->workflows->versions[1] = 0;
        $this->assertSame( 'The workflow has no saved version.', $this->start( $workflow, 0 )[1] );
        $this->assertSame( [], $this->runs->runs );
    }

    public function test_matched_says_whether_the_triggers_settings_take_the_event(): void {
        $status = new OrderStatusChanged();

        $this->assertTrue( $this->start( $this->workflow( self::graph( OrderStatusChanged::ID, $status->sanitize( [ 'to' => [ 'processing' ] ] ) ) ) )[2] );
        $this->assertFalse( $this->start( $this->workflow( self::graph( OrderStatusChanged::ID, $status->sanitize( [ 'to' => [ 'completed' ] ] ) ) ) )[2] );
        $this->assertTrue( $this->start( $this->workflow( self::graph( OrderStatusChanged::ID, $status->sanitize( [ 'from' => [ 'pending' ] ] ) ) ) )[2], 'from is not known in a test, so it is left out' );
    }

    public function test_each_trigger_builds_its_test_event(): void {
        $this->assertSame(
            [
                'order_id' => self::ORDER,
                'from'     => '',
                'to'       => 'processing',
            ],
            ( new OrderStatusChanged() )->test_args( self::ORDER )
        );
        $this->assertSame( [ 'order_id' => self::ORDER ], ( new OrderPaid() )->test_args( self::ORDER ) );
        $this->assertSame( [ 'customer_id' => 5 ], ( new CustomerAccountCreated() )->test_args( 5 ) );
        $tick = ( new Interval() )->test_args( 0 );
        $this->assertEqualsWithDelta( time(), $tick['tick'], 2 );
        $this->assertSame( $tick['tick'], $tick['at'] );
    }

    public function test_called_by_gives_each_input_its_default_else_its_sample_coerced(): void {
        $called = ( new CalledBy() )->configured(
            [
                'inputs' => [
                    [
                        'label'   => 'Points',
                        'type'    => 'number',
                        'default' => '5',
                    ],
                    [
                        'label' => 'Note',
                        'type'  => 'text',
                    ],
                    [
                        'label' => 'To',
                        'type'  => 'email',
                    ],
                    [
                        'label' => 'VIP',
                        'type'  => 'boolean',
                    ],
                ],
            ]
        );

        $this->assertSame(
            [
                'call'   => 'test',
                'inputs' => [
                    'points' => 5,
                    'note'   => 'Sample text',
                    'to'     => 'customer@example.com',
                    'vip'    => true,
                ],
            ],
            $called->test_args( 0 )
        );
    }

    public function test_a_manual_run_holds_who_and_when_as_text_and_its_subject_names_them(): void {
        $GLOBALS['yaymatik_test_user_id'] = 7;
        $GLOBALS['yaymatik_test_users']   = [
            7 => (object) [
                'display_name' => 'Jane Doe',
                'user_email'   => 'jane@example.test',
            ],
        ];
        $manual                           = new Manual();
        $event                            = Manual::event();
        $refs                             = $manual->refs( $event );

        $this->assertSame( 'manual:7', $manual->subject( $event ) );
        $this->assertSame( [ 'started_by', 'started_at' ], array_keys( $refs ) );
        $this->assertSame( 'Jane Doe', $refs['started_by'] );
        $this->assertSame( 'Started manually by Jane Doe', $this->label( 'manual:7' ) );
        unset( $GLOBALS['yaymatik_test_users'][7] );
        $this->assertSame( 'Started manually', $this->label( 'manual:7' ), 'a deleted user' );
    }

    /**
     * The run list's label of a subject.
     *
     * @param string $subject
     */
    private function label( string $subject ): string {
        $id = $this->runs->create_run(
            [
                'workflow_id' => 1,
                'version_id'  => 11,
                'trigger_id'  => Manual::ID,
                'subject'     => $subject,
                'scope'       => [],
            ]
        );
        return RunPresenter::item( $this->runs->find_run( $id ), 0 )['subjectLabel'];
    }

    public function test_only_these_triggers_offer_a_test_run(): void {
        $offered = [];
        foreach ( StepRegistry::triggers() as $trigger ) {
            if ( null !== $trigger->test_pick() ) {
                $offered[ $trigger->id() ] = $trigger->test_pick();
            }
        }
        ksort( $offered );

        $this->assertSame(
            [
                'called_by'                => '',
                'customer_account_created' => 'customer',
                'customer_tag_added'       => 'customer',
                'interval'                 => '',
                'manual'                   => '',
                'order_created'            => 'order',
                'order_paid'               => 'order',
                'order_status_changed'     => 'order',
            ] + ( YAYMATIK_TEST_LITE ? [] : [ 'webhook_received' => '' ] ),
            $offered
        );
        $this->assertNull( ( new FakeTrigger() )->test_pick(), 'a trigger that says nothing offers none' );
    }

    public function test_the_prefill_is_the_newest_real_order(): void {
        $GLOBALS['yaymatik_test_order_ids'] = [ 30 ];

        $this->assertSame( 30, TestSubject::latest_order() );
        $query = $GLOBALS['yaymatik_test_order_queries'][0];
        $this->assertSame( [ 'shop_order', 'ID', 'DESC', 1, 'ids' ], [ $query['type'], $query['orderby'], $query['order'], $query['limit'], $query['return'] ] );
        $this->assertNotContains( 'wc-checkout-draft', $query['status'] );
        $this->assertNotContains( 'trash', $query['status'] );
        $this->assertContains( 'wc-processing', $query['status'] );
    }

    public function test_the_lookup_line_and_what_it_refuses(): void {
        $GLOBALS['yaymatik_test_users'] = [
            5 => (object) [
                'display_name' => 'Ann Lee',
                'user_email'   => 'ann@example.test',
            ],
        ];

        $this->assertSame( '#12 — Jane Doe, $45.00, Processing', TestSubject::line( 'order', self::ORDER ) );
        $this->assertSame( '#5 — Ann Lee (ann@example.test)', TestSubject::line( 'customer', 5 ) );
        $this->assertNull( TestSubject::line( 'customer', 6 ) );
        FakeOrder::$found[ self::ORDER ]->data['order_number'] = 'A-1012';
        $this->assertSame( '#12 (Order #A-1012) — Jane Doe, $45.00, Processing', TestSubject::line( 'order', self::ORDER ), 'the id typed, and the number a plugin gave it' );
        foreach ( [ [ 'processing', 'shop_order_refund' ], [ 'checkout-draft', 'shop_order' ], [ 'auto-draft', 'shop_order' ], [ 'new', 'shop_order' ], [ 'trash', 'shop_order' ] ] as list( $status, $type ) ) {
            FakeOrder::$found[ self::ORDER ] = self::order( $status, $type );
            $this->assertNull( TestSubject::line( 'order', self::ORDER ), "$type $status" );
        }
    }

    public function test_run_now_starts_a_queued_live_run_of_an_active_manual_workflow(): void {
        $GLOBALS['yaymatik_test_user_id'] = 7;
        $this->runs->strict               = false;
        $wpdb                             = $GLOBALS['wpdb'] ?? null;
        $db                               = new FakeWpdb();
        $db->results                      = [
            [
                [
                    'id'              => '1',
                    'name'            => 'Weekly report',
                    'status'          => 'active',
                    'live_graph'      => wp_json_encode( self::graph( Manual::ID ) ),
                    'live_layout'     => null,
                    'settings'        => null,
                    'activated_at'    => '2026-12-01 10:00:00',
                    'updated_at'      => '2026-12-01 10:00:00',
                    'live_version_id' => '11',
                ],
            ],
        ];
        $GLOBALS['wpdb']                  = $db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress here.
        $this->workflows->versions[1]     = 11;
        $runtime                          = new \ReflectionProperty( Runtime::class, 'dispatcher' );
        $runtime->setAccessible( true );
        $runtime->setValue( null, $this->dispatcher );
        try {
            RestAPI::get_instance()->run_now( new \WP_REST_Request( [ 'id' => 1 ] ) );
        } finally {
            $runtime->setValue( null, null );
            $GLOBALS['wpdb'] = $wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- puts back what this test replaced.
        }
        $run = array_values( $this->runs->runs )[0] ?? [];

        $this->assertSame( [ RunStore::MODE_LIVE, 'manual:7', Manual::ID, 11 ], [ $run['mode'] ?? null, $run['subject'] ?? null, $run['trigger_id'] ?? null, $run['version_id'] ?? null ] );
        $this->assertSame( [ [ (int) $run['id'], null ] ], $this->queue->jobs );
    }

    public function test_run_now_refusals(): void {
        $manual = self::graph( Manual::ID );
        $off    = [
            'status' => 'inactive',
            'graph'  => $manual,
        ];

        $this->assertSame( 'Only a workflow that starts with Manual can run now.', RestAPI::run_now_refusal( [ 'graph' => self::graph( OrderPaid::ID ) ] + $off ) );
        $this->assertSame( 'Turn the workflow on to run it.', RestAPI::run_now_refusal( $off ) );
        $this->assertNull( RestAPI::run_now_refusal( [ 'status' => 'active' ] + $off ) );
    }

    public function test_who_may_start_what(): void {
        RestAPI::get_instance()->register_routes();
        $routes = $GLOBALS['yaymatik_test_routes'];
        $can    = function ( string $route, array $caps ) use ( $routes ): bool {
            $GLOBALS['yaymatik_test_caps'] = $caps;
            return (bool) call_user_func( $routes[ 'yaymatik/v1/workflows/(?P<id>\d+)/' . $route ]['permission_callback'] );
        };

        $this->assertTrue( $can( 'test-run', [ 'manage_options', 'manage_woocommerce' ] ) );
        $this->assertFalse( $can( 'test-run', [ 'manage_options' ] ), 'without can_email' );
        $this->assertFalse( $can( 'test-run', [ 'manage_woocommerce' ] ), 'without can_manage' );
        $this->assertTrue( $can( 'run-now', [ 'manage_options' ] ) );
        $this->assertFalse( $can( 'run-now', [ 'manage_woocommerce' ] ) );
        $this->assertTrue( $can( 'test-subject', [ 'manage_options', 'manage_woocommerce' ] ) );
        $this->assertFalse( $can( 'test-subject', [ 'manage_options' ] ), 'test-subject without can_email' );
        $this->assertFalse( $can( 'test-subject', [ 'manage_woocommerce' ] ), 'test-subject without can_manage' );
    }

    public function test_the_issues_text_of_a_test(): void {
        $this->assertSame( 'Fix 2 issues before you test this workflow.', Validator::issues_error( [ [], [] ], 'test' )->get_error_message() );
    }
}
