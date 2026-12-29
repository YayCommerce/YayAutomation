<?php
namespace YayMatik\Tests\Unit\Core\Runtime;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeClock;
use YayMatik\Tests\Support\FakeCondition;
use YayMatik\Tests\Support\FakeContainer;
use YayMatik\Tests\Support\FakeGraphSource;
use YayMatik\Tests\Support\FakeQueue;
use YayMatik\Tests\Support\FakeRunRepository;
use YayMatik\Tests\Support\FakeStep;
use YayMatik\Tests\Support\FakeTrigger;
use YayMatik\Tests\Support\FakeWorkflows;
use YayMatik\Workflow\Actions\AddOrderNote;
use YayMatik\Workflow\Actions\ChangeOrderStatus;
use YayMatik\Workflow\Actions\SetVariable;
use YayMatik\Workflow\Actions\Stop;
use YayMatik\Workflow\Conditions\Criteria;
use YayMatik\Workflow\Core\Data\GoneEntity;
use YayMatik\Workflow\Core\Data\Ref;
use YayMatik\Workflow\Core\Data\RefResolver;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Data\Template;
use YayMatik\Workflow\Core\Data\Type;
use YayMatik\Workflow\Core\Email\DeliveryStatus;
use YayMatik\Workflow\Core\Runtime\Executor;
use YayMatik\Workflow\Core\Steps\Step;
use YayMatik\Workflow\Core\Steps\StepResult;
use YayMatik\Workflow\Core\Storage\RunStepStore;
use YayMatik\Workflow\Extension\Health\Diagnostics;
use YayMatik\Workflow\Extension\Register\Extensions;

require_once dirname( __DIR__, 3 ) . '/Support/woocommerce-stubs.php';

/** The Executor over fakes: cursor, branches, error policy, waits, slices and safe resume. */
final class ExecutorTest extends TestCase {

    private const VERSION = 3;

    /** @var FakeRunRepository */
    private $runs;

    /** @var FakeGraphSource */
    private $graphs;

    /** @var FakeQueue */
    private $queue;

    /** @var FakeClock */
    private $clock;

    /** @var FakeWorkflows Workflow 9, active. */
    private $workflows;

    /** @var Step[] Step type id => step. */
    private $steps = [];

    /** @var object[] Order id => order the resolver finds. */
    private $orders = [];

    protected function setUp(): void {
        $this->runs                    = new FakeRunRepository();
        $this->graphs                  = new FakeGraphSource();
        $this->queue                   = new FakeQueue();
        $this->clock                   = new FakeClock();
        $this->workflows               = new FakeWorkflows();
        $this->workflows->workflows[9] = [
            'id'     => '9',
            'status' => 'active',
            'graph'  => [],
        ];
        $this->steps                   = [
            'act'       => new FakeStep( 'act' ),
            'condition' => new FakeCondition(),
        ];
    }

    /**
     * A graph from a trigger `t` down. Nodes: id => [ block, config ]. Edges: [ source, target, handle? ].
     *
     * @param array $nodes Steps under the trigger.
     * @param array $edges The trigger's included.
     */
    private function graph( array $nodes, array $edges ): void {
        $graph = [
            'nodes' => [
                [
                    'id'   => 't',
                    'kind' => 'trigger',
                    'data' => [
                        'block'  => 'order_created',
                        'config' => [],
                    ],
                ],
            ],
            'edges' => [],
        ];
        foreach ( $nodes as $id => list( $block, $config ) ) {
            $graph['nodes'][] = [
                'id'   => $id,
                'kind' => 'action',
                'data' => [
                    'block'  => $block,
                    'config' => $config,
                ],
            ];
        }
        foreach ( $edges as $edge ) {
            $graph['edges'][] = [
                'source'       => $edge[0],
                'target'       => $edge[1],
                'sourceHandle' => $edge[2] ?? null,
            ];
        }
        $this->graphs->graphs[ self::VERSION ] = $graph;
    }

    /**
     * A claimed run.
     *
     * @param array $scope
     */
    private function new_run( array $scope = [] ): int {
        $id = $this->runs->create_run(
            [
                'workflow_id' => 9,
                'version_id'  => self::VERSION,
                'scope'       => $scope,
            ]
        );
        $this->runs->claim_run( $id, [ 'queued' ] );
        return $id;
    }

    /**
     * Claims and runs a slice, as the Worker does.
     *
     * @param int $id
     */
    private function slice( int $id ): string {
        $this->runs->claim_run( $id, [ 'queued', 'waiting', 'running' ] );
        $executor = new Executor(
            $this->runs,
            $this->graphs,
            $this->queue,
            $this->workflows,
            $this->clock,
            fn( string $block ) => $this->steps[ $block ] ?? null,
            fn() => new RefResolver( [ 'order' => fn( string $order_id ) => $this->orders[ (int) $order_id ] ?? null ] )
        );
        return $executor->run( $this->runs->find_run( $id ) );
    }

    /**
     * Step id => status of the run's rows, in the order they ran.
     *
     * @param int $id
     */
    private function statuses( int $id ): array {
        return array_column( $this->runs->steps( $id ), 'status', 'step_id' );
    }

    /**
     * A saved position outside any loop.
     *
     * @param string[] $queue
     */
    private static function position_at( array $queue ): array {
        return [
            'queue'      => $queue,
            'frames'     => [],
            'iterations' => 0,
        ];
    }

    private function run_of( int $id ): array {
        return $this->runs->find_run( $id );
    }

    public function test_walks_the_steps_in_order_and_saves_the_cursor_after_each(): void {
        $this->graph(
            [
                'a' => [ 'act', [] ],
                'b' => [ 'act', [] ],
            ],
            [ [ 't', 'a' ], [ 'a', 'b' ] ]
        );
        $id = $this->new_run();

        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame(
            [
                'a' => 'completed',
                'b' => 'completed',
            ],
            $this->statuses( $id )
        );
        $run = $this->run_of( $id );
        $this->assertSame( self::position_at( [] ), $run['position'] );
        $this->assertSame( [ 'to' => 'a@x.com' ], $run['scope']['steps']['b'] );
        $this->assertNotNull( $run['finished_at'] );
        // One save per step, then the final one.
        $this->assertSame( 3, $this->runs->saves );
    }

    public function test_a_mail_status_reported_while_the_step_runs_is_kept_in_its_output(): void {
        $marks               = [];
        $this->steps['mail'] = new FakeStep(
            'mail',
            function ( Scope $scope ) use ( &$marks ): StepResult {
                $marks[] = $scope->step_key();
                DeliveryStatus::on_sent( [ 'headers' => "Content-Type: text/html\r\n" . DeliveryStatus::header( $scope->step_key() ) ] );
                return StepResult::ok( [ 'to' => 'a@x.com' ] );
            }
        );
        $this->steps['down'] = new FakeStep(
            'down',
            function ( Scope $scope ): StepResult {
                DeliveryStatus::on_failed( new \WP_Error( 'wp_mail_failed', 'SMTP connect() failed.', [ 'headers' => [ DeliveryStatus::HEADER . ': ' . $scope->step_key() ] ] ) );
                return StepResult::failed( 'Couldn’t send the email.' );
            },
            Step::ON_ERROR_CONTINUE
        );
        $this->graph(
            [
                'a' => [ 'mail', [] ],
                'b' => [ 'down', [] ],
                'c' => [ 'act', [] ],
            ],
            [ [ 't', 'a' ], [ 'a', 'b' ], [ 'b', 'c' ] ]
        );
        $id = $this->new_run();

        $this->slice( $id );

        $rows = array_column( $this->runs->steps( $id ), null, 'step_id' );
        $this->assertSame( [ $rows['a']['id'] . '.' . strtotime( '2026-10-12 10:00:00 UTC' ) ], $marks, 'the mark is the run-step row and its run’s start' );
        $this->assertSame( 'a@x.com', $rows['a']['output']['to'] );
        $this->assertSame( 'sent', $rows['a']['output']['delivery']['status'] );
        $this->assertSame(
            [ 'failed', 'SMTP connect() failed.' ],
            [ $rows['b']['output']['delivery']['status'], $rows['b']['output']['delivery']['reason'] ],
            'a failed step keeps its delivery'
        );
        $this->assertSame( [ 'to' => 'a@x.com' ], $rows['c']['output'], 'only the step that sent' );
        $this->assertArrayNotHasKey( 'delivery', $this->run_of( $id )['scope']['steps']['a'], 'not a value for later steps' );
    }

    public function test_a_finished_rows_delivery_stays_out_of_the_scope_on_resume(): void {
        $this->graph( [ 'a' => [ 'act', [] ] ], [ [ 't', 'a' ] ] );
        $id  = $this->new_run();
        $row = $this->runs->start_step( $id, 'a', 0, [] );
        $this->runs->finish_step(
            $row,
            'completed',
            [
                'to'       => 'a@x.com',
                'delivery' => [
                    'status' => 'sent',
                    'at'     => '2026-10-12T10:00:00+00:00',
                ],
            ]
        );

        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame( [ 'to' => 'a@x.com' ], $this->run_of( $id )['scope']['steps']['a'] );
    }

    public function test_condition_follows_then_on_yes_and_otherwise_on_no(): void {
        foreach ( [ [ true, 'yes_step' ], [ false, 'no_step' ] ] as list( $yes, $expected ) ) {
            $this->setUp();
            $this->graph(
                [
                    'c'        => [ 'condition', [ 'yes' => $yes ] ],
                    'yes_step' => [ 'act', [] ],
                    'no_step'  => [ 'act', [] ],
                ],
                [ [ 't', 'c' ], [ 'c', 'yes_step', 'then' ], [ 'c', 'no_step', 'otherwise' ] ]
            );
            $id = $this->new_run();

            $this->assertSame( 'completed', $this->slice( $id ) );
            $this->assertSame( [ 'c', $expected ], array_keys( $this->statuses( $id ) ) );
            $this->assertSame( [ 'result' => $yes ? 'yes' : 'no' ], $this->runs->steps( $id )[0]['output'] );
        }
    }

    public function test_failed_step_with_stop_fails_the_run_and_later_steps_dont_run(): void {
        $this->steps['boom'] = new FakeStep( 'boom', fn() => StepResult::failed( 'Mail server down.' ) );
        $this->graph(
            [
                'a' => [ 'boom', [] ],
                'b' => [ 'act', [] ],
            ],
            [ [ 't', 'a' ], [ 'a', 'b' ] ]
        );
        $id = $this->new_run();

        $this->assertSame( 'failed', $this->slice( $id ) );
        $this->assertSame( [ 'a' => 'failed' ], $this->statuses( $id ) );
        $this->assertSame( 'Mail server down.', $this->run_of( $id )['error'] );
        $this->assertSame( 'Mail server down.', $this->runs->steps( $id )[0]['error'] );
        $this->assertSame( 0, $this->steps['act']->runs );
    }

    public function test_a_steps_detail_is_kept_for_run_history_but_not_handed_on(): void {
        $this->steps['call'] = new FakeStep( 'call', fn() => StepResult::ok( [ 'to' => 'a@x.com' ] )->with_detail( [ 'line' => 'POST x → 200' ] ) );
        $this->steps['down'] = new FakeStep( 'down', fn() => StepResult::failed( 'POST x → 404' )->with_detail( [ 'line' => 'POST x → 404' ] ), Step::ON_ERROR_CONTINUE );
        $this->graph(
            [
                'a' => [ 'call', [] ],
                'b' => [ 'down', [] ],
            ],
            [ [ 't', 'a' ], [ 'a', 'b' ] ]
        );
        $id = $this->new_run();
        $this->slice( $id );
        $rows = array_column( $this->runs->steps( $id ), null, 'step_id' );

        $this->assertSame( [ 'line' => 'POST x → 200' ], $rows['a']['output'][ RunStepStore::DETAIL ] );
        $this->assertSame( [ 'line' => 'POST x → 404' ], $rows['b']['output'][ RunStepStore::DETAIL ] );
        $this->assertSame( [ 'to' => 'a@x.com' ], $this->run_of( $id )['scope']['steps']['a'] );
    }

    public function test_failed_step_with_continue_goes_on(): void {
        $this->steps['boom'] = new FakeStep( 'boom', fn() => StepResult::failed( 'Mail server down.' ), Step::ON_ERROR_CONTINUE );
        $this->graph(
            [
                'a' => [ 'boom', [] ],
                'b' => [ 'act', [] ],
            ],
            [ [ 't', 'a' ], [ 'a', 'b' ] ]
        );
        $id = $this->new_run();

        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame(
            [
                'a' => 'failed',
                'b' => 'completed',
            ],
            $this->statuses( $id )
        );
        $this->assertNull( $this->run_of( $id )['error'] );
    }

    public function test_a_throwing_step_fails_itself(): void {
        $this->steps['boom'] = new FakeStep(
            'boom',
            function () {
                throw new \RuntimeException( esc_html( "Table 'x' doesn't exist." ) );
            }
        );
        $this->graph( [ 'a' => [ 'boom', [] ] ], [ [ 't', 'a' ] ] );
        $id = $this->new_run();

        $this->assertSame( 'failed', $this->slice( $id ) );
        $this->assertSame( "Table 'x' doesn't exist.", $this->run_of( $id )['error'], 'stored as plain text, not escaped' );
    }

    public function test_a_tag_read_while_the_tag_tables_are_installed_fails_the_step(): void {
        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '12' ];
        $this->steps['read']              = new FakeStep(
            'read',
            function () {
                ( ( new \YayMatik\Workflow\DataItems\OrderData() )->fields()['tags']['value'] )( new \WC_Order( [ 'id' => 5 ] ) );
                return StepResult::ok();
            }
        );
        $this->graph( [ 'a' => [ 'read', [] ] ], [ [ 't', 'a' ] ] );
        $id = $this->new_run();

        $this->assertSame( 'failed', $this->slice( $id ), 'never read as "no tags", which "has none of" would match' );
        $this->assertStringContainsString( 'Tags are being set up', (string) $this->run_of( $id )['error'] );
        $GLOBALS['yaymatik_test_options'] = [];
    }

    public function test_a_gone_account_says_the_customer_was_deleted_and_other_customers_keep_their_text(): void {
        $this->assertSame( 'The customer was deleted.', Executor::gone_message( new GoneEntity( new Ref( 'customer', 'user:5' ) ) ) );
        $this->assertSame( 'Customer no longer exists.', Executor::gone_message( new GoneEntity( new Ref( 'customer', 'order:5' ) ) ) );
        $this->assertSame( 'Customer no longer exists.', Executor::gone_message( new GoneEntity( new Ref( 'customer', 'cart:5' ) ) ) );
    }

    public function test_gone_entity_skips_the_step_and_the_run_goes_on(): void {
        $this->steps['note'] = new FakeStep(
            'note',
            function ( Scope $scope ) {
                $scope->entity( 'order' );
                return StepResult::ok();
            }
        );
        $this->graph(
            [
                'a' => [ 'note', [] ],
                'b' => [ 'act', [] ],
            ],
            [ [ 't', 'a' ], [ 'a', 'b' ] ]
        );
        $id = $this->new_run( ( new Scope( [ 'trigger' => [ 'order' => new Ref( 'order', 99 ) ] ], null, [] ) )->to_array() );

        $this->assertSame( 'completed', $this->slice( $id ) );
        $rows = $this->runs->steps( $id );
        $this->assertSame( 'skipped', $rows[0]['status'] );
        $this->assertSame( 'Order no longer exists.', $rows[0]['error'] );
        $this->assertSame( 'completed', $rows[1]['status'] );
    }

    public function test_an_order_deleted_while_the_run_waits_skips_core_and_extension_steps(): void {
        $GLOBALS['yaymatik_test_options'] = [];
        $this->orders                     = [ 12 => new \stdClass() ];
        $until                            = $this->clock->now + 3600;
        $this->steps['wait']              = new FakeStep( 'wait', fn() => StepResult::wait( $until ) );
        $this->steps['note']              = new FakeStep(
            'note',
            function ( Scope $scope ) {
                $scope->entity( 'order' );
                return StepResult::ok();
            }
        );
        $this->steps['acme']              = Extensions::collect(
            [],
            function ( $registrar ) {
                $registrar->module(
                    [
                        'id'    => 'acme',
                        'label' => 'Acme',
                    ]
                )->action(
                    'acme_act',
                    [
                        'label'       => 'Act',
                        'description' => 'Reads the order.',
                        'handle'      => fn( array $config, $step ) => $step->order() ? $step->done() : $step->fail( 'No order.' ),
                    ]
                );
            }
        )[0]->actions()[0];
        $this->graph(
            [
                'w' => [ 'wait', [] ],
                'a' => [ 'acme', [] ],
                'n' => [ 'note', [] ],
            ],
            [ [ 't', 'w' ], [ 'w', 'a' ], [ 'a', 'n' ] ]
        );
        $id = $this->new_run( ( new Scope( [ 'trigger' => [ 'order' => new Ref( 'order', 12 ) ] ], null, [] ) )->to_array() );

        $this->assertSame( 'waiting', $this->slice( $id ) );
        $this->orders     = [];
        $this->runs->now  = '2026-10-12 11:00:00';
        $this->clock->now = $until;

        $this->assertSame( 'completed', $this->slice( $id ) );
        $rows = array_column( $this->runs->steps( $id ), null, 'step_id' );
        $this->assertSame( [ 'skipped', 'Order no longer exists.' ], [ $rows['a']['status'], $rows['a']['error'] ] );
        $this->assertSame( [ 'skipped', 'Order no longer exists.' ], [ $rows['n']['status'], $rows['n']['error'] ] );
        $this->assertSame( [], Diagnostics::recent( 24 ), 'a deleted order is not the extension\'s error' );
    }

    public function test_a_step_of_a_plugin_that_is_off_is_skipped_and_the_run_goes_on(): void {
        $GLOBALS['yaymatik_test_options'][ \YayMatik\Workflow\Extension\Health\StepIndex::OPTION ] = [
            'fingerprint' => 'x',
            'steps'       => [
                'acme_add_points' => [
                    'module'  => 'acme',
                    'plugin'  => 'Acme Rewards',
                    'kind'    => 'action',
                    'label'   => 'Add reward points',
                    'outputs' => [],
                ],
            ],
        ];
        $index = new \ReflectionProperty( \YayMatik\Workflow\Extension\Health\StepIndex::class, 'stored' );
        $index->setAccessible( true );
        $index->setValue( null, null );
        $this->graph(
            [
                'a' => [ 'acme_add_points', [] ],
                'b' => [ 'act', [] ],
                'c' => [ 'gone_step', [] ],
            ],
            [ [ 't', 'a' ], [ 'a', 'b' ], [ 'b', 'c' ] ]
        );
        $id = $this->new_run();

        try {
            $this->slice( $id );
        } finally {
            $index->setValue( null, null );
            unset( $GLOBALS['yaymatik_test_options'][ \YayMatik\Workflow\Extension\Health\StepIndex::OPTION ] );
        }
        $rows = array_column( $this->runs->steps( $id ), null, 'step_id' );
        $this->assertSame( [ 'skipped', 'Acme Rewards isn’t active.' ], [ $rows['a']['status'], $rows['a']['error'] ] );
        $this->assertSame( 'completed', $rows['b']['status'] );
        $this->assertSame( [ 'failed', 'Step type "gone_step" is not available.' ], [ $rows['c']['status'], $rows['c']['error'] ], 'not in the index: as before' );
    }

    public function test_skipped_condition_ends_its_path(): void {
        $this->steps['condition'] = new class() extends \YayMatik\Workflow\Core\Steps\Condition {
            public function id(): string {
                return 'condition';
            }
            public function label(): string {
                return '';
            }
            public function description(): string {
                return '';
            }
            public function icon(): string {
                return '';
            }
            public function fields(): array {
                return [];
            }
            public function summary(): string {
                return '';
            }
            public function evaluate( Scope $scope, array $config ): bool {
                return true;
            }
            public function run( Scope $scope, array $config ): StepResult {
                return StepResult::skipped( 'Order no longer exists.' );
            }
        };
        $this->graph(
            [
                'c' => [ 'condition', [] ],
                'a' => [ 'act', [] ],
            ],
            [ [ 't', 'c' ], [ 'c', 'a', 'then' ] ]
        );
        $id = $this->new_run();

        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame( [ 'c' => 'skipped' ], $this->statuses( $id ) );
    }

    public function test_a_container_that_fails_and_goes_on_skips_its_body(): void {
        $this->steps['loop'] = new FakeContainer();
        $this->graph(
            [
                'loop'  => [ 'loop', [ 'invalid' => true ] ],
                'inner' => [ 'act', [] ],
                'after' => [ 'act', [] ],
            ],
            [ [ 't', 'loop' ], [ 'loop', 'inner', 'body' ], [ 'loop', 'after', 'done' ] ]
        );
        $id = $this->new_run();

        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame(
            [
                'loop'  => 'failed',
                'after' => 'completed',
            ],
            $this->statuses( $id )
        );
        $this->assertSame( [], $this->steps['loop']->calls );
    }

    public function test_a_path_the_step_doesnt_have_fails_it(): void {
        $this->steps['odd']       = new FakeStep( 'odd', fn() => StepResult::ok( [], 'then' ) );
        $this->steps['condition'] = new class() extends \YayMatik\Workflow\Core\Steps\Condition {
            public function id(): string {
                return 'condition';
            }
            public function label(): string {
                return '';
            }
            public function description(): string {
                return '';
            }
            public function icon(): string {
                return '';
            }
            public function fields(): array {
                return [];
            }
            public function summary(): string {
                return '';
            }
            public function evaluate( Scope $scope, array $config ): bool {
                return true;
            }
            public function run( Scope $scope, array $config ): StepResult {
                return empty( $config['wait'] ) ? StepResult::ok( [ 'result' => 'yes' ] ) : StepResult::wait( time() + 60 );
            }
        };
        $cases                    = [
            [ 'odd', [], 'The step chose a path it doesn’t have: "then".' ],
            [ 'condition', [], 'The step didn’t choose a path.' ],
            [ 'condition', [ 'wait' => true ], 'The step didn’t choose a path.' ],
        ];
        foreach ( $cases as list( $block, $config, $error ) ) {
            $this->graph(
                [
                    's' => [ $block, $config ],
                    'a' => [ 'act', [] ],
                ],
                [ [ 't', 's' ], [ 's', 'a', 'odd' === $block ? null : 'then' ] ]
            );
            $id = $this->new_run();

            $this->assertSame( 'failed', $this->slice( $id ) );
            $this->assertSame( $error, $this->run_of( $id )['error'] );
            $this->assertSame( 0, $this->steps['act']->runs );
        }
    }

    /**
     * `<step id>@<iteration>` => status of the run's rows, in the order they were written.
     *
     * @param int $id
     */
    private function rows( int $id ): array {
        $rows = [];
        foreach ( $this->runs->steps( $id ) as $row ) {
            $rows[ $row['step_id'] . '@' . $row['iteration'] ] = $row['status'];
        }
        return $rows;
    }

    /** Trigger → loop (fake container, 2 items); its body a → w → b; after it, c. `w` is a 1-hour wait. */
    private function looped_with_a_wait(): void {
        $this->steps['loop'] = new FakeContainer();
        $this->steps['wait'] = new FakeStep( 'wait', fn() => StepResult::wait( $this->clock->now + 3600 ) );
        $this->graph(
            [
                'loop' => [ 'loop', [ 'items' => 2 ] ],
                'a'    => [ 'act', [] ],
                'w'    => [ 'wait', [] ],
                'b'    => [ 'act', [] ],
                'c'    => [ 'act', [] ],
            ],
            [ [ 't', 'loop' ], [ 'loop', 'a', 'body' ], [ 'a', 'w' ], [ 'w', 'b' ], [ 'loop', 'c', 'done' ] ]
        );
    }

    /**
     * The wait's time is up.
     *
     * @param int $id
     */
    private function wake( int $id ): void {
        $this->clock->now = strtotime( $this->run_of( $id )['wait_until'] . ' UTC' );
        $this->runs->now  = $this->run_of( $id )['wait_until'];
    }

    public function test_a_container_runs_its_body_once_per_item_with_a_row_each_then_goes_on(): void {
        $this->steps['loop'] = new FakeContainer();
        $this->graph(
            [
                'loop' => [ 'loop', [ 'items' => 3 ] ],
                'a'    => [ 'act', [] ],
                'b'    => [ 'act', [] ],
                'c'    => [ 'act', [] ],
            ],
            [ [ 't', 'loop' ], [ 'loop', 'a', 'body' ], [ 'a', 'b' ], [ 'loop', 'c', 'done' ] ]
        );
        $id = $this->new_run();

        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame(
            [
                'loop@0' => 'completed',
                'a@1'    => 'completed',
                'b@1'    => 'completed',
                'a@2'    => 'completed',
                'b@2'    => 'completed',
                'a@3'    => 'completed',
                'b@3'    => 'completed',
                'c@0'    => 'completed',
            ],
            $this->rows( $id )
        );
        $this->assertSame( [ null, [ 'index' => 0 ], [ 'index' => 1 ], [ 'index' => 2 ] ], $this->steps['loop']->calls );
        $this->assertSame(
            [
                'queue'      => [],
                'frames'     => [],
                'iterations' => 3,
            ],
            $this->run_of( $id )['position']
        );
        $keys = array_map( fn( $row ) => $row['id'] . '.' . strtotime( '2026-10-12 10:00:00 UTC' ), $this->runs->steps( $id ) );
        $this->assertSame( $keys, array_unique( $keys ), 'one step key per row' );
    }

    public function test_a_container_that_ends_after_its_last_item_stores_its_one_exit_or_none_when_it_has_several(): void {
        $this->steps['loop'] = new FakeContainer();
        $this->graph(
            [
                'loop' => [ 'loop', [ 'items' => 2 ] ],
                'a'    => [ 'act', [] ],
                'c'    => [ 'act', [] ],
            ],
            [ [ 't', 'loop' ], [ 'loop', 'a', 'body' ], [ 'loop', 'c', 'done' ] ]
        );
        $one = $this->new_run();
        $this->assertSame( 'completed', $this->slice( $one ) );
        $this->assertSame( 'done', $this->runs->steps( $one )[0]['handle'], 'its one way on, as an empty list stores it' );

        $this->graph(
            [
                'loop' => [
                    'loop',
                    [
                        'items' => 2,
                        'exits' => [ 'done', 'also' ],
                    ],
                ],
                'a'    => [ 'act', [] ],
                'c'    => [ 'act', [] ],
                'd'    => [ 'act', [] ],
            ],
            [ [ 't', 'loop' ], [ 'loop', 'a', 'body' ], [ 'loop', 'c', 'done' ], [ 'loop', 'd', 'also' ] ]
        );
        $several = $this->new_run();
        $this->assertSame( 'completed', $this->slice( $several ) );
        $this->assertNull( $this->runs->steps( $several )[0]['handle'], 'no one path to name' );
        $this->assertSame( [ 'c@0', 'd@0' ], array_slice( array_keys( $this->rows( $several ) ), -2 ), 'both exits go on' );
    }

    public function test_a_container_without_items_goes_straight_on(): void {
        $this->steps['loop'] = new FakeContainer();
        $this->graph(
            [
                'loop' => [ 'loop', [ 'items' => 0 ] ],
                'a'    => [ 'act', [] ],
                'c'    => [ 'act', [] ],
            ],
            [ [ 't', 'loop' ], [ 'loop', 'a', 'body' ], [ 'loop', 'c', 'done' ] ]
        );
        $id = $this->new_run();

        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame(
            [
                'loop@0' => 'completed',
                'c@0'    => 'completed',
            ],
            $this->rows( $id )
        );
    }

    public function test_a_wait_in_a_body_saves_the_frame_and_resumes_in_the_same_item(): void {
        $this->looped_with_a_wait();
        $id = $this->new_run();

        $this->assertSame( 'waiting', $this->slice( $id ) );
        $this->assertSame(
            [
                'queue'      => [ 'w' ],
                'frames'     => [
                    [
                        'step'      => 'loop',
                        'iteration' => 1,
                        'index'     => 1,
                        'state'     => [ 'index' => 0 ],
                        'after'     => [],
                    ],
                ],
                'iterations' => 1,
            ],
            $this->run_of( $id )['position']
        );
        $this->assertSame(
            [
                'loop@0' => 'running',
                'a@1'    => 'completed',
                'w@1'    => 'waiting',
            ],
            $this->rows( $id )
        );

        $this->wake( $id );
        $this->assertSame( 'waiting', $this->slice( $id ), 'item 2 waits too' );
        $this->assertSame( [ 'index' => 1 ], $this->run_of( $id )['position']['frames'][0]['state'] );

        $this->wake( $id );
        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame(
            [
                'loop@0' => 'completed',
                'a@1'    => 'completed',
                'w@1'    => 'completed',
                'b@1'    => 'completed',
                'a@2'    => 'completed',
                'w@2'    => 'completed',
                'b@2'    => 'completed',
                'c@0'    => 'completed',
            ],
            $this->rows( $id )
        );
        $this->assertSame( 2, $this->steps['wait']->runs, 'each item waited once' );
    }

    public function test_a_slice_that_ends_inside_a_body_resumes_at_the_same_item(): void {
        $this->steps['loop'] = new FakeContainer();
        $this->graph(
            [
                'loop' => [ 'loop', [ 'items' => 2 ] ],
                'a'    => [ 'act', [] ],
                'b'    => [ 'act', [] ],
            ],
            [ [ 't', 'loop' ], [ 'loop', 'a', 'body' ], [ 'a', 'b' ] ]
        );
        $id                   = $this->new_run();
        $this->clock->elapsed = Executor::SLICE_SECONDS;

        // Entering the loop takes the first slice's budget; `a` of item 1 is next.
        $this->assertSame( 'queued', $this->slice( $id ) );
        $this->assertSame( [ 'a' ], $this->run_of( $id )['position']['queue'] );
        $this->assertSame( 1, $this->run_of( $id )['position']['frames'][0]['iteration'] );

        $this->clock->elapsed = 0;
        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame( [ 'loop@0', 'a@1', 'b@1', 'a@2', 'b@2' ], array_keys( $this->rows( $id ) ) );
    }

    public function test_cancelling_a_run_that_waits_in_a_body_closes_its_rows(): void {
        $this->looped_with_a_wait();
        $id = $this->new_run();
        $this->assertSame( 'waiting', $this->slice( $id ) );

        $this->workflows->workflows[9]['status'] = 'inactive';
        $this->wake( $id );
        $this->assertSame( 'cancelled', $this->slice( $id ) );
        $this->assertSame(
            [
                'loop@0' => 'cancelled',
                'a@1'    => 'completed',
                'w@1'    => 'cancelled',
            ],
            $this->rows( $id )
        );
    }

    public function test_a_container_that_fails_between_items_ends_its_loop_by_its_error_policy(): void {
        $this->steps['loop'] = new FakeContainer();
        $this->graph(
            [
                'loop' => [
                    'loop',
                    [
                        'items' => 3,
                        'fail'  => true,
                    ],
                ],
                'a'    => [ 'act', [] ],
                'c'    => [ 'act', [] ],
            ],
            [ [ 't', 'loop' ], [ 'loop', 'a', 'body' ], [ 'loop', 'c', 'done' ] ]
        );
        $id = $this->new_run();

        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame(
            [
                'loop@0' => 'failed',
                'a@1'    => 'completed',
                'c@0'    => 'completed',
            ],
            $this->rows( $id )
        );
        $this->assertSame( 'Page 2 failed.', $this->runs->steps( $id )[0]['error'] );
    }

    public function test_a_run_that_fails_in_a_body_closes_its_container_row(): void {
        $this->steps['loop'] = new FakeContainer();
        $this->steps['boom'] = new FakeStep( 'boom', fn() => StepResult::failed( 'Mail server down.' ) );
        $this->graph(
            [
                'loop' => [ 'loop', [ 'items' => 2 ] ],
                'a'    => [ 'boom', [] ],
            ],
            [ [ 't', 'loop' ], [ 'loop', 'a', 'body' ] ]
        );
        $id = $this->new_run();

        $this->assertSame( 'failed', $this->slice( $id ) );
        $this->assertSame(
            [
                'loop@0' => 'failed',
                'a@1'    => 'failed',
            ],
            $this->rows( $id )
        );
        $this->assertSame( 'Mail server down.', $this->runs->steps( $id )[0]['error'] );
    }

    public function test_a_container_whose_plugin_turns_off_mid_loop_is_skipped_and_its_saved_exits_go_on(): void {
        $this->looped_with_a_wait();
        $id = $this->new_run();
        $this->assertSame( 'waiting', $this->slice( $id ) );

        $GLOBALS['yaymatik_test_options'][ \YayMatik\Workflow\Extension\Health\StepIndex::OPTION ] = [
            'fingerprint' => 'x',
            'steps'       => [
                'loop' => [
                    'module'  => 'acme',
                    'plugin'  => 'Acme Loops',
                    'kind'    => 'action',
                    'label'   => 'Loop',
                    'outputs' => [],
                ],
            ],
        ];
        $index = new \ReflectionProperty( \YayMatik\Workflow\Extension\Health\StepIndex::class, 'stored' );
        $index->setAccessible( true );
        $index->setValue( null, null );
        unset( $this->steps['loop'] );
        $this->wake( $id );
        try {
            $this->assertSame( 'completed', $this->slice( $id ) );
        } finally {
            $index->setValue( null, null );
            unset( $GLOBALS['yaymatik_test_options'][ \YayMatik\Workflow\Extension\Health\StepIndex::OPTION ] );
        }
        $this->assertSame(
            [
                'loop@0' => 'skipped',
                'a@1'    => 'completed',
                'w@1'    => 'completed',
                'b@1'    => 'completed',
                'c@0'    => 'completed',
            ],
            $this->rows( $id )
        );
        $this->assertSame( 'Acme Loops isn’t active.', $this->runs->steps( $id )[0]['error'] );
    }

    public function test_the_latest_row_of_a_step_decides_when_rows_repeat(): void {
        $this->graph(
            [
                'a' => [ 'act', [] ],
                'b' => [ 'act', [] ],
            ],
            [ [ 't', 'a' ], [ 'a', 'b' ] ]
        );
        $id = $this->new_run();
        foreach ( [ 'old@x.com', 'new@x.com' ] as $to ) {
            $this->runs->finish_step( $this->runs->start_step( $id, 'a', 0, [] ), 'completed', [ 'to' => $to ] );
        }

        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame( [ 'to' => 'new@x.com' ], $this->run_of( $id )['scope']['steps']['a'] );
        $this->assertSame( 1, $this->steps['act']->runs, 'only b ran' );
    }

    public function test_a_run_waiting_since_1_0_resumes_and_crosses_a_condition(): void {
        $this->steps['wait'] = new FakeStep( 'wait', fn() => StepResult::wait( $this->clock->now + 3600 ) );
        $this->graph(
            [
                'w'   => [ 'wait', [] ],
                'c'   => [ 'condition', [ 'yes' => true ] ],
                'yes' => [ 'act', [] ],
                'no'  => [ 'act', [] ],
            ],
            [ [ 't', 'w' ], [ 'w', 'c' ], [ 'c', 'yes', 'then' ], [ 'c', 'no', 'otherwise' ] ]
        );
        $id = $this->new_run();
        // As 1.0 left it: the run waiting, its position only a queue, the Wait's row at iteration 0 with no handle.
        $row                                   = $this->runs->start_step( $id, 'w', 0, [] );
        $this->runs->steps[ $row ]['status']   = 'waiting';
        $this->runs->runs[ $id ]['status']     = 'waiting';
        $this->runs->runs[ $id ]['position']   = [ 'queue' => [ 'w' ] ];
        $this->runs->runs[ $id ]['wait_until'] = '2026-10-12 11:00:00';
        $this->runs->now                       = '2026-10-12 11:00:00';
        $this->clock->now                      = strtotime( '2026-10-12 11:00:00 UTC' );

        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame(
            [
                'w@0'   => 'completed',
                'c@0'   => 'completed',
                'yes@0' => 'completed',
            ],
            $this->rows( $id )
        );
        $this->assertSame( 0, $this->steps['wait']->runs, 'the wait is not run again' );
        $this->assertSame( 'then', $this->runs->steps[2]['handle'], 'the condition\'s row keeps its path' );
        $this->assertSame( self::position_at( [] ), $this->run_of( $id )['position'] );
    }

    public function test_invalid_or_unknown_step_fails(): void {
        $this->graph( [ 'a' => [ 'act', [ 'invalid' => true ] ] ], [ [ 't', 'a' ] ] );
        $id = $this->new_run();

        $this->assertSame( 'failed', $this->slice( $id ) );
        $this->assertSame( 'Invalid settings: Fake needs a recipient.', $this->run_of( $id )['error'] );
        $this->assertSame( 0, $this->steps['act']->runs );

        $this->setUp();
        $this->graph( [ 'a' => [ 'gone_pro_step', [] ] ], [ [ 't', 'a' ] ] );
        $id = $this->new_run();

        $this->assertSame( 'failed', $this->slice( $id ) );
        $this->assertSame( 'Step type "gone_pro_step" is not available.', $this->run_of( $id )['error'] );
        $this->assertSame( [ 'a' => 'failed' ], $this->statuses( $id ) );
    }

    public function test_input_is_the_unrendered_config_and_output_the_declared_outputs_only(): void {
        $this->steps['act'] = new FakeStep(
            'act',
            fn() => StepResult::ok(
                [
                    'to'   => 'a@x.com',
                    'body' => '<p>Hi Ann</p>',
                ]
            )
        );
        $this->graph( [ 'a' => [ 'act', [ 'message' => 'Hi {{ customer.first_name }}' ] ] ], [ [ 't', 'a' ] ] );
        $id = $this->new_run();

        $this->slice( $id );
        $row = $this->runs->steps( $id )[0];
        $this->assertSame( [ 'message' => 'Hi {{ customer.first_name }}' ], $row['input'] );
        $this->assertSame( [ 'to' => 'a@x.com' ], $row['output'] );
        $this->assertSame( [ 'to' => 'a@x.com' ], $this->run_of( $id )['scope']['steps']['a'] );
    }

    public function test_later_steps_read_earlier_outputs(): void {
        $seen                = null;
        $this->steps['read'] = new FakeStep(
            'read',
            function ( Scope $scope ) use ( &$seen ) {
                $seen = $scope->get( 'steps.a.to' );
                return StepResult::ok();
            }
        );
        $this->graph(
            [
                'a' => [ 'act', [] ],
                'b' => [ 'read', [] ],
            ],
            [ [ 't', 'a' ], [ 'a', 'b' ] ]
        );
        $this->slice( $this->new_run() );

        $this->assertSame( 'a@x.com', $seen );
    }

    /**
     * A scope after step `a` gave these outputs.
     *
     * @param Step  $step
     * @param array $outputs
     */
    private static function scope_after( Step $step, array $outputs ): Scope {
        $scope = new Scope();
        $scope->set_output_display( Executor::output_display( [ 'a' => [ 'data' => [ 'block' => 'step' ] ] ], fn() => $step ) );
        $scope->set_step_outputs( 'a', $outputs );
        return $scope;
    }

    public function test_an_enum_output_prints_its_options_label(): void {
        $options = [
            'gold' => 'Gold <b> & more',
            3      => 'Silver',
        ];
        $enum    = fn( array $more ) => $more + [
            'label' => 'Role',
            'type'  => Type::enum(),
        ];
        $step    = $this->createMock( Step::class );
        $step->method( 'outputs' )->willReturn(
            [
                'role'  => $enum( [ 'options' => $options ] ),
                'late'  => $enum( [ 'options' => fn() => $options ] ),
                'gone'  => $enum( [ 'options' => $options ] ),
                'empty' => $enum( [ 'options' => $options ] ),
                'many'  => $enum( [ 'options' => $options ] ),
                'plain' => $enum( [] ),
                'own'   => $enum(
                    [
                        'options' => $options,
                        'display' => fn( array $outputs ) => 'Own ' . $outputs['own'],
                    ]
                ),
            ]
        );
        $scope = self::scope_after(
            $step,
            [
                'role'  => 'gold',
                'late'  => 3,
                'gone'  => 'a<b',
                'many'  => [ 'gold', 'x' ],
                'plain' => 'gold',
                'own'   => 'gold',
            ]
        );
        $text  = '{{ steps.a.role }}|{{ steps.a.late }}|{{ steps.a.gone }}|{{ steps.a.empty }}|{{ steps.a.many }}|{{ steps.a.plain }}|{{ steps.a.own }}';

        $this->assertSame( 'Gold <b> & more|Silver|a<b||gold, x|gold|Own gold', ( new Template() )->render( $text, $scope ) );
        $this->assertSame( 'Gold &lt;b&gt; &amp; more|Silver|a&lt;b||gold, x|gold|Own gold', ( new Template() )->render_html( $text, $scope ) );
        $this->assertSame( 'gold', $scope->get( 'steps.a.role' ), 'the typed value stays the key' );
    }

    public function test_a_money_output_prints_as_a_price_unless_it_has_its_own_display(): void {
        require_once dirname( __DIR__, 3 ) . '/Support/woocommerce-stubs.php';
        $money = fn( array $more ) => $more + [
            'label' => 'Discount',
            'type'  => Type::money(),
        ];
        $step  = $this->createMock( Step::class );
        $step->method( 'outputs' )->willReturn(
            [
                'off'  => $money( [] ),
                'own'  => $money( [ 'display' => fn( array $outputs ) => 'about ' . $outputs['own'] ] ),
                'text' => $money( [] ),
            ]
        );
        $scope = self::scope_after(
            $step,
            [
                'off'  => 5,
                'own'  => 5,
                'text' => 'n/a',
            ]
        );

        $this->assertSame( '$5.00|about 5|n/a', ( new Template() )->render( '{{ steps.a.off }}|{{ steps.a.own }}|{{ steps.a.text }}', $scope ) );
        $this->assertSame( 5, $scope->get( 'steps.a.off' ) );
    }

    public function test_core_enum_outputs_print_their_label(): void {
        $this->assertSame( 'Note to customer', self::scope_after( new AddOrderNote(), [ 'type' => 'customer' ] )->text( 'steps.a.type', false ) );
        $this->assertSame( 'Yes', self::scope_after( new Criteria(), [ 'result' => 'yes' ] )->text( 'steps.a.result', false ) );
        $scope = self::scope_after(
            new ChangeOrderStatus(),
            [
                'from' => 'processing',
                'to'   => 'completed',
            ]
        );
        $this->assertSame( 'Processing, Completed', $scope->text( 'steps.a.from', false ) . ', ' . $scope->text( 'steps.a.to', false ) );
    }

    public function test_a_step_knows_its_run_and_node(): void {
        $seen                = [];
        $this->steps['read'] = new FakeStep(
            'read',
            function ( Scope $scope ) use ( &$seen ) {
                $seen[] = [ $scope->get( 'run.id' ), $scope->get( 'run.step' ) ];
                return StepResult::ok();
            }
        );
        $this->graph(
            [
                'a' => [ 'read', [] ],
                'b' => [ 'read', [] ],
            ],
            [ [ 't', 'a' ], [ 'a', 'b' ] ]
        );
        $id = $this->new_run();
        $this->slice( $id );

        $this->assertSame( [ [ $id, 'a' ], [ $id, 'b' ] ], $seen );
    }

    public function test_wait_pauses_the_run_and_resumes_at_the_next_step(): void {
        $until               = $this->clock->now + 3600;
        $this->steps['wait'] = new FakeStep( 'wait', fn() => StepResult::wait( $until ) );
        $this->graph(
            [
                'w' => [ 'wait', [] ],
                'b' => [ 'act', [] ],
            ],
            [ [ 't', 'w' ], [ 'w', 'b' ] ]
        );
        $id = $this->new_run();

        $this->assertSame( 'waiting', $this->slice( $id ) );
        $run = $this->run_of( $id );
        $this->assertSame( '2026-10-12 11:00:00', $run['wait_until'] );
        $this->assertSame( self::position_at( [ 'w' ] ), $run['position'] );
        $this->assertSame( [ [ $id, $until ] ], $this->queue->jobs );
        $this->assertSame( [ 'w' => 'waiting' ], $this->statuses( $id ) );

        // Before its time no job can take it.
        $this->assertFalse( $this->runs->claim_run( $id, [ 'queued', 'waiting' ] ) );

        $this->runs->now  = '2026-10-12 11:00:00';
        $this->clock->now = $until;
        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertNull( $this->run_of( $id )['wait_until'] );
        $this->assertSame(
            [
                'w' => 'completed',
                'b' => 'completed',
            ],
            $this->statuses( $id )
        );
        $this->assertSame( 1, $this->steps['wait']->runs );
    }

    public function test_turning_the_workflow_off_stops_the_run_before_its_next_step(): void {
        $this->steps['off'] = new FakeStep(
            'off',
            function () {
                $this->workflows->workflows[9]['status'] = 'inactive';
                return StepResult::ok( [] );
            }
        );
        $this->graph(
            [
                'a' => [ 'off', [] ],
                'b' => [ 'act', [] ],
            ],
            [ [ 't', 'a' ], [ 'a', 'b' ] ]
        );
        $id = $this->new_run();

        $this->assertSame( 'cancelled', $this->slice( $id ) );
        $run = $this->run_of( $id );
        $this->assertSame( 'The workflow was deactivated.', $run['error'] );
        $this->assertSame( self::position_at( [ 'b' ] ), $run['position'] );
        $this->assertNotNull( $run['finished_at'] );
        $this->assertSame( [ 'a' => 'completed' ], $this->statuses( $id ) );
        $this->assertSame( 0, $this->steps['act']->runs );
    }

    public function test_a_wait_that_ends_after_turning_off_cancels_the_run_and_closes_the_wait(): void {
        $until               = $this->clock->now + 3600;
        $this->steps['wait'] = new FakeStep( 'wait', fn() => StepResult::wait( $until ) );
        $this->graph(
            [
                'w' => [ 'wait', [] ],
                'b' => [ 'act', [] ],
            ],
            [ [ 't', 'w' ], [ 'w', 'b' ] ]
        );
        $id = $this->new_run();
        $this->assertSame( 'waiting', $this->slice( $id ) );

        $this->workflows->workflows[9]['status'] = 'inactive';
        $this->runs->now                         = '2026-10-12 11:00:00';
        $this->clock->now                        = $until;
        $this->assertSame( 'cancelled', $this->slice( $id ) );
        $this->assertNull( $this->run_of( $id )['wait_until'] );
        $row = $this->runs->steps( $id )[0];
        $this->assertSame( 'cancelled', $row['status'] );
        $this->assertSame( 'The workflow was deactivated.', $row['error'] );
        $this->assertNotNull( $row['finished_at'] );
        $this->assertSame( 0, $this->steps['act']->runs );
    }

    public function test_turned_off_while_the_wait_step_ran_cancels_instead_of_waiting(): void {
        $this->steps['wait'] = new FakeStep(
            'wait',
            function () {
                $this->workflows->workflows[9]['status'] = 'inactive';
                return StepResult::wait( $this->clock->now + 3600 );
            }
        );
        $this->graph( [ 'w' => [ 'wait', [] ] ], [ [ 't', 'w' ] ] );
        $id = $this->new_run();

        $this->assertSame( 'cancelled', $this->slice( $id ) );
        $this->assertNull( $this->run_of( $id )['wait_until'] );
        $this->assertSame( [ 'w' => 'cancelled' ], $this->statuses( $id ) );
        $this->assertSame( [], $this->queue->jobs );
    }

    /**
     * A claimed run of a trigger whose stop reason the test sets.
     *
     * @return array [ run id, trigger ].
     */
    private function stoppable_run(): array {
        $trigger                     = new FakeTrigger();
        $this->steps['fake_trigger'] = $trigger;
        $id                          = $this->runs->create_run(
            [
                'workflow_id' => 9,
                'version_id'  => self::VERSION,
                'trigger_id'  => 'fake_trigger',
                'subject'     => 'cart:5',
                'scope'       => [],
            ]
        );
        return [ $id, $trigger ];
    }

    public function test_a_trigger_stop_reason_cancels_before_the_next_step(): void {
        list( $id, $trigger ) = $this->stoppable_run();
        $this->steps['first'] = new FakeStep(
            'first',
            function () use ( $trigger ) {
                $trigger->reason = 'The shopper placed order #7.';
                return StepResult::ok();
            }
        );
        $this->graph(
            [
                'a' => [ 'first', [] ],
                'b' => [ 'act', [] ],
            ],
            [ [ 't', 'a' ], [ 'a', 'b' ] ]
        );

        $this->assertSame( 'cancelled', $this->slice( $id ) );
        $this->assertSame( 'The shopper placed order #7.', $this->run_of( $id )['error'] );
        $this->assertSame( 1, $this->steps['first']->runs );
        $this->assertSame( 0, $this->steps['act']->runs );
    }

    public function test_a_trigger_stop_reason_set_while_the_wait_step_ran_cancels_instead_of_waiting(): void {
        list( $id, $trigger ) = $this->stoppable_run();
        $this->steps['wait']  = new FakeStep(
            'wait',
            function () use ( $trigger ) {
                $trigger->reason = 'The cart was emptied or deleted.';
                return StepResult::wait( $this->clock->now + 3600 );
            }
        );
        $this->graph( [ 'w' => [ 'wait', [] ] ], [ [ 't', 'w' ] ] );

        $this->assertSame( 'cancelled', $this->slice( $id ) );
        $this->assertNull( $this->run_of( $id )['wait_until'] );
        $this->assertSame( 'The cart was emptied or deleted.', $this->run_of( $id )['error'] );
        $this->assertSame( [ 'w' => 'cancelled' ], $this->statuses( $id ) );
        $this->assertSame( [], $this->queue->jobs );
    }

    public function test_a_wait_ending_after_the_stop_reason_cancels_and_closes_the_wait(): void {
        list( $id, $trigger ) = $this->stoppable_run();
        $until                = $this->clock->now + 3600;
        $this->steps['wait']  = new FakeStep( 'wait', fn() => StepResult::wait( $until ) );
        $this->graph(
            [
                'w' => [ 'wait', [] ],
                'b' => [ 'act', [] ],
            ],
            [ [ 't', 'w' ], [ 'w', 'b' ] ]
        );
        $this->assertSame( 'waiting', $this->slice( $id ) );

        $trigger->reason  = 'The cart was emptied or deleted.';
        $this->clock->now = $until;
        $this->assertSame( 'cancelled', $this->slice( $id ) );
        $this->assertSame( 'The cart was emptied or deleted.', $this->runs->steps( $id )[0]['error'] );
        $this->assertSame( 0, $this->steps['act']->runs );
    }

    public function test_the_stop_check_gets_the_pinned_config_and_is_woken_once_per_resumed_slice(): void {
        list( $id, $trigger ) = $this->stoppable_run();
        $until                = $this->clock->now + 3600;
        $this->steps['wait']  = new FakeStep( 'wait', fn() => StepResult::wait( $until ) );
        $this->graph(
            [
                'a' => [ 'act', [] ],
                'w' => [ 'wait', [] ],
                'b' => [ 'act', [] ],
                'c' => [ 'act', [] ],
            ],
            [ [ 't', 'a' ], [ 'a', 'w' ], [ 'w', 'b' ], [ 'b', 'c' ] ]
        );
        $this->graphs->graphs[ self::VERSION ]['nodes'][0]['data']['config'] = [ 'stop_on_order' => true ];

        $this->assertSame( 'waiting', $this->slice( $id ) );
        $this->assertSame( [ false ], array_unique( array_column( $trigger->stop_checks, 1 ) ), 'a fresh run is never woken' );
        $this->assertSame( [ 'stop_on_order' => true ], $trigger->stop_checks[0][0] );

        $trigger->stop_checks = [];
        $this->clock->now     = $until;
        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame( [ true, false, false ], array_column( $trigger->stop_checks, 1 ), 'only the first check after the wake' );
    }

    public function test_a_trigger_without_a_stop_reason_goes_on(): void {
        list( $id ) = $this->stoppable_run();
        $this->graph( [ 'a' => [ 'act', [] ] ], [ [ 't', 'a' ] ] );

        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame( 1, $this->steps['act']->runs );
    }

    public function test_a_run_whose_trigger_is_not_a_trigger_step_goes_on(): void {
        $id = $this->runs->create_run(
            [
                'workflow_id' => 9,
                'version_id'  => self::VERSION,
                'trigger_id'  => 'act',
                'subject'     => 'cart:5',
                'scope'       => [],
            ]
        );
        $this->graph( [ 'a' => [ 'act', [] ] ], [ [ 't', 'a' ] ] );

        $this->assertSame( 'completed', $this->slice( $id ) );
    }

    public function test_wait_without_a_queue_fails_the_run(): void {
        $this->queue->available = false;
        $this->steps['wait']    = new FakeStep( 'wait', fn() => StepResult::wait( 1791802800 ) );
        $this->graph(
            [
                'w' => [ 'wait', [] ],
                'b' => [ 'act', [] ],
            ],
            [ [ 't', 'w' ], [ 'w', 'b' ] ]
        );
        $id = $this->new_run();

        $this->assertSame( 'failed', $this->slice( $id ) );
        $this->assertSame( [ 'w' => 'failed' ], $this->statuses( $id ) );
        $this->assertStringContainsString( 'Action Scheduler', $this->run_of( $id )['error'] );
    }

    public function test_slice_budget_queues_the_next_slice_which_finishes_the_run(): void {
        $this->clock->tick = 25.0;
        $this->graph(
            [
                'a' => [ 'act', [] ],
                'b' => [ 'act', [] ],
                'c' => [ 'act', [] ],
            ],
            [ [ 't', 'a' ], [ 'a', 'b' ], [ 'b', 'c' ] ]
        );
        $id = $this->new_run();

        // First check reads 0 s, so `a` and `b` run; the next check is over budget.
        $this->assertSame( 'queued', $this->slice( $id ) );
        $this->assertSame( self::position_at( [ 'c' ] ), $this->run_of( $id )['position'] );
        $this->assertSame( [ [ $id, null ] ], $this->queue->jobs );

        $this->clock->elapsed = 0.0;
        $this->clock->tick    = 0.0;
        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame( 3, $this->steps['act']->runs );
        $this->assertCount( 3, $this->runs->steps( $id ) );
    }

    public function test_memory_budget_also_ends_the_slice(): void {
        $this->clock->memory = 0.85;
        $this->graph(
            [
                'a' => [ 'act', [] ],
                'b' => [ 'act', [] ],
            ],
            [ [ 't', 'a' ], [ 'a', 'b' ] ]
        );
        $id = $this->new_run();

        $this->assertSame( 'queued', $this->slice( $id ) );
        $this->assertSame( [ 'a' => 'completed' ], $this->statuses( $id ) );
    }

    public function test_no_slicing_without_a_queue(): void {
        $this->queue->available = false;
        $this->clock->tick      = 25.0;
        $this->graph(
            [
                'a' => [ 'act', [] ],
                'b' => [ 'act', [] ],
            ],
            [ [ 't', 'a' ], [ 'a', 'b' ] ]
        );

        $this->assertSame( 'completed', $this->slice( $this->new_run() ) );
    }

    public function test_failed_enqueue_leaves_the_run_queued(): void {
        $this->queue->succeeds = false;
        $this->clock->memory   = 0.9;
        $this->graph(
            [
                'a' => [ 'act', [] ],
                'b' => [ 'act', [] ],
            ],
            [ [ 't', 'a' ], [ 'a', 'b' ] ]
        );
        $id = $this->new_run();

        $this->assertSame( 'queued', $this->slice( $id ) );
        $this->assertSame( 'queued', $this->run_of( $id )['status'] );
        $this->assertSame( 1, $this->steps['act']->runs );
    }

    public function test_result_stored_before_the_cursor_is_not_run_again(): void {
        $this->graph(
            [
                'c' => [ 'condition', [ 'yes' => true ] ],
                'a' => [ 'act', [] ],
                'n' => [ 'act', [] ],
            ],
            [ [ 't', 'c' ], [ 'c', 'a', 'then' ], [ 'c', 'n', 'otherwise' ] ]
        );
        $id = $this->new_run();
        // Crash after the condition's row was finished (with "no"), before the cursor was saved.
        $row = $this->runs->start_step( $id, 'c', 0, [ 'yes' => true ] );
        $this->runs->finish_step( $row, 'completed', [ 'result' => 'no' ] );

        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame( 0, $this->steps['condition']->runs );
        // The stored branch is followed, not a fresh evaluation.
        $this->assertSame( [ 'c', 'n' ], array_keys( $this->statuses( $id ) ) );
        $this->assertSame( [ 'result' => 'no' ], $this->run_of( $id )['scope']['steps']['c'] );
    }

    public function test_step_left_running_fails_as_interrupted_and_its_policy_applies(): void {
        $this->steps['mail'] = new FakeStep( 'mail' );
        $this->graph(
            [
                'm' => [ 'mail', [] ],
                'b' => [ 'act', [] ],
            ],
            [ [ 't', 'm' ], [ 'm', 'b' ] ]
        );
        $id = $this->new_run();
        $this->runs->start_step( $id, 'm', 0, [] );

        $this->assertSame( 'failed', $this->slice( $id ) );
        $this->assertSame( 0, $this->steps['mail']->runs );
        $this->assertSame( [ 'm' => 'failed' ], $this->statuses( $id ) );
        $this->assertSame( 'Interrupted.', $this->run_of( $id )['error'] );

        $this->setUp();
        $this->steps['mail'] = new FakeStep( 'mail', null, Step::ON_ERROR_CONTINUE );
        $this->graph(
            [
                'm' => [ 'mail', [] ],
                'b' => [ 'act', [] ],
            ],
            [ [ 't', 'm' ], [ 'm', 'b' ] ]
        );
        $id = $this->new_run();
        $this->runs->start_step( $id, 'm', 0, [] );

        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame( 0, $this->steps['mail']->runs );
        $this->assertSame(
            [
                'm' => 'failed',
                'b' => 'completed',
            ],
            $this->statuses( $id )
        );
    }

    public function test_runs_the_pinned_version(): void {
        $this->graph( [ 'a' => [ 'act', [] ] ], [ [ 't', 'a' ] ] );
        $id = $this->new_run();

        $this->graphs->graphs[ self::VERSION + 1 ] = [
            'nodes' => [],
            'edges' => [],
        ];

        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame( [ 'a' => 'completed' ], $this->statuses( $id ) );
    }

    public function test_missing_version_or_storage_error_fails_the_run_without_throwing(): void {
        $id = $this->new_run();
        $this->assertSame( 'failed', $this->slice( $id ) );
        $this->assertStringContainsString( 'no longer exists', $this->run_of( $id )['error'] );

        $this->setUp();
        $this->graph( [ 'a' => [ 'act', [] ] ], [ [ 't', 'a' ] ] );
        $this->runs = new class() extends \YayMatik\Tests\Support\FakeRunRepository {
            public function start_step( int $run_id, string $step_id, int $iteration, array $input, string $path = '' ): int {
                return 0;
            }
        };

        $id = $this->new_run();
        $this->assertSame( 'failed', $this->slice( $id ) );
        $this->assertSame( 'Could not save the step result.', $this->run_of( $id )['error'] );
        $this->assertSame( 0, $this->steps['act']->runs );
    }

    public function test_sanitize_that_throws_still_writes_a_failed_row_with_the_raw_config(): void {
        $this->graph( [ 'a' => [ 'act', [ 'sanitize_throws' => true ] ] ], [ [ 't', 'a' ] ] );
        $id = $this->new_run();

        $this->assertSame( 'failed', $this->slice( $id ) );
        $row = $this->runs->steps( $id )[0];
        $this->assertSame( 'a', $row['step_id'] );
        $this->assertSame( 'failed', $row['status'] );
        $this->assertSame( 'Bad stored config.', $row['error'] );
        $this->assertSame( [ 'sanitize_throws' => true ], $row['input'] );
        $this->assertSame( 'Bad stored config.', $this->run_of( $id )['error'] );
        $this->assertSame( 0, $this->steps['act']->runs );
    }

    public function test_wait_woken_early_waits_again_until_the_same_time(): void {
        $until               = $this->clock->now + 3600;
        $this->steps['wait'] = new FakeStep( 'wait', fn() => StepResult::wait( $until ) );
        $this->graph(
            [
                'w' => [ 'wait', [] ],
                'b' => [ 'act', [] ],
            ],
            [ [ 't', 'w' ], [ 'w', 'b' ] ]
        );
        $id = $this->new_run();
        $this->slice( $id );
        // A recovery job takes it early (it may take a `running` run): force that state.
        $this->runs->runs[ $id ]['status'] = 'running';

        $this->assertSame( 'waiting', $this->slice( $id ) );
        $this->assertSame( '2026-10-12 11:00:00', $this->run_of( $id )['wait_until'] );
        $this->assertSame( [ 'w' => 'waiting' ], $this->statuses( $id ) );
        $this->assertSame( 1, $this->steps['wait']->runs );
        $this->assertSame( 0, $this->steps['act']->runs );
    }

    public function test_waiting_row_without_a_saved_wait_fails_as_interrupted(): void {
        $this->steps['wait'] = new FakeStep( 'wait' );
        $this->graph(
            [
                'w' => [ 'wait', [] ],
                'b' => [ 'act', [] ],
            ],
            [ [ 't', 'w' ], [ 'w', 'b' ] ]
        );
        $id = $this->new_run();
        // Crash after the step's row was written `waiting`, before the run was saved as waiting.
        $row = $this->runs->start_step( $id, 'w', 0, [] );
        $this->runs->finish_step( $row, 'waiting' );

        $this->assertSame( 'failed', $this->slice( $id ) );
        $this->assertSame( 'Interrupted.', $this->run_of( $id )['error'] );
        $this->assertSame( [ 'w' => 'failed' ], $this->statuses( $id ) );
        $this->assertSame( 0, $this->steps['act']->runs );
    }

    public function test_condition_that_only_implements_evaluate_follows_then_on_yes(): void {
        $this->steps['minimal'] = new class() extends \YayMatik\Workflow\Core\Steps\Condition {
            public function id(): string {
                return 'minimal';
            }
            public function label(): string {
                return '';
            }
            public function description(): string {
                return '';
            }
            public function icon(): string {
                return '';
            }
            public function fields(): array {
                return [];
            }
            public function summary(): string {
                return '';
            }
            public function evaluate( Scope $scope, array $config ): bool {
                return true;
            }
        };
        $this->graph(
            [
                'c'   => [ 'minimal', [] ],
                'yes' => [ 'act', [] ],
                'no'  => [ 'act', [] ],
            ],
            [ [ 't', 'c' ], [ 'c', 'yes', 'then' ], [ 'c', 'no', 'otherwise' ] ]
        );
        $id = $this->new_run();

        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame( [ 'c', 'yes' ], array_keys( $this->statuses( $id ) ) );
        $this->assertSame( [ 'result' => 'yes' ], $this->runs->steps( $id )[0]['output'] );
    }

    public function test_a_condition_on_a_fact_reads_the_runs_trigger_type(): void {
        $GLOBALS['yaymatik_test_options'] = [];
        foreach ( Extensions::collect(
            [],
            function ( $registrar ) {
                foreach ( [
                    'acme'  => 'money',
                    'other' => 'string',
                ] as $id => $type ) {
                    $registrar->module(
                        [
                            'id'    => $id,
                            'label' => ucfirst( $id ),
                        ]
                    )->trigger(
                        "{$id}_paid",
                        [
                            'label'       => 'T',
                            'description' => 'T.',
                            'provides'    => [ 'customer' ],
                            'facts'       => [
                                'amount' => [
                                    'label' => 'Amount',
                                    'type'  => $type,
                                ],
                            ],
                        ]
                    );
                }
            }
        ) as $module ) {
            $this->steps[ $module->triggers()[0]->id() ] = $module->triggers()[0];
        }
        $this->steps['condition'] = new Criteria();
        $rule                     = [
            'field'     => 'trigger.amount',
            'operator'  => 'equal',
            'value'     => '10',
            'valueType' => 'value',
        ];
        $this->graph(
            [
                'c' => [
                    'condition',
                    [
                        'match' => 'all',
                        'rules' => [ $rule ],
                    ],
                ],
            ],
            [ [ 't', 'c' ] ]
        );

        $results = [];
        foreach ( [ 'acme_paid', 'other_paid' ] as $trigger ) {
            $id = $this->runs->create_run(
                [
                    'workflow_id' => 9,
                    'version_id'  => self::VERSION,
                    'trigger_id'  => $trigger,
                    'scope'       => [ 'trigger' => [ 'amount' => '10.0' ] ],
                ]
            );
            $this->runs->claim_run( $id, [ 'queued' ] );
            $this->assertSame( 'completed', $this->slice( $id ) );
            $results[ $trigger ] = $this->runs->steps( $id )[0]['output']['result'] ?? null;
        }

        $this->assertSame(
            [
                'acme_paid'  => 'yes',
                'other_paid' => 'no',
            ],
            $results,
            'money: 10.0 is 10; text: "10.0" isn\'t "10"'
        );
    }

    /**
     * Runs trigger → set (Set variable) → read (fake step recording `steps.set.value` raw and as text) on order 7 of total 1234.5.
     *
     * @param array $config Set variable's.
     * @return array [ run status, raw value, text value, run ]
     */
    private function set_variable_run( array $config ): array {
        $this->steps['set_variable'] = new SetVariable();
        $seen                        = [];
        $this->steps['read']         = new FakeStep(
            'read',
            function ( Scope $scope ) use ( &$seen ) {
                $seen = [ $scope->get( 'steps.set.value' ), $scope->text( 'steps.set.value', false ) ];
                return StepResult::ok();
            }
        );
        $this->orders[7]             = new \WC_Order(
            [
                'total'    => 1234.5,
                'currency' => '',
            ]
        );
        $this->graph(
            [
                'set'  => [ 'set_variable', ( new SetVariable() )->sanitize( $config ) ],
                'read' => [ 'read', [] ],
            ],
            [ [ 't', 'set' ], [ 'set', 'read' ] ]
        );
        $id     = $this->new_run( ( new Scope( [ 'trigger' => [ 'order' => new Ref( 'order', 7 ) ] ], null, [] ) )->to_array() );
        $status = $this->slice( $id );
        return [ $status, $seen[0] ?? null, $seen[1] ?? null, $this->run_of( $id ) ];
    }

    public function test_set_variable_reads_a_money_tag_raw_whatever_the_store_separators(): void {
        foreach ( [ [ '.', ',' ], [ ',', '.' ] ] as $separators ) {
            $GLOBALS['yaymatik_test_separators'] = $separators;
            try {
                foreach ( [ 'money', 'number' ] as $type ) {
                    list( $status, $raw ) = $this->set_variable_run(
                        [
                            'name'  => 'Total',
                            'type'  => $type,
                            'value' => '{{ order.total }}',
                        ]
                    );
                    $this->assertSame( [ 'completed', 1234.5 ], [ $status, $raw ], "$type, decimal {$separators[0]}" );
                }
                list( , $raw ) = $this->set_variable_run(
                    [
                        'name'  => 'Total',
                        'type'  => 'text',
                        'value' => 'Total {{ order.total }}',
                    ]
                );
                // As text the tag prints in the store's format, which is why number and money read it raw.
                $this->assertSame( ',' === $separators[0] ? 'Total $1.234,50' : 'Total $1,234.50', $raw );
            } finally {
                unset( $GLOBALS['yaymatik_test_separators'] );
            }
        }
    }

    public function test_set_variable_keeps_fixed_numbers_and_shows_money_as_money(): void {
        list( $status, $raw, $text ) = $this->set_variable_run(
            [
                'name'  => 'Fee',
                'type'  => 'money',
                'value' => '12.5',
            ]
        );
        $this->assertSame( [ 'completed', 12.5, '$12.50' ], [ $status, $raw, $text ] );

        list( , $raw ) = $this->set_variable_run(
            [
                'name'  => 'Count',
                'type'  => 'number',
                'value' => ' 3 ',
            ]
        );
        $this->assertSame( 3, $raw );
    }

    public function test_a_text_variable_keeps_at_most_1000_characters(): void {
        list( $status, $raw ) = $this->set_variable_run(
            [
                'name'  => 'Long',
                'type'  => 'text',
                'value' => str_repeat( 'é', 1001 ),
            ]
        );
        $this->assertSame( [ 'completed', str_repeat( 'é', 1000 ) ], [ $status, $raw ] );
    }

    public function test_set_variable_fails_on_a_value_that_isnt_a_number_at_run_time(): void {
        list( $status, , , $run ) = $this->set_variable_run(
            [
                'name'  => 'Total',
                'type'  => 'number',
                'value' => '{{ order.number }}',
            ]
        );
        $this->assertSame( 'failed', $status );
        $this->assertSame( '“{{ order.number }}” isn’t a number here.', $run['error'] );
    }

    public function test_stop_ends_the_run_completed_with_its_reason_and_skips_what_follows(): void {
        $this->steps['stop'] = new Stop();
        $this->graph(
            [
                'a'    => [ 'act', [] ],
                'stop' => [ 'stop', [ 'reason' => 'Low total' ] ],
            ],
            [ [ 't', 'a' ], [ 'a', 'stop' ] ]
        );
        $id = $this->new_run();

        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame( 'Low total', $this->run_of( $id )['error'] );
        $this->assertSame(
            [
                'a@0'    => 'completed',
                'stop@0' => 'completed',
            ],
            $this->rows( $id )
        );
        $this->assertSame( self::position_at( [] ), $this->run_of( $id )['position'] );
    }

    public function test_stop_without_a_reason_says_the_workflow_stopped_the_run(): void {
        $this->steps['stop'] = new Stop();
        $this->graph( [ 'stop' => [ 'stop', [] ] ], [ [ 't', 'stop' ] ] );
        $id = $this->new_run();

        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame( 'The workflow stopped the run.', $this->run_of( $id )['error'] );
    }

    public function test_stop_in_a_loop_body_ends_the_whole_run_and_closes_the_loop(): void {
        $this->steps['loop'] = new FakeContainer();
        $this->steps['stop'] = new Stop();
        $this->graph(
            [
                'loop' => [ 'loop', [ 'items' => 3 ] ],
                'a'    => [ 'act', [] ],
                'stop' => [ 'stop', [ 'reason' => 'Enough' ] ],
                'c'    => [ 'act', [] ],
            ],
            [ [ 't', 'loop' ], [ 'loop', 'a', 'body' ], [ 'a', 'stop' ], [ 'loop', 'c', 'done' ] ]
        );
        $id = $this->new_run();

        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame(
            [
                'loop@0' => 'completed',
                'a@1'    => 'completed',
                'stop@1' => 'completed',
            ],
            $this->rows( $id ),
            'no second item, no done path'
        );
        $this->assertSame( 'Enough', $this->run_of( $id )['error'] );
        $this->assertSame( [], $this->run_of( $id )['position']['frames'] );
    }

    public function test_a_stop_row_read_again_on_resume_ends_the_run(): void {
        $this->steps['stop'] = new Stop();
        $this->graph(
            [
                'stop' => [ 'stop', [ 'reason' => 'Done here' ] ],
                'a'    => [ 'act', [] ],
            ],
            [ [ 't', 'stop' ] ]
        );
        $id  = $this->new_run();
        $row = $this->runs->start_step( $id, 'stop', 0, [] );
        $this->runs->finish_step( $row, 'completed', [] );
        $this->runs->save_run( $id, [ 'position' => self::position_at( [ 'stop' ] ) ] );

        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame( 'Done here', $this->run_of( $id )['error'] );
        $this->assertCount( 1, $this->runs->steps( $id ) );
    }

    public function test_steps_in_nested_loops_read_their_item_position_path(): void {
        $paths               = [];
        $this->steps['loop'] = new FakeContainer();
        $this->steps['seen'] = new FakeStep(
            'seen',
            function ( Scope $scope ) use ( &$paths ) {
                $paths[] = $scope->get( 'run.path' );
                return StepResult::ok();
            }
        );
        $this->graph(
            [
                'top'   => [ 'seen', [] ],
                'outer' => [ 'loop', [ 'items' => 2 ] ],
                'a'     => [ 'seen', [] ],
                'inner' => [ 'loop', [ 'items' => 2 ] ],
                'b'     => [ 'seen', [] ],
            ],
            [ [ 't', 'top' ], [ 'top', 'outer' ], [ 'outer', 'a', 'body' ], [ 'a', 'inner' ], [ 'inner', 'b', 'body' ] ]
        );
        $graph = $this->graphs->graphs[ self::VERSION ];
        foreach ( $graph['nodes'] as &$node ) {
            if ( in_array( $node['id'], [ 'a', 'inner' ], true ) ) {
                $node['parentId'] = 'outer';
            }
            if ( 'b' === $node['id'] ) {
                $node['parentId'] = 'inner';
            }
        }
        unset( $node );
        $this->graphs->graphs[ self::VERSION ] = $graph;
        $id                                    = $this->new_run();

        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame( [ '', '1', '1.1', '1.2', '2', '2.1', '2.2' ], $paths );
    }
}
