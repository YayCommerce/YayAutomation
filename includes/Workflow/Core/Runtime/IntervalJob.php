<?php
namespace YayMatik\Workflow\Core\Runtime;

use YayMatik\Utils\Logger;
use YayMatik\Workflow\Core\Definition\GraphSchema;
use YayMatik\Workflow\Core\Definition\ProUsage;
use YayMatik\Workflow\Triggers\Interval;

defined( 'ABSPATH' ) || exit;

/** One pending Action Scheduler action per active Interval workflow, at its next tick; the action starts that tick's run. */
final class IntervalJob {

    /** Args `[ workflow_id ]`. */
    public const HOOK = 'yaymatik_interval_tick';

    private const SKIPS = 'yaymatik_interval_skips_';

    // Not WorkflowStore::locked()'s name: a rate-limit pause inside a run start takes that one.
    private const LOCK = 'yaymatik_interval_';

    /** @var Workflows */
    private $workflows;

    /** @var Clock */
    private $clock;

    /** @var RunRepository */
    private $runs;

    /** @var Dispatcher */
    private $dispatcher;

    /** @var Lock */
    private $lock;

    public function __construct( Workflows $workflows, Clock $clock, RunRepository $runs, Dispatcher $dispatcher, Lock $lock ) {
        $this->workflows  = $workflows;
        $this->clock      = $clock;
        $this->runs       = $runs;
        $this->dispatcher = $dispatcher;
        $this->lock       = $lock;
    }

    /** The job over the real stores; null before the Dispatcher exists. */
    public static function make(): ?self {
        $dispatcher = Runtime::dispatcher();
        return $dispatcher ? new self( new RepositoryWorkflows(), new SystemClock(), new DbRunRepository(), $dispatcher, new MysqlLock() ) : null;
    }

    public static function boot(): void {
        $job = self::make();
        if ( ! $job ) {
            return;
        }
        add_action( 'yaymatik_workflow_changed', [ $job, 'sync' ] );
        add_action( self::HOOK, [ $job, 'tick' ] );
        add_action( 'yaymatik_workflow_deleted', [ $job, 'forget' ] );
    }

    /**
     * Starts the run of the latest tick, unless the workflow is still busy; schedules the next tick first.
     *
     * @param int $id
     */
    public function tick( int $id ): void {
        try {
            $loaded = $this->load( $id );
            if ( ! $loaded ) {
                return;
            }
            list( $workflow, $schedule ) = $loaded;
            $now                         = $this->clock->now();
            $this->schedule_next( $id, $schedule->next( $now ) );
            $tick = $schedule->latest( $now );
            if ( null === $tick ) {
                return;
            }
            // Two actions for one tick (a timed-out one run again) would both pass the checks below before either creates its run.
            if ( ! $this->lock->take( self::LOCK . $id ) ) {
                return;
            }
            try {
                $this->start( $id, $workflow, $tick, $now );
            } finally {
                $this->lock->release( self::LOCK . $id );
            }
        } catch ( \Throwable $e ) {
            Logger::error( "Interval tick of workflow {$id} failed: " . $e->getMessage(), [ 'workflow_id' => $id ] );
        }
    }

    /**
     * Forgets the skip count of a deleted workflow.
     *
     * @param int $id
     */
    public function forget( int $id ): void {
        delete_option( self::SKIPS . $id );
    }

    /**
     * The ticks skipped since the workflow was last turned on, as the overview shows them; null when none.
     *
     * @param array $workflow As `WorkflowStore::find()` gives it.
     * @return int[]|null `count`, `last` (Unix time).
     */
    public static function skips( array $workflow ): ?array {
        // Not autoloaded: a workflow list reads it for Interval workflows only.
        if ( Interval::ID !== ( GraphSchema::trigger( $workflow['graph']['nodes'] ?? [] )['data']['block'] ?? '' ) ) {
            return null;
        }
        $skips = get_option( self::SKIPS . (int) $workflow['id'] );
        if ( ! is_array( $skips ) || (int) ( $skips['count'] ?? 0 ) < 1 ) {
            return null;
        }
        // A workflow that is off has no activation time: it keeps the count it had.
        if ( null !== $workflow['activatedAt'] && (int) strtotime( $workflow['activatedAt'] ) !== (int) ( $skips['since'] ?? 0 ) ) {
            return null;
        }
        return [
            'count' => (int) $skips['count'],
            'last'  => (int) $skips['last'],
        ];
    }

    /**
     * @param int   $id
     * @param array $workflow
     * @param int   $tick
     * @param int   $now
     */
    private function start( int $id, array $workflow, int $tick, int $now ): void {
        $trigger = new Interval();
        // A run of this tick exists: this action ran twice.
        if ( 0 !== $this->runs->run_by_subject( $id, $trigger->subject( [ 'tick' => $tick ] ) ) || ProUsage::of( $workflow['graph'] ) ) {
            return;
        }
        if ( $this->runs->has_unfinished( $id ) ) {
            $this->skip( $workflow, $now );
            return;
        }
        $this->dispatcher->start(
            $workflow,
            $trigger,
            [
                'tick' => $tick,
                'at'   => $now,
            ]
        );
    }

    /**
     * @param array $workflow
     * @param int   $now
     */
    private function skip( array $workflow, int $now ): void {
        $count = self::skips( $workflow )['count'] ?? 0;
        // Not autoloaded: read by the overview only.
        update_option(
            self::SKIPS . (int) $workflow['id'],
            [
                'since' => (int) strtotime( (string) $workflow['activatedAt'] ),
                'count' => $count + 1,
                'last'  => $now,
            ],
            false
        );
    }

    /**
     * Pending only: the action running now is in progress, and the next one must still be added.
     *
     * @param int      $id
     * @param int|null $next
     */
    private function schedule_next( int $id, ?int $next ): void {
        if ( null !== $next && ! $this->pending( $id ) ) {
            as_schedule_single_action( $next, self::HOOK, [ $id ], ActionSchedulerQueue::GROUP );
        }
    }

    /**
     * The one pending action of the workflow at its next tick, or none when it isn't an active Interval workflow.
     *
     * @param int $id
     */
    public function sync( int $id ): void {
        try {
            $next = $this->next_tick( $id );
            if ( null === $next && ! $this->pending( $id ) ) {
                return;
            }
            // An overdue action is the catch-up tick: a save must not drop it.
            $due = as_next_scheduled_action( self::HOOK, [ $id ], ActionSchedulerQueue::GROUP );
            if ( null !== $next && is_int( $due ) && $due <= $this->clock->now() ) {
                return;
            }
            $this->cancel( $id );
            if ( null !== $next ) {
                as_schedule_single_action( $next, self::HOOK, [ $id ], ActionSchedulerQueue::GROUP );
            }
        } catch ( \Throwable $e ) {
            // The change is saved either way; reconcile() repairs the action within the hour.
            Logger::error( "Interval action of workflow {$id} not updated: " . $e->getMessage(), [ 'workflow_id' => $id ] );
        }
    }

    /** Adds a missing action, drops extra ones and those of workflows that no longer tick. */
    public function reconcile(): void {
        if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
            return;
        }
        try {
            $active = [];
            foreach ( $this->workflows->active_for_trigger( Interval::ID ) as $workflow ) {
                $active[ (int) $workflow['id'] ] = true;
            }
            $pending = [];
            foreach ( $this->pending_actions() as $action ) {
                $id             = (int) ( $action->get_args()[0] ?? 0 );
                $pending[ $id ] = ( $pending[ $id ] ?? 0 ) + 1;
            }
            foreach ( array_keys( $pending + $active ) as $id ) {
                // A single action stays where it is: one past due is the catch-up tick.
                if ( $id > 0 && ( $pending[ $id ] ?? 0 ) !== ( isset( $active[ $id ] ) ? 1 : 0 ) ) {
                    $this->sync( $id );
                }
            }
        } catch ( \Throwable $e ) {
            Logger::error( 'Interval actions not reconciled: ' . $e->getMessage() );
        }
    }

    /**
     * @param int $id
     */
    private function next_tick( int $id ): ?int {
        $loaded = $this->load( $id );
        return $loaded ? $loaded[1]->next( $this->clock->now() ) : null;
    }

    /**
     * The active Interval workflow with a valid schedule.
     *
     * @param int $id
     * @return array|null `workflow`, `Schedule`.
     */
    private function load( int $id ): ?array {
        $workflow = $this->workflows->find( $id );
        $trigger  = $workflow && 'active' === $workflow['status'] ? GraphSchema::trigger( $workflow['graph']['nodes'] ) : null;
        if ( ! $trigger || Interval::ID !== ( $trigger['data']['block'] ?? '' ) ) {
            return null;
        }
        $schedule = Interval::schedule( $trigger['data']['config'] ?? [], (int) strtotime( (string) $workflow['activatedAt'] ) );
        return $schedule ? [ $workflow, $schedule ] : null;
    }

    /**
     * @param int $id
     * @return int[]
     */
    private function pending( int $id ): array {
        return as_get_scheduled_actions( $this->query( [ 'args' => [ $id ] ] ), 'ids' );
    }

    private function pending_actions(): array {
        return as_get_scheduled_actions( $this->query( [ 'args' => null ] ) );
    }

    private function query( array $extra ): array {
        return $extra + [
            'hook'     => self::HOOK,
            'group'    => ActionSchedulerQueue::GROUP,
            'status'   => 'pending',
            'per_page' => -1,
        ];
    }

    /**
     * @param int $id
     */
    private function cancel( int $id ): void {
        as_unschedule_all_actions( self::HOOK, [ $id ], ActionSchedulerQueue::GROUP );
    }
}
