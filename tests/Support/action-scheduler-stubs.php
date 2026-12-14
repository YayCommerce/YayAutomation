<?php
/**
 * Action Scheduler functions over `$GLOBALS['yay_test_as']`: a list of `hook`, `args`, `group`, `at`, `status`.
 *
 * @package YayMatik
 */

// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed, Generic.CodeAnalysis.UnusedFunctionParameter, PHPCompatibility.FunctionDeclarations.NewClosure.ThisFoundOutsideClass

if ( ! function_exists( 'as_enqueue_async_action' ) ) {
    function as_enqueue_async_action( $hook, $args = [], $group = '' ) {
        return as_schedule_single_action( null, $hook, $args, $group );
    }

    function as_schedule_single_action( $timestamp, $hook, $args = [], $group = '' ) {
        if ( ! empty( $GLOBALS['yay_test_as_throws'] ) ) {
            throw new RuntimeException( 'Action Scheduler is down.' );
        }
        $GLOBALS['yay_test_as'][] = [
            'hook'   => $hook,
            'args'   => $args,
            'group'  => $group,
            'at'     => $timestamp,
            'status' => 'pending',
        ];
        return count( $GLOBALS['yay_test_as'] );
    }

    function as_get_scheduled_actions( $query = [], $return_format = 'OBJECT' ) {
        $found = [];
        foreach ( $GLOBALS['yay_test_as'] ?? [] as $i => $job ) {
            // Null args and an empty group: any, as in Action Scheduler.
            if ( $job['hook'] === $query['hook'] && ( null === $query['args'] || $job['args'] === $query['args'] ) && ( '' === $query['group'] || $job['group'] === $query['group'] ) && in_array( $job['status'], (array) $query['status'], true ) ) {
                $found[ $i + 1 ] = $job;
            }
        }
        if ( 'ids' === $return_format ) {
            return array_keys( $found );
        }
        // Like Action Scheduler's objects: `get_args()` and the time.
        return array_map(
            function ( $job ) {
                return new class( $job ) {
                    private $job;

                    public function __construct( $job ) {
                        $this->job = $job;
                    }

                    public function get_args() {
                        return $this->job['args'];
                    }
                };
            },
            $found
        );
    }

    function as_has_scheduled_action( $hook, $args = null, $group = '' ) {
        $query = [
            'hook'   => $hook,
            'args'   => $args,
            'group'  => $group,
            'status' => [ 'pending', 'in-progress' ],
        ];
        return (bool) as_get_scheduled_actions( $query );
    }

    function as_schedule_recurring_action( $timestamp, $interval_in_seconds, $hook, $args = [], $group = '' ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- same signature as Action Scheduler.
        return as_schedule_single_action( $timestamp, $hook, $args, $group );
    }

    // The first pending action's time, or false.
    function as_next_scheduled_action( $hook, $args = null, $group = '' ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- same signature as Action Scheduler.
        foreach ( $GLOBALS['yay_test_as'] ?? [] as $job ) {
            if ( $job['hook'] === $hook && ( '' === $group || $job['group'] === $group ) && 'pending' === $job['status'] ) {
                return $job['at'];
            }
        }
        return false;
    }

    // Pending actions of the hook; args and group narrow it only when given, as in Action Scheduler.
    function as_unschedule_all_actions( $hook, $args = null, $group = '' ) {
        foreach ( $GLOBALS['yay_test_as'] ?? [] as $i => $job ) {
            if ( $job['hook'] === $hook && 'pending' === $job['status'] && ( null === $args || $job['args'] === $args ) && ( '' === $group || $job['group'] === $group ) ) {
                $GLOBALS['yay_test_as'][ $i ]['status'] = 'canceled';
            }
        }
    }
}//end if
