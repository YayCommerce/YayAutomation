<?php
namespace YayMatik\Workflow\Core\Runtime;

use YayMatik\Workflow\Core\Definition\GraphSchema;
use YayMatik\Workflow\Core\Definition\ProUsage;
use YayMatik\Workflow\Core\Definition\Validator;
use YayMatik\Workflow\Core\Storage\RunStore;
use YayMatik\Workflow\Core\Storage\WorkflowStore;
use YayMatik\Workflow\Extension\Health\Diagnostics;
use YayMatik\Workflow\Extension\Register\ExtensionModule;
use YayMatik\Workflow\ModuleRegistry;
use YayMatik\Workflow\Modules\WoocommerceModule;
use YayMatik\Workflow\Modules\YayMatikModule;
use YayMatik\Workflow\Triggers\Interval;

defined( 'ABSPATH' ) || exit;

/** Finds runs and jobs Action Scheduler left behind; each check reports data only, the admin app words it. */
final class HealthCheck {

    /** Check id => fix id; `jobs_late` has none (the server's cron is the fix). Each `DailyJobs` check has `schedule`. */
    private const FIXES = [
        'runs_queued'  => 'enqueue',
        'runs_running' => 'recover',
        'cleanup_job'  => 'schedule',
    ];

    private const CRON_GUIDE = 'https://developer.wordpress.org/plugins/cron/hooking-wp-cron-into-the-system-task-scheduler/';

    /** Run ids per check; `count` still counts them all. */
    private const LIMIT = 50;

    /** Candidate runs read per check; a full scan makes `count` a lower bound (`capped`). */
    private const SCAN = 500;

    // Seconds; literals, as PHPUnit runs without WordPress's time constants.
    private const QUEUED_AFTER  = 300;
    private const WAITING_AFTER = 900;
    private const LATE_AFTER    = 900;
    private const CLEANUP_LATE  = 3600;

    /** @return array[] Every check: `id`, `status` (ok|problem|info), `count`, `runIds`, `fix` (null unless a problem), `capped` (count is a lower bound). */
    public static function run(): array {
        $now       = time();
        $runs      = self::runs( $now );
        $workflows = WorkflowStore::all();
        $daily     = [];
        foreach ( DailyJobs::needed() as $check => $job ) {
            $daily[] = self::result( $check, self::job( $job['hook'], $job['late'], $now ) );
        }
        return array_merge(
            [
                self::result( 'runs_queued', $runs['runs_queued'] ),
                self::result( 'runs_running', $runs['runs_running'] ),
                self::jobs_late( $now, $workflows ),
                self::result( 'cleanup_job', self::job( Cleanup::HOOK, self::CLEANUP_LATE, $now ) ),
            ],
            $daily,
            [ self::missing_plugin( $workflows ), self::needs_pro( $workflows ) ]
        );
    }

    /** @return string[] Fix id by check id. */
    public static function fixes(): array {
        return self::FIXES + array_fill_keys( array_keys( DailyJobs::needed() ), 'schedule' );
    }

    /**
     * Active workflows with a step of a plugin that isn't active, or a condition on its data: they keep running and skip it. No fix.
     *
     * @param array[] $workflows `WorkflowStore::all()`.
     * @return array The check, with `workflows` (`id`, `name`) and `plugins` (labels).
     */
    public static function missing_plugin( array $workflows ): array {
        $ids     = [];
        $plugins = [];
        foreach ( $workflows as $workflow ) {
            // One that needs YayMatik Pro doesn't start at all: `needs_pro` lists it.
            if ( 'active' !== $workflow['status'] || ProUsage::of( $workflow['graph'] ?? [] ) ) {
                continue;
            }
            foreach ( $workflow['graph']['nodes'] ?? [] as $node ) {
                $plugin = Validator::inactive_plugin( $node );
                if ( $plugin ) {
                    $ids[ (string) $workflow['id'] ] = (string) ( $workflow['name'] ?? '' );
                    $plugins[ $plugin ]              = true;
                }
            }
        }
        return [
            'id'        => 'missing_plugin',
            'status'    => $ids ? 'problem' : 'ok',
            'count'     => count( $ids ),
            'runIds'    => [],
            'fix'       => null,
            'workflows' => array_map(
                fn( $id, string $name ) => [
                    'id'   => (string) $id,
                    'name' => $name,
                ],
                array_keys( $ids ),
                $ids
            ),
            'plugins'   => array_keys( $plugins ),
        ];
    }

    /**
     * Active workflows that use YayMatik Pro while it isn't here: they don't start. No fix.
     *
     * @param array[] $workflows `WorkflowStore::all()`.
     * @return array The check, with `workflows` (`id`, `name`).
     */
    public static function needs_pro( array $workflows ): array {
        $found = array_filter( $workflows, fn( array $workflow ) => 'active' === $workflow['status'] && ProUsage::of( $workflow['graph'] ?? [] ) );
        return [
            'id'        => 'needs_pro',
            'status'    => $found ? 'problem' : 'ok',
            'count'     => count( $found ),
            'runIds'    => [],
            'fix'       => null,
            'workflows' => array_values(
                array_map(
                    fn( array $workflow ) => [
                        'id'   => (string) $workflow['id'],
                        'name' => (string) ( $workflow['name'] ?? '' ),
                    ],
                    $found
                )
            ),
        ];
    }

    /**
     * Other plugins' modules, and any module with an error in the last 24 hours (a refused one included).
     *
     * @return array[] `id`, `label`, `requiresApi` (null when not given), `errors` (newest first: `callback`, `message`, `count` (at least), `time` ISO 8601).
     */
    public static function extensions(): array {
        $modules = ModuleRegistry::modules();
        $rows    = [];
        foreach ( $modules as $id => $module ) {
            if ( YayMatikModule::ID !== $id && WoocommerceModule::ID !== $id ) {
                $rows[ $id ] = self::extension( $id, $module->label(), $module instanceof ExtensionModule ? $module->requires_api() : null );
            }
        }
        foreach ( Diagnostics::recent( 24 ) as $entry ) {
            $id                      = $entry['module'];
            $rows[ $id ]           ??= self::extension( $id, isset( $modules[ $id ] ) ? $modules[ $id ]->label() : $id );
            $rows[ $id ]['errors'][] = [
                'callback' => $entry['callback'],
                'message'  => $entry['message'],
                'count'    => $entry['count'],
                'time'     => gmdate( 'c', $entry['time'] ),
            ];
        }
        return array_values( $rows );
    }

    /**
     * Runs the check again and fixes what it finds now.
     *
     * @param string $check A key of `fixes()`.
     * @return int Runs queued or recovered; 1 when a daily job was scheduled again.
     */
    public static function fix( string $check ): int {
        $now = time();
        if ( 'cleanup_job' === $check ) {
            if ( ! self::job( Cleanup::HOOK, self::CLEANUP_LATE, $now )['count'] ) {
                return 0;
            }
            Cleanup::reschedule();
            return 1;
        }
        if ( isset( DailyJobs::all()[ $check ] ) ) {
            $job = DailyJobs::needed()[ $check ] ?? null;
            if ( ! $job || ! self::job( $job['hook'], $job['late'], $now )['count'] ) {
                return 0;
            }
            as_unschedule_all_actions( $job['hook'], [], ActionSchedulerQueue::GROUP );
            ( $job['schedule'] )();
            return 1;
        }
        $queue = new ActionSchedulerQueue();
        $fixed = 0;
        foreach ( self::runs( $now )[ $check ]['ids'] as $run_id ) {
            $done   = 'runs_queued' === $check ? $queue->enqueue( $run_id ) : $queue->recover( $run_id );
            $fixed += $done ? 1 : 0;
        }
        return $fixed;
    }

    /**
     * Stuck runs among the candidates, oldest first.
     *
     * @param array[]  $runs `id`, `status`, `started_at`, `wait_until` (GMT), oldest first.
     * @param callable $has_job fn( int $run_id, string $hook ): bool — a pending or in-progress job.
     * @param int      $now
     * @return array[] `runs_queued` / `runs_running` => [ `count`, `ids` (first 50), `capped` when `$runs` filled the scan ].
     */
    public static function classify( array $runs, callable $has_job, int $now ): array {
        $found = [
            'runs_queued'  => [],
            'runs_running' => [],
        ];
        foreach ( $runs as $run ) {
            $id = (int) $run['id'];
            switch ( $run['status'] ) {
                case RunStore::STATUS_QUEUED:
                    $overdue = self::before( $run['started_at'], $now - self::QUEUED_AFTER );
                    break;
                case RunStore::STATUS_WAITING:
                    $overdue = self::before( $run['wait_until'], $now - self::WAITING_AFTER );
                    break;
                default:
                    $overdue = RunStore::STATUS_RUNNING === $run['status'];
            }
            // A recovery job takes queued and waiting runs too.
            if ( $overdue && ! $has_job( $id, ActionSchedulerQueue::HOOK ) && ! $has_job( $id, ActionSchedulerQueue::RECOVER_HOOK ) ) {
                $found[ RunStore::STATUS_RUNNING === $run['status'] ? 'runs_running' : 'runs_queued' ][] = $id;
            }
        }
        $capped = count( $runs ) >= self::SCAN;
        return array_map(
            fn( array $ids ) => [
                'count' => count( $ids ),
                'ids'   => array_slice( $ids, 0, self::LIMIT ),
            ] + ( $capped ? [ 'capped' => true ] : [] ),
            $found
        );
    }

    /**
     * @param int $now
     */
    private static function runs( int $now ): array {
        $candidates = RunStore::overdue(
            gmdate( 'Y-m-d H:i:s', $now - self::QUEUED_AFTER ),
            gmdate( 'Y-m-d H:i:s', $now - self::WAITING_AFTER ),
            self::SCAN
        );
        return self::classify(
            $candidates,
            fn( int $run_id, string $hook ) => as_has_scheduled_action( $hook, [ $run_id ], ActionSchedulerQueue::GROUP ),
            $now
        );
    }

    /**
     * Whether an active workflow starts on a timer.
     *
     * @param array[] $workflows `WorkflowStore::all()`.
     */
    public static function uses_interval( array $workflows ): bool {
        foreach ( $workflows as $workflow ) {
            if ( 'active' === $workflow['status'] && Interval::ID === ( GraphSchema::trigger( $workflow['graph']['nodes'] ?? [] )['data']['block'] ?? '' ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * `cronOff`: WP-Cron is turned off while a workflow runs on a timer; a real server cron can't be detected, so it's a notice.
     *
     * @param int     $now
     * @param array[] $workflows
     */
    private static function jobs_late( int $now, array $workflows ): array {
        $count    = (int) \ActionScheduler::store()->query_actions(
            [
                'group'        => ActionSchedulerQueue::GROUP,
                'status'       => \ActionScheduler_Store::STATUS_PENDING,
                'date'         => as_get_datetime_object( $now - self::LATE_AFTER ),
                'date_compare' => '<',
            ],
            'count'
        );
        $cron_off = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON && self::uses_interval( $workflows );
        return [
            'id'      => 'jobs_late',
            'status'  => $count || $cron_off ? 'info' : 'ok',
            'count'   => $count,
            'runIds'  => [],
            'fix'     => null,
            'guide'   => self::CRON_GUIDE,
            'cronOff' => $cron_off,
        ];
    }

    /**
     * A recurring job that is missing, or late by more than `$late` seconds.
     *
     * @param string $hook
     * @param int    $late
     * @param int    $now
     * @return array `count`, `ids`.
     */
    private static function job( string $hook, int $late, int $now ): array {
        // True = running now (or async); an int = the next run's time.
        $next    = as_next_scheduled_action( $hook, [], ActionSchedulerQueue::GROUP );
        $problem = false === $next || ( is_int( $next ) && $next < $now - $late );
        return [
            'count' => $problem ? 1 : 0,
            'ids'   => [],
        ];
    }

    /**
     * @param string $id
     * @param array  $found `count`, `ids`, `capped`?.
     */
    private static function result( string $id, array $found ): array {
        return [
            'id'     => $id,
            'status' => $found['count'] ? 'problem' : 'ok',
            'count'  => $found['count'],
            'runIds' => $found['ids'],
            'fix'    => $found['count'] ? self::fixes()[ $id ] : null,
        ] + ( empty( $found['capped'] ) ? [] : [ 'capped' => true ] );
    }

    /**
     * @param string      $id
     * @param string      $label
     * @param string|null $requires_api
     */
    private static function extension( string $id, string $label, ?string $requires_api = null ): array {
        return [
            'id'          => $id,
            'label'       => $label,
            'requiresApi' => $requires_api,
            'errors'      => [],
        ];
    }

    /**
     * @param string|null $gmt
     * @param int         $cutoff
     */
    private static function before( ?string $gmt, int $cutoff ): bool {
        return ! empty( $gmt ) && strtotime( $gmt . ' UTC' ) < $cutoff;
    }
}
