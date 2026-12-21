<?php
namespace YayMatik\Workflow\Core\Runtime;

use YayMatik\Workflow\Core\Email\DeliveryStatus;
use YayMatik\Workflow\Core\Steps\StepRegistry;
use YayMatik\Workflow\Extension\Run\Fire;

defined( 'ABSPATH' ) || exit;

/** Builds the Dispatcher and the Worker over the real stores and Action Scheduler, and hooks them. */
final class Runtime {

    /** @var Dispatcher|null */
    private static $dispatcher = null;

    /** @var Worker|null */
    private static $worker = null;

    /** @var Replay|null */
    private static $replay = null;

    public static function boot(): void {
        if ( self::$worker ) {
            return;
        }
        $runs      = new DbRunRepository();
        $queue     = new ActionSchedulerQueue();
        $workflows = new RepositoryWorkflows();

        $graphs           = new VersionGraphSource();
        $worker           = new Worker( $runs, $graphs, $queue, $workflows );
        self::$worker     = $worker;
        self::$replay     = new Replay( $runs, $graphs, $queue, $workflows );
        self::$dispatcher = new Dispatcher(
            $runs,
            $queue,
            $workflows,
            function ( int $run_id ) use ( $worker ): void {
                $worker->run( $run_id );
            },
            [ $worker, 'current' ],
            [ StepRegistry::class, 'triggers' ]
        );
        $worker->register();
        add_action( 'yaymatik_workflow_deleted', [ RefusedStarts::class, 'forget' ] );
        DeliveryStatus::register();
        ( new Fire( $workflows, self::$dispatcher, [ StepRegistry::class, 'get' ] ) )->register();
        // Not on plugins_loaded: the trigger list reads the modules, and a plugin loaded after this one adds its own then.
        add_action( 'init', [ self::$dispatcher, 'register' ], 0 );
    }

    /** Null before `boot()`, e.g. without WooCommerce. */
    public static function dispatcher(): ?Dispatcher {
        return self::$dispatcher;
    }

    /** Null before `boot()`. */
    public static function replay(): ?Replay {
        return self::$replay;
    }

    /** Null before `boot()`. */
    public static function worker(): ?Worker {
        return self::$worker;
    }
}
