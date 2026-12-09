<?php
namespace YayMatik\Workflow\Core\Runtime;

use YayMatik\Workflow\Core\Data\DataItem;
use YayMatik\Workflow\Core\Data\Ref;
use YayMatik\Workflow\Core\Data\RefResolver;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Storage\CartStore;
use YayMatik\Workflow\Core\Steps\StepRegistry;
use YayMatik\Workflow\Core\Steps\Trigger;
use YayMatik\Workflow\Core\Storage\RunStore;
use YayMatik\Workflow\DataItems\CustomerData;

defined( 'ABSPATH' ) || exit;

/** Runs, step rows and run stats shaped like the TS types, without scope or cursor. */
final class RunPresenter {

    /**
     * @param array $run
     */
    private static function run( array $run ): array {
        return [
            'id'          => (string) $run['id'],
            'workflowId'  => (string) $run['workflow_id'],
            'versionId'   => (string) $run['version_id'],
            'triggerId'   => (string) $run['trigger_id'],
            'subject'     => (string) $run['subject'],
            'status'      => (string) $run['status'],
            'error'       => null === $run['error'] ? null : (string) $run['error'],
            'waitUntil'   => self::iso( $run['wait_until'] ?? null ),
            // 0 in the table: started by an event, not by another run.
            'parentRunId' => (int) $run['parent_run_id'] ? (string) $run['parent_run_id'] : null,
            'rootRunId'   => (string) $run['root_run_id'],
            'depth'       => (int) $run['depth'],
            'startedAt'   => self::iso( $run['started_at'] ?? null ),
            'finishedAt'  => self::iso( $run['finished_at'] ?? null ),
        ];
    }

    /**
     * A row of a workflow's runs list.
     *
     * @param array $run
     * @param int   $steps_run
     */
    public static function item( array $run, int $steps_run ): array {
        return self::run( $run ) + self::subject( (string) $run['subject'], (array) ( $run['scope'] ?? [] ) ) + [ 'stepsRun' => $steps_run ];
    }

    /**
     * What a run is about, for people: "Order #1012" and its admin URL (null once the order is gone), a cart's shopper, an account's email, or a guest's.
     *
     * @param string $subject
     * @param array  $scope
     * @return array `subjectLabel`, `subjectUrl`.
     */
    private static function subject( string $subject, array $scope ): array {
        list( $type, $id ) = array_pad( explode( ':', $subject, 2 ), 2, '' );
        if ( 'email' === $type ) {
            $customer = Ref::from_json( $scope['trigger'][ CustomerData::ID ] ?? null );
            $email    = $customer ? $customer->id() : '';
            return [
                // An erased guest's ref holds `[deleted]`, and its subject `email:[deleted]`.
                'subjectLabel' => is_email( $email ) ? $email : __( 'Guest customer', 'yaymatik-automation-for-woocommerce' ),
                'subjectUrl'   => null,
            ];
        }
        if ( 'cart' === $type && (int) $id > 0 ) {
            $cart = CartStore::find( (int) $id );
            return [
                /* translators: %d: cart id */
                'subjectLabel' => $cart && '' !== $cart['email'] ? $cart['email'] : sprintf( __( 'Cart #%d', 'yaymatik-automation-for-woocommerce' ), (int) $id ),
                'subjectUrl'   => null,
            ];
        }
        if ( 'user' === $type && (int) $id > 0 ) {
            $customer = RefResolver::account( (int) $id );
            $email    = $customer ? (string) $customer->get_billing_email() : '';
            return [
                /* translators: %d: user id */
                'subjectLabel' => '' !== $email ? $email : sprintf( __( 'Customer #%d', 'yaymatik-automation-for-woocommerce' ), (int) $id ),
                // Not get_edit_user_link(): empty when this user can't edit that one. The page checks access itself.
                'subjectUrl'   => $customer ? admin_url( 'user-edit.php?user_id=' . (int) $id ) : null,
            ];
        }
        if ( 'review' === $type && (int) $id > 0 ) {
            $review = get_comment( (int) $id );
            return [
                /* translators: %d: review (comment) id */
                'subjectLabel' => sprintf( __( 'Review #%d', 'yaymatik-automation-for-woocommerce' ), (int) $id ),
                // Not get_edit_comment_link(): empty when this user can't edit it. The page checks access itself.
                'subjectUrl'   => $review ? admin_url( 'comment.php?action=editcomment&c=' . (int) $id ) : null,
            ];
        }
        if ( 'order' !== $type || (int) $id <= 0 ) {
            return [
                'subjectLabel' => $subject,
                'subjectUrl'   => null,
            ];
        }
        $order = function_exists( 'wc_get_order' ) ? wc_get_order( (int) $id ) : false;
        return [
            /* translators: %s: order number */
            'subjectLabel' => sprintf( __( 'Order #%s', 'yaymatik-automation-for-woocommerce' ), $order ? $order->get_order_number() : (int) $id ),
            'subjectUrl'   => $order ? $order->get_edit_order_url() : null,
        ];
    }

    /**
     * A run with its subject and step rows, each with its step type and the label of the path it took.
     *
     * @param array      $run
     * @param array[]    $steps
     * @param array|null $graph
     */
    public static function detail( array $run, array $steps, ?array $graph ): array {
        $types   = [];
        $configs = [];
        foreach ( (array) ( $graph['nodes'] ?? [] ) as $node ) {
            $block = $node['data']['block'] ?? null;
            if ( is_string( $block ) && '' !== $block ) {
                $types[ (string) ( $node['id'] ?? '' ) ]   = $block;
                $configs[ (string) ( $node['id'] ?? '' ) ] = (array) ( $node['data']['config'] ?? [] );
            }
        }
        $labels = [];
        $path   = function ( array $step ) use ( $types, $configs, &$labels ): ?string {
            $handle  = (string) ( $step['handle'] ?? '' );
            $step_id = (string) $step['step_id'];
            $type    = $types[ $step_id ] ?? null;
            if ( '' === $handle || null === $type ) {
                return null;
            }
            if ( ! isset( $labels[ $step_id ] ) ) {
                $def                = StepRegistry::get( $type );
                $labels[ $step_id ] = $def ? $def->handles( $def->sanitize( $configs[ $step_id ] ) ) : [];
            }
            return $labels[ $step_id ][ $handle ] ?? null;
        };
        return self::run( $run ) + self::subject( (string) $run['subject'], (array) ( $run['scope'] ?? [] ) ) + [
            'facts'             => self::facts( $run ),
            'stoppedByOrderUrl' => self::stopped_by_order_url( $run ),
            'steps'             => array_map(
                fn( array $step ) => self::step( $step ) + [
                    'stepType'    => $types[ (string) $step['step_id'] ] ?? null,
                    'handleLabel' => $path( $step ),
                ],
                $steps
            ),
        ];
    }

    /**
     * The trigger's facts as stored at event time, with their labels.
     *
     * @param array $run
     * @return array[] [ [ 'label', 'value' ], … ]
     */
    private static function facts( array $run ): array {
        $trigger = StepRegistry::get( (string) $run['trigger_id'] );
        $values  = (array) ( $run['scope']['trigger'] ?? [] );
        $facts   = [];
        foreach ( $trigger instanceof Trigger ? $trigger->facts() : [] as $key => $fact ) {
            if ( isset( $values[ $key ] ) && is_scalar( $values[ $key ] ) ) {
                $facts[] = [
                    'label' => $fact['label'],
                    'value' => DataItem::display( [ 'value' => fn() => Scope::fact_value( $fact, $values[ $key ] ) ] + $fact, null, false ),
                ];
            }
        }
        return $facts;
    }

    /**
     * The admin URL of the order that ended or skipped a cart run; null for anything else, also an order placed after the run stopped for another reason.
     *
     * @param array $run
     */
    private static function stopped_by_order_url( array $run ): ?string {
        list( $type, $id ) = array_pad( explode( ':', (string) $run['subject'], 2 ), 2, '' );
        if ( 'cart' !== $type || ! in_array( $run['status'], [ RunStore::STATUS_CANCELLED, RunStore::STATUS_SKIPPED ], true ) ) {
            return null;
        }
        $cart = CartStore::find( (int) $id );
        if ( ! $cart || CartStore::ORDERED !== $cart['status'] || (int) $cart['order_id'] <= 0 ) {
            return null;
        }
        $order   = wc_get_order( (int) $cart['order_id'] );
        $created = $order ? $order->get_date_created() : null;
        return $created && $created->getTimestamp() <= strtotime( (string) $run['finished_at'] . ' UTC' ) ? $order->get_edit_order_url() : null;
    }

    /**
     * A workflow's run stats, zero when it never ran.
     *
     * @param array|null $stats From `RunStore::stats()`.
     */
    public static function stats( ?array $stats ): array {
        return [
            'runs30d'       => (int) ( $stats['recent'] ?? 0 ),
            'lastRunAt'     => self::iso( $stats['last_run'] ?? null ),
            'lastRunStatus' => $stats['last_status'] ?? null,
            'lastRunId'     => $stats ? (string) $stats['last_id'] : null,
            'waitingRuns'   => (int) ( $stats['waiting'] ?? 0 ),
        ];
    }

    private static function step( array $step ): array {
        return [
            'id'         => (string) $step['id'],
            'runId'      => (string) $step['run_id'],
            'stepId'     => (string) $step['step_id'],
            'iteration'  => (int) $step['iteration'],
            'status'     => (string) $step['status'],
            'input'      => (object) $step['input'],
            'output'     => (object) $step['output'],
            'error'      => null === $step['error'] ? null : (string) $step['error'],
            'handle'     => isset( $step['handle'] ) && '' !== $step['handle'] ? (string) $step['handle'] : null,
            'attempt'    => (int) $step['attempt'],
            'startedAt'  => self::iso( $step['started_at'] ?? null ),
            'finishedAt' => self::iso( $step['finished_at'] ?? null ),
        ];
    }

    /**
     * Stored GMT `Y-m-d H:i:s` → `2026-10-12T08:03:04+00:00`; empty → null.
     *
     * @param string|null $gmt
     */
    public static function iso( ?string $gmt ): ?string {
        if ( null === $gmt || '' === $gmt || 0 === strpos( $gmt, '0000-00-00' ) ) {
            return null;
        }
        return ( new \DateTimeImmutable( $gmt, new \DateTimeZone( 'UTC' ) ) )->format( 'c' );
    }
}
