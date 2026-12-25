<?php
namespace YayMatik\Workflow\Templates\Welcome;

use YayMatik\Workflow\Core\Templates\Chain;

defined( 'ABSPATH' ) || exit;

/** One welcome email. */
final class WelcomeEmail extends WelcomeTemplate {

    public const ID = 'welcome-email';

    public function name(): string {
        return __( 'Welcome email', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'When a customer creates an account, welcome them with links to their account and the shop.', 'yaymatik-automation-for-woocommerce' );
    }

    public function steps(): array {
        return Chain::line( 'customer_account_created', [ Chain::email( 'email-1', self::welcome() ) ] );
    }
}
