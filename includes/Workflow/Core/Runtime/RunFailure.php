<?php
namespace YayMatik\Workflow\Core\Runtime;

defined( 'ABSPATH' ) || exit;

/** Ends a run as failed, and announces it once. */
final class RunFailure {

    /** @var int Failures announced in this process: tells two failures of one run apart. */
    private static $count = 0;

    /**
     * Fails the run unless it already is, then fires `yaymatik_run_failed` ( run id, count ); a replay that fails again fires again.
     *
     * @param RunRepository $runs
     * @param int           $id
     * @param array         $fields `error`, and `position`, `scope`, `wait_until` as `save_run()` takes them.
     */
    public static function finish( RunRepository $runs, int $id, array $fields ): void {
        if ( $runs->fail_run( $id, $fields ) ) {
            do_action( 'yaymatik_run_failed', $id, ++self::$count );
        }
    }
}
