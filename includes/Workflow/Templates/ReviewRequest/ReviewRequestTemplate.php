<?php
namespace YayMatik\Workflow\Templates\ReviewRequest;

use YayMatik\Workflow\Core\Templates\Chain;
use YayMatik\Workflow\Core\Templates\Template;

defined( 'ABSPATH' ) || exit;

/** Ask for a review of what the customer hasn't reviewed yet. */
abstract class ReviewRequestTemplate extends Template {

    public function workflow(): string {
        return 'review_request';
    }

    public function category(): string {
        return 'post_purchase';
    }

    public function created(): string {
        return '2026-11-03';
    }

    /**
     * Something to review → wait → check again with fresh data → email; the reminder repeats the last three.
     *
     * @param array|null $reminder The reminder's Send email settings.
     */
    protected static function chain( ?array $reminder = null ): array {
        $has_products = Chain::rule( 'order.has_products_not_reviewed', 'is_true' );
        $still_valid  = fn( string $id, array $then ) => [
            'id'     => $id,
            'step'   => 'condition',
            'config' => [
                'match' => 'all',
                'rules' => [ Chain::rule( 'order.status', 'is', 'completed' ), $has_products, Chain::rule( 'customer.unsubscribed', 'is_false' ) ],
            ],
            'then'   => $then,
        ];
        $first        = Chain::customer_email(
            __( 'How did your order go?', 'yaymatik-automation-for-woocommerce' ),
            __( 'Tell us what you think', 'yaymatik-automation-for-woocommerce' ),
            [
                __( 'Thanks again for order {{ order.number }}. If you have a minute, tell other shoppers what you think:', 'yaymatik-automation-for-woocommerce' ),
                '{{ order.review_products }}',
                __( 'It takes a minute and helps a lot.', 'yaymatik-automation-for-woocommerce' ),
            ]
        );
        $emails       = [ Chain::email( 'email', $first ) ];
        if ( $reminder ) {
            $emails[] = Chain::wait( 'wait-2', 7, 'days' );
            $emails[] = $still_valid( 'still-valid-2', [ Chain::email( 'email-2', $reminder ) ] );
        }
        return [
            [
                'id'     => 'trigger',
                'step'   => 'order_status_changed',
                'config' => [
                    'from'          => [],
                    'to'            => [ 'completed' ],
                    'only_checkout' => false,
                ],
            ],
            [
                'id'     => 'condition',
                'step'   => 'condition',
                'config' => [
                    'match' => 'all',
                    'rules' => [ $has_products ],
                ],
                'then'   => [ Chain::wait( 'wait', 7, 'days' ), $still_valid( 'still-valid', $emails ) ],
            ],
        ];
    }
}
