<?php
namespace YayMatik\Workflow\Actions;

use YayMatik\Workflow\Core\Tags\TagStore;
use YayMatik\Workflow\Triggers\CustomerTagAdded;

defined( 'ABSPATH' ) || exit;

/** Tags the customer, making the tag when it doesn't exist. */
class AddCustomerTag extends TagAction {

    public const ID = 'add_customer_tag';

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return __( 'Add customer tag', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'Tag the customer: their account, or their email for a guest.', 'yaymatik-automation-for-woocommerce' );
    }

    public function emits(): array {
        return [ CustomerTagAdded::ID ];
    }

    protected function adds(): bool {
        return true;
    }

    protected function target(): string {
        return TagStore::CUSTOMER;
    }
}
