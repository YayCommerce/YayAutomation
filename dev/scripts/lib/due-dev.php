<?php
/**
 * Shared by due-sweep, wake-run, due-reset and check-due-dates (wp eval-file): the runtime on a fixed day, with no Action
 * Scheduler job, so the site's own cron never runs these runs.
 *
 * @package YayMatik
 */

// phpcs:disable Generic.Files.OneObjectStructurePerFile, Squiz.Classes.ClassFileName, Universal.Files.SeparateFunctionsFromOO, WordPress.Security.EscapeOutput.OutputNotEscaped -- a dev script in one file.

use YayMatik\Workflow\Core\Runtime\Clock;
use YayMatik\Workflow\Core\Runtime\DbRunRepository;
use YayMatik\Workflow\Core\Runtime\Dispatcher;
use YayMatik\Workflow\Core\Runtime\DueFollow;
use YayMatik\Workflow\Core\Runtime\DueSweep;
use YayMatik\Workflow\Core\Runtime\Queue;
use YayMatik\Workflow\Core\Runtime\RepositoryWorkflows;
use YayMatik\Workflow\Core\Runtime\VersionGraphSource;
use YayMatik\Workflow\Core\Runtime\Worker;
use YayMatik\Workflow\Core\Steps\StepRegistry;
use YayMatik\Workflow\Core\Storage\RunStore;

const YAYMATIK_DUE_TRIGGER = 'acme_rewards_reward_expires';

/** The time is fixed; the slice budget counts real seconds. */
final class Yaymatik_Due_Clock implements Clock {

    /** @var int */
    private $now;

    /** @var float */
    private $start;

    /**
     * @param int $now
     */
    public function __construct( int $now ) {
        $this->now   = $now;
        $this->start = microtime( true );
    }

    public function now(): int {
        return $this->now;
    }

    public function elapsed(): float {
        return microtime( true ) - $this->start;
    }

    public function memory(): float {
        return 0.0;
    }
}

/** Notes the runs to go now, in order; a run that waits is left to wake-run. */
final class Yaymatik_Due_Queue implements Queue {

    /** @var int[] */
    public $now = [];

    /** @var int[] Runs a date move put on a new wait: never run here, never counted as started. */
    public $moved = [];

    /** @var int */
    private $at;

    /**
     * @param int $at
     */
    public function __construct( int $at ) {
        $this->at = $at;
    }

    public function available(): bool {
        return true;
    }

    public function enqueue( int $run_id, ?int $at = null ): bool {
        if ( null === $at || $at <= $this->at ) {
            $this->now[] = $run_id;
        }
        return true;
    }

    public function reschedule( int $run_id, int $at ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- interface signature.
        $this->moved[] = $run_id;
        return true;
    }

    public function recover( int $run_id ): bool {
        $this->now[] = $run_id;
        return true;
    }
}

/** Stops unless this is a development site. */
function yaymatik_due_dev_only(): void {
    if ( ! in_array( wp_get_environment_type(), [ 'local', 'development' ], true ) ) {
        echo 'Refused: this site is "', wp_get_environment_type(), '", not a local or development site.', "\n";
        exit( 1 );
    }
}

/**
 * The day's 08:00 store time, or exit on a bad day.
 *
 * @param string $day
 */
function yaymatik_due_dev_time( string $day ): int {
    $date = DateTime::createFromFormat( '!Y-m-d', $day, wp_timezone() );
    if ( ! $date || $date->format( 'Y-m-d' ) !== $day ) {
        echo "Give the day as Y-m-d, not \"{$day}\".\n";
        exit( 1 );
    }
    return \YayMatik\Workflow\Core\Runtime\DueTiming::sweep_time( $day );
}

/**
 * The Dispatcher, a Worker and their queue, as if now were `$at`.
 *
 * @param int $at
 * @return array{queue: Yaymatik_Due_Queue, dispatcher: Dispatcher, worker: Worker, clock: Yaymatik_Due_Clock, follow: DueFollow}
 */
function yaymatik_due_dev_runtime( int $at ): array {
    $runs      = new DbRunRepository();
    $queue     = new Yaymatik_Due_Queue( $at );
    $workflows = new RepositoryWorkflows();
    $worker    = new Worker( $runs, new VersionGraphSource(), $queue, $workflows, fn() => new Yaymatik_Due_Clock( $at ) );
    return [
        'queue'      => $queue,
        'clock'      => new Yaymatik_Due_Clock( $at ),
        'follow'     => new DueFollow( $runs, new VersionGraphSource(), $queue, new Yaymatik_Due_Clock( $at ), [ StepRegistry::class, 'get' ] ),
        'worker'     => $worker,
        'dispatcher' => new Dispatcher(
            $runs,
            $queue,
            $workflows,
            function ( int $run_id ) use ( $worker ): void {
                $worker->run( $run_id );
            },
            [ $worker, 'current' ],
            [ StepRegistry::class, 'triggers' ]
        ),
    ];
}

/**
 * Runs every chain of the day's sweep to its end, pages back to back; the ids of the runs it started.
 *
 * @param array $runtime From yaymatik_due_dev_runtime().
 * @param float $slowest Seconds of the slowest page.
 * @return int[]
 */
function yaymatik_due_dev_sweep( array $runtime, float &$slowest = 0.0 ): array {
    $pages = [];
    $sweep = new DueSweep(
        new RepositoryWorkflows(),
        $runtime['clock'],
        $runtime['dispatcher'],
        [ StepRegistry::class, 'get' ],
        function ( int $at, string $hook, array $args ) use ( &$pages ): void {
            if ( DueSweep::PAGE_HOOK === $hook ) {
                $pages[] = $args;
            }
        },
        $runtime['follow']
    );
    $sweep->sweep();
    while ( $pages ) {
        $start = microtime( true );
        $sweep->page( ...array_shift( $pages ) );
        $slowest = max( $slowest, microtime( true ) - $start );
    }
    $started               = $runtime['queue']->now;
    $runtime['queue']->now = [];
    return $started;
}

/**
 * Runs each run's slices while it has more to do now.
 *
 * @param array $runtime
 * @param int[] $ids
 */
function yaymatik_due_dev_run( array $runtime, array $ids ): void {
    $queue      = $runtime['queue'];
    $queue->now = $ids;
    while ( $queue->now ) {
        $runtime['worker']->run( array_shift( $queue->now ) );
    }
}

/**
 * "Run 12 (reward 7): cancelled, "…"" for one run.
 *
 * @param int $id
 */
function yaymatik_due_dev_status( int $id ): string {
    $run = RunStore::find( $id );
    if ( ! $run ) {
        return "Run {$id}: not found.";
    }
    $item = $run['scope']['trigger']['due_item'] ?? '';
    // No wait_until: a Wait counts from the real time, not from the day these scripts pretend.
    return "Run {$id}" . ( '' === $item ? '' : " (reward {$item})" ) . ": {$run['status']}" . ( empty( $run['error'] ) ? '.' : ', "' . $run['error'] . '"' );
}
