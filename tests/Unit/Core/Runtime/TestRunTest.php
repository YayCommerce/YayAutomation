<?php
namespace YayMatik\Tests\Unit\Core\Runtime;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeCouponWriter;
use YayMatik\Tests\Support\FakeMailer;
use YayMatik\Tests\Support\FakeOrder;
use YayMatik\Tests\Support\FakeStep;
use YayMatik\Tests\Support\LoopRuns;
use YayMatik\Workflow\Actions\AddOrderNote;
use YayMatik\Workflow\Actions\CallWorkflow;
use YayMatik\Workflow\Actions\ChangeOrderStatus;
use YayMatik\Workflow\Actions\GenerateCoupon;
use YayMatik\Workflow\Actions\SendEmail;
use YayMatik\Workflow\Actions\SendInternalEmail;
use YayMatik\Workflow\Actions\SetVariable;
use YayMatik\Workflow\Actions\Wait;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Email\UnsubscribeLink;
use YayMatik\Workflow\Core\Runtime\Dispatcher;
use YayMatik\Workflow\Core\Runtime\Executor;
use YayMatik\Workflow\Core\Storage\RunStepStore;
use YayMatik\Workflow\Core\Storage\RunStore;
use YayMatik\Workflow\Core\Storage\Settings;
use YayMatik\Workflow\Core\Steps\StepResult;
use YayMatik\Workflow\Extension\Register\Extensions;

require_once dirname( __DIR__, 3 ) . '/Support/woocommerce-stubs.php';
require_once dirname( __DIR__, 3 ) . '/Support/fake-wc.php';

/** A test run: actions with effects change and send nothing, read steps run, loops stop at 20, and the run never yields. */
final class TestRunTest extends TestCase {

    use LoopRuns;

    /** @var FakeCouponWriter */
    private $coupons;

    /** @var int Times Call workflow asked for its dispatcher. */
    private $calls = 0;

    /** @var array What the extension's handle saw: is_test() per call. */
    private $handled = [];

    protected function setUp(): void {
        $this->set_up_runs();
        $this->steps['read']->effects = false;
        FakeMailer::$current          = new FakeMailer();
        $this->coupons                = new FakeCouponWriter();
        $this->calls                  = 0;
        $this->handled                = [];
        $this->orders[5]              = new FakeOrder(
            [
                'id'            => 5,
                'total'         => 20.0,
                'billing_email' => 'ann@x.com',
                'status'        => 'processing',
            ]
        );
        $calls                        = &$this->calls;
        $this->steps                 += [
            'mail'       => new SendEmail( new UnsubscribeLink( 'secret' ), fn() => false ),
            'staff_mail' => new SendInternalEmail(),
            'coupon'     => new GenerateCoupon( $this->coupons, fn() => 1792189800, new \DateTimeZone( 'UTC' ) ),
            'add_note'   => new AddOrderNote(),
            'set_status' => new ChangeOrderStatus(),
            'call'       => new class( $calls ) extends CallWorkflow {
                /** @var int */
                private $calls;

                public function __construct( int &$calls ) {
                    $this->calls = &$calls;
                }

                protected function dispatcher(): ?Dispatcher {
                    ++$this->calls;
                    return null;
                }
            },
            'set_var'    => new SetVariable(),
            'wait'       => new Wait(),
        ];
    }

    protected function tearDown(): void {
        FakeMailer::$current = null;
        unset( $GLOBALS['yaymatik_test_options'] );
        $built = new \ReflectionProperty( Settings::class, 'all' );
        $built->setAccessible( true );
        $built->setValue( null, null );
    }

    /** A claimed test run on order 5. */
    private function test_run(): int {
        $id                              = $this->new_run();
        $this->runs->runs[ $id ]['mode'] = RunStore::MODE_TEST;
        return $id;
    }

    /**
     * Trigger → `$block` with `$config` → a read step that keeps what it sees of the action's outputs.
     *
     * @param string $block
     * @param array  $config
     */
    private function one_action( string $block, array $config ): void {
        $this->steps['after']          = new FakeStep(
            'after',
            function ( Scope $scope ): StepResult {
                $this->seen[] = $scope->get( 'steps.act' );
                return StepResult::ok();
            }
        );
        $this->steps['after']->effects = false;
        $this->graph(
            [
                'act'   => [ $block, $config ],
                'after' => [ 'after', [] ],
            ],
            [ [ 't', 'act' ], [ 'act', 'after' ] ]
        );
    }

    /**
     * Runs `$block` in one test run; returns its row.
     *
     * @param string $block
     * @param array  $config
     */
    private function tested( string $block, array $config ): array {
        $this->one_action( $block, $config );
        $id = $this->test_run();
        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertSame( 'completed', $this->row( $id, 'after' )['status'], 'the run goes on past it' );
        return $this->row( $id, 'act' );
    }

    public function test_send_email_builds_but_sends_nothing(): void {
        $row = $this->tested(
            'mail',
            [
                'to'      => 'ann@x.com',
                'subject' => 'Hi',
                'heading' => '',
                'message' => '<p>Hi</p>',
            ]
        );

        $this->assertSame( [], FakeMailer::$current->sent );
        $this->assertSame( 'completed', $row['status'] );
        $this->assertSame( 'ann@x.com', $row['output']['to'], 'who it would send to' );
        $this->assertSame( 'effect', $row['output'][ RunStepStore::TEST_MARK ] );
        $this->assertArrayNotHasKey( 'delivery', $row['output'], 'no sent mark' );
    }

    public function test_send_internal_email_sends_nothing(): void {
        $row = $this->tested(
            'staff_mail',
            [
                'recipients' => 'boss@x.com',
                'subject'    => 'New order',
                'message'    => 'Body',
            ]
        );

        $this->assertSame( [], FakeMailer::$current->sent );
        $this->assertSame( [ [ 'boss@x.com' ], 'effect' ], [ $row['output']['to'], $row['output'][ RunStepStore::TEST_MARK ] ] );
    }

    public function test_generate_coupon_creates_none_and_later_steps_read_its_sample(): void {
        $row = $this->tested(
            'coupon',
            [
                'discount_type'     => 'percent',
                'amount'            => 10,
                'limit_to_customer' => false,
            ]
        );

        $this->assertSame( [], $this->coupons->created );
        $this->assertSame( 'effect', $row['output'][ RunStepStore::TEST_MARK ] );
        $this->assertNotEmpty( $this->seen[0]['code'] ?? '', 'a sample code' );
    }

    public function test_what_run_checks_before_it_acts_fails_the_test_too(): void {
        $this->one_action(
            'coupon',
            [
                'discount_type'     => 'percent',
                'amount'            => 10,
                'limit_to_customer' => true,
            ]
        );
        $id = $this->test_run();

        $this->assertSame( 'failed', $this->slice( $id ) );
        $row = $this->row( $id, 'act' );
        $this->assertSame( [ 'failed', 'The customer has no email address to limit the coupon to.' ], [ $row['status'], $row['error'] ] );
        $this->assertSame( [], $this->coupons->created );
    }

    public function test_add_order_note_adds_none(): void {
        $row = $this->tested(
            'add_note',
            [
                'note' => 'Hi',
                'type' => 'private',
            ]
        );

        $this->assertSame( [], $this->orders[5]->notes );
        $this->assertSame( 'effect', $row['output'][ RunStepStore::TEST_MARK ] );
    }

    public function test_change_order_status_changes_nothing(): void {
        $row = $this->tested( 'set_status', [ 'status' => 'completed' ] );

        $this->assertSame( [], $this->orders[5]->status_changes );
        $this->assertSame( 'processing', $this->orders[5]->get_status() );
        $this->assertSame( 'effect', $row['output'][ RunStepStore::TEST_MARK ] );
    }

    public function test_call_workflow_starts_no_run(): void {
        $row = $this->tested(
            'call',
            [
                'workflow' => '2',
                'inputs'   => [],
            ]
        );

        $this->assertSame( 0, $this->calls, 'never reaches the dispatcher' );
        $this->assertSame( [ 0, 'effect' ], [ $row['output']['run_id'], $row['output'][ RunStepStore::TEST_MARK ] ] );
    }

    public function test_the_same_actions_run_in_a_live_run(): void {
        $this->one_action(
            'add_note',
            [
                'note' => 'Hi',
                'type' => 'private',
            ]
        );
        $id = $this->new_run();

        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertCount( 1, $this->orders[5]->notes );
        $this->assertArrayNotHasKey( RunStepStore::TEST_MARK, $this->row( $id, 'act' )['output'] );
    }

    public function test_invalid_settings_fail_before_the_test(): void {
        $this->one_action(
            'add_note',
            [
                'note' => '',
                'type' => 'private',
            ]
        );
        $id = $this->test_run();

        $this->assertSame( 'failed', $this->slice( $id ) );
        $row = $this->row( $id, 'act' );
        $this->assertSame( 'failed', $row['status'] );
        $this->assertArrayNotHasKey( RunStepStore::TEST_MARK, (array) $row['output'] );
    }

    public function test_a_step_whose_plugin_is_off_fails_before_the_test(): void {
        $this->one_action( 'gone_block', [] );
        $id = $this->test_run();

        $this->slice( $id );
        $this->assertNotSame( 'completed', $this->row( $id, 'act' )['status'] );
        $this->assertArrayNotHasKey( RunStepStore::TEST_MARK, (array) $this->row( $id, 'act' )['output'] );
    }

    public function test_a_gone_order_skips_the_action_as_in_a_live_run(): void {
        $this->orders[5] = false;
        $row             = $this->tested(
            'add_note',
            [
                'note' => 'Hi',
                'type' => 'private',
            ]
        );

        $this->assertSame( [ 'skipped', 'Order no longer exists.' ], [ $row['status'], $row['error'] ] );
        $this->assertArrayNotHasKey( RunStepStore::TEST_MARK, (array) $row['output'] );
    }

    public function test_a_read_step_runs_for_real(): void {
        $row = $this->tested(
            'set_var',
            [
                'name'  => 'total',
                'value' => '{{ order.total }}',
            ]
        );

        $this->assertSame( 'completed', $row['status'] );
        $this->assertArrayNotHasKey( RunStepStore::TEST_MARK, $row['output'], 'no effect, no mark' );
    }

    public function test_a_wait_goes_on_at_once_with_its_mark(): void {
        $row = $this->tested(
            'wait',
            [
                'amount' => 2,
                'unit'   => 'days',
            ]
        );
        $run = $this->runs->find_run( (int) $row['run_id'] );

        $this->assertSame( [ 'completed', 'wait' ], [ $row['status'], $row['output'][ RunStepStore::TEST_MARK ] ] );
        $this->assertEmpty( $run['wait_until'] );
        $this->assertSame( [], $this->queue->jobs );
    }

    public function test_a_retryable_failure_fails_at_once(): void {
        $flaky                   = new FakeStep( 'flaky', fn() => StepResult::failed( 'Down.', true ) );
        $flaky->retryable        = true;
        $flaky->effects          = false;
        $this->steps            += [ 'flaky' => $flaky ];
        $this->graphs->graphs[3] = [
            'nodes' => [
                [
                    'id'   => 't',
                    'kind' => 'trigger',
                    'data' => [
                        'block'  => 'order_created',
                        'config' => [],
                    ],
                ],
                [
                    'id'   => 'act',
                    'kind' => 'action',
                    'data' => [
                        'block'   => 'flaky',
                        'config'  => [],
                        'retries' => 3,
                    ],
                ],
            ],
            'edges' => [
                [
                    'source' => 't',
                    'target' => 'act',
                ],
            ],
        ];
        $id                      = $this->test_run();

        $this->assertSame( 'failed', $this->slice( $id ) );
        $this->assertSame( [], $this->queue->jobs, 'no retry later' );
    }

    public function test_a_workflow_turned_off_still_tests(): void {
        $this->workflows->workflows[9]['status'] = 'inactive';
        $row                                     = $this->tested(
            'add_note',
            [
                'note' => 'Hi',
                'type' => 'private',
            ]
        );

        $this->assertSame( 'completed', $row['status'] );
    }

    public function test_an_error_in_the_email_still_shows(): void {
        FakeMailer::$current = null;
        $this->one_action(
            'mail',
            [
                'to'      => 'not an address',
                'subject' => 'Hi',
                'heading' => '',
                'message' => '<p>Hi</p>',
            ]
        );
        $id = $this->test_run();

        $this->slice( $id );
        $this->assertNotSame( 'completed', $this->row( $id, 'act' )['status'] );
    }

    /**
     * Trigger → For each order item → read, then a second For each over them → read.
     *
     * @param int $count Order items.
     */
    private function two_loops( int $count ): void {
        $this->order_items( array_map( fn( int $n ) => "Item {$n}", range( 1, $count ) ) );
        $this->graph(
            [
                'loop'   => [ 'for_each', [ 'source' => 'order.items' ] ],
                'read'   => [ 'read', [], 'loop' ],
                'again'  => [ 'for_each', [ 'source' => 'order.items' ] ],
                'read_2' => [ 'read', [], 'again' ],
            ],
            [ [ 't', 'loop' ], [ 'loop', 'read', 'body' ], [ 'loop', 'again', 'done' ], [ 'again', 'read_2', 'body' ] ]
        );
    }

    public function test_a_loop_stops_at_20_items_with_its_mark_and_line_and_a_second_loop_closes_at_once(): void {
        unset( $this->orders[5] );
        $this->two_loops( 50 );
        $id = $this->test_run();

        $this->assertSame( 'completed', $this->slice( $id ) );
        $this->assertCount( Executor::TEST_ITEMS, $this->seen );
        $loop = $this->row( $id, 'loop' );
        $this->assertSame(
            [
                'count'                 => 20,
                RunStepStore::TEST_MARK => 'items',
            ],
            $loop['output']
        );
        $this->assertSame( 'Test run: stopped at 20 loop items.', $loop['error'] );
        $again = $this->row( $id, 'again' );
        $this->assertSame(
            [
                'completed',
                [
                    'count'                 => 0,
                    RunStepStore::TEST_MARK => 'items',
                ],
            ],
            [ $again['status'], $again['output'] ],
            'the cap is per run'
        );
    }

    public function test_a_live_run_goes_through_all_50(): void {
        unset( $this->orders[5] );
        $this->two_loops( 50 );
        $id = $this->new_run();
        $this->slice( $id );
        while ( 'completed' !== $this->runs->find_run( $id )['status'] ) {
            $this->slice( $id );
        }

        $this->assertCount( 100, $this->seen );
        $this->assertSame( [ 'count' => 50 ], $this->row( $id, 'loop' )['output'] );
    }

    public function test_nested_loops_share_the_20(): void {
        unset( $this->orders[5] );
        $this->order_items( array_map( fn( int $n ) => "Item {$n}", range( 1, 8 ) ) );
        $this->graph(
            [
                'outer' => [ 'for_each', [ 'source' => 'order.items' ] ],
                'inner' => [ 'for_each', [ 'source' => 'order.items' ], 'outer' ],
                'read'  => [ 'read', [], 'inner' ],
            ],
            [ [ 't', 'outer' ], [ 'outer', 'inner', 'body' ], [ 'inner', 'read', 'body' ] ]
        );
        $id = $this->test_run();

        $this->assertSame( 'completed', $this->slice( $id ) );
        // Outer 1 (1) + inner 8 (2–9), outer 2 (10) + inner 8 (11–18), outer 3 (19) + inner 1 (20).
        $this->assertCount( 17, $this->seen );
    }

    public function test_a_lower_setting_keeps_its_own_note_and_no_mark(): void {
        unset( $this->orders[5] );
        Settings::update( [ 'loop_item_limit' => 10 ] );
        $this->two_loops( 50 );
        $id = $this->test_run();

        $this->assertSame( 'completed', $this->slice( $id ) );
        $loop = $this->row( $id, 'loop' );
        $this->assertSame( [ [ 'count' => 10 ], 'Stopped at 10 items, the limit per run (Settings).' ], [ $loop['output'], $loop['error'] ] );
    }

    public function test_a_test_run_never_yields_or_queues(): void {
        unset( $this->orders[5] );
        $this->two_loops( 50 );
        $this->clock->elapsed = Executor::SLICE_SECONDS + 1;
        $this->clock->memory  = 0.95;
        $id                   = $this->test_run();

        $this->assertSame( 'completed', $this->slice( $id ), 'one slice: a loop’s batch read and the time budget don’t end it' );
        $this->assertSame( [], $this->queue->jobs );
    }

    /**
     * An extension action with an output named `test`, whose handle records is_test().
     *
     * @param array $declared More declaration keys.
     */
    private function extension( array $declared = [] ): void {
        $this->steps['acme_act'] = Extensions::collect(
            [],
            function ( $registrar ) use ( $declared ) {
                $registrar->module(
                    [
                        'id'    => 'acme',
                        'label' => 'Acme',
                    ]
                )->action(
                    'acme_act',
                    $declared + [
                        'label'       => 'Act',
                        'description' => 'Does it.',
                        'outputs'     => [
                            'test' => [
                                'label' => 'Test',
                                'type'  => 'string',
                            ],
                        ],
                        'handle'      => function ( array $config, $step ) {
                            $this->handled[] = $step->is_test();
                            return $step->done( [ 'test' => 'kept' ] );
                        },
                    ]
                );
            }
        )[0]->actions()[0];
    }

    public function test_an_extension_handle_sees_is_test_and_its_output_named_test_survives(): void {
        unset( $this->orders[5] );
        $this->extension();
        $row = $this->tested( 'acme_act', [] );

        $this->assertSame( [ true ], $this->handled );
        $this->assertSame( [ 'kept', 'effect' ], [ $row['output']['test'], $row['output'][ RunStepStore::TEST_MARK ] ] );
        $this->assertSame( 'kept', $this->seen[0]['test'] ?? null );
    }

    public function test_an_extension_output_named_test_survives_a_live_runs_read_back(): void {
        unset( $this->orders[5] );
        $this->extension();
        $this->one_action( 'acme_act', [] );
        $id = $this->new_run();
        // Every check is past the time budget: the run yields after each step, and the next slice reads the row back.
        $this->clock->elapsed = Executor::SLICE_SECONDS + 1;
        $this->slice( $id );
        while ( 'completed' !== $this->runs->find_run( $id )['status'] ) {
            $this->slice( $id );
        }

        $this->assertSame( [ false ], $this->handled );
        $this->assertNotEmpty( $this->queue->jobs, 'it did yield' );
        $this->assertSame( 'kept', $this->seen[0]['test'] ?? null );
    }

    public function test_an_extension_skip_gives_later_steps_its_sample(): void {
        unset( $this->orders[5] );
        $this->extension(
            [
                'handle'         => function ( array $config, $step ) {
                    $this->handled[] = $step->is_test();
                    return $step->skip( 'Not now.' );
                },
                'sample_outputs' => fn() => [ 'test' => 'sample' ],
            ]
        );
        $row = $this->tested( 'acme_act', [] );

        $this->assertSame( [ 'skipped', 'Not now.', [] ], [ $row['status'], $row['error'], $row['output'] ] );
        $this->assertSame( 'sample', $this->seen[0]['test'] ?? null, 'later steps read its sample' );
    }
}
