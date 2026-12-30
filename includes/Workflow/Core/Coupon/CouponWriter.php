<?php
namespace YayMatik\Workflow\Core\Coupon;

defined( 'ABSPATH' ) || exit;

/**
 * Where the coupon steps read and write WooCommerce coupons.
 */
interface CouponWriter {

    /**
     * Whether a coupon with this code exists, any status.
     *
     * @param string $code
     */
    public function exists( string $code ): bool;

    /**
     * The coupon with this code: null when there is none in any status, `published` false when it isn't published.
     *
     * @param string $code
     * @return array{published: bool, code?: string, discount_type?: string, amount?: float, free_shipping?: bool, expires?: int|null, usage_limit?: int, usage_count?: int}|null
     */
    public function lookup( string $code ): ?array;

    /**
     * Creates a coupon, always single use, once per customer.
     *
     * @param array $coupon [
     *     'code'           => string,
     *     'discount_type'  => 'percent'|'fixed_cart',
     *     'amount'         => float, 0 for free shipping,
     *     'free_shipping'  => bool,
     *     'expires'        => int|null Unix time, null = never,
     *     'minimum_amount' => float|null,
     *     'individual_use' => bool,
     *     'email'          => string Allowed email, '' = anyone,
     *     'run_id'         => int Run that made it, 0 = none (a preview never makes one),
     *     'node_id'        => string Graph node of the step that made it,
     *     'step_key'       => string The step's key, '' = none,
     *     'description'    => string,
     * ].
     * @return int 0 when it couldn't be saved.
     */
    public function create( array $coupon ): int;

    /**
     * The coupon an earlier try of this step saved: by its step key, else, outside a loop, a 1.0 coupon (no key) of this run and node.
     *
     * @param string $step_key
     * @param int    $run_id
     * @param string $node_id
     * @param bool   $in_loop
     * @return array{code: string, discount_type: string, amount: float, free_shipping: bool, expires: int|null}|null
     */
    public function find( string $step_key, int $run_id, string $node_id, bool $in_loop ): ?array;
}
