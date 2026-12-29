<?php
namespace YayMatik\Workflow\Core\Runtime;

use YayMatik\Utils\Logger;
use YayMatik\Workflow\Core\Data\GoneEntity;
use YayMatik\Workflow\Core\Data\Ref;
use YayMatik\Workflow\Core\Data\RefResolver;
use YayMatik\Workflow\Core\Steps\StepRegistry;
use YayMatik\Workflow\Core\Steps\Trigger;
use YayMatik\Workflow\Core\Storage\RunStepStore;
use YayMatik\Workflow\Core\Storage\RunStore;

defined( 'ABSPATH' ) || exit;

/** Runs a run's next slice when its job fires; never throws (errors go to the run or `Logger`). */
final class Worker {

    /** @var RunRepository */
    private $runs;

    /** @var GraphSource */
    private $graphs;

    /** @var Queue */
    private $queue;

    /** @var Workflows */
    private $workflows;

    /** @var callable fn(): Clock */
    private $clock;

    /** @var callable|null fn( string $id ): ?Step */
    private $steps;

    /** @var callable fn(): RefResolver */
    private $resolver;

    /** @var array|null */
    private $current = null;

    /**
     * @param RunRepository $runs
     * @param GraphSource   $graphs
     * @param Queue         $queue
     * @param Workflows     $workflows
     * @param callable|null $clock     New Clock per slice; null = SystemClock.
     * @param callable|null $steps     Null = `StepRegistry::get()`.
     * @param callable|null $resolver  New RefResolver per slice; null = the WooCommerce one.
     */
    public function __construct( RunRepository $runs, GraphSource $graphs, Queue $queue, Workflows $workflows, ?callable $clock = null, ?callable $steps = null, ?callable $resolver = null ) {
        $this->runs      = $runs;
        $this->graphs    = $graphs;
        $this->queue     = $queue;
        $this->workflows = $workflows;
        $this->clock     = $clock ?? fn() => new SystemClock();
        $this->steps     = $steps;
        $this->resolver  = $resolver ?? fn() => new RefResolver();
    }

    public function register(): void {
        add_action( ActionSchedulerQueue::HOOK, fn( $run_id ) => $this->run( (int) $run_id ), 10, 1 );
        add_action( ActionSchedulerQueue::RECOVER_HOOK, fn( $run_id ) => $this->run( (int) $run_id, true ), 10, 1 );
        foreach ( [ 'action_scheduler_failed_execution', 'action_scheduler_failed_action', 'action_scheduler_unexpected_shutdown' ] as $hook ) {
            add_action( $hook, [ $this, 'action_failed' ], 10, 1 );
        }
    }

    /**
     * Action Scheduler gave up on a job (fatal error, timeout): a run job gets a recovery job.
     *
     * @param int $action_id
     */
    public function action_failed( $action_id ): void {
        try {
            if ( ! class_exists( '\ActionScheduler' ) ) {
                return;
            }
            $action = \ActionScheduler::store()->fetch_action( (string) $action_id );
            $this->recover_job( (string) $action->get_hook(), (array) $action->get_args() );
        } catch ( \Throwable $e ) {
            Logger::error( 'Could not recover a run: ' . $e->getMessage(), [ 'action_id' => $action_id ] );
        }
    }

    /**
     * A dead recovery job isn't retried again.
     *
     * @param string $hook
     * @param array  $args
     */
    public function recover_job( string $hook, array $args ): void {
        $run_id = (int) ( $args[0] ?? 0 );
        if ( ActionSchedulerQueue::HOOK !== $hook || $run_id <= 0 ) {
            return;
        }
        if ( ! $this->queue->recover( $run_id ) ) {
            Logger::error( "Run {$run_id}: could not queue its recovery.", [ 'run_id' => $run_id ] );
        }
    }

    /**
     * Runs the run's next slice, if this call gets it.
     *
     * @param int  $run_id
     * @param bool $recover May take the run from `running` too; the Executor then fails the interrupted step.
     * @return string|null The run's status afterwards; null when the run wasn't taken.
     */
    public function run( int $run_id, bool $recover = false ): ?string {
        try {
            $from = [ RunStore::STATUS_QUEUED, RunStore::STATUS_WAITING ];
            if ( $recover ) {
                $from[] = RunStore::STATUS_RUNNING;
            }
            if ( ! $this->runs->claim_run( $run_id, $from ) ) {
                $this->keep_waiting( $run_id );
                return null;
            }
            $run = $this->runs->find_run( $run_id );
            if ( ! $run ) {
                return null;
            }

            $resolver = ( $this->resolver )();
            // A replayed run has its marker saved, not its queue.
            if ( ! is_array( $run['position']['queue'] ?? null ) ) {
                $ended = $this->start( $run, $resolver );
                if ( $ended ) {
                    return $ended;
                }
            }

            $this->current = $run;
            $executor      = new Executor( $this->runs, $this->graphs, $this->queue, $this->workflows, ( $this->clock )(), $this->steps, fn() => $resolver );
            return $executor->run( $run );
        } catch ( \Throwable $e ) {
            Logger::error( "Run {$run_id} failed: " . $e->getMessage(), [ 'run_id' => $run_id ] );
            try {
                try {
                    $this->runs->close_steps( $run_id, RunStepStore::STATUS_FAILED, $e->getMessage() );
                } finally {
                    RunFailure::finish( $this->runs, $run_id, [ 'error' => $e->getMessage() ] );
                }
            } catch ( \Throwable $ignored ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- already logged.
            }
            return RunStore::STATUS_FAILED;
        } finally {
            $this->current = null;
        }
    }

    /**
     * The run being run now, the parent of events it causes.
     *
     * @return array|null `id`, `workflow_id`, `root_run_id`, `depth`.
     */
    public function current(): ?array {
        return $this->current;
    }

    /**
     * A job that came before the wait is over can't take the run, so make sure one comes at `wait_until`.
     *
     * @param int $run_id
     */
    private function keep_waiting( int $run_id ): void {
        $run = $this->runs->find_run( $run_id );
        if ( ! $run || RunStore::STATUS_WAITING !== $run['status'] || empty( $run['wait_until'] ) ) {
            return;
        }
        $until = (int) strtotime( $run['wait_until'] . ' UTC' );
        if ( $until > ( $this->clock )()->now() && ! $this->queue->enqueue( $run_id, $until ) ) {
            Logger::error( "Run {$run_id}: could not queue the end of its wait.", [ 'run_id' => $run_id ] );
        }
    }

    /**
     * Ends the run, or puts it to wait, and returns its status when it shouldn't start now; `$run` gets a due item's refreshed scope.
     *
     * @param array       $run
     * @param RefResolver $resolver
     */
    private function start( array &$run, RefResolver $resolver ): ?string {
        $workflow_id = (int) $run['workflow_id'];
        $test        = RunStore::MODE_TEST === ( $run['mode'] ?? '' );
        // A test runs the latest saved version, often of a workflow never turned on; it holds no claim to release.
        if ( ! $test && ! $this->workflows->is_active( $workflow_id ) ) {
            $this->release_claim( $run );
            $reason = $this->workflows->find( $workflow_id )
                ? Cancellation::turned_off()
                : __( 'The workflow was deleted before this run started.', 'yaymatik-automation-for-woocommerce' );
            return $this->end( (int) $run['id'], RunStore::STATUS_CANCELLED, $reason );
        }
        // Before the refs: a gone cart ends cancelled, not skipped.
        // The pinned graph isn't read here: a fresh or replayed run's first slice does the check that needs its settings.
        $reason = $test ? null : Executor::stop_reason( $run, $this->steps ?? [ StepRegistry::class, 'get' ], [], false );
        if ( null !== $reason ) {
            return $this->end( (int) $run['id'], RunStore::STATUS_CANCELLED, $reason );
        }
        // Before the refs too: a moved item's run reads its refreshed refs.
        $checked = ( new DueCheck( $this->runs, $this->graphs, $this->queue, ( $this->clock )(), $this->steps ?? [ StepRegistry::class, 'get' ] ) )->start( $run );
        if ( null !== $checked ) {
            return $checked;
        }
        try {
            foreach ( (array) ( $run['scope']['trigger'] ?? [] ) as $value ) {
                $ref = Ref::from_json( $value );
                if ( $ref ) {
                    $resolver->load( $ref );
                }
            }
        } catch ( GoneEntity $gone ) {
            return $this->end( (int) $run['id'], RunStore::STATUS_SKIPPED, Executor::gone_message( $gone ) );
        }
        return null;
    }

    /**
     * A run cancelled by turning the workflow off before any step did nothing, so its subject can start again once it's back on.
     *
     * @param array $run
     */
    private function release_claim( array $run ): void {
        $key = $run['scope']['trigger'][ DueTiming::CLAIM_KEY ] ?? null;
        if ( null === $key ) {
            // A run started before claims were named in the run: its trigger's claim, if it claims whatever its settings.
            $trigger = ( $this->steps ?? [ StepRegistry::class, 'get' ] )( (string) $run['trigger_id'] );
            if ( ! $trigger instanceof Trigger || ! $trigger->claims_per_workflow( [] ) ) {
                return;
            }
            $key = $run['subject'];
        }
        // A recovered run has no position yet even if a first step already ran.
        if ( ! $this->runs->steps( (int) $run['id'] ) ) {
            $this->runs->release_subject( (int) $run['workflow_id'], (string) $key );
        }
    }

    /**
     * A first step interrupted by a crash is still `running`: its row ends with the run.
     *
     * @param int    $id
     * @param string $status
     * @param string $reason
     */
    private function end( int $id, string $status, string $reason ): string {
        $this->runs->save_run(
            $id,
            [
                'status' => $status,
                'error'  => $reason,
            ]
        );
        $this->runs->close_steps( $id, $status, $reason );
        return $status;
    }
}
