<?php
namespace YayMatik\Workflow\Core\Runtime;

use YayMatik\Utils\Logger;
use YayMatik\Workflow\Core\Definition\GraphSchema;
use YayMatik\Workflow\Core\Steps\Step;
use YayMatik\Workflow\Core\Storage\DueRunStore;
use YayMatik\Workflow\Core\Storage\RunStepStore;
use YayMatik\Workflow\Core\Storage\RunStore;
use YayMatik\Workflow\Extension\Register\ExtensionTrigger;
use YayMatik\Workflow\Extension\Run\DueList;

defined( 'ABSPATH' ) || exit;

/** Moves a waiting due run to its item's date as `find` or the sweep gives it: its Wait or hold shifted by the days moved, or the run ended. */
final class DueFollow {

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
     * `DueRunStore::move()`'s answer; a moved run's job is replaced to wake at its new time.
     *
     * @param int              $run_id
     * @param ExtensionTrigger $trigger
     * @param array            $item  From `DueList`, resolved in the run's year.
     * @param bool             $swept The sweep of the new fire day: a far move ends the run for that sweep to start it again.
     */
    public function move( int $run_id, ExtensionTrigger $trigger, array $item, bool $swept ): string {
        $until = 0;
        $moved = $this->runs->move_due(
            $run_id,
            RunStore::STATUS_WAITING,
            function ( array $run ) use ( $trigger, $item, $swept, &$until ): array {
                return $this->plan( $run, $trigger, $item, $swept, $until );
            }
        );
        if ( DueRunStore::MOVED === $moved['answer'] && ! $this->queue->reschedule( $run_id, $until ) ) {
            Logger::error( "Run {$run_id}: could not queue the end of its moved wait.", [ 'run_id' => $run_id ] );
        }
        return $moved['answer'];
    }

    /**
     * What to write, decided on the locked run.
     *
     * @param array            $run
     * @param ExtensionTrigger $trigger
     * @param array            $item
     * @param bool             $swept
     * @param int              $until
     */
    private function plan( array $run, ExtensionTrigger $trigger, array $item, bool $swept, int &$until ): array {
        $state = DueMove::state( $run );
        $old   = (string) ( $run['scope']['trigger'][ DueList::FACT ] ?? '' );
        $at    = empty( $run['wait_until'] ) ? 0 : (int) strtotime( $run['wait_until'] . ' UTC' );
        if ( ! in_array( $state, [ DueMove::WAIT, DueMove::HOLD ], true ) || ! $at ) {
            return [ 'do' => 'leave' ];
        }
        if ( $old === $item['day'] ) {
            return [ 'do' => 'same' ];
        }
        $label  = (string) $trigger->due()['label'];
        $graph  = $this->graphs->graph( (int) $run['version_id'] );
        $timing = DueTiming::of_graph( $graph );
        $now    = $this->clock->now();
        $today  = DueTiming::today( $now );
        if ( ! $timing ) {
            return [
                'do'     => 'end',
                'reason' => DueMove::moved( $label, $item['day'] ),
            ];
        }
        if ( ! DueTiming::ahead( $timing['when'], $item, $today, $now ) ) {
            return [
                'do'     => 'end',
                'reason' => DueMove::past( $label ),
            ];
        }
        $days   = DueMove::days( $old, $item['day'] );
        $yearly = DueList::YEARLY === $trigger->due()['type'];
        // A yearly run keeps its claim for the year: ended, the rest of that year's steps would never run.
        if ( ! $yearly && ( $swept ? $days >= DueMove::FAR_DAYS : DueMove::far( $days, $timing, $item['day'], $today ) ) ) {
            return [
                'do'     => 'end',
                'reason' => DueMove::moved( $label, $item['day'] ),
            ];
        }
        $shifted               = DueMove::shifted( $at, $days );
        $until                 = max( $shifted, $now );
        list( $key, $expires ) = DueTiming::claim( (string) $trigger->due()['type'], $trigger->id(), $item['id'], $item['day'], DueTiming::fire_day( $timing, $item['day'] ) );
        $plan                  = [
            'do'        => 'move',
            'trigger'   => DueCheck::scope( $trigger, $item, [ DueTiming::CLAIM_KEY => $key ] + (array) ( $run['scope']['trigger'] ?? [] ) ),
            'key'       => $key,
            'expires'   => $expires,
            'item_hash' => DueRunStore::hash( $trigger->id(), $item['id'] ),
            'due_on'    => $item['day'],
            'taken'     => DueMove::taken( $label ),
        ];
        $row                   = DueMove::WAIT === $state ? $this->waiting_row( (int) $run['id'] ) : null;
        if ( $row ) {
            $wait        = $this->moved_wait( $graph, $row, $shifted, $now );
            $until       = $wait['until'];
            $plan['row'] = [
                'id'     => (int) $row['id'],
                'output' => $wait['output'],
            ];
        }
        $plan['fields'] = [ 'wait_until' => gmdate( 'Y-m-d H:i:s', $until ) ];
        return $plan;
    }

    /**
     * @param int $run_id
     */
    private function waiting_row( int $run_id ): ?array {
        $rows = array_filter( $this->runs->steps( $run_id ), fn( array $row ) => RunStepStore::STATUS_WAITING === $row['status'] );
        return $rows ? end( $rows ) : null;
    }

    /**
     * The Wait's own rule for its shifted time; a step that can't be read keeps the shifted time.
     *
     * @param array|null $graph
     * @param array      $row
     * @param int        $shifted
     * @param int        $now
     */
    private function moved_wait( ?array $graph, array $row, int $shifted, int $now ): array {
        $output = is_array( $row['output'] ?? null ) ? $row['output'] : [];
        $node   = GraphSchema::by_id( (array) ( $graph['nodes'] ?? [] ) )[ $row['step_id'] ] ?? null;
        $step   = $node ? ( $this->steps )( (string) ( $node['data']['block'] ?? '' ) ) : null;
        if ( $step instanceof Step ) {
            try {
                return $step->moved_wait( $step->sanitize( (array) ( $node['data']['config'] ?? [] ) ), $shifted, $now, $output );
            } catch ( \Throwable $e ) {
                Logger::error( "Run {$row['run_id']}: could not read its Wait to move it: " . $e->getMessage() );
            }
        }
        return [
            'until'  => max( $shifted, $now ),
            'output' => $output,
        ];
    }
}
