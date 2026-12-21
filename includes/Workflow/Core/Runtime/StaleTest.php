<?php
namespace YayMatik\Workflow\Core\Runtime;

use YayMatik\Workflow\Core\Storage\RunStepStore;
use YayMatik\Workflow\Core\Storage\RunStore;

defined( 'ABSPATH' ) || exit;

/**
 * Ends a test run whose request died. Nothing recovers a test (the health check reads live runs only), so it is ended
 * where it is read: the run detail and the runs list, the only places that show it.
 */
final class StaleTest {

    /** Seconds a test run may stay queued or running; past any request a test runs in. A literal: PHPUnit has no MINUTE_IN_SECONDS. */
    public const AFTER = 300;

    /**
     * The run as it reads now: a test run queued or running for longer than `AFTER` ends Failed with its open steps closed.
     * Not through `RunFailure`: it starts no Workflow run failed run.
     *
     * @param RunRepository $runs
     * @param array         $run A run row.
     * @param int           $now Unix time.
     */
    public static function close( RunRepository $runs, array $run, int $now ): array {
        $stale = RunStore::MODE_TEST === ( $run['mode'] ?? '' )
            && in_array( $run['status'] ?? '', [ RunStore::STATUS_QUEUED, RunStore::STATUS_RUNNING ], true )
            && strtotime( $run['started_at'] . ' UTC' ) < $now - self::AFTER;
        if ( ! $stale ) {
            return $run;
        }
        $error = __( 'The test run stopped before it finished.', 'yaymatik-automation-for-woocommerce' );
        if ( $runs->fail_run( (int) $run['id'], [ 'error' => $error ] ) ) {
            $runs->close_steps( (int) $run['id'], RunStepStore::STATUS_FAILED, $error );
        }
        return $runs->find_run( (int) $run['id'] ) ?? $run;
    }
}
