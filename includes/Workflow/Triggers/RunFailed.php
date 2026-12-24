<?php
namespace YayMatik\Workflow\Triggers;

use YayMatik\Workflow\Core\Data\DataItem;
use YayMatik\Workflow\Core\Data\Type;
use YayMatik\Workflow\Core\Runtime\VersionGraphSource;
use YayMatik\Workflow\Core\Steps\StepRegistry;
use YayMatik\Workflow\Core\Steps\Trigger;
use YayMatik\Workflow\Core\Storage\RunStepStore;
use YayMatik\Workflow\Core\Storage\RunStore;
use YayMatik\Workflow\Core\Storage\WorkflowStore;

defined( 'ABSPATH' ) || exit;

/** A workflow run failed, for good: a retry that waits, a step that went on (`continue`) and a cancelled run don't count. Event args hold `run_id` and `count`. */
class RunFailed extends Trigger {

    public const ID = 'run_failed';

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return __( 'Workflow run failed', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'Starts when a workflow run fails, so you can be told which step failed and why.', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'bell';
    }

    public function category(): string {
        return 'flow';
    }

    public function summary(): string {
        return __( 'When a workflow run fails', 'yaymatik-automation-for-woocommerce' );
    }

    public function provides(): array {
        return [];
    }

    public function fields(): array {
        return [];
    }

    public function facts(): array {
        $fact = [
            'type'         => DataItem::TYPE_STRING,
            'value_type'   => Type::string(),
            'options'      => null,
            'conditional'  => true,
            'merge_tag'    => true,
            'block'        => false,
            'display'      => null,
            'timestamp'    => null,
            'help'         => null,
            'search'       => null,
            'meta'         => null,
            'meta_blocked' => null,
        ];
        return [
            'workflow_name' => [ 'label' => __( 'Workflow', 'yaymatik-automation-for-woocommerce' ) ] + $fact,
            'step'          => [ 'label' => __( 'Failed step', 'yaymatik-automation-for-woocommerce' ) ] + $fact,
            'error'         => [ 'label' => __( 'Error', 'yaymatik-automation-for-woocommerce' ) ] + $fact,
            'run_url'       => [ 'label' => __( 'Run link', 'yaymatik-automation-for-woocommerce' ) ] + $fact,
        ];
    }

    public function sample_facts(): array {
        return [
            'workflow_name' => __( 'Order follow-up', 'yaymatik-automation-for-woocommerce' ),
            'step'          => __( 'Send email', 'yaymatik-automation-for-woocommerce' ),
            'error'         => __( 'Couldn’t send the email.', 'yaymatik-automation-for-woocommerce' ),
            'run_url'       => self::url( 1, 1 ),
        ];
    }

    /**
     * Each failure, and which one it is in this process.
     *
     * @param callable $emit
     */
    public function listen( callable $emit ): void {
        add_action(
            'yaymatik_run_failed',
            function ( $run_id, $count ) use ( $emit ) {
                $emit(
                    [
                        'run_id' => (int) $run_id,
                        'count'  => (int) $count,
                    ]
                );
            },
            10,
            2
        );
    }

    /**
     * Null for a failed run of a workflow on this trigger (an alert that fails must not start another), for a test run, and for a run that is gone.
     *
     * @param array $args
     */
    public function context( array $args ): ?array {
        $run = RunStore::find( (int) ( $args['run_id'] ?? 0 ) );
        return $run && self::ID !== $run['trigger_id'] && RunStore::MODE_TEST !== ( $run['mode'] ?? '' ) ? [ 'run_id' => (int) $run['id'] ] : null;
    }

    /**
     * What the alert says, as text: no address stays in it, so the alert's run keeps none.
     *
     * @param array $args
     */
    public function refs( array $args ): ?array {
        $run = RunStore::find( (int) ( $args['run_id'] ?? 0 ) );
        if ( ! $run ) {
            return null;
        }
        $shown    = WorkflowStore::find( (int) $run['workflow_id'] );
        $workflow = $shown ?? WorkflowStore::find( (int) $run['workflow_id'], true );
        return [
            'workflow_name' => $workflow ? (string) $workflow['name'] : '#' . $run['workflow_id'],
            'step'          => self::failed_step( $run ),
            'error'         => (string) preg_replace( '/[^\s<>"\'@]+@[^\s<>"\'@]+/', '[email]', (string) $run['error'] ),
            // A hidden workflow (a broadcast's) has no editor page; its run shows on the broadcast.
            'run_url'       => $workflow && ! $shown ? admin_url( 'admin.php?page=yaymatik#/segments?tab=broadcasts' ) : self::url( (int) $run['workflow_id'], (int) $run['id'] ),
        ];
    }

    /**
     * @param array $args
     */
    public function subject( array $args ): string {
        return 'run:' . (int) ( $args['run_id'] ?? 0 );
    }

    /**
     * The name of the step the run stopped at: its last failed row with the run's error.
     *
     * @param array $run
     */
    private static function failed_step( array $run ): string {
        $row   = RunStepStore::failed_at( (int) $run['id'], (string) $run['error'] );
        $graph = $row ? ( new VersionGraphSource() )->graph( (int) $run['version_id'] ) : null;
        $block = '';
        foreach ( (array) ( $graph['nodes'] ?? [] ) as $node ) {
            if ( $row && ( $node['id'] ?? '' ) === $row['step_id'] ) {
                $block = (string) ( $node['data']['block'] ?? '' );
            }
        }
        $step = '' === $block ? null : StepRegistry::get( $block );
        return $step ? $step->label() : '';
    }

    /**
     * @param int $workflow_id
     * @param int $run_id
     */
    private static function url( int $workflow_id, int $run_id ): string {
        return admin_url( 'admin.php?page=yaymatik#/workflows/' . $workflow_id . '?run=' . $run_id );
    }
}
