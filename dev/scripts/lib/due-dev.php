<?php
/**
 * Shared by due-sweep, due-changes, wake-run, due-reset and check-due-dates (wp eval-file): the runtime on a fixed day, with no Action
 * Scheduler job, so the site's own cron never runs these runs.
 *
 * @package YayMatik
 */

// phpcs:disable Generic.Files.OneObjectStructurePerFile, Squiz.Classes.ClassFileName, Universal.Files.SeparateFunctionsFromOO, WordPress.Security.EscapeOutput.OutputNotEscaped -- a dev script in one file.

use YayMatik\Workflow\Core\Runtime\Clock;
use YayMatik\Workflow\Core\Runtime\DbRunRepository;
use YayMatik\Workflow\Core\Runtime\Dispatcher;
use YayMatik\Workflow\Core\Runtime\DueFollow;
use YayMatik\Workflow\Core\Runtime\DueMove;
use YayMatik\Workflow\Core\Runtime\DueSweep;
use YayMatik\Workflow\Core\Runtime\Queue;
use YayMatik\Workflow\Core\Runtime\RepositoryWorkflows;
use YayMatik\Workflow\Core\Runtime\VersionGraphSource;
use YayMatik\Workflow\Core\Runtime\Worker;
use YayMatik\Workflow\Core\Steps\StepRegistry;
use YayMatik\Workflow\Core\Storage\RunStore;

/** The example's due-date triggers: Reward expires, then the two yearly ones. */
const YAYMATIK_DUE_TRIGGERS = [ 'acme_rewards_reward_expires', 'acme_rewards_birthday', 'acme_rewards_member_anniversary' ];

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
    global $wpdb;
    $queue      = $runtime['queue'];
    $queue->now = $ids;
    while ( $queue->now ) {
        $id     = array_shift( $queue->now );
        $before = RunStore::find( $id );
        $runtime['worker']->run( $id );
        $run = RunStore::find( $id );
        if ( ! $run || RunStore::STATUS_WAITING !== $run['status'] || DueMove::WAIT !== DueMove::state( $run ) || ( $before['wait_until'] ?? null ) === $run['wait_until'] ) {
            continue;
        }
        // A Wait counts from the real time(): one started here moves onto the pretended day with its real time left, rounded up to
        // the minute, so a 1-day Wait swept on 2027-03-07 at 08:00 waits until 2027-03-08 08:00. A hold and a moved Wait already
        // count from the pretended clock.
        $left = max( 0, (int) strtotime( $run['wait_until'] . ' UTC' ) - time() );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a dev script.
        $wpdb->update( RunStore::table(), [ 'wait_until' => gmdate( 'Y-m-d H:i:s', $runtime['clock']->now() + (int) ceil( $left / 60 ) * 60 ) ], [ 'id' => $id ] );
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
    if ( RunStore::STATUS_WAITING === $run['status'] && ! empty( $run['wait_until'] ) ) {
        return yaymatik_due_dev_name( $run ) . ': waiting until ' . yaymatik_due_dev_store_time( $run['wait_until'] ) . '.';
    }
    return yaymatik_due_dev_name( $run ) . ": {$run['status']}" . ( empty( $run['error'] ) ? '.' : ', "' . $run['error'] . '"' );
}

/**
 * "Run 12 (reward 7): moved to 2027-03-12, waits until 2027-03-10 08:00." for a run a date move put on a new wait.
 *
 * @param int $id
 */
function yaymatik_due_dev_moved( int $id ): string {
    $run = RunStore::find( $id );
    if ( ! $run ) {
        return "Run {$id}: not found.";
    }
    return yaymatik_due_dev_name( $run ) . ': moved to ' . ( $run['scope']['trigger']['due_date'] ?? '?' ) . ', waits until ' . yaymatik_due_dev_store_time( (string) $run['wait_until'] ) . '.';
}

/**
 * "Run 12 (reward 7)", or "Run 12 (customer 5)" on a yearly trigger.
 *
 * @param array $run
 */
function yaymatik_due_dev_name( array $run ): string {
    $item = $run['scope']['trigger']['due_item'] ?? '';
    $what = ( $run['trigger_id'] ?? '' ) === YAYMATIK_DUE_TRIGGERS[0] ? 'reward' : 'customer';
    return "Run {$run['id']}" . ( '' === $item ? '' : " ({$what} {$item})" );
}

/**
 * A stored GMT time in store time, `Y-m-d H:i`.
 *
 * @param string $gmt
 */
function yaymatik_due_dev_store_time( string $gmt ): string {
    return ( new DateTimeImmutable( $gmt, new DateTimeZone( 'UTC' ) ) )->setTimezone( wp_timezone() )->format( 'Y-m-d H:i' );
}
