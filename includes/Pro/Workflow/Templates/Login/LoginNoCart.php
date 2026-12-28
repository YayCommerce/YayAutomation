<?php
namespace YayMatik\Pro\Workflow\Templates\Login;

use YayMatik\Workflow\Core\Templates\Chain;
use YayMatik\Workflow\Core\Templates\Template;

defined( 'ABSPATH' ) || exit;

/** A customer logs in and, an hour later, has added nothing to the cart since: a nudge back to the shop. */
final class LoginNoCart extends Template {

    public const ID = 'login-no-cart';

    public function workflow(): string {
        return 'login_no_cart';
    }

    public function category(): string {
        return 'customer_lifecycle';
    }

    public function created(): string {
        return '2026-11-18';
    }

    public function name(): string {
        return __( 'Logged in, nothing added to cart', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'When a customer logs in and adds nothing to the cart within an hour, send a reminder with a link to the shop. Once a week at most.', 'yaymatik-automation-for-woocommerce' );
    }

    public function steps(): array {
        $email = Chain::customer_email(
            __( 'Still looking around, {{ customer.first_name | default: "there" }}?', 'yaymatik-automation-for-woocommerce' ),
            __( 'Good to see you again', 'yaymatik-automation-for-woocommerce' ),
            [ __( 'Thanks for stopping by {{ site.name }}. Your favorites are a click away:', 'yaymatik-automation-for-woocommerce' ), '{{ site.shop_button }}' ]
        );
        return [
            [
                'id'     => 'trigger',
                'step'   => 'customer_logged_in',
                'config' => [
                    'when' => [ 'sign_in', 'return' ],
                    'days' => 7,
                ],
            ],
            Chain::wait( 'wait', 1, 'hours' ),
            [
                'id'     => 'condition',
                'step'   => 'condition',
                // Added before the login (or never): nothing added since. Same-day adds compare by time.
                'config' => [
                    'match' => 'any',
                    'rules' => [
                        Chain::rule( 'customer.last_added_to_cart', 'is_not_set' ),
                        array_merge( Chain::rule( 'customer.last_added_to_cart', 'before', 'trigger.time' ), [ 'valueType' => 'variable' ] ),
                    ],
                ],
                'then'   => [ Chain::email( 'email', $email ) ],
            ],
        ];
    }
}
