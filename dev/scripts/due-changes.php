<?php
/**
 * For due-changes.sh, in wp-cli: the example triggers' pending change jobs, run as if today were the day at 08:00 store time.
 *
 * @package YayMatik
 */

// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.GlobalVariablesOverride.Prohibited -- a dev script, in global scope.

require_once __DIR__ . '/lib/due-dev.php';

use YayMatik\Workflow\Core\Runtime\Cancellation;
use YayMatik\Workflow\Core\Runtime\DbRunRepository;
use YayMatik\Workflow\Core\Runtime\DueChangeJob;
use YayMatik\Workflow\Core\Runtime\ActionSchedulerQueue;
use YayMatik\Workflow\Core\Steps\StepRegistry;
use YayMatik\Workflow\Core\Storage\DueRunStore;
use YayMatik\Workflow\Core\Storage\RunStore;

yaymatik_due_dev_only();
$runtime = yaymatik_due_dev_runtime( yaymatik_due_dev_time( (string) ( $args[0] ?? '' ) ) );
// Marked complete first, so the site's own Action Scheduler can't run one at the real time meanwhile.
$jobs = [];
foreach ( as_get_scheduled_actions(
    [
        'hook'     => DueChangeJob::HOOK,
        'status'   => 'pending',
        'per_page' => -1,
    ]
) as $action_id => $action ) {
    if ( in_array( $action->get_args()[0] ?? '', YAYMATIK_DUE_TRIGGERS, true ) ) {
        ActionScheduler::store()->mark_complete( $action_id );
        $jobs[] = $action->get_args();
    }
}

$job     = new DueChangeJob(
    new DbRunRepository(),
    $runtime['follow'],
    $runtime['clock'],
    [ StepRegistry::class, 'get' ],
    function ( int $at, string $hook, array $job_args ): void {
        as_schedule_single_action( $at, $hook, $job_args, ActionSchedulerQueue::GROUP );
    },
    [ Cancellation::class, 'due_gone' ]
);
$waiting = [];
foreach ( $jobs as $job_args ) {
    $hashes = array_map( fn( $id ) => DueRunStore::hash( (string) $job_args[0], (string) $id ), (array) ( $job_args[1] ?? [] ) );
    foreach ( (array) DueRunStore::live_for_items( $hashes, null ) as $run ) {
        if ( RunStore::STATUS_WAITING === $run['status'] ) {
            $waiting[] = (int) $run['run_id'];
        }
    }
    $job->run( (string) $job_args[0], (array) $job_args[1], (int) ( $job_args[2] ?? 0 ), (int) ( $job_args[3] ?? 0 ) );
}

foreach ( array_unique( $waiting ) as $id ) {
    $run = RunStore::find( $id );
    if ( in_array( $id, $runtime['queue']->moved, true ) ) {
        echo yaymatik_due_dev_moved( $id ), "\n";
    } elseif ( $run && RunStore::STATUS_WAITING !== $run['status'] ) {
        echo yaymatik_due_dev_status( $id ), "\n";
    } else {
        echo ( $run ? yaymatik_due_dev_name( $run ) : "Run {$id}" ), ": left to its next check.\n";
    }
}
echo count( $jobs ), " change job(s) run.\n";
