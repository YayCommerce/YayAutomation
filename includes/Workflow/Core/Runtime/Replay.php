<?php
namespace YayMatik\Workflow\Core\Runtime;

use YayMatik\Utils\Logger;
use YayMatik\Workflow\Core\Definition\ProUsage;
use YayMatik\Workflow\Core\Storage\RunStepStore;
use YayMatik\Workflow\Core\Storage\RunStore;

defined( 'ABSPATH' ) || exit;

/** Runs a failed run again from the step that failed. */
final class Replay {

    /** @var RunRepository */
    private $runs;

    /** @var GraphSource */
    private $graphs;

    /** @var Queue */
    private $queue;

    /** @var Workflows */
    private $workflows;

    /**
     * @param RunRepository $runs
     * @param GraphSource   $graphs
     * @param Queue         $queue
     * @param Workflows     $workflows
     */
    public function __construct( RunRepository $runs, GraphSource $graphs, Queue $queue, Workflows $workflows ) {
        $this->runs      = $runs;
        $this->graphs    = $graphs;
        $this->queue     = $queue;
        $this->workflows = $workflows;
    }

    /**
     * Why this failed run can't be run again now, or null when it can.
     *
     * @param array      $run
     * @param array|null $graph The run's version when the caller has it read already.
     */
    public function blocked( array $run, ?array $graph = null ): ?string {
        // A test run's workflow is usually off, and its draft may have changed since.
        if ( RunStore::MODE_TEST === ( $run['mode'] ?? '' ) ) {
            return __( 'Start a new test run.', 'yaymatik-automation-for-woocommerce' );
        }
        if ( RunStore::STATUS_FAILED !== $run['status'] ) {
            return __( 'Only a failed run can be run again.', 'yaymatik-automation-for-woocommerce' );
        }
        if ( ! empty( $run['scope'][ RunStore::ERASED ] ) ) {
            return __( 'A customer’s personal data was erased from this run, so it can’t run again.', 'yaymatik-automation-for-woocommerce' );
        }
        $workflow_id = (int) $run['workflow_id'];
        if ( ! $this->workflows->find( $workflow_id ) ) {
            return __( 'The workflow was deleted.', 'yaymatik-automation-for-woocommerce' );
        }
        if ( ! $this->workflows->is_active( $workflow_id ) ) {
            return __( 'Turn the workflow on to run this again.', 'yaymatik-automation-for-woocommerce' );
        }
        $graph = $graph ?? $this->graphs->graph( (int) $run['version_id'] );
        if ( ! $graph ) {
            return __( 'The workflow version this run started on no longer exists.', 'yaymatik-automation-for-woocommerce' );
        }
        if ( ProUsage::of( $graph ) ) {
            return __( 'Needs YayMatik Pro.', 'yaymatik-automation-for-woocommerce' );
        }
        return $this->queue->available() ? null : __( 'Action Scheduler is not available.', 'yaymatik-automation-for-woocommerce' );
    }

    /**
     * Queues the run to go on from its failed step; one call wins when several come at once.
     *
     * @param array $run
     * @return string|null The reason it can't, null once queued.
     */
    public function run( array $run ): ?string {
        $reason = $this->blocked( $run );
        if ( null !== $reason ) {
            return $reason;
        }
        $id       = (int) $run['id'];
        $position = is_array( $run['position'] ?? null ) ? $run['position'] : [];
        // A replay tries a start check's waits again from the first.
        unset( $position['retry'], $position['check'] );
        $marker = $this->marker( $run, $position );
        if ( $marker ) {
            $position['retry'] = $marker;
        }
        if ( ! $this->runs->requeue_run( $id, $position ? $position : null ) ) {
            return __( 'The run is not failed any more.', 'yaymatik-automation-for-woocommerce' );
        }
        $this->reopen_containers( $id, $position );
        // A job that can't be queued is left to the health check, which queues an overdue run again.
        if ( ! $this->queue->enqueue( $id ) ) {
            Logger::error( "Run {$id}: could not queue its replay.", [ 'run_id' => $id ] );
        }
        return null;
    }

    /**
     * The row the worker reopens when it takes the run: the failed step, when the run stopped at it.
     *
     * @param array $run
     * @param array $position Without a marker.
     * @return array{row: int, replay: bool}|null
     */
    private function marker( array $run, array $position ): ?array {
        $id = (int) $run['id'];
        if ( is_array( $position['queue'] ?? null ) ) {
            // A run that stopped at a loop's next item has no step to start again: its loop row is reopened instead.
            if ( ! $position['queue'] ) {
                return null;
            }
            $frames = (array) ( $position['frames'] ?? [] );
            $row    = $this->runs->step( $id, (string) $position['queue'][0], $frames ? (int) end( $frames )['iteration'] : 0 );
            // A row still running on a failed run was cut off by a crash the run recorded without closing it.
            return $row && in_array( $row['status'], [ RunStepStore::STATUS_FAILED, RunStepStore::STATUS_RUNNING ], true ) ? self::mark( $row ) : null;
        }
        // No saved place: the run starts again from the trigger, and its finished steps give their stored results. The step that failed is the last failed row with the run's error; any other failed row went on (`continue`).
        $failed = $this->runs->failed_step( $id, (string) $run['error'] );
        return $failed ? self::mark( $failed ) : null;
    }

    /**
     * @param array $row
     * @return array{row: int, replay: bool}
     */
    private static function mark( array $row ): array {
        return [
            'row'    => (int) $row['id'],
            'replay' => true,
        ];
    }

    /**
     * The loops the run was in were closed with it: they run again from the item it stopped at.
     *
     * @param int   $id
     * @param array $position
     */
    private function reopen_containers( int $id, array $position ): void {
        $iteration = 0;
        foreach ( (array) ( $position['frames'] ?? [] ) as $frame ) {
            $row = $this->runs->step( $id, (string) $frame['step'], $iteration );
            if ( $row && RunStepStore::STATUS_FAILED === $row['status'] ) {
                $this->runs->reopen_step( (int) $row['id'], (int) $row['attempt'] );
            }
            $iteration = (int) $frame['iteration'];
        }
    }
}
