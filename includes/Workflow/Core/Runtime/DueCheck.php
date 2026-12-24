<?php
namespace YayMatik\Workflow\Core\Runtime;

use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Steps\StepResult;
use YayMatik\Workflow\Core\Storage\RunStepStore;
use YayMatik\Workflow\Core\Storage\RunStore;
use YayMatik\Workflow\Core\Storage\DueRunStore;
use YayMatik\Workflow\Core\Storage\TriggerClaimStore;
use YayMatik\Workflow\Extension\Health\StepIndex;
use YayMatik\Workflow\Extension\Register\ExtensionTrigger;
use YayMatik\Workflow\Extension\Run\DueList;
use YayMatik\Workflow\Extension\Run\DueUnavailable;

defined( 'ABSPATH' ) || exit;

/**
 * Asks a due-date trigger's `find` whether a run's item is still due, at the run's start: gone or moved, the run ends or follows
 * the new date. Whether a step has run is read from the run's step rows; only a run with none gives its claim back.
 */
final class DueCheck {

    /** Run key the start check sets once it read the item: the slice it starts asks no more. */
    public const READ = 'due_read';

    /** @var RunRepository */
    private $runs;

    /** @var GraphSource */
    private $graphs;

    /** @var Queue */
    private $queue;

    /** @var Clock */
    private $clock;

    /** @var callable fn( string $id ): ?Step */
    private $steps;

    /**
     * @param RunRepository $runs
     * @param GraphSource   $graphs
     * @param Queue         $queue
     * @param Clock         $clock
     * @param callable      $steps
     */
    public function __construct( RunRepository $runs, GraphSource $graphs, Queue $queue, Clock $clock, callable $steps ) {
        $this->runs   = $runs;
        $this->graphs = $graphs;
        $this->queue  = $queue;
        $this->clock  = $clock;
        $this->steps  = $steps;
    }

    /**
     * The due-date trigger of a run of one, or null (another run, a test, or a plugin that is off).
     *
     * @param array $run
     */
    private function trigger( array $run ): ?ExtensionTrigger {
        if ( ! isset( $run['scope']['trigger'][ DueTiming::ITEM ] ) || RunStore::MODE_TEST === ( $run['mode'] ?? '' ) ) {
            return null;
        }
        $trigger = ( $this->steps )( (string) $run['trigger_id'] );
        return $trigger instanceof ExtensionTrigger && $trigger->due() ? $trigger : null;
    }

    /**
     * The start check. Null to go on (scope refreshed, except a moved run with step rows); else the status it ended or waited in.
     *
     * @param array $run
     */
    public function start( array &$run ): ?string {
        $trigger = $this->trigger( $run );
        if ( ! $trigger ) {
            return null;
        }
        $id    = (int) $run['id'];
        $scope = (array) $run['scope']['trigger'];
        $label = (string) $trigger->due()['label'];
        $rows  = (bool) $this->runs->steps( $id );
        try {
            $item = ( new DueList( $this->clock ) )->find( $trigger, (string) $scope[ DueTiming::ITEM ] );
        } catch ( DueUnavailable $e ) {
            return $this->unavailable( $run, $label, $e->getMessage() );
        }
        if ( null === $item ) {
            /* translators: %s: what is due, e.g. "Reward expiry" */
            return $this->end( $run, $rows, sprintf( __( '%s is no longer due.', 'yaymatik-automation-for-woocommerce' ), $label ) );
        }
        $old    = (string) ( $scope[ DueList::FACT ] ?? '' );
        $timing = $rows ? null : DueTiming::of_graph( $this->graphs->graph( (int) $run['version_id'] ) );
        $now    = $this->clock->now();
        $today  = DueTiming::today( $now );
        if ( $item['day'] === $old ) {
            // A run that starts days late. Once a step ran, a Wait may have passed the date on purpose, and `find` alone decides.
            if ( $timing && ! DueTiming::ahead( $timing['when'], $item, $today, $now ) ) {
                /* translators: %s: what is due, e.g. "Reward expiry" */
                return $this->end( $run, false, sprintf( __( '%s is already past.', 'yaymatik-automation-for-woocommerce' ), $label ) );
            }
            return $this->go_on( $run, $trigger, $item, self::scope( $trigger, $item, $scope ), (string) ( $scope[ DueTiming::CLAIM_KEY ] ?? '' ) );
        }
        if ( ! $timing ) {
            // Steps ran: the check before the next action holds, moves or ends it, on the action's row.
            $cleared = $this->cleared( $run );
            if ( $cleared ) {
                $this->runs->save_run( $id, $cleared );
            }
            return null;
        }
        $moved = self::moved( $label, $item['day'] );
        if ( ! DueTiming::ahead( $timing['when'], $item, $today, $now ) ) {
            /* translators: %s: what is due, e.g. "Reward expiry" */
            return $this->end( $run, false, sprintf( __( '%s moved to a day already past.', 'yaymatik-automation-for-woocommerce' ), $label ) );
        }
        $fire = DueTiming::fire_day( $timing, $item['day'] );
        // Later, with a fire day still to come: the sweep starts it then. Today or past, sending now isn't early.
        if ( strcmp( $item['day'], $old ) > 0 && strcmp( $fire, $today ) > 0 ) {
            return $this->end( $run, false, $moved );
        }
        $key       = TriggerClaimStore::due_key( $trigger->id(), $item['id'], $item['day'] );
        $refreshed = self::scope( $trigger, $item, [ DueTiming::CLAIM_KEY => $key ] + $scope );
        $fields    = $this->cleared( $run );
        $base      = $run['scope'];
        /* translators: %s: what is due, e.g. "Reward expiry" */
        $taken = sprintf( __( '%s moved to a date this workflow already handled.', 'yaymatik-automation-for-woocommerce' ), $label );
        // The Worker holds this run: nothing else moves a `running` run, so the dates compared above still stand on the locked row.
        $result = $this->runs->move_due(
            $id,
            RunStore::STATUS_RUNNING,
            fn() => [
                'do'        => 'move',
                'trigger'   => $refreshed,
                'key'       => $key,
                'expires'   => DueTiming::expires( $item['day'], $fire ),
                'item_hash' => DueRunStore::hash( $trigger->id(), $item['id'] ),
                'due_on'    => $item['day'],
                'fields'    => $fields,
                'base'      => $base,
                'taken'     => $taken,
            ]
        );
        switch ( $result['answer'] ) {
            case DueRunStore::MOVED:
                $run['scope']['trigger'] = $result['scope'];
                $run[ self::READ ]       = true;
                return null;
            case DueRunStore::TAKEN:
                return RunStore::STATUS_CANCELLED;
            case DueRunStore::LOST:
                $now_run = $this->runs->find_run( $id );
                return (string) ( $now_run['status'] ?? RunStore::STATUS_CANCELLED );
            default:
                return $this->unavailable( $run, $label, __( 'Its new date couldn’t be saved.', 'yaymatik-automation-for-woocommerce' ) );
        }
    }

    /**
     * The check before an action with effects: null runs it, else `cancel`, `result`, `lost`, `hold` (saved until) or `no_queue`.
     *
     * @param array $run
     * @param Scope $scope
     * @param array $position The Executor's own, for a hold.
     * @param int   $row
     */
    public function before_action( array $run, Scope $scope, array $position, int $row ): ?array {
        $data = $scope->trigger_data();
        if ( ! isset( $data[ DueTiming::ITEM ] ) || $scope->is_test() ) {
            return null;
        }
        $trigger = ( $this->steps )( (string) $run['trigger_id'] );
        if ( ! $trigger instanceof ExtensionTrigger || ! $trigger->due() ) {
            $entry = StepIndex::get( (string) $run['trigger_id'] );
            return [
                'result' => StepResult::skipped(
                    sprintf(
                        /* translators: 1: what is due, e.g. "Reward expiry", 2: plugin name */
                        __( 'Can’t check %1$s: %2$s isn’t active.', 'yaymatik-automation-for-woocommerce' ),
                        (string) ( $entry['facts'][ DueList::FACT ] ?? __( 'the due date', 'yaymatik-automation-for-woocommerce' ) ),
                        (string) ( $entry['plugin'] ?? $run['trigger_id'] )
                    )
                ),
            ];
        }
        $label = (string) $trigger->due()['label'];
        try {
            $item = ( new DueList( $this->clock ) )->find( $trigger, (string) $data[ DueTiming::ITEM ] );
        } catch ( DueUnavailable $e ) {
            return [ 'result' => StepResult::unavailable( self::unreadable( $label, $e->getMessage() ) ) ];
        }
        if ( null === $item ) {
            /* translators: %s: what is due, e.g. "Reward expiry" */
            return [ 'cancel' => sprintf( __( '%s is no longer due.', 'yaymatik-automation-for-woocommerce' ), $label ) ];
        }
        $stored = ( new Scope( [ 'trigger' => $data ], null, [] ) )->to_array()['trigger'];
        $old    = (string) ( $data[ DueList::FACT ] ?? '' );
        if ( $old === $item['day'] ) {
            $scope->set_trigger_data( self::scope( $trigger, $item, $stored ) );
            return null;
        }
        $timing = DueTiming::of_graph( $this->graphs->graph( (int) $run['version_id'] ) );
        $now    = $this->clock->now();
        $today  = DueTiming::today( $now );
        if ( ! $timing ) {
            return [ 'cancel' => self::moved( $label, $item['day'] ) ];
        }
        if ( ! DueTiming::ahead( $timing['when'], $item, $today, $now ) ) {
            /* translators: %s: what is due, e.g. "Reward expiry" */
            return [ 'cancel' => sprintf( __( '%s moved to a day already past.', 'yaymatik-automation-for-woocommerce' ), $label ) ];
        }
        $days = DueMove::days( $old, $item['day'] );
        if ( DueMove::far( $days, $timing, $item['day'], $today ) ) {
            return [ 'cancel' => self::moved( $label, $item['day'] ) ];
        }
        $hold = $days > 0;
        if ( $hold && ! $this->queue->available() ) {
            return [ 'no_queue' => true ];
        }
        $key   = TriggerClaimStore::due_key( $trigger->id(), $item['id'], $item['day'] );
        $plan  = [
            'do'        => 'move',
            'trigger'   => self::scope( $trigger, $item, [ DueTiming::CLAIM_KEY => $key ] + $stored ),
            'key'       => $key,
            'expires'   => DueTiming::expires( $item['day'], DueTiming::fire_day( $timing, $item['day'] ) ),
            'item_hash' => DueRunStore::hash( $trigger->id(), $item['id'] ),
            'due_on'    => $item['day'],
        ];
        $until = DueMove::shifted( $now, $days );
        if ( $hold ) {
            $plan += [
                'base'   => $scope->to_array(),
                'fields' => [
                    'status'     => RunStore::STATUS_WAITING,
                    'wait_until' => gmdate( 'Y-m-d H:i:s', $until ),
                    'position'   => [
                        'retry' => [
                            'row'  => $row,
                            'hold' => true,
                        ],
                    ] + $position,
                    'error'      => null,
                ],
                'row'    => [
                    'id'     => $row,
                    'status' => RunStepStore::STATUS_WAITING,
                    'error'  => null,
                ],
            ];
        }
        // The Worker holds this run: nothing else moves a `running` run, so the dates compared above still stand on the locked row.
        $moved = $this->runs->move_due( (int) $run['id'], RunStore::STATUS_RUNNING, fn() => $plan );
        switch ( $moved['answer'] ) {
            case DueRunStore::MOVED:
                $scope->set_trigger_data( $moved['scope'] );
                return $hold ? [ 'hold' => $until ] : null;
            case DueRunStore::TAKEN:
                /* translators: %s: what is due, e.g. "Reward expiry" */
                return [ 'cancel' => sprintf( __( '%s moved to a date this workflow already handled.', 'yaymatik-automation-for-woocommerce' ), $label ) ];
            case DueRunStore::LOST:
                // The run is no longer this Worker's: the row it just started would stay `running` on an ended run.
                $current = $this->runs->find_run( (int) $run['id'] );
                $this->runs->finish_step( $row, RunStepStore::STATUS_CANCELLED, [], (string) ( $current['error'] ?? '' ) );
                return [ 'lost' => (string) ( $current['status'] ?? RunStore::STATUS_CANCELLED ) ];
            default:
                return [ 'result' => StepResult::unavailable( self::unreadable( $label, __( 'Its new date couldn’t be saved.', 'yaymatik-automation-for-woocommerce' ) ) ) ];
        }
    }

    /**
     * The reason a run ends with when its date moved later, to a day its sweep starts.
     *
     * @param string $label
     * @param string $day
     */
    private static function moved( string $label, string $day ): string {
        /* translators: 1: what is due, e.g. "Reward expiry", 2: its new date, Y-m-d */
        return sprintf( __( '%1$s moved to %2$s.', 'yaymatik-automation-for-woocommerce' ), $label, $day );
    }

    /**
     * @param string $label
     * @param string $message
     */
    private static function unreadable( string $label, string $message ): string {
        /* translators: 1: what is due, e.g. "Reward expiry", 2: why it couldn't be checked */
        return sprintf( __( 'Couldn’t check %1$s: %2$s', 'yaymatik-automation-for-woocommerce' ), $label, $message );
    }

    /**
     * The run's trigger section from the item now: its refs and facts, the due date, and the item and claim keys kept.
     *
     * @param ExtensionTrigger $trigger
     * @param array            $item
     * @param array            $scope
     */
    private static function scope( ExtensionTrigger $trigger, array $item, array $scope ): array {
        $args                  = $item['args'];
        $args[ DueList::FACT ] = $item['day'];
        $refs                  = $trigger->resolved_refs( $args );
        return [
            DueTiming::ITEM      => $scope[ DueTiming::ITEM ],
            DueTiming::CLAIM_KEY => $scope[ DueTiming::CLAIM_KEY ] ?? '',
        ] + ( null === $refs ? $scope : ( new Scope( [ 'trigger' => $refs ], null, [] ) )->to_array()['trigger'] );
    }

    /**
     * Saves the refreshed scope, clears a start check's wait and writes the link a run started before it had one lacks.
     *
     * @param array            $run
     * @param ExtensionTrigger $trigger
     * @param array            $item
     * @param array            $trigger_scope
     * @param string           $key
     */
    private function go_on( array &$run, ExtensionTrigger $trigger, array $item, array $trigger_scope, string $key ): ?string {
        $saved            = $run['scope'];
        $saved['trigger'] = [ DueTiming::CLAIM_KEY => $key ] + $trigger_scope;
        $this->runs->save_run( (int) $run['id'], [ 'scope' => $saved ] + $this->cleared( $run ) );
        $this->runs->link_due( (int) $run['id'], (int) $run['workflow_id'], DueRunStore::hash( $trigger->id(), $item['id'] ), $item['day'] );
        $run['scope']      = $saved;
        $run[ self::READ ] = true;
        return null;
    }

    /**
     * What a start check's wait left on the run: its place and reason.
     *
     * @param array $run
     */
    private function cleared( array $run ): array {
        if ( ! isset( $run['position']['check'] ) ) {
            return [];
        }
        $position = $run['position'];
        unset( $position['check'] );
        return [
            'position' => $position ? $position : null,
            'error'    => null,
        ];
    }

    /**
     * `find` can't be read now: the run waits and checks again, as a step whose consent read failed; past the last wait it fails.
     *
     * @param array  $run
     * @param string $label
     * @param string $message
     */
    private function unavailable( array $run, string $label, string $message ): string {
        $id    = (int) $run['id'];
        $tries = (int) ( $run['position']['check'] ?? 0 ) + 1;
        $error = self::unreadable( $label, $message );
        if ( $tries > count( Executor::UNAVAILABLE_BACKOFF ) || ! $this->queue->available() ) {
            try {
                $this->runs->close_steps( $id, RunStepStore::STATUS_FAILED, $error );
            } finally {
                RunFailure::finish( $this->runs, $id, [ 'error' => $error ] );
            }
            return RunStore::STATUS_FAILED;
        }
        $until = $this->clock->now() + Executor::UNAVAILABLE_BACKOFF[ $tries - 1 ];
        // No `queue`: the wake-up goes through this check again.
        $this->runs->save_run(
            $id,
            [
                'status'     => RunStore::STATUS_WAITING,
                'wait_until' => gmdate( 'Y-m-d H:i:s', $until ),
                // A replay's marker stays: the step it reopens comes after the check.
                'position'   => [ 'check' => $tries ] + ( is_array( $run['position'] ?? null ) ? $run['position'] : [] ),
                'error'      => $error,
            ]
        );
        $this->queue->enqueue( $id, $until );
        return RunStore::STATUS_WAITING;
    }

    /**
     * Ends the run cancelled; a run with no step rows gives its claim back.
     *
     * @param array  $run
     * @param bool   $rows
     * @param string $reason
     */
    private function end( array $run, bool $rows, string $reason ): string {
        $id = (int) $run['id'];
        $this->runs->save_run(
            $id,
            [
                'status'     => RunStore::STATUS_CANCELLED,
                'error'      => $reason,
                'wait_until' => null,
            ]
        );
        $this->runs->close_steps( $id, RunStepStore::STATUS_CANCELLED, $reason );
        if ( ! $rows ) {
            $this->runs->release_subject( (int) $run['workflow_id'], (string) ( $run['scope']['trigger'][ DueTiming::CLAIM_KEY ] ?? '' ) );
        }
        return RunStore::STATUS_CANCELLED;
    }
}
