<?php
namespace YayMatik\Workflow\Core\Runtime;

use YayMatik\Utils\Logger;
use YayMatik\Utils\OptionCache;

defined( 'ABSPATH' ) || exit;

/** Starts a workflow's run limit refused, one option per workflow, as the overview shows them. */
final class RefusedStarts {

    private const OPTION = 'yaymatik_run_limit_refused_';

    // Take() doesn't wait: a request that finds the counter busy tries again for about 100 ms.
    private const TRIES = 5;
    private const PAUSE = 20000;

    /**
     * The starts refused since the workflow was last turned on; null when none.
     *
     * @param array $workflow As `WorkflowStore::find()` gives it.
     * @return int[]|null `count`, `last` (Unix time).
     */
    public static function of( array $workflow ): ?array {
        // Shown while a limit is set: the line names the limit. Not autoloaded, so the list reads one option per workflow with a limit only.
        if ( ! array_filter( $workflow['settings']['runLimit'] ?? [] ) ) {
            return null;
        }
        $stored = get_option( self::OPTION . (int) $workflow['id'] );
        if ( ! is_array( $stored ) || (int) ( $stored['count'] ?? 0 ) < 1 ) {
            return null;
        }
        // A workflow that is off has no activation time: it keeps the count it had.
        if ( null !== $workflow['activatedAt'] && (int) strtotime( $workflow['activatedAt'] ) !== (int) ( $stored['since'] ?? 0 ) ) {
            return null;
        }
        return [
            'count' => (int) $stored['count'],
            'last'  => (int) $stored['last'],
        ];
    }

    /**
     * Adds to the counter; one that counts from another activation starts again.
     *
     * @param Lock $lock
     * @param int  $workflow_id
     * @param int  $since
     * @param int  $count
     * @param int  $last
     */
    public static function add( Lock $lock, int $workflow_id, int $since, int $count, int $last ): void {
        $name  = 'yaymatik_run_limit_' . $workflow_id;
        $taken = $lock->take( $name );
        for ( $try = 1; ! $taken && $try < self::TRIES; $try++ ) {
            usleep( self::PAUSE );
            $taken = $lock->take( $name );
        }
        if ( ! $taken ) {
            Logger::error( "Workflow {$workflow_id}: {$count} refused starts not counted, the counter was busy.", [ 'workflow_id' => $workflow_id ] );
            return;
        }
        try {
            // Another request may have written since this one cached the option: update_option() would compare with the old copy.
            OptionCache::forget( self::OPTION . $workflow_id );
            $stored = get_option( self::OPTION . $workflow_id );
            $before = is_array( $stored ) && (int) ( $stored['since'] ?? 0 ) === $since ? (int) ( $stored['count'] ?? 0 ) : 0;
            update_option(
                self::OPTION . $workflow_id,
                [
                    'since' => $since,
                    'count' => $before + $count,
                    'last'  => $last,
                ],
                false
            );
        } finally {
            $lock->release( $name );
        }
    }

    /**
     * @param int $workflow_id
     */
    public static function forget( int $workflow_id ): void {
        delete_option( self::OPTION . $workflow_id );
    }
}
