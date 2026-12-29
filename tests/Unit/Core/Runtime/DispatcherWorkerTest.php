<?php
namespace YayMatik\Tests\Unit\Core\Runtime;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeClock;
use YayMatik\Tests\Support\FakeGraphSource;
use YayMatik\Tests\Support\FakeOrder;
use YayMatik\Tests\Support\FakeQueue;
use YayMatik\Tests\Support\FakeRunRepository;
use YayMatik\Tests\Support\FakeStep;
use YayMatik\Tests\Support\FakeTrigger;
use YayMatik\Tests\Support\FakeWorkflows;
use YayMatik\Workflow\Core\Data\Ref;
use YayMatik\Workflow\Core\Data\RefResolver;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Definition\GraphSchema;
use YayMatik\Workflow\Core\Runtime\ActionSchedulerQueue;
use YayMatik\Workflow\Core\Runtime\Dispatcher;
use YayMatik\Workflow\Core\Runtime\Worker;
use YayMatik\Workflow\Core\Steps\StepResult;
use YayMatik\Workflow\Extension\Register\Extensions;
use YayMatik\Workflow\Extension\Run\Fire;
use YayMatik\Workflow\Triggers\OrderStatusChanged;
use YayMatik\Workflow\Triggers\ProductOutOfStock;
use YayMatik\Workflow\Triggers\StockTrigger;

require_once dirname( __DIR__, 3 ) . '/Support/woocommerce-stubs.php';

/** Dispatcher (events → runs) and Worker (job → slice) over fakes. */
final class DispatcherWorkerTest extends TestCase {

    private const ORDER = 12;

    /** @var FakeRunRepository */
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

    /** @var OrderStatusChanged */
    private $trigger;

    protected function setUp(): void {
        FakeOrder::$found = [
            self::ORDER => new FakeOrder(
                [
                    'id'   => self::ORDER,
                    'type' => 'shop_order',
                ]
            ),
        ];
        $this->runs       = new FakeRunRepository();
        $this->queue      = new FakeQueue();
        $this->workflows  = new FakeWorkflows();
        $this->graphs     = new FakeGraphSource();
        $this->trigger    = new OrderStatusChanged();
        $this->steps      = [ 'act' => new FakeStep( 'act' ) ];
        $this->build();
        $this->add_workflow( 1 );
    }

    protected function tearDown(): void {
        FakeOrder::$found = [];
    }

    private function build(): void {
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
            fn() => []
        );
    }

    /**
     * An active "Order status changed → act" workflow; its live version is `10 + id`.
     *
     * @param int    $id
     * @param string $block Step under the trigger.
     */
    private function add_workflow( int $id, string $block = 'act' ): void {
        $graph                             = [
            'nodes' => [
                [
                    'id'   => 't',
                    'kind' => 'trigger',
                    'data' => [
                        'block'  => OrderStatusChanged::ID,
                        'config' => $this->trigger->sanitize( [] ),
                    ],
                ],
                [
                    'id'   => 'a',
                    'kind' => 'action',
                    'data' => [
                        'block'  => $block,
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
        $this->workflows->workflows[ $id ] = [
            'id'     => (string) $id,
            'status' => 'active',
            'graph'  => $graph,
        ];
        $this->workflows->versions[ $id ]  = 10 + $id;
        $this->graphs->graphs[ 10 + $id ]  = $graph;
    }

    private function event(): array {
        return [
            'order_id' => self::ORDER,
            'from'     => 'pending',
            'to'       => 'processing',
        ];
    }

    /**
     * A queued run of workflow 1, as the Dispatcher makes it.
     *
     * @param array $trigger
     */
    private function queued_run( array $trigger ): int {
        return $this->runs->create_run(
            [
                'workflow_id' => 1,
                'version_id'  => 11,
                'scope'       => ( new Scope( [ 'trigger' => $trigger ], null, [] ) )->to_array(),
            ]
        );
    }

    public function test_matching_event_creates_a_queued_run_with_refs_only_and_one_job(): void {
        $this->dispatcher->collect( $this->trigger, $this->event() );
        $this->dispatcher->collect( $this->trigger, $this->event() );
        $this->dispatcher->flush();

        $this->assertCount( 1, $this->runs->runs );
        $run = $this->runs->runs[1];
        $this->assertSame( 'queued', $run['status'] );
        $this->assertSame( 11, $run['version_id'] );
        $this->assertSame( 'order_status_changed', $run['trigger_id'] );
        $this->assertSame( 'order:12', $run['subject'] );
        $this->assertSame( [ 'trigger' ], array_keys( array_filter( $run['scope'] ) ) );
        $this->assertSame( [ '__ref' => [ 'type' => 'order', 'id' => '12' ] ], $run['scope']['trigger']['order'] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
        $this->assertSame( 'processing', $run['scope']['trigger']['to'] );
        $this->assertSame( [ 0, 1, 0 ], [ $run['parent_run_id'], $run['root_run_id'], $run['depth'] ] );
        $this->assertSame( [ [ 1, null ] ], $this->queue->jobs );
    }

    public function test_no_match_no_workflow_or_gone_order_starts_nothing(): void {
        $this->workflows->workflows[1]['graph']['nodes'][0]['data']['config']['to'] = [ 'completed' ];
        $this->dispatcher->collect( $this->trigger, $this->event() );
        $gone             = $this->event();
        $gone['order_id'] = 99;
        $this->dispatcher->collect( $this->trigger, $gone );
        $this->dispatcher->flush();

        $this->assertSame( [], $this->runs->runs );
        $this->assertSame( [], $this->queue->jobs );
    }

    public function test_no_run_without_a_live_version(): void {
        $this->workflows->versions[1] = 0;
        $this->dispatcher->collect( $this->trigger, $this->event() );
        $this->dispatcher->flush();

        $this->assertSame( [], $this->runs->runs );
    }

    /** The status trigger, opted in to a claim per workflow and subject. */
    private function claiming_trigger(): OrderStatusChanged {
        return new class() extends OrderStatusChanged {
            public function claims_per_workflow( array $config ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- the parent's signature.
                return true;
            }
        };
    }

    public function test_claiming_trigger_starts_once_per_subject_across_requests(): void {
        $trigger = $this->claiming_trigger();
        $this->dispatcher->collect( $trigger, $this->event() );
        $this->dispatcher->flush();
        $this->dispatcher->collect( $trigger, $this->event() );
        $this->dispatcher->flush();

        $this->assertCount( 1, $this->runs->runs );
        $this->assertSame( [ '1|order:12' => true ], $this->runs->claims );
    }

    public function test_claim_is_per_workflow(): void {
        $this->add_workflow( 2 );
        $this->dispatcher->collect( $this->claiming_trigger(), $this->event() );
        $this->dispatcher->flush();

        $this->assertSame( [ 1, 2 ], array_column( $this->runs->runs, 'workflow_id' ) );
    }

    public function test_trigger_without_claims_starts_every_time_and_writes_none(): void {
        $this->dispatcher->collect( $this->trigger, $this->event() );
        $this->dispatcher->flush();
        $this->dispatcher->collect( $this->trigger, $this->event() );
        $this->dispatcher->flush();

        $this->assertCount( 2, $this->runs->runs );
        $this->assertSame( [], $this->runs->claims );
    }

    public function test_claim_is_released_when_the_run_could_not_start_and_retried_later(): void {
        $trigger                      = $this->claiming_trigger();
        $this->workflows->versions[1] = 0;
        $this->dispatcher->collect( $trigger, $this->event() );
        $this->dispatcher->flush();

        $this->assertSame( [], $this->runs->runs );
        $this->assertSame( [], $this->runs->claims );

        $this->workflows->versions[1] = 11;
        $this->dispatcher->collect( $trigger, $this->event() );
        $this->dispatcher->flush();

        $this->assertCount( 1, $this->runs->runs );
        $this->assertSame( [ '1|order:12' => true ], $this->runs->claims );
    }

    public function test_claim_is_released_when_the_rate_limit_stops_the_run(): void {
        $this->runs->recent = [ 1 => [ 'direct' => Dispatcher::CEILING ] ];
        $this->dispatcher->collect( $this->claiming_trigger(), $this->event() );
        $this->dispatcher->flush();

        $this->assertSame( [], $this->runs->runs );
        $this->assertSame( [], $this->runs->claims );
    }

    public function test_claim_is_released_when_starting_the_run_throws(): void {
        $runs       = new class() extends FakeRunRepository {
            public function create_run( array $run ): int {
                throw new \RuntimeException( 'write failed' );
            }
        };
        $dispatcher = new Dispatcher( $runs, $this->queue, $this->workflows, function (): void {}, fn() => null, fn() => [] );
        $dispatcher->collect( $this->claiming_trigger(), $this->event() );
        $dispatcher->flush();

        $this->assertSame( [], $runs->claims );
        $this->assertSame( [], $this->queue->jobs );
    }

    public function test_turning_the_workflow_off_before_a_queued_run_starts_releases_its_claim(): void {
        $trigger                               = $this->claiming_trigger();
        $this->steps[ OrderStatusChanged::ID ] = $trigger;
        $this->dispatcher->collect( $trigger, $this->event() );
        $this->dispatcher->flush();
        $this->workflows->deactivate( 1 );

        $this->assertSame( 'cancelled', $this->worker->run( 1 ) );
        $this->assertSame( [], $this->runs->claims );
    }

    public function test_a_run_started_by_1_0_without_a_claim_key_releases_its_subject_when_turned_off_before_its_first_step(): void {
        $trigger                               = $this->claiming_trigger();
        $this->steps[ OrderStatusChanged::ID ] = $trigger;
        $this->dispatcher->collect( $trigger, $this->event() );
        $this->dispatcher->flush();
        unset( $this->runs->runs[1]['scope']['trigger']['claim_key'] );
        $this->workflows->deactivate( 1 );

        $this->assertSame( 'order:12', $this->runs->runs[1]['subject'] );
        $this->assertSame( [ '1|order:12' => true ], $this->runs->claims );
        $this->assertSame( 'cancelled', $this->worker->run( 1 ) );
        $this->assertSame( [], $this->runs->claims );
    }

    public function test_turning_the_workflow_off_keeps_the_claim_when_a_step_already_ran(): void {
        $trigger                               = $this->claiming_trigger();
        $this->steps[ OrderStatusChanged::ID ] = $trigger;
        $this->dispatcher->collect( $trigger, $this->event() );
        $this->dispatcher->flush();
        $this->runs->start_step( 1, 'a', 0, [] );
        $this->workflows->deactivate( 1 );

        $this->assertSame( 'cancelled', $this->worker->run( 1 ) );
        $this->assertSame( [ '1|order:12' => true ], $this->runs->claims );
    }

    /** A claiming trigger whose claim comes back after `config.days` days, like the login triggers. */
    private function cooldown_trigger(): OrderStatusChanged {
        return new class() extends OrderStatusChanged {
            /** @var array[] Configs `claim_cooldown()` was given. */
            public $configs = [];

            public function claims_per_workflow( array $config ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- the parent's signature.
                return true;
            }

            public function claim_cooldown( array $config ): int {
                $this->configs[] = $config;
                return 2 * DAY_IN_SECONDS;
            }
        };
    }

    public function test_cooldown_claim_is_refused_inside_it_and_taken_again_after_it(): void {
        $trigger = $this->cooldown_trigger();
        $this->dispatcher->collect( $trigger, $this->event() );
        $this->dispatcher->flush();
        $this->runs->now = '2026-10-14 09:59:59';
        $this->dispatcher->collect( $trigger, $this->event() );
        $this->dispatcher->flush();

        $this->assertCount( 1, $this->runs->runs, 'inside the cooldown' );

        $this->runs->now = '2026-10-14 10:00:01';
        $this->dispatcher->collect( $trigger, $this->event() );
        $this->dispatcher->flush();

        $this->assertCount( 2, $this->runs->runs, 'after the cooldown' );
        $this->assertSame( [ '1|order:12' => '2026-10-14 10:00:01' ], $this->runs->claimed_at );
        $this->assertSame( GraphSchema::trigger( $this->workflows->workflows[1]['graph']['nodes'] )['data']['config'], $trigger->configs[0], 'the node config matches() gets' );
    }

    public function test_cooldown_claim_released_by_a_run_that_never_started_leaves_no_cooldown(): void {
        $trigger                      = $this->cooldown_trigger();
        $this->workflows->versions[1] = 0;
        $this->dispatcher->collect( $trigger, $this->event() );
        $this->dispatcher->flush();
        $this->workflows->versions[1] = 11;
        $this->dispatcher->collect( $trigger, $this->event() );
        $this->dispatcher->flush();

        $this->assertCount( 1, $this->runs->runs );
    }

    /** A claiming trigger that counts by the person, like the milestones: its key isn't the subject. */
    private function person_trigger(): OrderStatusChanged {
        return new class() extends OrderStatusChanged {
            public function claims_per_workflow( array $config ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- the parent's signature.
                return true;
            }

            public function claim_key( array $args ): string {
                return 'user:7';
            }

            public function refs( array $args ): ?array {
                return parent::refs( $args ) + [ 'claim_key' => 'user:7' ];
            }
        };
    }

    public function test_claims_by_its_key_and_keeps_the_order_as_subject(): void {
        $trigger = $this->person_trigger();
        $this->dispatcher->collect( $trigger, $this->event() );
        $this->dispatcher->flush();
        $this->dispatcher->collect( $trigger, [ 'order_id' => self::ORDER ] + $this->event() + [ 'other' => 1 ] );
        $this->dispatcher->flush();

        $this->assertCount( 1, $this->runs->runs, 'the same person, another event' );
        $this->assertSame( 'order:12', $this->runs->runs[1]['subject'] );
        $this->assertSame( [ '1|user:7' => true ], $this->runs->claims );
    }

    public function test_releases_its_key_when_the_run_could_not_start(): void {
        $this->workflows->versions[1] = 0;
        $this->dispatcher->collect( $this->person_trigger(), $this->event() );
        $this->dispatcher->flush();

        $this->assertSame( [], $this->runs->claims );
    }

    public function test_worker_releases_the_key_kept_in_the_run_scope(): void {
        $trigger                               = $this->person_trigger();
        $this->steps[ OrderStatusChanged::ID ] = $trigger;
        $this->dispatcher->collect( $trigger, $this->event() );
        $this->dispatcher->flush();
        $this->workflows->deactivate( 1 );

        $this->assertSame( 'cancelled', $this->worker->run( 1 ) );
        $this->assertSame( [], $this->runs->claims );
    }

    /**
     * Workflow 1 on a new live version `$version` whose trigger has these settings, as a save and Update make it.
     *
     * @param int   $version
     * @param array $config Raw trigger config.
     */
    private function update_trigger( int $version, array $config ): void {
        $graph                                  = $this->workflows->workflows[1]['graph'];
        $graph['nodes'][0]['data']['config']    = $this->trigger->sanitize( $config );
        $this->workflows->workflows[1]['graph'] = $graph;
        $this->workflows->versions[1]           = $version;
        $this->graphs->graphs[ $version ]       = $graph;
    }

    /**
     * @param string $to
     */
    private function status_event( string $to ): array {
        return [ 'to' => $to ] + $this->event();
    }

    public function test_once_per_order_claims_after_matches_and_starts_once_per_order(): void {
        $GLOBALS['yaymatik_test_options']['yaymatik_db_version'] = '21';
        $this->update_trigger(
            12,
            [
                'to'             => [ 'completed' ],
                'once_per_order' => true,
            ]
        );
        $this->dispatcher->collect( $this->trigger, $this->status_event( 'processing' ) );
        $this->dispatcher->flush();

        $this->assertSame( [], $this->runs->claims, 'no claim for an event that doesn\'t match' );
        $this->assertSame( [], $this->runs->runs );

        foreach ( [ 'completed', 'processing', 'completed' ] as $to ) {
            $this->dispatcher->collect( $this->trigger, $this->status_event( $to ) );
            $this->dispatcher->flush();
        }

        $this->assertCount( 1, $this->runs->runs, 'Completed → Processing → Completed starts once' );
        $this->assertSame( [ '1|order:12' => true ], $this->runs->claims );
        $this->assertSame( [ '1|order:12' => wp_date( 'Y-m-d', time() + 365 * DAY_IN_SECONDS ) ], $this->runs->expires, 'kept a year' );
        unset( $GLOBALS['yaymatik_test_options']['yaymatik_db_version'] );
    }

    public function test_once_per_order_claim_has_no_expiry_before_db_21(): void {
        $GLOBALS['yaymatik_test_options']['yaymatik_db_version'] = '20';
        $this->update_trigger( 12, [ 'once_per_order' => true ] );
        $this->dispatcher->collect( $this->trigger, $this->event() );
        $this->dispatcher->flush();

        $this->assertSame( [ '1|order:12' => true ], $this->runs->claims );
        $this->assertSame( [], $this->runs->expires );
        unset( $GLOBALS['yaymatik_test_options']['yaymatik_db_version'] );
    }

    public function test_a_saved_config_without_once_per_order_starts_every_time(): void {
        $this->workflows->workflows[1]['graph']['nodes'][0]['data']['config'] = [
            'from'          => [],
            'to'            => [],
            'only_checkout' => false,
        ];
        $this->dispatcher->collect( $this->trigger, $this->event() );
        $this->dispatcher->flush();
        $this->dispatcher->collect( $this->trigger, $this->event() + [ 'again' => 1 ] );
        $this->dispatcher->flush();

        $this->assertCount( 2, $this->runs->runs );
        $this->assertSame( [], $this->runs->claims );
    }

    public function test_only_a_run_that_claimed_releases_the_claim(): void {
        $this->steps[ OrderStatusChanged::ID ] = $this->trigger;
        $this->dispatcher->collect( $this->trigger, $this->event() );
        $this->dispatcher->flush();
        $this->update_trigger( 12, [ 'once_per_order' => true ] );
        $this->dispatcher->collect( $this->trigger, $this->event() + [ 'again' => 1 ] );
        $this->dispatcher->flush();
        $this->workflows->deactivate( 1 );

        $this->assertSame( [ 11, 12 ], array_column( $this->runs->runs, 'version_id' ) );
        $this->assertSame( 'cancelled', $this->worker->run( 1 ) );
        $this->assertSame( [ '1|order:12' => true ], $this->runs->claims, 'a run on a version with the setting off claimed nothing' );
        $this->assertSame( 'cancelled', $this->worker->run( 2 ) );
        $this->assertSame( [], $this->runs->claims, 'the run that claimed releases it' );
    }

    public function test_only_the_workflow_that_claimed_names_the_claim_in_its_run(): void {
        $this->steps[ OrderStatusChanged::ID ] = $this->trigger;
        $this->add_workflow( 2 );
        $this->update_trigger( 12, [ 'once_per_order' => true ] );
        $this->dispatcher->collect( $this->trigger, $this->event() );
        $this->dispatcher->flush();

        $this->assertSame( [ 1, 2 ], array_column( $this->runs->runs, 'workflow_id' ) );
        $this->assertSame( 'order:12', $this->runs->runs[1]['scope']['trigger']['claim_key'] ?? null );
        $this->assertArrayNotHasKey( 'claim_key', $this->runs->runs[2]['scope']['trigger'], 'the workflow with the setting off took no claim' );

        $this->runs->claims['2|order:12'] = true;
        $this->workflows->deactivate( 1 );
        $this->workflows->deactivate( 2 );
        $this->worker->run( 1 );
        $this->worker->run( 2 );

        $this->assertSame( [ '2|order:12' => true ], $this->runs->claims, 'only the first run\'s claim goes' );
    }

    public function test_the_worker_releases_what_was_claimed_when_the_pinned_version_says_otherwise(): void {
        $this->steps[ OrderStatusChanged::ID ] = $this->trigger;
        // The Dispatcher reads the graph it cached; the run pins the version made by an Update in between.
        $this->workflows->workflows[1]['graph']['nodes'][0]['data']['config'] = $this->trigger->sanitize( [ 'once_per_order' => true ] );
        $this->dispatcher->collect( $this->trigger, $this->event() );
        $this->dispatcher->flush();
        $this->workflows->deactivate( 1 );

        $this->assertSame( 'order:12', $this->runs->runs[1]['scope']['trigger']['claim_key'] ?? null );
        $this->assertSame( 'cancelled', $this->worker->run( 1 ) );
        $this->assertSame( [], $this->runs->claims, 'claimed under the cached setting on, released though the pinned version has it off' );
    }

    public function test_the_worker_frees_no_claim_it_didnt_take_when_the_pinned_version_says_claim(): void {
        $this->steps[ OrderStatusChanged::ID ]                  = $this->trigger;
        $this->graphs->graphs[11]['nodes'][0]['data']['config'] = $this->trigger->sanitize( [ 'once_per_order' => true ] );
        $this->runs->claims['1|order:12']                       = true;
        $this->dispatcher->collect( $this->trigger, $this->event() );
        $this->dispatcher->flush();
        $this->workflows->deactivate( 1 );

        $this->assertCount( 1, $this->runs->runs, 'the cached setting is off: it starts without claiming' );
        $this->assertSame( 'cancelled', $this->worker->run( 1 ) );
        $this->assertSame( [ '1|order:12' => true ], $this->runs->claims, 'another run\'s claim stays' );
    }

    public function test_a_test_run_releases_no_claim(): void {
        $this->steps[ OrderStatusChanged::ID ] = $this->trigger;
        $this->update_trigger( 12, [ 'once_per_order' => true ] );
        $this->dispatcher->collect( $this->trigger, $this->event() );
        $this->dispatcher->flush();
        $test = $this->runs->create_run(
            [
                'workflow_id' => 1,
                'version_id'  => 12,
                'trigger_id'  => OrderStatusChanged::ID,
                'subject'     => 'order:12',
                'mode'        => 'test',
                'scope'       => ( new Scope( [ 'trigger' => [ 'order' => new Ref( 'order', self::ORDER ) ] ], null, [] ) )->to_array(),
            ]
        );
        $this->workflows->deactivate( 1 );
        $this->worker->run( $test );

        $this->assertSame( [ '1|order:12' => true ], $this->runs->claims );
    }

    /**
     * A person trigger that also looks at these other keys; counts its look-ups.
     *
     * @param string[]|\Throwable $aliases
     */
    private function alias_trigger( $aliases ): OrderStatusChanged {
        return new class( $aliases ) extends OrderStatusChanged {
            /** @var string[]|\Throwable */
            private $aliases;

            /** @var int */
            public $asked = 0;

            /**
             * @param string[]|\Throwable $aliases
             */
            public function __construct( $aliases ) {
                $this->aliases = $aliases;
            }

            public function claims_per_workflow( array $config ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- the parent's signature.
                return true;
            }

            public function claim_key( array $args ): string {
                return 'email:guest';
            }

            public function claim_aliases( array $args ): array {
                ++$this->asked;
                if ( $this->aliases instanceof \Throwable ) {
                    throw $this->aliases;
                }
                return $this->aliases;
            }
        };
    }

    public function test_a_claim_under_another_key_of_the_person_starts_nothing_and_writes_nothing(): void {
        $this->add_workflow( 2 );
        $this->runs->claims['1|user:5'] = true;
        $trigger                        = $this->alias_trigger( [ 'user:5' ] );
        $this->dispatcher->collect( $trigger, $this->event() );
        $this->dispatcher->flush();

        $this->assertSame( [ 2 ], array_column( $this->runs->runs, 'workflow_id' ), 'the workflow that holds the other key starts nothing' );
        $this->assertSame(
            [
                '1|user:5'      => true,
                '2|email:guest' => true,
            ],
            $this->runs->claims,
            'no claim written for it'
        );
        $this->assertSame( 1, $trigger->asked, 'looked up once per event' );
    }

    public function test_no_alias_lookup_when_no_workflow_matches(): void {
        $this->workflows->workflows[1]['graph']['nodes'][0]['data']['config']['to'] = [ 'completed' ];
        $trigger = $this->alias_trigger( [ 'user:5' ] );
        $this->dispatcher->collect( $trigger, $this->event() );
        $this->dispatcher->flush();

        $this->assertSame( 0, $trigger->asked );
        $this->assertSame( 0, $this->runs->alias_lookups );
    }

    public function test_a_failed_alias_read_starts_nothing(): void {
        $this->dispatcher->collect( $this->alias_trigger( new \RuntimeException( 'read failed' ) ), $this->event() );
        $this->dispatcher->flush();

        $this->assertSame( [], $this->runs->runs );
        $this->assertSame( [], $this->runs->claims );
    }

    public function test_a_failed_claim_read_skips_only_that_workflow(): void {
        $runs = new class() extends FakeRunRepository {
            public function claimed_any( int $workflow_id, array $keys ): bool {
                if ( 1 === $workflow_id ) {
                    throw new \RuntimeException( 'read failed' );
                }
                return parent::claimed_any( $workflow_id, $keys );
            }
        };
        $this->add_workflow( 2 );
        $dispatcher = new Dispatcher( $runs, $this->queue, $this->workflows, function (): void {}, fn() => null, fn() => [] );
        $dispatcher->collect( $this->alias_trigger( [ 'user:5' ] ), $this->event() );
        $dispatcher->flush();

        $this->assertSame( [ 2 ], array_column( $runs->runs, 'workflow_id' ) );
        $this->assertSame( [ '2|email:guest' => true ], $runs->claims );
    }

    public function test_events_raised_by_a_run_carry_it_as_parent(): void {
        $this->add_workflow( 2 );
        $this->steps['raise']       = new FakeStep(
            'raise',
            function () {
                $this->dispatcher->collect( $this->trigger, $this->event() + [ 'note' => 'from run' ] );
                return StepResult::ok();
            }
        );
        $this->workflows->workflows = [];
        $this->add_workflow( 1, 'raise' );
        $this->add_workflow( 2 );
        $parent = $this->queued_run( [ 'order' => new Ref( 'order', self::ORDER ) ] );

        $this->assertSame( 'completed', $this->worker->run( $parent ) );
        $this->dispatcher->flush();

        // Workflow 1 is in the chain, so only workflow 2 starts, as a child of the run.
        $this->assertCount( 2, $this->runs->runs );
        $child = $this->runs->runs[2];
        $this->assertSame( 2, $child['workflow_id'] );
        $this->assertSame( [ $parent, $parent, 1 ], [ $child['parent_run_id'], $child['root_run_id'], $child['depth'] ] );
        $this->assertNull( $this->worker->current() );
    }

    public function test_workflow_in_the_parent_chain_is_not_started_again(): void {
        $this->add_workflow( 2 );
        $root  = $this->queued_run( [] );
        $child = $this->runs->create_run(
            [
                'workflow_id'   => 2,
                'version_id'    => 12,
                'parent_run_id' => $root,
                'root_run_id'   => $root,
                'depth'         => 1,
            ]
        );

        $this->dispatcher->start_run( $this->workflows->workflows[1], $this->trigger, $this->event(), $this->runs->find_run( $child ) );

        $this->assertCount( 2, $this->runs->runs );
    }

    /**
     * A run of "acme_points → acme_act", where acme_act fires acme_points again through `yaymatik_fire`.
     *
     * @param array $emits The action's `emits`.
     * @return int Runs of the workflow.
     */
    private function refire_through_yaymatik_fire( array $emits ): int {
        $module                     = Extensions::collect(
            [],
            function ( $registrar ) use ( $emits ) {
                $module = $registrar->module(
                    [
                        'id'    => 'acme',
                        'label' => 'Acme',
                    ]
                );
                $module->trigger(
                    'acme_points',
                    [
                        'label'       => 'Points earned',
                        'description' => 'When points are earned.',
                        'provides'    => [ 'customer' ],
                    ]
                );
                $module->action(
                    'acme_act',
                    [
                        'label'       => 'Add points',
                        'description' => 'Adds points, which fires Points earned.',
                        'emits'       => $emits,
                        'handle'      => function ( array $config, $step ) {
                            do_action( Fire::HOOK, 'acme_points', [ 'order_id' => self::ORDER ] );
                            return $step->done();
                        },
                    ]
                );
            }
        )[0];
        $trigger                    = $module->triggers()[0];
        $this->steps['acme_points'] = $trigger;
        $this->steps['acme_act']    = $module->actions()[0];
        $this->workflows->workflows = [];
        $this->add_workflow( 5, 'acme_act' );
        $this->workflows->workflows[5]['graph']['nodes'][0]['data'] = [
            'block'  => 'acme_points',
            'config' => [],
        ];
        $this->graphs->graphs[15]                                   = $this->workflows->workflows[5]['graph'];
        $GLOBALS['yaymatik_test_filters'][ Fire::HOOK ]             = [];
        ( new Fire( $this->workflows, $this->dispatcher, fn( string $id ) => $this->steps[ $id ] ?? null ) )->register();

        try {
            do_action( Fire::HOOK, 'acme_points', [ 'order_id' => self::ORDER ] );
            $this->dispatcher->flush();
            foreach ( array_keys( $this->runs->runs ) as $id ) {
                $this->worker->run( $id );
            }
            $this->dispatcher->flush();
        } finally {
            unset( $GLOBALS['yaymatik_test_filters'][ Fire::HOOK ] );
        }
        $this->assertSame( 'completed', $this->runs->runs[1]['status'] );
        return count( $this->runs->runs );
    }

    public function test_an_extension_action_firing_its_own_trigger_does_not_restart_the_workflow(): void {
        $this->assertSame( 1, $this->refire_through_yaymatik_fire( [] ), 'no emits needed: the loop guard' );
    }

    public function test_emits_changes_nothing_at_runtime(): void {
        $this->assertSame( 1, $this->refire_through_yaymatik_fire( [ 'acme_points' ] ) );
    }

    public function test_chain_deeper_than_max_depth_is_not_started(): void {
        $parent = [
            'id'          => 500,
            'workflow_id' => 7,
            'root_run_id' => 400,
            'depth'       => Dispatcher::MAX_DEPTH,
        ];

        $this->assertSame( 0, $this->dispatcher->start_run( $this->workflows->workflows[1], $this->trigger, $this->event(), $parent ) );

        $parent['depth'] = Dispatcher::MAX_DEPTH - 1;
        $this->assertGreaterThan( 0, $this->dispatcher->start_run( $this->workflows->workflows[1], $this->trigger, $this->event(), $parent ) );
        $this->assertSame( Dispatcher::MAX_DEPTH, end( $this->runs->runs )['depth'] );
    }

    public function test_bulk_edit_of_150_orders_does_not_turn_the_workflow_off(): void {
        $this->runs->recent[1] = [ 'direct' => 149 ];
        $this->dispatcher->collect( $this->trigger, $this->event() );
        $this->dispatcher->flush();

        $this->assertCount( 1, $this->runs->runs );
        $this->assertSame( [], $this->workflows->deactivated );
    }

    public function test_ceiling_on_direct_runs_turns_the_workflow_off(): void {
        $this->runs->recent[1] = [ 'direct' => Dispatcher::CEILING ];
        $this->dispatcher->collect( $this->trigger, $this->event() );
        $this->dispatcher->flush();

        $this->assertSame( [], $this->runs->runs );
        $this->assertSame( [ 1 ], $this->workflows->deactivated );
    }

    public function test_stock_starts_over_the_ceiling_are_refused_and_the_workflow_stays_on(): void {
        $trigger = new ProductOutOfStock();
        $this->add_stock_workflow( 2, $trigger );
        $log     = (string) tempnam( sys_get_temp_dir(), 'ceiling' );
        $old_log = (string) ini_set( 'error_log', $log ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- reads what Logger writes.
        try {
            // One product each: events with the same args count once per flush.
            for ( $id = 1; $id <= Dispatcher::CEILING + 1; ++$id ) {
                $GLOBALS['yaymatik_test_products'][ $id ] = new \WC_Product(
                    [
                        'id'        => $id,
                        'parent_id' => 0,
                        'status'    => 'publish',
                    ]
                );
                $this->dispatcher->collect(
                    $trigger,
                    [
                        'product_id'  => $id,
                        'from_status' => 'instock',
                        'to_status'   => 'outofstock',
                    ]
                );
            }
            $this->dispatcher->flush();
            $logged = (string) file_get_contents( $log ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a temp file.

            // The next flush, past the window, refuses nothing and logs nothing.
            file_put_contents( $log, '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a temp file.
            $started          = count( $this->runs->runs );
            $this->runs->runs = [];
            $this->dispatcher->collect(
                $trigger,
                [
                    'product_id'  => 1,
                    'from_status' => 'instock',
                    'to_status'   => 'outofstock',
                ]
            );
            $this->dispatcher->flush();
            $later = (string) file_get_contents( $log ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a temp file.
        } finally {
            ini_set( 'error_log', $old_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- put back.
            unlink( $log ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- a temp file, no WordPress here.
            unset( $GLOBALS['yaymatik_test_products'] );
        }

        $this->assertSame( Dispatcher::CEILING, $started );
        $this->assertCount( 1, $this->runs->runs );
        $this->assertStringNotContainsString( 'stock starts refused', $later );
        $this->assertSame( [], $this->workflows->deactivated );
        $this->assertSame( 'active', $this->workflows->workflows[2]['status'] );
        $this->assertSame( 1, substr_count( $logged, 'Workflow 2: 1 stock starts refused over 1000 runs within 60 seconds. The workflow stays on.' ) );
    }

    public function test_a_refused_stock_start_names_its_reason(): void {
        $trigger = new ProductOutOfStock();
        $this->add_stock_workflow( 2, $trigger );
        $GLOBALS['yaymatik_test_products'][5] = new \WC_Product(
            [
                'id'        => 5,
                'parent_id' => 0,
                'status'    => 'publish',
            ]
        );
        $this->runs->recent[2]                = [ 'direct' => Dispatcher::CEILING ];
        $refusal                              = '';
        $run_id                               = $this->dispatcher->start_run( $this->workflows->workflows[2], $trigger, [ 'product_id' => 5 ], null, null, $refusal );
        unset( $GLOBALS['yaymatik_test_products'] );

        $this->assertSame( 0, $run_id );
        $this->assertSame( 'Too many stock changes at once: this start was refused.', $refusal );
        $this->assertSame( [], $this->workflows->deactivated );
    }

    /**
     * An active stock trigger → act workflow; its live version is `10 + id`.
     *
     * @param int          $id
     * @param StockTrigger $trigger
     */
    private function add_stock_workflow( int $id, StockTrigger $trigger ): void {
        $graph                             = [
            'nodes' => [
                [
                    'id'   => 't',
                    'kind' => 'trigger',
                    'data' => [
                        'block'  => $trigger->id(),
                        'config' => [],
                    ],
                ],
                [
                    'id'   => 'a',
                    'kind' => 'action',
                    'data' => [
                        'block'  => 'act',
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
        $this->workflows->workflows[ $id ] = [
            'id'     => (string) $id,
            'status' => 'active',
            'graph'  => $graph,
        ];
        $this->workflows->versions[ $id ]  = 10 + $id;
        $this->graphs->graphs[ 10 + $id ]  = $graph;
    }

    public function test_loop_limit_turns_the_workflow_off_once_and_starts_no_run(): void {
        $this->runs->recent[1] = [
            'chained'  => Dispatcher::LOOP_LIMIT,
            'subjects' => [ 'order:' . self::ORDER => Dispatcher::LOOP_LIMIT ],
        ];
        $this->dispatcher->collect( $this->trigger, $this->event() );
        $this->dispatcher->collect( $this->trigger, [ 'to' => 'on-hold' ] + $this->event() );
        $this->dispatcher->flush();

        $this->assertSame( [], $this->runs->runs );
        $this->assertSame( [ 1 ], $this->workflows->deactivated );
    }

    /**
     * @dataProvider chained_runs
     * @param int    $count
     * @param string $subjects Their subject; `%d` = one each.
     * @param string $subject  The new run's.
     * @param bool   $one_root
     * @param bool   $paused
     */
    public function test_the_loop_limit_counts_chained_runs_on_the_same_subject( int $count, string $subjects, string $subject, bool $one_root, bool $paused ): void {
        for ( $i = 1; $i <= $count; $i++ ) {
            $this->runs->create_run(
                [
                    'workflow_id'   => 1,
                    'version_id'    => 11,
                    'subject'       => sprintf( $subjects, 1000 + $i ),
                    'parent_run_id' => 5000 + $i,
                    'root_run_id'   => $one_root ? 5000 : 5000 + $i,
                    'depth'         => 1,
                ]
            );
        }
        $trigger = new class( $subject ) extends OrderStatusChanged {
            /** @var string */
            private $subject;

            public function __construct( string $subject ) {
                $this->subject = $subject;
            }

            public function subject( array $args ): string {
                return $this->subject;
            }
        };
        $parent  = [
            'id'          => 9000,
            'workflow_id' => 7,
            'root_run_id' => $one_root ? 5000 : 9000,
            'depth'       => 0,
        ];

        $run_id = $this->dispatcher->start_run( $this->workflows->workflows[1], $trigger, $this->event(), $parent );

        $this->assertSame( $paused, 0 === $run_id );
        $this->assertSame( $paused ? [ 1 ] : [], $this->workflows->deactivated );
    }

    public function chained_runs(): array {
        return [
            '200 subjects, a root each'        => [ 200, 'user:%d', 'user:1', false, false ],
            '200 subjects, the last one again' => [ 200, 'user:%d', 'user:1200', false, false ],
            '100 on one subject, one root'     => [ Dispatcher::LOOP_LIMIT, 'user:1', 'user:1', true, true ],
            '100 on one subject, a root each'  => [ Dispatcher::LOOP_LIMIT, 'user:1', 'user:1', false, true ],
            '99 on one subject'                => [ Dispatcher::LOOP_LIMIT - 1, 'user:1', 'user:1', false, false ],
            'no subject: all chained runs'     => [ Dispatcher::LOOP_LIMIT, 'user:%d', '', false, true ],
        ];
    }

    public function test_without_a_queue_the_run_goes_inline(): void {
        $this->queue->available = false;
        $this->dispatcher->collect( $this->trigger, $this->event() );
        $this->dispatcher->flush();

        $this->assertSame( 'completed', $this->runs->runs[1]['status'] );
        $this->assertSame( 1, $this->steps['act']->runs );
    }

    public function test_failed_enqueue_leaves_the_run_queued_and_never_runs_inline(): void {
        $this->queue->succeeds = false;
        $this->dispatcher->collect( $this->trigger, $this->event() );
        $this->dispatcher->flush();

        $this->assertSame( 'queued', $this->runs->runs[1]['status'] );
        $this->assertSame( 0, $this->steps['act']->runs );
    }

    public function test_dispatcher_never_throws(): void {
        $this->workflows = new class() extends FakeWorkflows {
            public function active_for_trigger( string $trigger_id ): array {
                throw new \RuntimeException( 'DB down.' );
            }
        };
        $this->build();
        $this->dispatcher->collect( $this->trigger, $this->event() );
        $this->dispatcher->flush();

        $this->assertSame( [], $this->runs->runs );
    }

    public function test_worker_runs_a_queued_run_to_the_end(): void {
        $id = $this->queued_run( [ 'order' => new Ref( 'order', self::ORDER ) ] );

        $this->assertSame( 'completed', $this->worker->run( $id ) );
        $this->assertSame( 1, $this->steps['act']->runs );
        // A second job for the same run finds nothing to take.
        $this->assertNull( $this->worker->run( $id ) );
    }

    public function test_worker_cancels_when_the_workflow_was_turned_off_or_deleted(): void {
        $id                                      = $this->queued_run( [] );
        $this->workflows->workflows[1]['status'] = 'inactive';

        $this->assertSame( 'cancelled', $this->worker->run( $id ) );
        $this->assertSame( 'The workflow was deactivated.', $this->runs->runs[ $id ]['error'] );

        $id = $this->queued_run( [] );
        unset( $this->workflows->workflows[1] );
        $this->assertSame( 'cancelled', $this->worker->run( $id ) );
        $this->assertSame( 0, $this->steps['act']->runs );
    }

    public function test_worker_skips_when_the_trigger_order_is_gone(): void {
        $id = $this->queued_run( [ 'order' => new Ref( 'order', 99 ) ] );

        $this->assertSame( 'skipped', $this->worker->run( $id ) );
        $this->assertSame( 'Order no longer exists.', $this->runs->runs[ $id ]['error'] );
        $this->assertNotNull( $this->runs->runs[ $id ]['finished_at'] );
        $this->assertSame( [], $this->runs->steps( $id ) );
    }

    public function test_worker_cancels_before_the_first_step_on_a_stop_reason_even_if_a_ref_is_gone(): void {
        $trigger                     = new FakeTrigger();
        $trigger->reason             = 'The cart was emptied or deleted.';
        $this->steps['fake_trigger'] = $trigger;
        $id                          = $this->runs->create_run(
            [
                'workflow_id' => 1,
                'version_id'  => 11,
                'trigger_id'  => 'fake_trigger',
                'subject'     => 'cart:5',
                'scope'       => ( new Scope( [ 'trigger' => [ 'order' => new Ref( 'order', 99 ) ] ], null, [] ) )->to_array(),
            ]
        );

        $this->assertSame( 'cancelled', $this->worker->run( $id ) );
        $this->assertSame( 'The cart was emptied or deleted.', $this->runs->runs[ $id ]['error'] );
        $this->assertSame( 0, $this->steps['act']->runs );
    }

    public function test_turning_off_stops_a_run_already_going_before_its_next_step(): void {
        $this->graphs->graphs[11]['nodes'][] = [
            'id'   => 'b',
            'kind' => 'action',
            'data' => [
                'block'  => 'act',
                'config' => [],
            ],
        ];
        $this->graphs->graphs[11]['edges'][] = [
            'source'       => 'a',
            'target'       => 'b',
            'sourceHandle' => null,
        ];
        $id                                  = $this->queued_run( [] );
        $this->runs->save_run( $id, [ 'position' => [ 'queue' => [ 'b' ] ] ] );
        $this->workflows->workflows[1]['status'] = 'inactive';

        $this->assertSame( 'cancelled', $this->worker->run( $id ) );
        $this->assertSame( 'The workflow was deactivated.', $this->runs->runs[ $id ]['error'] );
        $this->assertSame( [], $this->runs->steps( $id ) );
    }

    public function test_cancelling_before_the_first_step_closes_a_first_step_left_running(): void {
        $id = $this->queued_run( [] );
        $this->runs->claim_run( $id, [ 'queued' ] );
        $this->runs->start_step( $id, 'a', 0, [] );
        $this->workflows->workflows[1]['status'] = 'inactive';

        $this->assertSame( 'cancelled', $this->worker->run( $id, true ) );
        $row = $this->runs->steps( $id )[0];
        $this->assertSame( 'cancelled', $row['status'] );
        $this->assertSame( 'The workflow was deactivated.', $row['error'] );
        $this->assertNotNull( $row['finished_at'] );
    }

    public function test_a_cancelled_runs_job_does_nothing(): void {
        $id = $this->queued_run( [] );
        $this->runs->save_run(
            $id,
            [
                'status'   => 'cancelled',
                'position' => [ 'queue' => [ 'a' ] ],
            ]
        );
        $saves = $this->runs->saves;

        $this->assertNull( $this->worker->run( $id ) );
        $this->assertNull( $this->worker->run( $id, true ) );
        $this->assertSame( 'cancelled', $this->runs->runs[ $id ]['status'] );
        $this->assertSame( $saves, $this->runs->saves );
        $this->assertSame( [], $this->queue->jobs );
        $this->assertSame( 0, $this->steps['act']->runs );
    }

    public function test_recovery_takes_a_run_left_running_and_fails_the_interrupted_step(): void {
        $id = $this->queued_run( [] );
        $this->runs->claim_run( $id, [ 'queued' ] );
        $this->runs->save_run( $id, [ 'position' => [ 'queue' => [ 'a' ] ] ] );
        $this->runs->start_step( $id, 'a', 0, [] );

        // A normal job can't take a running run; the recovery job can.
        $this->assertNull( $this->worker->run( $id ) );
        $this->assertSame( 'failed', $this->worker->run( $id, true ) );
        $this->assertSame( 'Interrupted.', $this->runs->runs[ $id ]['error'] );
        $this->assertSame( 0, $this->steps['act']->runs );
    }

    public function test_only_dead_run_jobs_get_a_recovery_job(): void {
        $this->worker->recover_job( ActionSchedulerQueue::HOOK, [ 5 ] );
        $this->worker->recover_job( ActionSchedulerQueue::RECOVER_HOOK, [ 6 ] );
        $this->worker->recover_job( 'woocommerce_cleanup', [ 7 ] );

        $this->assertSame( [ 5 ], $this->queue->recoveries );
    }

    public function test_worker_never_throws(): void {
        $this->runs = new class() extends FakeRunRepository {
            public function claim_run( int $id, array $from ): bool {
                throw new \RuntimeException( 'DB down.' );
            }
        };
        $this->build();

        $this->assertSame( 'failed', $this->worker->run( 1 ) );
        $this->assertNull( $this->worker->current() );
    }

    public function test_early_job_leaves_the_waiting_run_and_queues_one_at_wait_until(): void {
        $id = $this->queued_run( [] );
        $this->runs->save_run(
            $id,
            [
                'status'     => 'waiting',
                'position'   => [ 'queue' => [ 'a' ] ],
                'wait_until' => '2026-10-12 11:00:00',
            ]
        );

        $this->assertNull( $this->worker->run( $id ) );
        $this->assertSame( 'waiting', $this->runs->runs[ $id ]['status'] );
        $this->assertSame( [ [ $id, 1791802800 ] ], $this->queue->jobs );
        $this->assertSame( 0, $this->steps['act']->runs );
    }

    public function test_job_after_the_wait_takes_the_run_and_clears_wait_until(): void {
        $id = $this->queued_run( [] );
        $this->runs->save_run(
            $id,
            [
                'status'     => 'waiting',
                'position'   => [ 'queue' => [ 'a' ] ],
                'wait_until' => '2026-10-12 09:00:00',
            ]
        );

        $this->assertSame( 'completed', $this->worker->run( $id ) );
        $this->assertNull( $this->runs->runs[ $id ]['wait_until'] );
        $this->assertSame( [], $this->queue->jobs );
    }

    /**
     * A Dispatcher over these triggers and the test's workflows.
     *
     * @param FakeTrigger[] $triggers
     */
    private function dispatcher_with( array $triggers ): Dispatcher {
        return new Dispatcher( $this->runs, $this->queue, $this->workflows, function (): void {}, fn() => null, fn() => $triggers );
    }

    public function test_listens_only_to_triggers_with_an_active_workflow(): void {
        $active = new FakeTrigger( OrderStatusChanged::ID );
        $idle   = new FakeTrigger( 'idle' );
        $this->dispatcher_with( [ $active, $idle ] )->listen_active();

        $this->assertSame( 1, $active->listens );
        $this->assertSame( 0, $idle->listens );
    }

    public function test_a_change_adds_a_new_trigger_once(): void {
        $active     = new FakeTrigger( OrderStatusChanged::ID );
        $later      = new FakeTrigger( 'later' );
        $dispatcher = $this->dispatcher_with( [ $active, $later ] );
        $dispatcher->listen_active();

        $this->workflows->workflows[2] = [
            'id'     => 2,
            'status' => 'active',
            'graph'  => [
                'nodes' => [
                    [
                        'kind' => 'trigger',
                        'data' => [ 'block' => 'later' ],
                    ],
                ],
            ],
        ];
        $dispatcher->listen_active();
        $dispatcher->listen_active();

        $this->assertSame( 1, $active->listens );
        $this->assertSame( 1, $later->listens );
    }

    public function test_an_unreadable_list_listens_to_every_trigger(): void {
        $this->workflows->list_fails = true;
        $idle                        = new FakeTrigger( 'idle' );
        $this->dispatcher_with( [ $idle ] )->listen_active();

        $this->assertSame( 1, $idle->listens );
    }

    public function test_active_workflows_are_read_once_per_flush(): void {
        $this->dispatcher->collect( $this->trigger, self::paid( 12 ) );
        $this->dispatcher->collect( $this->trigger, self::paid( 13 ) );
        $this->dispatcher->flush();
        $this->assertSame( 1, $this->workflows->lookups );

        $this->dispatcher->collect( $this->trigger, self::paid( 14 ) );
        $this->dispatcher->flush();
        $this->assertSame( 2, $this->workflows->lookups );
    }

    public function test_a_refused_claim_with_a_reason_records_a_skipped_run_per_listening_workflow(): void {
        $this->add_workflow( 2 );
        $this->add_workflow( 3 );
        unset( $this->workflows->versions[3] );
        $trigger                = new FakeTrigger( OrderStatusChanged::ID );
        $trigger->claims        = false;
        $trigger->skip          = 'This shopper already got a reminder series in the last 7 days.';
        $trigger->event_context = [ 'order' => 12 ];
        $dispatcher             = $this->dispatcher_with( [ $trigger ] );

        $dispatcher->collect( $trigger, self::paid( 12 ) );
        $dispatcher->flush();

        $this->assertSame( [ 1, 2 ], array_column( $this->runs->runs, 'workflow_id' ) );
        foreach ( $this->runs->runs as $run ) {
            $this->assertSame( 'skipped', $run['status'] );
            $this->assertSame( $trigger->skip, $run['error'] );
            $this->assertNotNull( $run['finished_at'] );
            $this->assertSame( OrderStatusChanged::ID, $run['trigger_id'] );
        }
        $this->assertSame( [], $this->queue->jobs );
    }

    public function test_a_refused_claim_without_a_reason_or_without_a_workflow_records_nothing(): void {
        $trigger         = new FakeTrigger( OrderStatusChanged::ID );
        $trigger->claims = false;
        $dispatcher      = $this->dispatcher_with( [ $trigger ] );
        $dispatcher->collect( $trigger, self::paid( 12 ) );
        $dispatcher->flush();
        $this->assertSame( [], $this->runs->runs );

        $other         = new FakeTrigger( 'other' );
        $other->skip   = 'Skipped.';
        $other->claims = false;
        $dispatcher    = $this->dispatcher_with( [ $other ] );
        $dispatcher->collect( $other, self::paid( 12 ) );
        $dispatcher->flush();
        $this->assertSame( [], $this->runs->runs );
    }

    public function test_a_full_sweep_of_skips_does_not_pause_the_workflow(): void {
        $trigger                = new FakeTrigger( OrderStatusChanged::ID );
        $trigger->claims        = false;
        $trigger->skip          = 'Skipped.';
        $trigger->event_context = [ 'order' => 12 ];
        $dispatcher             = $this->dispatcher_with( [ $trigger ] );
        for ( $i = 0; $i < 200; $i++ ) {
            $dispatcher->collect( $trigger, self::paid( 100 + $i ) );
        }
        $dispatcher->flush();

        $this->assertCount( 200, $this->runs->runs );
        $this->assertSame( [], $this->workflows->deactivated );

        // Under the ceiling, so the next real event still starts a run.
        $this->dispatcher->collect( $this->trigger, self::paid( self::ORDER ) );
        $this->dispatcher->flush();
        $this->assertCount( 201, $this->runs->runs );
        $this->assertSame( 'queued', end( $this->runs->runs )['status'] );
        $this->assertSame( [ [ 201, null ] ], $this->queue->jobs );
        $this->assertSame( [], $this->workflows->deactivated );
    }

    /**
     * A status event for an order.
     *
     * @param int $order_id
     */
    private static function paid( int $order_id ): array {
        return [
            'order_id' => $order_id,
            'from'     => 'pending',
            'to'       => 'processing',
        ];
    }
}
