<?php
namespace YayMatik\Extension;

defined( 'ABSPATH' ) || exit;

/** The saved cart that a data field on `cart` reads. */
interface CartView {

    public function id(): int;

    public function email(): string;

    /** The cart owner's account id, or 0 for a guest. */
    public function user_id(): int;

    public function currency(): string;

    public function total(): float;

    /** @return array[] One array per cart line, with `product_id`, `variation_id`, `quantity` and `line_total`. */
    public function items(): array;
}
