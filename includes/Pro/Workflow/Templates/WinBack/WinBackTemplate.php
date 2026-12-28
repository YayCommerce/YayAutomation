<?php
namespace YayMatik\Pro\Workflow\Templates\WinBack;

use YayMatik\Workflow\Core\Templates\Chain;
use YayMatik\Workflow\Core\Templates\Template;

defined( 'ABSPATH' ) || exit;

/** Bring back a customer whose last order is 90 days old; versions differ in the coupon and its line. */
abstract class WinBackTemplate extends Template {

    public function workflow(): string {
        return 'win_back';
    }

    public function category(): string {
        return 'customer_lifecycle';
    }

    public function created(): string {
        return '2026-11-03';
    }

    /**
     * @param array  $coupon Generate coupon settings over its defaults and 14 days.
     * @param string $offer
     */
    protected static function chain( array $coupon, string $offer ): array {
        $email = Chain::customer_email(
            __( 'We miss you at {{ site.name }}', 'yaymatik-automation-for-woocommerce' ),
            __( 'It’s been a while', 'yaymatik-automation-for-woocommerce' ),
            [ $offer, Chain::COUPON_LINE, '{{ site.shop_button }}' ]
        );
        return [
            [
                'id'     => 'trigger',
                'step'   => 'customer_inactive',
                'config' => [ 'days' => 90 ],
            ],
            [
                'id'     => 'condition',
                'step'   => 'condition',
                'config' => [
                    'match' => 'all',
                    'rules' => [ Chain::rule( 'customer.unsubscribed', 'is_false' ) ],
                ],
                'then'   => [
                    Chain::coupon( array_merge( [ 'expiry_days' => 14 ], $coupon ) ),
                    Chain::email( 'email', $email ),
                ],
            ],
        ];
    }
}
