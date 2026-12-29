<?php
namespace YayMatik\Workflow\Core\Runtime;

use YayMatik\Utils\Logger;
use YayMatik\Workflow\Core\Consent\ConsentUnavailable;
use YayMatik\Workflow\Core\Data\DataItem;
use YayMatik\Workflow\Core\Data\DataRegistry;
use YayMatik\Workflow\Core\Data\GoneEntity;
use YayMatik\Workflow\Core\Data\Ref;
use YayMatik\Workflow\Core\Data\RefResolver;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Data\Type;
use YayMatik\Workflow\Core\Definition\GraphSchema;
use YayMatik\Workflow\Core\Definition\ProUsage;
use YayMatik\Workflow\Core\Definition\Validator;
use YayMatik\Workflow\Core\Email\DeliveryStatus;
use YayMatik\Workflow\Core\Steps\Action;
use YayMatik\Workflow\Core\Steps\Condition;
use YayMatik\Workflow\Core\Steps\Container;
use YayMatik\Workflow\Core\Steps\EndsRun;
use YayMatik\Workflow\Core\Steps\Field;
use YayMatik\Workflow\Core\Steps\Step;
use YayMatik\Workflow\Core\Steps\StepRegistry;
use YayMatik\Workflow\Core\Steps\StepResult;
use YayMatik\Workflow\Core\Steps\Trigger;
use YayMatik\Workflow\Core\Storage\RunStepStore;
use YayMatik\Workflow\Core\Storage\RunStore;
use YayMatik\Workflow\Core\Storage\Settings;
use YayMatik\Workflow\DataItems\CustomerData;
use YayMatik\Workflow\Triggers\CartTrigger;
use YayMatik\Workflow\Extension\Health\StepIndex;
use YayMatik\Workflow\Extension\Register\ExtensionAction;

defined( 'ABSPATH' ) || exit;

/** Runs one slice of a claimed run over its pinned version's graph, saving position and scope after each step. */
final class Executor {

    public const SLICE_SECONDS = 20;
    public const MEMORY_SHARE  = 0.8;

    /** Loop body passes a test run may make, over all its loops, when the setting allows more. */
    public const TEST_ITEMS = 20;

    /** Outcome of a container that has a first item: its body runs next. */
    private const ENTERED = 'entered';

    /** Outcome of a step that failed for a passing reason and is tried again later. */
    private const RETRY = 'retry';

    /** Outcome of an action whose due item is gone or moved: the run ends with its row. */
    private const END = 'end';

    /** A check before an action held the run until its moved date: saved, it only needs its job. */
    private const HOLD = 'hold';

    /** A check before an action found the run ended by something else: nothing more is written. */
    private const LOST = 'lost';

    /** A check before an action has to hold the run, with no queue to wake it. */
    private const NO_QUEUE = 'no_queue';

    /** Seconds before each next try: 1 minute, 5 minutes, 15 minutes, 1 hour, 3 hours. */
    private const BACKOFF = [ 60, 300, 900, 3600, 10800 ];

    /** Seconds before each try again of a check core couldn't read (2, 5, 15 minutes), whatever the step's Retries: consent, a due date. */
    public const UNAVAILABLE_BACKOFF = [ 120, 300, 900 ];

    /** Step result → `run_steps` status. */
    private const STATUS_OF = [
        StepResult::OK      => RunStepStore::STATUS_COMPLETED,
        StepResult::SKIPPED => RunStepStore::STATUS_SKIPPED,
        StepResult::FAILED  => RunStepStore::STATUS_FAILED,
        StepResult::WAIT    => RunStepStore::STATUS_WAITING,
    ];

    /** @var RunRepository */
    private $runs;

    /** @var GraphSource */
    private $graphs;

    /** @var Queue */
    private $queue;

    /** @var Workflows */
    private $workflows;

    /** @var Clock */
    private $clock;

    /** @var callable fn( string $id ): ?Step */
    private $steps;

    /** @var callable fn(): RefResolver */
    private $resolver;

    /** @var bool A container just read a new batch of items: the slice ends before its pass. */
    private $batch_read = false;

    /** @var bool The due item was read in this slice: its later actions reuse the answer. */
    private $due_checked = false;

    /** @var array The trigger config of the run's version, for its stop check. */
    private $trigger_config = [];

    /** @var bool The slice's next stop check is its first after the run resumed. */
    private $woke = false;

    /**
     * @param RunRepository $runs
     * @param GraphSource   $graphs
     * @param Queue         $queue
     * @param Workflows     $workflows
     * @param Clock         $clock
     * @param callable|null $steps     Null = `StepRegistry::get()`.
     * @param callable|null $resolver  Null = the WooCommerce one.
     */
    public function __construct( RunRepository $runs, GraphSource $graphs, Queue $queue, Workflows $workflows, Clock $clock, ?callable $steps = null, ?callable $resolver = null ) {
        $this->runs      = $runs;
        $this->graphs    = $graphs;
        $this->queue     = $queue;
        $this->workflows = $workflows;
        $this->clock     = $clock;
        $this->steps     = $steps ?? [ StepRegistry::class, 'get' ];
        $this->resolver  = $resolver ?? fn() => new RefResolver();
    }

    /**
     * Runs steps until the run ends, waits, or the slice is used up. Never throws.
     *
     * @param array $run Claimed (`running`).
     * @return string The run's status afterwards.
     */
    public function run( array $run ): string {
        $id = (int) $run['id'];
        try {
            return $this->slice( $run );
        } catch ( \Throwable $e ) {
            Logger::error( "Run {$id} failed: " . self::message( $e ), [ 'run_id' => $id ] );
            try {
                $this->runs->close_steps( $id, RunStepStore::STATUS_FAILED, self::message( $e ) );
            } finally {
                RunFailure::finish( $this->runs, $id, [ 'error' => self::message( $e ) ] );
            }
            return RunStore::STATUS_FAILED;
        }
    }

    /**
     * Step outputs' display texts (`outputs()` `display`, or an enum's option label), for `Scope::set_output_display()`.
     *
     * @param array[]  $nodes By id.
     * @param callable $steps fn( string $id ): ?Step.
     */
    public static function output_display( array $nodes, callable $steps ): callable {
        return function ( string $step_id, string $key, array $outputs, bool $html ) use ( $nodes, $steps ): ?string {
            $id     = (string) ( $nodes[ $step_id ]['data']['block'] ?? '' );
            $step   = '' === $id ? null : $steps( $id );
            $output = $step instanceof Step ? ( $step->outputs( (array) ( $nodes[ $step_id ]['data']['config'] ?? [] ) )[ $key ] ?? null ) : null;
            if ( isset( $output['display'] ) ) {
                return (string) ( $output['display'] )( $outputs, $html );
            }
            if ( isset( $output['type'] ) && $output['type']->is( Type::MONEY ) && is_numeric( $outputs[ $key ] ?? null ) ) {
                return DataItem::money( (float) $outputs[ $key ], '', $html );
            }
            if ( ! isset( $output['options'] ) || ! $output['type']->is( Type::ENUM ) || ! is_scalar( $outputs[ $key ] ?? null ) ) {
                return null;
            }
            $options = $output['options'];
            return DataItem::display(
                [
                    'type'    => DataItem::TYPE_ENUM,
                    'display' => null,
                    'value'   => fn() => $outputs[ $key ],
                    'options' => is_callable( $options ) ? $options : fn() => $options,
                ],
                null,
                $html
            );
        };
    }

    /**
     * Why the run's trigger stops it now, or null to go on.
     *
     * @param array    $run
     * @param callable $steps  fn( string $id ): ?Step.
     * @param array    $config The trigger node's config in the run's version.
     * @param bool     $woke   The first check after the run resumed.
     */
    public static function stop_reason( array $run, callable $steps, array $config, bool $woke ): ?string {
        $trigger = $steps( (string) ( $run['trigger_id'] ?? '' ) );
        return $trigger instanceof Trigger ? $trigger->stop_reason( (string) ( $run['subject'] ?? '' ), $config, $woke ) : null;
    }

    /**
     * This slice's stop check; only its first counts as just woken.
     *
     * @param array $run
     */
    private function stop( array $run ): ?string {
        $woke       = $this->woke;
        $this->woke = false;
        return self::stop_reason( $run, $this->steps, $this->trigger_config, $woke );
    }

    /**
     * Transactional-only when the run's workflow and every run that called it have the switch on and none began with a
     * cart trigger: a cart reminder must not reach an unsubscribed shopper through a called workflow, nor through a run
     * pinned to a cart version of a workflow switched on later.
     *
     * @param array $run
     */
    private function transactional( array $run ): bool {
        for ( $depth = 0; $run && $depth <= Dispatcher::MAX_DEPTH; ++$depth ) {
            if ( ( $this->steps )( (string) ( $run['trigger_id'] ?? '' ) ) instanceof CartTrigger
                || empty( $this->workflows->find( (int) $run['workflow_id'] )['settings']['transactional'] ) ) {
                return false;
            }
            $parent = (int) ( $run['parent_run_id'] ?? 0 );
            if ( ! $parent ) {
                return true;
            }
            $run = $this->runs->find_run( $parent );
        }
        return false;
    }

    private function slice( array $run ): string {
        $this->due_checked = ! empty( $run[ DueCheck::READ ] );
        $id                = (int) $run['id'];
        $graph             = $this->graphs->graph( (int) $run['version_id'] );
        if ( ! $graph || ! is_array( $graph['nodes'] ?? null ) ) {
            return $this->fail( $id, null, null, __( 'The workflow version this run started on no longer exists.', 'yaymatik-automation-for-woocommerce' ) );
        }
        $this->trigger_config = (array) ( GraphSchema::trigger( $graph['nodes'] )['data']['config'] ?? [] );
        // A stored position (a queue, or a replay's marker) means the run went on after time passed since its trigger.
        $this->woke = ! empty( $run['position'] );
        $nodes      = GraphSchema::by_id( $graph['nodes'] );
        $edges      = is_array( $graph['edges'] ?? null ) ? $graph['edges'] : [];
        $scope      = Scope::from_array( is_array( $run['scope'] ?? null ) ? $run['scope'] : [], ( $this->resolver )() );
        $test       = RunStore::MODE_TEST === ( $run['mode'] ?? '' );
        $scope->set_test( $test );
        // Read each slice: a waiting run follows the switch as it is when it resumes.
        $scope->set_transactional( $this->transactional( $run ) );
        $scope->set_workflow( (int) ( $run['workflow_id'] ?? 0 ) );
        $trigger = ( $this->steps )( (string) ( $run['trigger_id'] ?? '' ) );
        $scope->set_trigger( $trigger instanceof Trigger ? $trigger->configured( (array) ( GraphSchema::trigger( $graph['nodes'] )['data']['config'] ?? [] ) ) : null );
        $scope->set_output_display( self::output_display( $nodes, $this->steps ) );
        // A run with no saved queue walks from its trigger, so its marker waits for the step it names.
        $saved    = is_array( $run['position']['queue'] ?? null );
        $position = self::position( $run['position'] ?? null, $edges, $graph['nodes'] );
        // A test never goes on later: its pinned draft may change before a next slice.
        $can_slice = ! $test && $this->queue->available();

        while ( $position['queue'] || $position['frames'] ) {
            // A test runs the latest saved version, often of a workflow never turned on.
            if ( ! $test && ! $this->workflows->is_active( (int) $run['workflow_id'] ) ) {
                return $this->cancel( $id, $position, $scope, Cancellation::turned_off() );
            }
            $reason = $test ? null : $this->stop( $run );
            if ( null !== $reason ) {
                return $this->cancel( $id, $position, $scope, $reason );
            }
            $this->batch_read = false;
            if ( ! $position['queue'] ) {
                $ended = $this->next_item( $id, $nodes, $edges, $scope, $position );
                if ( null !== $ended ) {
                    return $ended;
                }
            } else {
                $step_id   = $position['queue'][0];
                $iteration = self::iteration( $position );
                $node      = $nodes[ $step_id ] ?? null;
                $step      = $node ? ( $this->steps )( (string) ( $node['data']['block'] ?? '' ) ) : null;
                $step      = $step instanceof Step && Step::KIND_TRIGGER !== $step->kind() ? $step : null;
                $row       = $this->runs->step( $id, $step_id, $iteration );
                $this->set_loop( $nodes, $position, $scope );
                $reopened = null;
                if ( isset( $position['retry'] ) ) {
                    // A stale marker (another step's, or a row that finished) is dropped.
                    $marked   = $row && (int) $position['retry']['row'] === (int) $row['id'] && ! in_array( $row['status'], [ RunStepStore::STATUS_COMPLETED, RunStepStore::STATUS_SKIPPED, RunStepStore::STATUS_CANCELLED ], true );
                    $reopened = $marked ? $row : null;
                }
                // A run that started on YayMatik Pro stops before a step this site can't run as written; a second try too.
                if ( $node && ( ! $row || $reopened ) && ProUsage::node( $node ) ) {
                    return $this->cancel( $id, $position, $scope, __( 'Needs YayMatik Pro.', 'yaymatik-automation-for-woocommerce' ) );
                }
                if ( $reopened ) {
                    // A replay counts its tries again from the first; a hold spent none.
                    if ( ! empty( $position['retry']['replay'] ) ) {
                        $reopened['attempt'] = 1;
                    } else {
                        $reopened['attempt'] = (int) $row['attempt'] + ( empty( $position['retry']['hold'] ) ? 1 : 0 );
                    }
                    // The marker only says the step hasn't started this try: it goes before the step does, so a crash during it reads as "Interrupted".
                    if ( ! $this->runs->reopen_step( (int) $row['id'], $reopened['attempt'] ) ) {
                        throw new \RuntimeException( esc_html__( 'Could not save the step result.', 'yaymatik-automation-for-woocommerce' ) );
                    }
                    unset( $position['retry'] );
                    $this->runs->save_run(
                        $id,
                        [
                            'position'   => $position,
                            'scope'      => $scope->to_array(),
                            'wait_until' => null,
                        ]
                    );
                } elseif ( isset( $position['retry'] ) && $saved ) {
                    unset( $position['retry'] );
                }
                $outcome = $this->outcome(
                    $run,
                    [
                        'nodes' => $graph['nodes'],
                        'edges' => $edges,
                    ],
                    $step_id,
                    $iteration,
                    implode( '.', array_map( fn( array $frame ) => (int) ( $frame['index'] ?? 0 ), $position['frames'] ) ),
                    $node,
                    $step,
                    $reopened ? null : $row,
                    $scope,
                    $position,
                    $reopened
                );

                if ( self::HOLD === $outcome['status'] ) {
                    return $this->held( $run, $position, $scope, $outcome );
                }
                if ( self::LOST === $outcome['status'] ) {
                    return (string) $outcome['run'];
                }
                if ( self::NO_QUEUE === $outcome['status'] ) {
                    return $this->no_queue( $run, $position, $scope, $outcome );
                }
                if ( self::RETRY === $outcome['status'] ) {
                    return $this->retry_wait( $run, $position, $scope, $outcome );
                }
                if ( self::END === $outcome['status'] ) {
                    return $this->cancel( $id, $position, $scope, (string) $outcome['error'] );
                }
                if ( RunStepStore::STATUS_WAITING === $outcome['status'] ) {
                    return $this->wait( $run, $position, $scope, $outcome );
                }
                if ( RunStepStore::STATUS_FAILED === $outcome['status'] && ( ! $step || Step::ON_ERROR_CONTINUE !== ( $node['data']['onError'] ?? $step->on_error() ) ) ) {
                    return $this->fail( $id, $position, $scope, (string) $outcome['error'] );
                }

                $rest = array_slice( $position['queue'], 1 );
                if ( self::ENTERED === $outcome['status'] && self::at_limit( $scope, $node, $position['iterations'] ) ) {
                    $this->runs->finish_step( (int) $outcome['row'], RunStepStore::STATUS_COMPLETED, self::count_output( $step, $node, 0 ) + self::cap_mark( $scope ), self::limit_note( $scope ), self::exit_handle( $step, $node ) );
                    $scope->set_step_outputs( $step_id, self::count_output( $step, $node, 0 ) );
                    $position['queue'] = array_merge( $rest, self::past( $edges, $step_id, $node, $step ) );
                } elseif ( self::ENTERED === $outcome['status'] ) {
                    $scope->forget_step_outputs( self::body_steps( $edges, $step_id ) );
                    $position['frames'][] = [
                        'step'      => $step_id,
                        'iteration' => ++$position['iterations'],
                        'index'     => 1,
                        'state'     => $outcome['state'],
                        'after'     => $rest,
                    ];
                    $position['queue']    = self::children( $edges, $step_id, Container::BODY );
                } elseif ( RunStepStore::STATUS_COMPLETED === $outcome['status'] ) {
                    $scope->set_step_outputs( $step_id, $outcome['output'] );
                    if ( $step instanceof EndsRun ) {
                        return $this->end( $id, $nodes, $position, $scope, $step->reason( $step->sanitize( (array) ( $node['data']['config'] ?? [] ) ) ) );
                    }
                    $next              = $step instanceof Container ? self::past( $edges, $step_id, $node, $step ) : self::children( $edges, $step_id, $outcome['handle'] );
                    $position['queue'] = array_merge( $rest, $next );
                } else {
                    if ( ! empty( $outcome['sample'] ) ) {
                        $this->sample_outputs( $scope, $step_id, $node, $step );
                    }
                    $position['queue'] = array_merge( $rest, self::past( $edges, $step_id, $node, $step ) );
                }
            }

            $fields = [
                'position'   => $position,
                'scope'      => $scope->to_array(),
                'wait_until' => null,
            ];
            $yield  = ( $position['queue'] || $position['frames'] ) && $can_slice && ( $this->batch_read || $this->clock->elapsed() >= self::SLICE_SECONDS || $this->clock->memory() >= self::MEMORY_SHARE );
            if ( $yield ) {
                $fields['status'] = RunStore::STATUS_QUEUED;
            }
            $this->runs->save_run( $id, $fields );
            if ( $yield ) {
                if ( ! $this->queue->enqueue( $id ) ) {
                    Logger::error( "Run {$id}: could not queue its next slice.", [ 'run_id' => $id ] );
                }
                return RunStore::STATUS_QUEUED;
            }
        }

        $this->runs->save_run(
            $id,
            [
                'status'     => RunStore::STATUS_COMPLETED,
                'position'   => $position,
                'scope'      => $scope->to_array(),
                'wait_until' => null,
            ]
        );
        return RunStore::STATUS_COMPLETED;
    }

    /**
     * The saved cursor: pending step ids (a tree needs no visited set), the loops it is in (innermost last), the last iteration taken.
     *
     * @param mixed   $stored
     * @param array[] $edges
     * @param array[] $nodes
     * @return array{queue: string[], frames: array[], iterations: int, retry?: array{row: int, replay?: bool, hold?: bool}}
     */
    private static function position( $stored, array $edges, array $nodes ): array {
        // The row whose next try is due, or whose replay starts: it stays until that try starts.
        $retry = isset( $stored['retry']['row'] ) ? [
            'retry' => [ 'row' => (int) $stored['retry']['row'] ] + array_fill_keys(
                array_keys(
                    array_filter(
                        array_intersect_key(
                            $stored['retry'],
                            [
                                'replay' => 1,
                                'hold'   => 1,
                            ]
                        )
                    )
                ),
                true
            ),
        ] : [];
        if ( ! is_array( $stored['queue'] ?? null ) ) {
            return [
                'queue'      => self::children( $edges, (string) ( GraphSchema::trigger( $nodes )['id'] ?? '' ) ),
                'frames'     => [],
                'iterations' => 0,
            ] + $retry;
        }
        // A run saved by 1.0 has only its queue.
        return [
            'queue'      => array_values( array_map( 'strval', $stored['queue'] ) ),
            'frames'     => is_array( $stored['frames'] ?? null ) ? array_values( $stored['frames'] ) : [],
            'iterations' => (int) ( $stored['iterations'] ?? 0 ),
        ] + $retry;
    }

    /**
     * The loop iteration steps run in now; 0 outside a loop.
     *
     * @param array $position
     */
    private static function iteration( array $position ): int {
        $frames = $position['frames'];
        return $frames ? (int) end( $frames )['iteration'] : 0;
    }

    /**
     * Gives the scope the item of every loop the step is in and the innermost's index, or none outside loops.
     *
     * @param array[] $nodes
     * @param array   $position
     * @param Scope   $scope
     */
    private function set_loop( array $nodes, array $position, Scope $scope ): void {
        $frames = $position['frames'];
        $items  = [];
        foreach ( $frames as $frame ) {
            $step    = ( $this->steps )( (string) ( $nodes[ $frame['step'] ]['data']['block'] ?? '' ) );
            $items[] = $step instanceof Container ? $step->item( (array) $frame['state'] ) : null;
        }
        $last = $frames ? end( $frames ) : null;
        $scope->set_loop( $items, $last ? (int) ( $last['index'] ?? 0 ) : 0 );
    }

    /**
     * Ids of the steps inside a container's body, nested containers' bodies included.
     *
     * @param array[] $edges
     * @param string  $container
     * @return string[]
     */
    private static function body_steps( array $edges, string $container ): array {
        $found = [];
        $queue = self::children( $edges, $container, Container::BODY );
        while ( $queue ) {
            $id = array_shift( $queue );
            if ( isset( $found[ $id ] ) ) {
                continue;
            }
            $found[ $id ] = true;
            foreach ( $edges as $edge ) {
                if ( ( $edge['source'] ?? '' ) === $id ) {
                    $queue[] = (string) $edge['target'];
                }
            }
        }
        return array_map( 'strval', array_keys( $found ) );
    }

    /**
     * A finished container's `count` output: the items whose pass started; none when the step doesn't declare it.
     *
     * @param Step|null  $step
     * @param array|null $node
     * @param int        $count
     */
    private static function count_output( ?Step $step, ?array $node, int $count ): array {
        if ( ! $step ) {
            return [];
        }
        try {
            $config = $step->sanitize( (array) ( $node['data']['config'] ?? [] ) );
        } catch ( \Throwable $e ) {
            return [];
        }
        return array_intersect_key( [ 'count' => $count ], $step->outputs( $config ) );
    }

    /**
     * The path a finished container goes on by: its one handle besides the body; null when it has several or none.
     *
     * @param Step|null  $step
     * @param array|null $node
     */
    private static function exit_handle( ?Step $step, ?array $node ): ?string {
        if ( ! $step ) {
            return null;
        }
        try {
            $config = $step->sanitize( (array) ( $node['data']['config'] ?? [] ) );
        } catch ( \Throwable $e ) {
            return null;
        }
        $exits = array_values( array_diff( array_map( 'strval', array_keys( $step->handles( $config ) ) ), [ Container::BODY ] ) );
        return 1 === count( $exits ) ? $exits[0] : null;
    }

    /**
     * Whether a loop stops before its next item; a live run of a loop with `data.allItems` (a broadcast's) never does.
     *
     * @param Scope $scope
     * @param array $node
     * @param int   $iterations
     */
    private static function at_limit( Scope $scope, array $node, int $iterations ): bool {
        if ( ! $scope->is_test() && ! empty( $node['data']['allItems'] ) ) {
            return false;
        }
        return $iterations >= self::item_limit( $scope );
    }

    /**
     * Body passes one run may start, over all its loops.
     *
     * @param Scope $scope
     */
    private static function item_limit( Scope $scope ): int {
        $limit = (int) Settings::get( 'loop_item_limit' );
        return $scope->is_test() ? min( $limit, self::TEST_ITEMS ) : $limit;
    }

    /**
     * Whether the test cap, not the setting, is the run's limit.
     *
     * @param Scope $scope
     */
    private static function test_capped( Scope $scope ): bool {
        return $scope->is_test() && self::TEST_ITEMS < (int) Settings::get( 'loop_item_limit' );
    }

    /**
     * @param Scope $scope
     */
    private static function limit_note( Scope $scope ): string {
        if ( self::test_capped( $scope ) ) {
            /* translators: %d: most loop items a test run goes through */
            return sprintf( __( 'Test run: stopped at %d loop items.', 'yaymatik-automation-for-woocommerce' ), self::TEST_ITEMS );
        }
        /* translators: %d: most loop items one run may go through */
        return sprintf( __( 'Stopped at %d items, the limit per run (Settings).', 'yaymatik-automation-for-woocommerce' ), self::item_limit( $scope ) );
    }

    /**
     * The row mark of a loop the test cap closed.
     *
     * @param Scope $scope
     */
    private static function cap_mark( Scope $scope ): array {
        return self::test_capped( $scope ) ? [ RunStepStore::TEST_MARK => 'items' ] : [];
    }

    /**
     * In a test, a skipped extension action's made-up outputs, so later steps still read values; its row keeps none.
     *
     * @param Scope      $scope
     * @param string     $step_id
     * @param array|null $node
     * @param Step|null  $step
     */
    private function sample_outputs( Scope $scope, string $step_id, ?array $node, ?Step $step ): void {
        if ( ! $step instanceof Action ) {
            return;
        }
        try {
            $config = $step->sanitize( (array) ( $node['data']['config'] ?? [] ) );
            $scope->set_step_outputs( $step_id, array_intersect_key( $step->sample_outputs( $config ), $step->outputs( $config ) ) );
        } catch ( \Throwable $e ) {
            Logger::error( "Test run: no sample outputs for step {$step_id}: " . self::message( $e ) );
        }
    }

    /**
     * Ends a pass of the innermost container's body: starts its next item, or ends the container and goes on after it.
     *
     * @param int     $id
     * @param array[] $nodes
     * @param array[] $edges
     * @param Scope   $scope
     * @param array   $position
     * @return string|null The run's status when it ends here.
     */
    private function next_item( int $id, array $nodes, array $edges, Scope $scope, array &$position ): ?string {
        $frames   = $position['frames'];
        $frame    = end( $frames );
        $block    = (string) ( $nodes[ $frame['step'] ]['data']['block'] ?? '' );
        $step     = ( $this->steps )( $block );
        $config   = (array) ( $nodes[ $frame['step'] ]['data']['config'] ?? [] );
        $state    = null;
        $status   = RunStepStore::STATUS_COMPLETED;
        $error    = null;
        $inactive = $step instanceof Container ? null : StepIndex::inactive( $block );
        $note     = null;
        try {
            if ( $inactive ) {
                $status = RunStepStore::STATUS_SKIPPED;
                /* translators: %s: plugin name, e.g. "YayMail" */
                $error = sprintf( __( '%s isn’t active.', 'yaymatik-automation-for-woocommerce' ), $inactive['plugin'] );
            } elseif ( ! $step instanceof Container ) {
                /* translators: %s: step type id */
                throw new \RuntimeException( esc_html( sprintf( __( 'Step type "%s" is not available.', 'yaymatik-automation-for-woocommerce' ), $block ) ) );
            } else {
                $config = $step->sanitize( $config );
                $state  = $step->next( $scope, $config, (array) $frame['state'] );
            }
        } catch ( GoneEntity $gone ) {
            $status = RunStepStore::STATUS_SKIPPED;
            $error  = self::gone_message( $gone );
        } catch ( \Throwable $e ) {
            $status = RunStepStore::STATUS_FAILED;
            $error  = self::message( $e );
        }

        // Asked first, so a list that ends exactly at the limit isn't reported as cut short.
        if ( null !== $state && self::at_limit( $scope, $nodes[ $frame['step'] ], $position['iterations'] ) ) {
            $state = null;
            $note  = self::limit_note( $scope );
        }
        if ( null !== $state ) {
            $scope->forget_step_outputs( self::body_steps( $edges, (string) $frame['step'] ) );
            array_pop( $position['frames'] );
            $frame['state']       = $state;
            $frame['iteration']   = ++$position['iterations'];
            $frame['index']       = (int) ( $frame['index'] ?? 0 ) + 1;
            $position['frames'][] = $frame;
            $position['queue']    = self::children( $edges, (string) $frame['step'], Container::BODY );
            $this->batch_read     = $step->batch_read( $state );
            return null;
        }
        array_pop( $position['frames'] );
        $row    = $this->runs->step( $id, (string) $frame['step'], self::iteration( $position ) );
        $output = RunStepStore::STATUS_COMPLETED === $status ? self::count_output( $step, $nodes[ $frame['step'] ] ?? null, (int) ( $frame['index'] ?? 0 ) ) : [];
        if ( $row ) {
            $this->runs->finish_step( (int) $row['id'], $status, null === $note ? $output : $output + self::cap_mark( $scope ), $error ?? $note, RunStepStore::STATUS_COMPLETED === $status ? self::exit_handle( $step, $nodes[ $frame['step'] ] ?? null ) : null );
        }
        if ( RunStepStore::STATUS_COMPLETED === $status ) {
            $scope->set_step_outputs( (string) $frame['step'], $output );
        }
        if ( RunStepStore::STATUS_FAILED === $status && ( ! $step instanceof Container || Step::ON_ERROR_CONTINUE !== $step->on_error() ) ) {
            // Saved as it was before this call.
            $position['frames'][] = $frame;
            return $this->fail( $id, $position, $scope, (string) $error );
        }
        $position['queue'] = array_merge( (array) $frame['after'], self::past( $edges, (string) $frame['step'], $nodes[ $frame['step'] ] ?? null, $step instanceof Container ? $step : null ) );
        return null;
    }

    /**
     * The step's `status`, `output`, `error`, `until`, from its stored row or by running it.
     *
     * @param array      $run
     * @param array      $graph
     * @param string     $step_id
     * @param int        $iteration
     * @param string     $path      Item positions of the loops the step is in, e.g. `3.1`.
     * @param array|null $node
     * @param Step|null  $step      Null when unknown or not runnable.
     * @param array|null $row       From an earlier slice.
     * @param Scope      $scope
     * @param array      $position
     * @param array|null $reopened  The row of a second try or replay, already reopened: the step runs on it again.
     */
    private function outcome( array $run, array $graph, string $step_id, int $iteration, string $path, ?array $node, ?Step $step, ?array $row, Scope $scope, array $position, ?array $reopened = null ): array {
        $run_id = (int) $run['id'];
        // A step with a row already ran: its stored result applies, so a finished step never runs twice.
        if ( $row ) {
            // An email's delivery status, a test's mark and a step's detail are run detail, not values for later steps.
            $output = array_diff_key(
                (array) $row['output'],
                [
                    'delivery'              => true,
                    RunStepStore::TEST_MARK => true,
                    RunStepStore::DETAIL    => true,
                ]
            );
            switch ( $row['status'] ) {
                case RunStepStore::STATUS_RUNNING:
                    // Still running from an earlier slice: it was interrupted, and its error policy applies.
                    $error = __( 'Interrupted.', 'yaymatik-automation-for-woocommerce' );
                    // The output stays: an email's mark says the mail went, so a replay doesn't send it again.
                    $this->runs->finish_step( (int) $row['id'], RunStepStore::STATUS_FAILED, (array) $row['output'], $error );
                    return self::result( RunStepStore::STATUS_FAILED, [], $error );
                case RunStepStore::STATUS_WAITING:
                    $until = empty( $run['wait_until'] ) ? 0 : (int) strtotime( $run['wait_until'] . ' UTC' );
                    if ( ! $until ) {
                        // The run was never saved as waiting (crash right after the step): its time is unknown.
                        $error = __( 'Interrupted.', 'yaymatik-automation-for-woocommerce' );
                        $this->runs->finish_step( (int) $row['id'], RunStepStore::STATUS_FAILED, [], $error );
                        return self::result( RunStepStore::STATUS_FAILED, [], $error );
                    }
                    if ( $until > $this->clock->now() ) {
                        // Woken early: wait again until the same time.
                        $outcome        = self::result( RunStepStore::STATUS_WAITING, $output, null, $until );
                        $outcome['row'] = (int) $row['id'];
                        return $outcome;
                    }
                    // Woken after its wait: the step is done.
                    $this->runs->finish_step( (int) $row['id'], RunStepStore::STATUS_COMPLETED, (array) $row['output'] );
                    return self::result( RunStepStore::STATUS_COMPLETED, $output );
                default:
                    $outcome = self::result( (string) $row['status'], $output, $row['error'] );
                    if ( RunStepStore::STATUS_COMPLETED === $row['status'] ) {
                        $outcome['handle'] = self::stored_handle( $row, $step );
                    }
                    return $outcome;
            }
        }

        // A sanitize() that throws still gets a row (with the raw config), so run history names the step.
        $config = is_array( $node['data']['config'] ?? null ) ? $node['data']['config'] : [];
        $broken = null;
        try {
            $config = $step ? $step->sanitize( $config ) : $config;
        } catch ( \Throwable $e ) {
            $broken = StepResult::failed( self::message( $e ) );
        }
        $item   = $scope->loop_item();
        $input  = $step && ! $broken ? Field::seal_all( $step->fields(), $config ) : $config;
        $row_id = $reopened ? (int) $reopened['id'] : $this->runs->start_step( $run_id, $step_id, $iteration, $item ? $input + [ RunStepStore::ITEM_KEY => $item->key() ] : $input, $path );
        if ( ! $row_id ) {
            throw new \RuntimeException( esc_html__( 'Could not save the step result.', 'yaymatik-automation-for-woocommerce' ) );
        }

        $key = StepKey::of( $row_id, (string) $run['started_at'] );
        $scope->set_current_step( $run_id, $step_id, $key, $path, $reopened ? (array) $reopened['output'] : null );
        $scope->set_fields( Validator::fields( $graph, $step_id, $scope->trigger() ) );
        $state = null;
        $enter = $step instanceof Container ? function () use ( $step, $config, $scope, &$state ): StepResult {
            $state = $step->next( $scope, $config, null );
            // No items: the container's own result, which takes its other paths.
            return null === $state ? $step->run( $scope, $config ) : StepResult::ok();
        } : null;
        // A test run asks an action with effects for its test instead, after the same setting checks.
        $gated = $scope->is_test() && $step instanceof Action && $step->has_effects();
        if ( ! $broken && ! $this->due_checked && $step instanceof Action && $step->has_effects() ) {
            $due = ( new DueCheck( $this->runs, $this->graphs, $this->queue, $this->clock, $this->steps ) )->before_action( $run, $scope, $position, $row_id );
            if ( isset( $due['cancel'] ) ) {
                $outcome        = self::result( self::END, [], $due['cancel'] );
                $outcome['row'] = $row_id;
                return $outcome;
            }
            if ( isset( $due['hold'] ) || isset( $due['lost'] ) || isset( $due['no_queue'] ) ) {
                $outcome        = self::result( isset( $due['hold'] ) ? self::HOLD : ( isset( $due['lost'] ) ? self::LOST : self::NO_QUEUE ), [], null, (int) ( $due['hold'] ?? 0 ) );
                $outcome['row'] = $row_id;
                $outcome['run'] = $due['lost'] ?? null;
                return $outcome;
            }
            $broken            = $due['result'] ?? null;
            $this->due_checked = null === $broken;
        }
        DeliveryStatus::start( $key );
        $result   = $broken ?? self::run_step( $node, $step, $config, $scope, Validator::variable_paths( $graph, $step_id ), $enter, $gated );
        $delivery = DeliveryStatus::finish( $key );
        $mark     = $gated && ! $broken && $result->is_ok() ? 'effect' : null;
        if ( $scope->is_test() && $result->is_wait() ) {
            $result = StepResult::ok( $result->outputs() );
            $mark   = 'wait';
        }
        $tries   = $reopened ? (int) $reopened['attempt'] : 1;
        $retries = (int) ( $node['data']['retries'] ?? 0 );
        // Past its own tries, a check that couldn't be read still has what is left of the step's Retries, as any passing failure.
        $unavailable = $result->is_failed() && $result->is_unavailable() && ! $scope->is_test() && ( $tries <= count( self::UNAVAILABLE_BACKOFF ) || $tries <= $retries ) && $this->queue->available();
        if ( $unavailable || ( $result->is_failed() && $result->retry() && ! $scope->is_test() && ! $broken && $step && $step->retryable() && $tries <= $retries && $this->queue->available() ) ) {
            $delay          = $unavailable && $tries <= count( self::UNAVAILABLE_BACKOFF ) ? self::UNAVAILABLE_BACKOFF[ $tries - 1 ] : self::BACKOFF[ min( $tries, count( self::BACKOFF ) ) - 1 ];
            $outcome        = self::result( self::RETRY, [], $result->message(), $this->clock->now() + $delay );
            $outcome['row'] = $row_id;
            return $outcome;
        }
        if ( null !== $state && $result->is_ok() ) {
            // The row stays running while the container runs its items; the last one finishes it.
            $outcome          = self::result( self::ENTERED, [] );
            $outcome['row']   = $row_id;
            $outcome['state'] = $state;
            return $outcome;
        }
        $status   = self::STATUS_OF[ $result->status() ];
        $output   = $result->is_ok() || $result->is_wait() ? array_intersect_key( $result->outputs(), $step ? $step->outputs( $config ) : [] ) : [];
        $error    = $result->is_skipped() || $result->is_failed() ? $result->message() : null;
        $delivery = $delivery ?? self::kept_delivery( $reopened );
        $stored   = $delivery ? $output + [ 'delivery' => $delivery ] : $output;
        if ( $result->detail() ) {
            $stored[ RunStepStore::DETAIL ] = $result->detail();
        }
        if ( null !== $mark ) {
            $stored[ RunStepStore::TEST_MARK ] = $mark;
        }
        $this->runs->finish_step( $row_id, $status, $stored, $error, $result->handle() );
        $outcome           = self::result( $status, $output, $error, $result->until() );
        $outcome['row']    = $row_id;
        $outcome['handle'] = $result->handle();
        // An extension's handle may skip only because it is a test, and its next steps would read nothing; a core action skips for a real reason.
        $outcome['sample'] = $gated && $result->is_skipped() && $step instanceof ExtensionAction;
        return $outcome;
    }

    /**
     * The mark a step's earlier try left, when this try reported none: a send that went stays on the row; a failed one doesn't.
     *
     * @param array|null $reopened
     */
    private static function kept_delivery( ?array $reopened ): ?array {
        $delivery = $reopened['output']['delivery'] ?? null;
        return is_array( $delivery ) && ! in_array( $delivery['status'] ?? '', [ DeliveryStatus::FAILED, DeliveryStatus::BOUNCED ], true ) ? $delivery : null;
    }

    /**
     * Never throws: an unknown or invalid step fails, a deleted entity skips it, any other error fails it.
     *
     * @param array|null    $node
     * @param Step|null     $step
     * @param array         $config
     * @param Scope         $scope
     * @param callable      $variables
     * @param callable|null $act
     * @param bool          $test_only Calls the action's `test()` in place of `run()`.
     */
    private static function run_step( ?array $node, ?Step $step, array $config, Scope $scope, callable $variables, ?callable $act = null, bool $test_only = false ): StepResult {
        if ( ! $step ) {
            $block    = (string) ( $node['data']['block'] ?? '' );
            $inactive = StepIndex::inactive( $block );
            if ( $inactive ) {
                // The plugin is off: the run goes on without this step.
                /* translators: %s: plugin name, e.g. "YayMail" */
                return StepResult::skipped( sprintf( __( '%s isn’t active.', 'yaymatik-automation-for-woocommerce' ), $inactive['plugin'] ) );
            }
            /* translators: %s: step type id */
            return StepResult::failed( sprintf( __( 'Step type "%s" is not available.', 'yaymatik-automation-for-woocommerce' ), $block ) );
        }
        try {
            $off = $step->inactive_plugin( $config );
            if ( $off ) {
                // Its rule's data is gone with the plugin: the path ends here, as when the step's own plugin is off.
                /* translators: %s: plugin name, e.g. "YayPricing" */
                return StepResult::skipped( sprintf( __( '%s isn’t active.', 'yaymatik-automation-for-woocommerce' ), $off ) );
            }
            $valid = $step->validate( $config );
            if ( true === $valid ) {
                $valid = $step->context_error( $config, self::available( $scope ), $scope->fields(), $variables ) ?? true;
            }
            if ( true !== $valid ) {
                /* translators: %s: what is wrong with the step's settings */
                return StepResult::failed( sprintf( __( 'Invalid settings: %s', 'yaymatik-automation-for-woocommerce' ), is_wp_error( $valid ) ? $valid->get_error_message() : '' ) );
            }
            if ( $act ) {
                return $act();
            }
            $result = $test_only && $step instanceof Action ? $step->test( $scope, $config ) : $step->run( $scope, $config );
            // A wait can't carry a handle: a step with handles finishes by choosing one.
            if ( ( $result->is_ok() || $result->is_wait() ) && ! self::declares( $step, $config, $result->handle() ) ) {
                return StepResult::failed(
                    null === $result->handle()
                        ? __( 'The step didn’t choose a path.', 'yaymatik-automation-for-woocommerce' )
                        /* translators: %s: handle id, e.g. "then" */
                        : sprintf( __( 'The step chose a path it doesn’t have: "%s".', 'yaymatik-automation-for-woocommerce' ), $result->handle() )
                );
            }
            return $result;
        } catch ( GoneEntity $gone ) {
            return StepResult::skipped( self::gone_message( $gone ) );
        } catch ( ConsentUnavailable $e ) {
            return StepResult::unavailable( ConsentUnavailable::step_message() );
        } catch ( \Throwable $e ) {
            return StepResult::failed( self::message( $e ) );
        }
    }

    /**
     * Data item ids the run's trigger holds a ref for, plus the ones always there.
     *
     * @param Scope $scope
     */
    private static function available( Scope $scope ): array {
        $refs = array_filter( (array) $scope->get( 'trigger' ), fn( $value ) => $value instanceof Ref );
        return array_values( array_unique( array_merge( array_keys( $refs ), DataRegistry::ALWAYS, $scope->loop_provides() ) ) );
    }

    /**
     * An exception's message as plain text: messages are escaped where they are thrown, and the run history
     * escapes what it shows.
     *
     * @param \Throwable $e
     */
    private static function message( \Throwable $e ): string {
        return htmlspecialchars_decode( $e->getMessage(), ENT_QUOTES );
    }

    /**
     * "Order no longer exists."; an account is a person, so "The customer was deleted."
     *
     * @param GoneEntity $gone
     */
    public static function gone_message( GoneEntity $gone ): string {
        if ( CustomerData::ID === $gone->ref()->type() && 0 === strpos( $gone->ref()->id(), 'user:' ) ) {
            return __( 'The customer was deleted.', 'yaymatik-automation-for-woocommerce' );
        }
        $entity = DataRegistry::entities()[ $gone->ref()->type() ] ?? null;
        /* translators: %s: what was deleted, e.g. "Order" or order:12 */
        return sprintf( __( '%s no longer exists.', 'yaymatik-automation-for-woocommerce' ), $entity ? $entity->label() : $gone->ref()->type() );
    }

    /**
     * Pauses the run until the step's `until`. Without a queue nothing could wake it, so it fails.
     *
     * @param array $run
     * @param array $position
     * @param Scope $scope
     * @param array $outcome
     */
    private function wait( array $run, array $position, Scope $scope, array $outcome ): string {
        $id    = (int) $run['id'];
        $until = (int) $outcome['until'];
        if ( ! $this->queue->available() ) {
            return $this->no_queue( $run, $position, $scope, $outcome );
        }
        $this->runs->save_run(
            $id,
            [
                'status'     => RunStore::STATUS_WAITING,
                'wait_until' => gmdate( 'Y-m-d H:i:s', $until ),
                'position'   => $position,
                'scope'      => $scope->to_array(),
            ]
        );
        // Turned off or stopped while the step ran: Cancellation only finds runs already saved as waiting.
        if ( ! $this->workflows->is_active( (int) $run['workflow_id'] ) ) {
            return $this->cancel( $id, $position, $scope, Cancellation::turned_off() );
        }
        $reason = $this->stop( $run );
        if ( null !== $reason ) {
            return $this->cancel( $id, $position, $scope, $reason );
        }
        if ( ! $this->queue->enqueue( $id, $until ) ) {
            Logger::error( "Run {$id}: could not queue the end of its wait.", [ 'run_id' => $id ] );
        }
        return RunStore::STATUS_WAITING;
    }

    /**
     * Fails the step and the run: with no queue, nothing would wake it.
     *
     * @param array $run
     * @param array $position
     * @param Scope $scope
     * @param array $outcome
     */
    private function no_queue( array $run, array $position, Scope $scope, array $outcome ): string {
        $error = __( 'This run can\'t wait: Action Scheduler is not available.', 'yaymatik-automation-for-woocommerce' );
        $this->runs->finish_step( (int) $outcome['row'], RunStepStore::STATUS_FAILED, [], $error );
        return $this->fail( (int) $run['id'], $position, $scope, $error );
    }

    /**
     * Wakes a run the check before an action held, once it is still active: the hold itself is saved.
     *
     * @param array $run
     * @param array $position
     * @param Scope $scope
     * @param array $outcome
     */
    private function held( array $run, array $position, Scope $scope, array $outcome ): string {
        $id                = (int) $run['id'];
        $position['retry'] = [
            'row'  => (int) $outcome['row'],
            'hold' => true,
        ];
        // Turned off or stopped while the check ran: Cancellation only finds runs already saved as waiting.
        if ( ! $this->workflows->is_active( (int) $run['workflow_id'] ) ) {
            return $this->cancel( $id, $position, $scope, Cancellation::turned_off() );
        }
        $reason = $this->stop( $run );
        if ( null !== $reason ) {
            return $this->cancel( $id, $position, $scope, $reason );
        }
        // `enqueue()` would keep a later pending job, and the hold would wake late.
        if ( ! $this->queue->reschedule( $id, (int) $outcome['until'] ) ) {
            Logger::error( "Run {$id}: could not queue the end of its hold.", [ 'run_id' => $id ] );
        }
        return RunStore::STATUS_WAITING;
    }

    /**
     * Pauses the run until a failed step's next try.
     *
     * @param array $run
     * @param array $position
     * @param Scope $scope
     * @param array $outcome
     */
    private function retry_wait( array $run, array $position, Scope $scope, array $outcome ): string {
        $id                = (int) $run['id'];
        $until             = (int) $outcome['until'];
        $position['retry'] = [ 'row' => (int) $outcome['row'] ];
        // This order keeps every crash point right: before the run is saved, the row is `running` with no marker ("Interrupted");
        // the row only goes `waiting` if still running, so a Deactivate in between stays cancelled; the active checks come after.
        $this->runs->save_run(
            $id,
            [
                'status'     => RunStore::STATUS_WAITING,
                'wait_until' => gmdate( 'Y-m-d H:i:s', $until ),
                'position'   => $position,
                'scope'      => $scope->to_array(),
            ]
        );
        // False is a closed row (a cancel got in) or a failed query: only the run itself says which. The marker makes the wake-up retry a row that still reads `running`.
        $current = $this->runs->wait_step( (int) $outcome['row'], (string) $outcome['error'] ) ? null : $this->runs->find_run( $id );
        if ( $current && RunStore::STATUS_WAITING !== $current['status'] ) {
            return RunStore::STATUS_CANCELLED;
        }
        if ( ! $this->workflows->is_active( (int) $run['workflow_id'] ) ) {
            return $this->cancel( $id, $position, $scope, Cancellation::turned_off() );
        }
        $reason = $this->stop( $run );
        if ( null !== $reason ) {
            return $this->cancel( $id, $position, $scope, $reason );
        }
        if ( ! $this->queue->enqueue( $id, $until ) ) {
            Logger::error( "Run {$id}: could not queue its next try.", [ 'run_id' => $id ] );
        }
        return RunStore::STATUS_WAITING;
    }

    /**
     * @param int        $id
     * @param array|null $position Null keeps the stored one.
     * @param Scope|null $scope    Null keeps the stored one.
     * @param string     $error
     */
    private function fail( int $id, ?array $position, ?Scope $scope, string $error ): string {
        $fields = [
            'error'      => $error,
            'wait_until' => null,
        ];
        if ( null !== $position && $scope ) {
            $fields['position'] = $position;
            $fields['scope']    = $scope->to_array();
        }
        // The steps close first: an alert for the run reads them. A throw while closing still fails the run.
        try {
            $this->runs->close_steps( $id, RunStepStore::STATUS_FAILED, $error );
        } finally {
            RunFailure::finish( $this->runs, $id, $fields );
        }
        return RunStore::STATUS_FAILED;
    }

    /**
     * Ends the run `completed` at a step that ends it: pending paths and open loops are dropped.
     *
     * @param int     $id
     * @param array[] $nodes
     * @param array   $position
     * @param Scope   $scope
     * @param string  $reason
     */
    private function end( int $id, array $nodes, array $position, Scope $scope, string $reason ): string {
        // The containers the run is in end with it, innermost first; each row sits at its outer loop's iteration.
        while ( $position['frames'] ) {
            $frame = array_pop( $position['frames'] );
            $row   = $this->runs->step( $id, (string) $frame['step'], self::iteration( $position ) );
            if ( $row ) {
                $node = $nodes[ $frame['step'] ] ?? null;
                $this->runs->finish_step( (int) $row['id'], RunStepStore::STATUS_COMPLETED, self::count_output( ( $this->steps )( (string) ( $node['data']['block'] ?? '' ) ), $node, (int) ( $frame['index'] ?? 0 ) ) );
            }
        }
        $position['queue'] = [];
        $this->runs->save_run(
            $id,
            [
                'status'     => RunStore::STATUS_COMPLETED,
                'error'      => $reason,
                'wait_until' => null,
                'position'   => $position,
                'scope'      => $scope->to_array(),
            ]
        );
        return RunStore::STATUS_COMPLETED;
    }

    /**
     * Stops the run before its next step.
     *
     * @param int    $id
     * @param array  $position
     * @param Scope  $scope
     * @param string $reason
     */
    private function cancel( int $id, array $position, Scope $scope, string $reason ): string {
        $this->runs->save_run(
            $id,
            [
                'status'     => RunStore::STATUS_CANCELLED,
                'error'      => $reason,
                'wait_until' => null,
                'position'   => $position,
                'scope'      => $scope->to_array(),
            ]
        );
        $this->runs->close_steps( $id, RunStepStore::STATUS_CANCELLED, $reason );
        return RunStore::STATUS_CANCELLED;
    }

    private static function result( string $status, array $output, ?string $error = null, int $until = 0 ): array {
        return [
            'status' => $status,
            'output' => $output,
            'error'  => $error,
            'until'  => $until,
            'row'    => 0,
            'handle' => null,
        ];
    }

    /**
     * Whether the step has this handle; null fits a step without handles only.
     *
     * @param Step        $step
     * @param array       $config
     * @param string|null $handle
     */
    private static function declares( Step $step, array $config, ?string $handle ): bool {
        $handles = $step->handles( $config );
        return null === $handle ? ! $handles : isset( $handles[ $handle ] );
    }

    /**
     * The handle a finished row took.
     *
     * @param array     $row
     * @param Step|null $step
     */
    private static function stored_handle( array $row, ?Step $step ): ?string {
        if ( isset( $row['handle'] ) && '' !== $row['handle'] ) {
            return (string) $row['handle'];
        }
        // A condition's row saved by 1.0 has no handle; its result names the path.
        if ( $step instanceof Condition ) {
            return 'yes' === ( $row['output']['result'] ?? '' ) ? Condition::THEN : Condition::OTHERWISE;
        }
        return null;
    }

    /**
     * Where the run goes on after a step that didn't complete (skipped, failed with `continue`, plugin off).
     *
     * @param array[]    $edges
     * @param string     $step_id
     * @param array|null $node
     * @param Step|null  $step
     * @return string[]
     */
    private static function past( array $edges, string $step_id, ?array $node, ?Step $step ): array {
        if ( ! $step ) {
            // A step of a plugin that's off: its saved paths other than a body go on; any other unknown step ends its path.
            if ( null === StepIndex::inactive( (string) ( $node['data']['block'] ?? '' ) ) ) {
                return [];
            }
            $next = [];
            foreach ( $edges as $edge ) {
                if ( ( $edge['source'] ?? '' ) === $step_id && Container::BODY !== ( $edge['sourceHandle'] ?? null ) ) {
                    $next[] = (string) $edge['target'];
                }
            }
            return $next;
        }
        $config = (array) ( $node['data']['config'] ?? [] );
        try {
            $config = $step->sanitize( $config );
        } catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- the step already failed for it; its saved config decides.
        }
        if ( $step instanceof Container ) {
            return self::exits( $edges, $step_id, $step, $config );
        }
        // A step with handles ends its path, as it chose none.
        return $step->handles( $config ) ? [] : self::children( $edges, $step_id );
    }

    /**
     * The children of a container's handles other than its body, which the run takes after the container.
     *
     * @param array[] $edges
     * @param string  $step_id
     * @param Step    $step
     * @param array   $config
     * @return string[]
     */
    private static function exits( array $edges, string $step_id, Step $step, array $config ): array {
        $next = [];
        foreach ( array_keys( $step->handles( $config ) ) as $handle ) {
            if ( Container::BODY !== (string) $handle ) {
                $next = array_merge( $next, self::children( $edges, $step_id, (string) $handle ) );
            }
        }
        return $next;
    }

    /**
     * @param array[]     $edges
     * @param string      $source
     * @param string|null $handle Null = no handle.
     * @return string[]
     */
    private static function children( array $edges, string $source, ?string $handle = null ): array {
        $children = [];
        foreach ( $edges as $edge ) {
            if ( ( $edge['source'] ?? '' ) === $source && ( $edge['sourceHandle'] ?? null ) === $handle ) {
                $children[] = (string) $edge['target'];
            }
        }
        return $children;
    }
}
