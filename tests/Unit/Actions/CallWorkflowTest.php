<?php
namespace YayMatik\Tests\Unit\Actions;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeQueue;
use YayMatik\Tests\Support\FakeRunRepository;
use YayMatik\Tests\Support\FakeWorkflows;
use YayMatik\Workflow\Actions\CallWorkflow;
use YayMatik\Workflow\Core\Data\Ref;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Runtime\Dispatcher;
use YayMatik\Workflow\Core\Steps\StepResult;
use YayMatik\Workflow\Triggers\CalledBy;

require_once dirname( __DIR__, 2 ) . '/Support/woocommerce-stubs.php';

/** The Call workflow step: what it hands the called workflow, and how each outcome ends the step. */
final class CallWorkflowTest extends TestCase {

    /** @var FakeRunRepository */
    private $runs;

    /** @var FakeWorkflows */
    private $workflows;

    /** @var CallWorkflow */
    private $step;

    protected function setUp(): void {
        $this->runs                    = new FakeRunRepository();
        $this->workflows               = new FakeWorkflows();
        $dispatcher                    = new Dispatcher( $this->runs, new FakeQueue(), $this->workflows, function (): void {}, fn() => null, fn() => [ new CalledBy() ] );
        $this->step                    = new class( $dispatcher ) extends CallWorkflow {
            /** @var Dispatcher|null */
            public $dispatcher;

            public function __construct( ?Dispatcher $dispatcher ) {
                $this->dispatcher = $dispatcher;
            }

            protected function dispatcher(): ?Dispatcher {
                return $this->dispatcher;
            }
        };
        $this->workflows->workflows[1] = [
            'id'     => '1',
            'status' => 'active',
            'graph'  => [
                'nodes' => [
                    [
                        'id'   => 't',
                        'kind' => 'trigger',
                        'data' => [
                            'block'  => 'order_paid',
                            'config' => [],
                        ],
                    ],
                ],
                'edges' => [],
            ],
        ];
        $this->workflows->versions[1]  = 11;
        $this->workflows->workflows[2] = [
            'id'     => '2',
            'status' => 'active',
            'graph'  => [
                'nodes' => [
                    [
                        'id'   => 't',
                        'kind' => 'trigger',
                        'data' => [
                            'block'  => CalledBy::ID,
                            'config' => ( new CalledBy() )->sanitize(
                                [
                                    'inputs' => [
                                        [
                                            'label' => 'Total',
                                            'type'  => 'number',
                                        ],
                                        [ 'label' => 'Note' ],
                                    ],
                                ]
                            ),
                        ],
                    ],
                ],
                'edges' => [],
            ],
        ];
        $this->workflows->versions[2]  = 22;
        $this->runs->create_run(
            [
                'workflow_id' => 1,
                'version_id'  => 11,
            ]
        );
    }

    private function scope( ?array $reopened = null ): Scope {
        $scope = new Scope();
        $scope->set_step_outputs(
            'sum',
            [
                'total' => 12.5,
                'name'  => 'ten',
            ]
        );
        $scope->set_current_step( 1, 'call', '7.1000', '', $reopened );
        return $scope;
    }

    private function config( array $inputs, string $workflow = '2' ): array {
        return $this->step->sanitize(
            [
                'workflow' => $workflow,
                'inputs'   => $inputs,
            ]
        );
    }

    public function test_a_single_tag_hands_over_its_raw_value_and_other_text_as_text(): void {
        $result = $this->step->run(
            $this->scope(),
            $this->config(
                [
                    'total' => '{{ steps.sum.total }}',
                    'note'  => 'Total {{ steps.sum.total }}',
                ]
            )
        );

        $this->assertTrue( $result->is_ok() );
        $this->assertSame( [ 'run_id' => 2 ], $result->outputs() );
        $this->assertSame(
            [
                'total' => 12.5,
                'note'  => 'Total 12.5',
            ],
            $this->runs->runs[2]['scope']['trigger']
        );
        $this->assertSame( 'call:7.1000', $this->runs->runs[2]['subject'] );
    }

    public function test_a_call_in_a_loop_links_each_child_to_its_item_and_outside_one_to_the_trigger(): void {
        $config = $this->config( [ 'note' => 'For {{ loop.index }}' ] );
        foreach ( [ 1 => new Ref( 'order', '12' ), 2 => new Ref( 'order', '13' ) ] as $index => $item ) {
            $scope = new Scope( [ 'trigger' => [ 'order' => new Ref( 'order', '99' ) ] ] );
            $scope->set_loop( [ $item ], $index );
            $scope->set_current_step( 1, 'call', "7.{$index}", (string) $index );
            $this->step->run( $scope, $config );
        }
        $this->assertSame( [ 2 => [ ( new Ref( 'order', '12' ) )->to_json() ], 3 => [ ( new Ref( 'order', '13' ) )->to_json() ] ], $this->runs->about, 'each child its own order, never the trigger’s' );

        $scope = new Scope(
            [
                'trigger' => [
                    'order'    => new Ref( 'order', '12' ),
                    'customer' => new Ref( 'customer', 'order:12' ),
                    'note'     => 'plain fact',
                ],
            ]
        );
        $scope->set_current_step( 1, 'call', '8.1000', '' );
        $this->step->run( $scope, $config );
        $this->assertSame( [ ( new Ref( 'order', '12' ) )->to_json(), ( new Ref( 'customer', 'order:12' ) )->to_json() ], $this->runs->about[4], 'outside a loop: the trigger’s refs' );

        $this->step->run( $this->scope( [ 'status' => 'failed' ] ), $this->config( [ 'note' => 'x' ] ) );
        $before = $this->runs->about;
        $this->step->run( $this->scope( [ 'status' => 'failed' ] ), $this->config( [ 'note' => 'x' ] ) );
        $this->assertSame( $before, $this->runs->about, 'a replayed call starts no child and links nothing again' );
    }

    public function test_a_second_try_gets_the_same_child(): void {
        $config = $this->config( [ 'total' => '5' ] );
        $first  = $this->step->run( $this->scope(), $config );
        $again  = $this->step->run( $this->scope( [ 'status' => 'failed' ] ), $config );

        $this->assertSame( $first->outputs(), $again->outputs() );
        $this->assertCount( 2, $this->runs->runs );
    }

    public function test_a_refusal_skips_and_a_wrong_type_fails(): void {
        $this->workflows->workflows[2]['status'] = 'inactive';
        $skipped                                 = $this->step->run( $this->scope(), $this->config( [ 'total' => '5' ] ) );
        $this->assertSame( StepResult::SKIPPED, $skipped->status() );
        $this->assertSame( 'The called workflow is off.', $skipped->message() );

        $this->workflows->workflows[2]['status'] = 'active';
        $failed                                  = $this->step->run( $this->scope(), $this->config( [ 'total' => '{{ steps.sum.name }}' ] ) );
        $this->assertSame( StepResult::FAILED, $failed->status() );
        $this->assertFalse( $failed->retry() );
    }

    public function test_a_filtered_tag_is_text(): void {
        $result = $this->step->run( $this->scope(), $this->config( [ 'total' => '{{ steps.sum.total | upper }}' ] ) );

        $this->assertTrue( $result->is_ok() );
        $this->assertSame( 12.5, $this->runs->runs[2]['scope']['trigger']['total'] );
    }

    public function test_without_a_dispatcher_the_step_is_skipped(): void {
        $this->step->dispatcher = null;

        $this->assertSame( StepResult::SKIPPED, $this->step->run( $this->scope(), $this->config( [] ) )->status() );
    }

    public function test_sanitize_keeps_only_well_formed_keys_and_never_cuts_a_tag(): void {
        $config = $this->config(
            [
                'ok'       => "  a\nb  ",
                'Bad Key'  => 'x',
                'long'     => str_repeat( 'y', 1200 ) . '{{ order.number }}',
                'nonsense' => [ 'array' ],
            ]
        );

        $this->assertSame( [ 'ok', 'long' ], array_keys( $config['inputs'] ) );
        $this->assertSame( 'a b', $config['inputs']['ok'] );
        $this->assertStringEndsWith( '{{ order.number }}', $config['inputs']['long'] );
    }

    public function test_validate_needs_a_workflow_id(): void {
        $this->assertTrue( $this->step->validate( $this->config( [] ) ) );
        $this->assertSame( 'Call workflow needs a workflow.', $this->step->validate( $this->config( [], '' ) )->get_error_message() );
        $this->assertSame( 'Choose a workflow.', $this->step->validate( $this->config( [], 'abc' ) )->get_error_message() );
    }

    public function test_it_is_not_retryable_and_outputs_the_called_run(): void {
        $this->assertFalse( $this->step->retryable() );
        $this->assertSame( [ 'run_id' ], array_keys( $this->step->outputs( [] ) ) );
    }
}
