<?php
namespace YayMatik\Extension;

defined( 'ABSPATH' ) || exit;

/** The step an action's `handle` receives. It reads the run's data and returns how the step ends. */
interface Step {

    /**
     * The run's order, or null when it has none. Inside a For each over orders, the item's order.
     *
     * @return \WC_Order|null
     */
    public function order();

    /**
     * The order's account if it has one, else the account of the payload's `user_id`. It is null for a guest. Inside a For each over orders or customers, the item's customer: no fallback to the payload.
     *
     * @return \WP_User|null
     */
    public function user();

    /** The customer's email, or '' when there is none. Inside a For each over orders or customers, the item's. */
    public function customer_email(): string;

    /**
     * The run's saved cart, or null when it has none.
     *
     * @return object|null
     */
    public function cart();

    /**
     * The loaded object of a data item, or null when the run has none.
     *
     * @param string $id
     * @return object|null
     */
    public function item( string $id );

    /**
     * A value by its merge-tag path, such as `customer.first_name` or `steps.coupon.code`. It is null when the value is missing.
     *
     * @param string $path
     * @return mixed
     */
    public function get( string $path );

    /**
     * Returns `$text` with its merge tags filled in.
     *
     * @param string $text
     * @param bool   $html Escape the values for HTML.
     */
    public function render( string $text, bool $html = false ): string;

    /** Whether the step runs on sample or made-up data, as in Preview and Send test. */
    public function is_preview(): bool;

    /** The unsubscribe link for an email action's footer. It is `#` in Preview and Send test, and '' outside an email's `build`. */
    public function unsubscribe_url(): string;

    /** Whether the step must do nothing real: in a test run, and in an email's `build` during Send test. An action with a side effect then skips it. */
    public function is_test(): bool;

    /** The run step's key, which stays the same when the run is replayed, or '' outside a run. Store it with a grant so the grant happens once. */
    public function key(): string;

    /**
     * Return this from `handle` when the step is done.
     *
     * @param array $outputs
     * @return mixed
     */
    public function done( array $outputs = [] );

    /**
     * Return this from `handle` when there is nothing to do. The run goes on.
     *
     * @param string $reason
     * @return mixed
     */
    public function skip( string $reason );

    /**
     * Return this from `handle` on an error. The step's `on_error` setting decides what happens next; `$retry` marks an error that may pass (a timeout): with `retry` declared on the action and Retries set on the step, it is tried again later.
     *
     * @param string $reason
     * @param bool   $retry
     * @return mixed
     */
    public function fail( string $reason, bool $retry = false );
}
