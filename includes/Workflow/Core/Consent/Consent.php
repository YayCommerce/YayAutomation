<?php
namespace YayMatik\Workflow\Core\Consent;

use YayMatik\Workflow\Core\Email\UnsubscribeLink;
use YayMatik\Workflow\Core\Runtime\Cancellation;
use YayMatik\Workflow\Core\Storage\CartStore;
use YayMatik\Workflow\Core\Storage\ConsentStore;

defined( 'ABSPATH' ) || exit;

/** Whether marketing email may go to an address, and the unsubscribes that stop it. */
final class Consent {

    /**
     * Why a delivery to the address is held back; null = it may go.
     *
     * @param string|null $status `ConsentStore::status()` of the recipient.
     */
    public static function delivery_block( ?string $status ): ?string {
        return ConsentStore::UNSUBSCRIBED === $status ? __( 'The customer unsubscribed from these emails.', 'yaymatik-automation-for-woocommerce' ) : null;
    }

    /**
     * Why a cart's reminders don't reach its shopper; null = they may.
     *
     * @param string $email
     * @throws ConsentUnavailable When the read fails.
     */
    public static function marketing_block( string $email ): ?string {
        return ConsentStore::UNSUBSCRIBED === ConsentStore::status( $email ) ? Cancellation::unsubscribed() : null;
    }

    /**
     * Records the unsubscribe and stops the address's waiting cart runs, so none later makes a coupon nobody gets.
     *
     * @param string $email
     * @param string $source
     */
    public static function unsubscribe( string $email, string $source ): bool {
        if ( ! ConsentStore::unsubscribe( $email, $source ) ) {
            return false;
        }
        $carts = CartStore::for_email( UnsubscribeLink::normalize( $email ) );
        Cancellation::carts( array_map( 'intval', array_column( $carts, 'id' ) ), Cancellation::unsubscribed() );
        return true;
    }
}
