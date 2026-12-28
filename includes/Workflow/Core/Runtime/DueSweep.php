<?php
namespace YayMatik\Workflow\Core\Runtime;

use YayMatik\Utils\Logger;
use YayMatik\Workflow\Core\Steps\StepRegistry;
use YayMatik\Workflow\Core\Storage\Schema;
use YayMatik\Workflow\Core\Storage\WorkflowStore;
use YayMatik\Workflow\Extension\Register\ExtensionTrigger;
use YayMatik\Workflow\Extension\Run\DueList;

defined( 'ABSPATH' ) || exit;

/**
 * The daily sweep of due-date triggers at 08:00 store time: one chain of pages per trigger, each page one store day's items after
 * a cursor, the days a workflow needs read in order. A chain that reaches its end marks the run day swept for its trigger.
 */
final class DueSweep {

    public const HOOK = 'yaymatik_due_sweep';

    /** Args `[ trigger id, run day, due day, after due, after id ]`; '' for no cursor. */
    public const PAGE_HOOK = 'yaymatik_due_page';

    /** Health check id. */
    public const CHECK = 'due_sweep_job';

    /** Seconds overdue before the health check reports the job. */
    public const LATE = 26 * 3600;

    /** Per trigger, not autoloaded: the last run day whose chain finished. */
    public const SWEPT = 'yaymatik_due_swept_';

    /** Seconds between two pages: at most 100 starts a minute per workflow, far under the Dispatcher's ceiling. */
    private const NEXT_AFTER = 120;

    /** @var Workflows */
    private $workflows;

    /** @var Clock */
    private $clock;

    /** @var Dispatcher */
    private $dispatcher;

    /** @var DueList */
    private $list;

    /** @var callable fn( string $id ): ?Step */
    private $steps;

    /** @var callable fn( int $at, string $hook, array $args ): void */
    private $schedule;

    /** @var DueFollow */
    private $follow;

    /**
     * @param Workflows  $workflows
     * @param Clock      $clock
     * @param Dispatcher $dispatcher
     * @param callable   $steps    Finds a registered step by id.
     * @param callable   $schedule Queues an Action Scheduler action.
     * @param DueFollow  $follow
     */
    public function __construct( Workflows $workflows, Clock $clock, Dispatcher $dispatcher, callable $steps, callable $schedule, DueFollow $follow ) {
        $this->workflows  = $workflows;
        $this->clock      = $clock;
        $this->dispatcher = $dispatcher;
        $this->list       = new DueList( $clock );
        $this->steps      = $steps;
        $this->schedule   = $schedule;
        $this->follow     = $follow;
    }

    /** The job over the real stores; null before the Dispatcher exists. */
    public static function make(): ?self {
        $dispatcher = Runtime::dispatcher();
        $clock      = new SystemClock();
        return $dispatcher ? new self(
            new RepositoryWorkflows(),
            $clock,
            $dispatcher,
            [ StepRegistry::class, 'get' ],
            function ( int $at, string $hook, array $args ): void {
                as_schedule_single_action( $at, $hook, $args, ActionSchedulerQueue::GROUP );
            },
            new DueFollow( new DbRunRepository(), new VersionGraphSource(), new ActionSchedulerQueue(), $clock, [ StepRegistry::class, 'get' ] )
        ) : null;
    }

    public static function boot(): void {
        add_action(
            self::HOOK,
            function () {
                $job = self::make();
                if ( $job ) {
                    $job->sweep();
                }
            }
        );
        add_action(
            self::PAGE_HOOK,
            function ( $trigger_id, $run_day, $due_day, $after_due = '', $after_id = '' ) {
                $job = self::make();
                if ( $job ) {
                    $job->page( (string) $trigger_id, (string) $run_day, (string) $due_day, (string) $after_due, (string) $after_id );
                }
            },
            10,
            5
        );
        DailyJobs::add( self::CHECK, self::HOOK, self::LATE, [ self::class, 'schedule' ], [ self::class, 'needed' ] );
    }

    /** Queues the next sweep; Cleanup calls it when none is pending. */
    public static function schedule(): void {
        $job = self::make();
        if ( $job ) {
            $job->schedule_next();
        }
    }

    /** An active workflow starts on a due-date trigger, or that isn't known. */
    public static function needed(): bool {
        $ids = WorkflowStore::active_trigger_ids();
        if ( null === $ids ) {
            return true;
        }
        foreach ( $ids as $id ) {
            $step = StepRegistry::get( $id );
            if ( $step instanceof ExtensionTrigger && $step->due() ) {
                return true;
            }
        }
        return false;
    }

    /** The next 08:00 store time after now. */
    public function schedule_next(): void {
        $now  = $this->clock->now();
        $next = DueTiming::sweep_time( DueTiming::today( $now ) );
        if ( $next <= $now ) {
            $next = DueTiming::sweep_time( DueTiming::shift( DueTiming::today( $now ), 1 ) );
        }
        ( $this->schedule )( $next, self::HOOK, [] );
    }

    /** Queues the first page of each due-date trigger an active workflow uses; schedules tomorrow's sweep first. */
    public function sweep(): void {
        try {
            $this->schedule_next();
            // Until DB 21 is in, claims may have no expiry and runs no link: the next sweep catches up on today.
            if ( ! Schema::due_ready() ) {
                return;
            }
            $now = $this->clock->now();
            // The last day whose 08:00 has passed: a job Action Scheduler runs late, past midnight, still sweeps its own day.
            $run_day = DueTiming::today( $now );
            if ( DueTiming::sweep_time( $run_day ) > $now ) {
                $run_day = DueTiming::shift( $run_day, -1 );
            }
            foreach ( (array) $this->workflows->active_trigger_ids() as $id ) {
                $trigger = ( $this->steps )( (string) $id );
                if ( ! $trigger instanceof ExtensionTrigger || ! $trigger->due() ) {
                    continue;
                }
                $days = $this->due_days( $trigger, $run_day );
                if ( $days ) {
                    ( $this->schedule )( $now, self::PAGE_HOOK, [ $trigger->id(), $run_day, $days[0], '', '' ] );
                } else {
                    self::mark_swept( $trigger->id(), $run_day );
                }
            }
        } catch ( \Throwable $e ) {
            Logger::error( 'Could not start the due-date sweep: ' . $e->getMessage() );
        } finally {
            $this->dispatcher->flush();
        }
    }

    /**
     * Starts the runs of one page and queues the next: the same due day after the page's last item, else the next later due day
     * the active workflows need, else marks the run day swept.
     *
     * @param string $trigger_id
     * @param string $run_day
     * @param string $due_day
     * @param string $after_due
     * @param string $after_id
     */
    public function page( string $trigger_id, string $run_day, string $due_day, string $after_due = '', string $after_id = '' ): void {
        try {
            $trigger = ( $this->steps )( $trigger_id );
            // A plugin turned off since the sweep: its list can't be read; the next sweep catches up on today.
            if ( ! $trigger instanceof ExtensionTrigger || ! $trigger->due() || ! Schema::due_ready() ) {
                return;
            }
            $after = '' === $after_due && '' === $after_id ? null : [
                'due' => $after_due,
                'id'  => $after_id,
            ];
            $now   = $this->clock->now();
            // Core never compares ids, so a list whose order swaps two cursors could page forever: no chain outlives its catch-up.
            if ( strcmp( $run_day, DueTiming::shift( DueTiming::today( $now ), -1 ) ) < 0 ) {
                Logger::error( "Due-date sweep of {$trigger_id} for {$run_day} stopped: its day is over." );
                return;
            }
            $page = $this->list->page( $trigger, $due_day, $after );
            if ( null === $page ) {
                return;
            }
            $counts = $this->dispatcher->due( $trigger, $page['items'], $due_day, $run_day, $this->catches_up( $trigger_id, $run_day ), $now, $this->follow );
            if ( null === $counts || $page['stopped'] ) {
                return;
            }
            if ( null !== $page['after'] ) {
                ( $this->schedule )( $now + self::NEXT_AFTER, self::PAGE_HOOK, [ $trigger_id, $run_day, $due_day, $page['after']['due'], $page['after']['id'] ] );
                return;
            }
            $next = null;
            foreach ( $this->due_days( $trigger, $run_day ) as $day ) {
                if ( strcmp( $day, $due_day ) > 0 ) {
                    $next = $day;
                    break;
                }
            }
            if ( null === $next ) {
                self::mark_swept( $trigger_id, $run_day );
            } else {
                ( $this->schedule )( $now + self::NEXT_AFTER, self::PAGE_HOOK, [ $trigger_id, $run_day, $next, '', '' ] );
            }
        } catch ( \Throwable $e ) {
            Logger::error( "Due-date sweep of {$trigger_id} stopped: " . $e->getMessage() );
        } finally {
            // One long Action Scheduler process runs many pages: each starts its runs now, not at its shutdown.
            $this->dispatcher->flush();
        }
    }

    /**
     * The due days the trigger's active workflows need on this run day, ascending: its fire day, and the day before's when
     * that chain didn't finish; a `before` or `on` day already past isn't read.
     *
     * @param ExtensionTrigger $trigger
     * @param string           $run_day
     * @return string[]
     */
    public function due_days( ExtensionTrigger $trigger, string $run_day ): array {
        $fire_days = $this->catches_up( $trigger->id(), $run_day ) ? [ $run_day, DueTiming::shift( $run_day, -1 ) ] : [ $run_day ];
        $today     = DueTiming::today( $this->clock->now() );
        $days      = [];
        foreach ( $this->dispatcher->listening( $trigger ) as $workflow ) {
            $timing = DueTiming::of_graph( $workflow['graph'] );
            if ( ! $timing ) {
                continue;
            }
            foreach ( $fire_days as $fire ) {
                $day = DueTiming::due_day( $timing, $fire );
                if ( DueTiming::sweep_time( $fire ) > (int) strtotime( (string) ( $workflow['activatedAt'] ?? '' ) ) && ( DueList::AFTER === $timing['when'] || strcmp( $day, $today ) >= 0 ) ) {
                    $days[ $day ] = true;
                }
            }
        }
        $days = array_keys( $days );
        sort( $days );
        return array_map( 'strval', $days );
    }

    /**
     * Whether yesterday's chain of the trigger didn't finish.
     *
     * @param string $trigger_id
     * @param string $run_day
     */
    private function catches_up( string $trigger_id, string $run_day ): bool {
        return strcmp( (string) get_option( self::SWEPT . $trigger_id, '' ), DueTiming::shift( $run_day, -1 ) ) < 0;
    }

    /**
     * Records the run day as swept, only forward: a slow chain of yesterday that ends after today's leaves today's day.
     *
     * @param string $trigger_id
     * @param string $run_day
     */
    public static function mark_swept( string $trigger_id, string $run_day ): void {
        global $wpdb;
        $option = self::SWEPT . $trigger_id;
        if ( add_option( $option, $run_day, '', false ) ) {
            return;
        }
        // `Y-m-d` sorts as text; the row lock makes two chains ending at once write in turn.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a conditional write update_option() can't make; the cache is dropped below.
        $wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value < %s', $wpdb->options, $run_day, $option, $run_day ) );
        wp_cache_delete( $option, 'options' );
    }
}
