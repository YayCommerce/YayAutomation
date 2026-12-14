<?php
namespace YayMatik\Workflow\Core\Runtime;

use YayMatik\Utils\Logger;
use YayMatik\Workflow\Core\Definition\GraphSchema;
use YayMatik\Workflow\Triggers\Interval;

defined( 'ABSPATH' ) || exit;

/** One pending Action Scheduler action per active Interval workflow, at its next tick. */
final class IntervalJob {

    /** Args `[ workflow_id ]`. */
    public const HOOK = 'yaymatik_interval_tick';

    /** @var Workflows */
    private $workflows;

    /** @var Clock */
    private $clock;

    public function __construct( Workflows $workflows, Clock $clock ) {
        $this->workflows = $workflows;
        $this->clock     = $clock;
    }

    public static function boot(): void {
        $job = new self( new RepositoryWorkflows(), new SystemClock() );
        add_action( 'yaymatik_workflow_changed', [ $job, 'sync' ] );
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
        $workflow = $this->workflows->find( $id );
        $trigger  = $workflow && 'active' === $workflow['status'] ? GraphSchema::trigger( $workflow['graph']['nodes'] ) : null;
        if ( ! $trigger || Interval::ID !== ( $trigger['data']['block'] ?? '' ) ) {
            return null;
        }
        $schedule = Interval::schedule( $trigger['data']['config'] ?? [], (int) strtotime( (string) $workflow['activatedAt'] ) );
        return $schedule ? $schedule->next( $this->clock->now() ) : null;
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
