<?php
namespace YayMatik\Workflow\Core\Runtime;

use YayMatik\Utils\Logger;
use YayMatik\Workflow\Core\Steps\StepRegistry;
use YayMatik\Workflow\Core\Storage\DueRunStore;
use YayMatik\Workflow\Core\Storage\Schema;
use YayMatik\Workflow\Core\Storage\WorkflowStore;
use YayMatik\Workflow\Extension\Register\ExtensionTrigger;
use YayMatik\Workflow\Extension\Run\DueList;

defined( 'ABSPATH' ) || exit;

/** `yaymatik_due_changed( trigger id, item id )`: reports gathered in memory become jobs for the items a live run follows. */
final class DueChanges {

    public const HOOK = 'yaymatik_due_changed';

    /** Items gathered before an early flush, once `init` has run. */
    private const FLUSH_AT = 500;

    /** Hashes per lookup query. */
    private const LOOKUP = 200;

    /** Items per job: 50 ids of 64 characters stay far under Action Scheduler's 8,000 characters of args. */
    private const JOB_SIZE = 50;

    /** @var RunRepository */
    private $runs;

    /** @var Clock */
    private $clock;

    /** @var callable fn(): ?string[] */
    private $active;

    /** @var callable fn( string $id ): ?Step */
    private $steps;

    /** @var callable fn( int $at, string $hook, array $args ): void */
    private $schedule;

    /** @var array<string, array<string, true>> Trigger id => item ids. */
    private $items = [];

    /** @var int */
    private $count = 0;

    /**
     * @param RunRepository $runs
     * @param Clock         $clock
     * @param callable      $active   The trigger ids active workflows start on; null when unknown.
     * @param callable      $steps
     * @param callable      $schedule
     */
    public function __construct( RunRepository $runs, Clock $clock, callable $active, callable $steps, callable $schedule ) {
        $this->runs     = $runs;
        $this->clock    = $clock;
        $this->active   = $active;
        $this->steps    = $steps;
        $this->schedule = $schedule;
    }

    public static function boot(): void {
        $schedule = function ( int $at, string $hook, array $args ): void {
            as_schedule_single_action( $at, $hook, $args, ActionSchedulerQueue::GROUP );
        };
        $changes  = new self( new DbRunRepository(), new SystemClock(), [ WorkflowStore::class, 'active_trigger_ids' ], [ StepRegistry::class, 'get' ], $schedule );
        add_action( self::HOOK, [ $changes, 'report' ], 10, 2 );
        // Last: a plugin that saves its items in its own shutdown handler reports after ours would have flushed, and that report would be lost.
        add_action( 'shutdown', [ $changes, 'shutdown' ], PHP_INT_MAX );
        add_action(
            DueChangeJob::HOOK,
            function ( $trigger_id, $ids, $find_tries = 0, $busy_tries = 0 ) use ( $schedule ) {
                if ( ! Schema::due_ready() ) {
                    return;
                }
                $runs  = new DbRunRepository();
                $queue = new ActionSchedulerQueue();
                $clock = new SystemClock();
                $steps = [ StepRegistry::class, 'get' ];
                ( new DueChangeJob( $runs, new DueFollow( $runs, new VersionGraphSource(), $queue, $clock, $steps ), $clock, $steps, $schedule, [ Cancellation::class, 'due_gone' ] ) )
                    ->run( (string) $trigger_id, (array) $ids, (int) $find_tries, (int) $busy_tries );
            },
            10,
            4
        );
    }

    /**
     * The hook: no query and no registry, since it may fire before `init` (registries cached then would miss later plugins).
     *
     * @param mixed $trigger_id
     * @param mixed $item_id
     */
    public function report( $trigger_id, $item_id = null ): void {
        if ( ! is_string( $trigger_id ) || ! is_string( $item_id ) || ! DueList::valid_id( $item_id ) || isset( $this->items[ $trigger_id ][ $item_id ] ) ) {
            return;
        }
        $active = ( $this->active )();
        if ( null !== $active && ! in_array( $trigger_id, $active, true ) ) {
            return;
        }
        $this->items[ $trigger_id ][ $item_id ] = true;
        ++$this->count;
        // Inside the plugin's own `do_action()`: a throw must not reach its import loop.
        if ( $this->count >= self::FLUSH_AT && did_action( 'init' ) ) {
            $this->shutdown();
        }
    }

    /** The flush, never throwing: it runs in a shutdown handler and inside a plugin's `do_action()`. */
    public function shutdown(): void {
        try {
            $this->flush();
        } catch ( \Throwable $e ) {
            Logger::error( 'Could not queue due-date changes: ' . $e->getMessage() );
        }
    }

    /** Queues jobs for the reported items a live run follows; the others are dropped. */
    public function flush(): void {
        $items       = $this->items;
        $this->items = [];
        $this->count = 0;
        if ( ! $items || ! Schema::due_ready() ) {
            return;
        }
        foreach ( $items as $trigger_id => $ids ) {
            $trigger = ( $this->steps )( (string) $trigger_id );
            if ( ! $trigger instanceof ExtensionTrigger || ! $trigger->due() ) {
                continue;
            }
            $followed = [];
            foreach ( array_chunk( array_map( 'strval', array_keys( $ids ) ), self::LOOKUP ) as $chunk ) {
                $hashes = [];
                foreach ( $chunk as $id ) {
                    $hashes[ DueRunStore::hash( (string) $trigger_id, $id ) ] = $id;
                }
                $live = $this->runs->live_due( array_keys( $hashes ), null );
                // Unread, every item goes to a job, which looks again.
                $found    = null === $live ? $chunk : array_map( fn( array $run ) => $hashes[ $run['item_hash'] ], $live );
                $followed = array_merge( $followed, array_values( array_unique( $found ) ) );
            }
            foreach ( array_chunk( $followed, self::JOB_SIZE ) as $job ) {
                ( $this->schedule )( $this->clock->now(), DueChangeJob::HOOK, [ (string) $trigger_id, $job, 0, 0 ] );
            }
        }
    }
}
