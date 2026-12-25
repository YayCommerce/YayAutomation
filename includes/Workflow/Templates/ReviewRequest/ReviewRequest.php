<?php
namespace YayMatik\Workflow\Templates\ReviewRequest;

defined( 'ABSPATH' ) || exit;

/** One review request a week after the order is completed. */
final class ReviewRequest extends ReviewRequestTemplate {

    public const ID = 'review-request';

    public function name(): string {
        return __( 'Review request', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( '7 days after an order is completed, ask for a review of each product the customer hasn’t reviewed yet.', 'yaymatik-automation-for-woocommerce' );
    }

    public function steps(): array {
        return self::chain();
    }
}
