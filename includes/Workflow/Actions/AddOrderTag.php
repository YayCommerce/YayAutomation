<?php
namespace YayMatik\Workflow\Actions;

use YayMatik\Workflow\Core\Tags\TagStore;

defined( 'ABSPATH' ) || exit;

/** Tags the order, making the tag when it doesn't exist. */
class AddOrderTag extends TagAction {

    public const ID = 'add_order_tag';

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return __( 'Add order tag', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'Tag the order.', 'yaymatik-automation-for-woocommerce' );
    }

    protected function adds(): bool {
        return true;
    }

    protected function target(): string {
        return TagStore::ORDER;
    }
}
