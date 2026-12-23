<?php
namespace YayMatik\Workflow\Actions;

use YayMatik\Workflow\Core\Tags\TagStore;

defined( 'ABSPATH' ) || exit;

/** Takes a tag off the customer. */
class RemoveCustomerTag extends TagAction {

    public const ID = 'remove_customer_tag';

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return __( 'Remove customer tag', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'Take a tag off the customer.', 'yaymatik-automation-for-woocommerce' );
    }

    protected function adds(): bool {
        return false;
    }

    protected function target(): string {
        return TagStore::CUSTOMER;
    }
}
