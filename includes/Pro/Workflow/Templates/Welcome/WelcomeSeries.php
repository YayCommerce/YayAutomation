<?php
namespace YayMatik\Pro\Workflow\Templates\Welcome;

use YayMatik\Workflow\Core\Templates\Chain;
use YayMatik\Workflow\Templates\Welcome\WelcomeTemplate;

defined( 'ABSPATH' ) || exit;

/** The welcome email, new products after 3 days, an offer to help after 7. */
final class WelcomeSeries extends WelcomeTemplate {

    public const ID = 'welcome-series';

    public function name(): string {
        return __( 'Welcome 3-email series', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'Three emails after a customer creates an account: a welcome right away, new products after 3 days, an offer to help after 7 days.', 'yaymatik-automation-for-woocommerce' );
    }

    public function steps(): array {
        $new_subject  = __( 'New in the shop', 'yaymatik-automation-for-woocommerce' );
        $help_subject = __( 'Anything we can help with?', 'yaymatik-automation-for-woocommerce' );
        return Chain::line(
            'customer_account_created',
            [
                Chain::email( 'email-1', self::welcome() ),
                Chain::wait( 'wait-1', 3, 'days' ),
                Chain::email(
                    'email-2',
                    Chain::customer_email(
                        $new_subject,
                        $new_subject,
                        [ __( 'Here’s what just arrived at {{ site.name }}:', 'yaymatik-automation-for-woocommerce' ), '{{ site.new_products }}', '{{ site.shop_button }}' ]
                    )
                ),
                Chain::wait( 'wait-2', 4, 'days' ),
                Chain::email(
                    'email-3',
                    Chain::customer_email(
                        $help_subject,
                        $help_subject,
                        [ __( 'Reply to this email if you have a question. Your orders and addresses are in your account:', 'yaymatik-automation-for-woocommerce' ), '{{ site.account_button }}' ]
                    )
                ),
            ]
        );
    }
}
