<?php
namespace YayMatik\Workflow\Core\Runtime;

use YayMatik\Workflow\Core\Storage\RunStepStore;
use YayMatik\Workflow\Core\Storage\RunStore;
use YayMatik\Workflow\Core\Storage\TriggerClaimStore;

defined( 'ABSPATH' ) || exit;

/** Cancels waiting runs: a workflow's when it is turned off or updated, a cart's when it is ordered or gone or its shopper unsubscribes, a person's by a step. */
final class Cancellation {

    /** Why a run stopped: its workflow was deactivated. */
    public static function turned_off(): string {
        return __( 'The workflow was deactivated.', 'yaymatik-automation-for-woocommerce' );
    }

    /** Why a waiting run stopped: its workflow was updated. */
    public static function updated(): string {
        return __( 'The workflow was updated.', 'yaymatik-automation-for-woocommerce' );
    }

    /** Why a run about a cart stopped: the cart's row is gone. */
    public static function cart_gone(): string {
        return __( 'The cart was emptied or deleted.', 'yaymatik-automation-for-woocommerce' );
    }

    /** Why a run about a cart stopped: its shopper unsubscribed. */
    public static function unsubscribed(): string {
        return __( 'The shopper unsubscribed from these emails.', 'yaymatik-automation-for-woocommerce' );
    }

    /**
     * Why a run about a cart stopped: its shopper ordered.
     *
     * @param int $order_id
     */
    public static function order_placed( int $order_id ): string {
        $order = wc_get_order( $order_id );
        /* translators: %s: order number */
        return sprintf( __( 'The shopper placed order #%s.', 'yaymatik-automation-for-woocommerce' ), $order ? $order->get_order_number() : $order_id );
    }

    /**
     * Why a run about an inactive customer stopped: they ordered again.
     *
     * @param int $order_id
     */
    public static function customer_ordered( int $order_id ): string {
        $order = wc_get_order( $order_id );
        /* translators: %s: order number */
        return sprintf( __( 'The customer placed order #%s.', 'yaymatik-automation-for-woocommerce' ), $order ? $order->get_order_number() : $order_id );
    }

    /**
     * Why a waiting run stopped: a Stop waiting runs step ended it.
     *
     * @param string $workflow_name
     * @param int    $run_id
     */
    public static function stopped_by_step( string $workflow_name, int $run_id ): string {
        /* translators: 1: workflow name, 2: run number */
        return sprintf( __( 'Stopped by “%1$s” (run #%2$d).', 'yaymatik-automation-for-woocommerce' ), $workflow_name, $run_id );
    }

    /**
     * Ends these runs if still waiting.
     *
     * @param int[]  $run_ids
     * @param string $reason
     * @return int How many runs were cancelled.
     */
    public static function stopped_by( array $run_ids, string $reason ): int {
        return $run_ids ? self::cancel( $run_ids, $reason ) : 0;
    }

    /**
     * Their Action Scheduler jobs stay: when one fires, the run can't be taken, so it does nothing.
     *
     * @param int    $workflow_id
     * @param string $reason
     * @return int How many runs were cancelled.
     */
    public static function waiting( int $workflow_id, string $reason ): int {
        return self::cancel( RunStore::waiting_ids( $workflow_id ), $reason );
    }

    /**
     * Ends these due runs whose item is gone, if they are still waiting (a Wait, a hold, or a backoff).
     *
     * @param int[]  $run_ids
     * @param string $reason
     */
    public static function due_gone( array $run_ids, string $reason ): int {
        return $run_ids ? self::cancel( $run_ids, $reason ) : 0;
    }

    /**
     * @param int[]  $cart_ids
     * @param string $reason
     * @return int How many runs were cancelled.
     */
    public static function carts( array $cart_ids, string $reason ): int {
        return self::cancel( RunStore::waiting_ids_for_subjects( array_map( fn( int $id ) => 'cart:' . $id, $cart_ids ) ), $reason );
    }

    /**
     * @param int[]  $ids
     * @param string $reason
     */
    private static function cancel( array $ids, string $reason ): int {
        $count = RunStore::cancel_waiting( $ids, $reason );
        if ( $count ) {
            RunStepStore::cancel_waiting( $ids, $reason );
            // A due run still at its start check did nothing: the sweep may start its item again.
            foreach ( RunStore::unstarted_due_claims( $ids, $reason ) as list( $workflow_id, $key ) ) {
                TriggerClaimStore::release( $workflow_id, $key );
            }
        }
        return $count;
    }
}
