<?php
namespace YayMatik\Workflow\Core\Runtime;

use YayMatik\Utils\Logger;
use YayMatik\Workflow\Core\Storage\DueRunStore;
use YayMatik\Workflow\Core\Storage\RunStore;
use YayMatik\Workflow\Extension\Register\ExtensionTrigger;
use YayMatik\Workflow\Extension\Run\DueList;
use YayMatik\Workflow\Extension\Run\DueUnavailable;

defined( 'ABSPATH' ) || exit;

/** The job a reported change queues: reads each item once and moves or ends its waiting runs; busy ones are looked at again. */
final class DueChangeJob {

    /** Args `[ trigger id, item ids, find tries, busy tries ]`. */
    public const HOOK = 'yaymatik_due_change';

    /** Seconds a job works before it queues the rest. */
    private const BUDGET = 20.0;

    /** A queued or running run is looked at again this much later, this many times. */
    private const BUSY_AFTER = 60;
    private const BUSY_TRIES = 5;

    /** @var RunRepository */
    private $runs;

    /** @var DueFollow */
    private $follow;

    /** @var Clock */
    private $clock;

    /** @var callable fn( string $id ): ?Step */
    private $steps;

    /** @var callable fn( int $at, string $hook, array $args ): void */
    private $schedule;

    /** @var callable fn( int[] $run_ids, string $reason ): int */
    private $gone;

    /**
     * @param RunRepository $runs
     * @param DueFollow     $follow
     * @param Clock         $clock
     * @param callable      $steps
     * @param callable      $schedule
     * @param callable      $gone     Ends waiting runs whose item is gone.
     */
    public function __construct( RunRepository $runs, DueFollow $follow, Clock $clock, callable $steps, callable $schedule, callable $gone ) {
        $this->runs     = $runs;
        $this->follow   = $follow;
        $this->clock    = $clock;
        $this->steps    = $steps;
        $this->schedule = $schedule;
        $this->gone     = $gone;
    }

    /**
     * @param string   $trigger_id
     * @param string[] $ids
     * @param int      $find_tries Earlier reads that failed.
     * @param int      $busy_tries Earlier looks that found a run busy.
     */
    public function run( string $trigger_id, array $ids, int $find_tries, int $busy_tries ): void {
        $trigger = ( $this->steps )( $trigger_id );
        if ( ! $trigger instanceof ExtensionTrigger || ! $trigger->due() ) {
            return;
        }
        $ids    = array_values( array_unique( array_map( 'strval', $ids ) ) );
        $hashes = [];
        foreach ( $ids as $id ) {
            $hashes[ DueRunStore::hash( $trigger_id, $id ) ] = $id;
        }
        $live = $this->runs->live_due( array_keys( $hashes ), null );
        if ( null === $live ) {
            $this->again( $trigger_id, $ids, $find_tries, $busy_tries, 'find' );
            return;
        }
        $by_item = [];
        foreach ( $live as $run ) {
            $by_item[ $hashes[ $run['item_hash'] ] ][] = $run;
        }
        $list   = new DueList( $this->clock );
        $busy   = [];
        $failed = [];
        $rest   = [];
        foreach ( $ids as $i => $id ) {
            if ( ! isset( $by_item[ $id ] ) ) {
                continue;
            }
            if ( $this->clock->elapsed() >= self::BUDGET ) {
                $rest = array_slice( $ids, $i );
                break;
            }
            try {
                $found = $list->find( $trigger, $id );
            } catch ( DueUnavailable $e ) {
                $failed[] = $id;
                continue;
            }
            $gone = [];
            foreach ( $by_item[ $id ] as $run ) {
                // A yearly item's runs of different years each follow their own occurrence.
                $item = null === $found ? null : DueList::resolve( $trigger, $found, (string) $run['due_on'] );
                if ( null === $item ) {
                    if ( RunStore::STATUS_WAITING === $run['status'] ) {
                        $gone[] = $run['run_id'];
                    }
                    continue;
                }
                try {
                    $answer = RunStore::STATUS_WAITING === $run['status'] ? $this->follow->move( $run['run_id'], $trigger, $item, false ) : DueRunStore::LOST;
                } catch ( \Throwable $e ) {
                    // A plugin's refs or a filter threw while the move was planned: the rest of the job still runs.
                    Logger::error( "Run {$run['run_id']}: could not follow its due date: " . $e->getMessage(), [ 'run_id' => $run['run_id'] ] );
                    $answer = DueRunStore::FAILED;
                }
                if ( DueRunStore::LOST === $answer ) {
                    $busy[] = $id;
                } elseif ( DueRunStore::FAILED === $answer ) {
                    $failed[] = $id;
                }
            }
            if ( $gone ) {
                ( $this->gone )( $gone, DueMove::gone( (string) $trigger->due()['label'] ) );
            }
        }
        $failed = array_values( array_unique( $failed ) );
        // One job per item: a failed move waits on the backoff even if another of its runs was busy.
        $busy = array_values( array_diff( array_unique( $busy ), $failed ) );
        $this->again( $trigger_id, $rest, $find_tries, $busy_tries, 'now' );
        $this->again( $trigger_id, $busy, $find_tries, $busy_tries, 'busy' );
        $this->again( $trigger_id, $failed, $find_tries, $busy_tries, 'find' );
    }

    /**
     * Queues these items again: now (out of time), after a busy run, or on the `find` backoff; past the last try they are dropped.
     *
     * @param string   $trigger_id
     * @param string[] $ids
     * @param int      $find_tries
     * @param int      $busy_tries
     * @param string   $why
     */
    private function again( string $trigger_id, array $ids, int $find_tries, int $busy_tries, string $why ): void {
        if ( ! $ids ) {
            return;
        }
        $now = $this->clock->now();
        if ( 'busy' === $why ) {
            if ( $busy_tries < self::BUSY_TRIES ) {
                ( $this->schedule )( $now + self::BUSY_AFTER, self::HOOK, [ $trigger_id, $ids, $find_tries, $busy_tries + 1 ] );
            }
            return;
        }
        if ( 'find' === $why ) {
            if ( $find_tries < count( Executor::UNAVAILABLE_BACKOFF ) ) {
                ( $this->schedule )( $now + Executor::UNAVAILABLE_BACKOFF[ $find_tries ], self::HOOK, [ $trigger_id, $ids, $find_tries + 1, $busy_tries ] );
            }
            return;
        }
        ( $this->schedule )( $now, self::HOOK, [ $trigger_id, $ids, $find_tries, $busy_tries ] );
    }
}
