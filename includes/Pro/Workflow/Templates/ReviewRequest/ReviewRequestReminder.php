<?php
namespace YayMatik\Pro\Workflow\Templates\ReviewRequest;

use YayMatik\Workflow\Core\Templates\Chain;
use YayMatik\Workflow\Templates\ReviewRequest\ReviewRequestTemplate;

defined( 'ABSPATH' ) || exit;

/** The review request, then one reminder a week later. */
final class ReviewRequestReminder extends ReviewRequestTemplate {

    public const ID = 'review-request-reminder';

    public function name(): string {
        return __( 'Review request + reminder', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( '7 days after an order is completed, ask for a review of each product; a week later, remind once about the ones still not reviewed.', 'yaymatik-automation-for-woocommerce' );
    }

    public function steps(): array {
        return self::chain(
            Chain::customer_email(
                __( 'A quick review?', 'yaymatik-automation-for-woocommerce' ),
                __( 'Still have a minute?', 'yaymatik-automation-for-woocommerce' ),
                [ __( 'You haven’t reviewed these yet:', 'yaymatik-automation-for-woocommerce' ), '{{ order.review_products }}' ]
            )
        );
    }
}
