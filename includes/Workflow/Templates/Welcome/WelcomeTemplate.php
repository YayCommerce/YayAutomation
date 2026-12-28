<?php
namespace YayMatik\Workflow\Templates\Welcome;

use YayMatik\Workflow\Core\Templates\Chain;
use YayMatik\Workflow\Core\Templates\Template;

defined( 'ABSPATH' ) || exit;

/** Welcome a customer who creates an account. */
abstract class WelcomeTemplate extends Template {

    public function workflow(): string {
        return 'welcome';
    }

    public function category(): string {
        return 'customer_lifecycle';
    }

    public function created(): string {
        return '2026-11-03';
    }

    protected static function welcome(): array {
        $subject = __( 'Welcome to {{ site.name }}', 'yaymatik-automation-for-woocommerce' );
        return Chain::customer_email(
            $subject,
            $subject,
            [
                __( 'Your account is ready. You can track orders, save addresses and check out faster next time.', 'yaymatik-automation-for-woocommerce' ),
                '{{ site.welcome_links }}',
            ]
        );
    }
}
