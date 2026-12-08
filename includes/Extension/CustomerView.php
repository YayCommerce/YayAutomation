<?php
namespace YayMatik\Extension;

defined( 'ABSPATH' ) || exit;

/** The customer that a data field on `customer` reads. It is the same whatever the trigger: order, cart, account or review. */
interface CustomerView {

    public function email(): string;

    /** The customer's account id, or 0 for a guest. */
    public function user_id(): int;

    public function first_name(): string;

    public function last_name(): string;

    /** The order id, or 0 unless the customer comes from an order. */
    public function order_id(): int;
}
