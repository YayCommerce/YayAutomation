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
     * @param bool        $opt_in Opt-in mode applies: it's on and the recipient is the run's customer.
     */
    public static function delivery_block( ?string $status, bool $opt_in ): ?string {
        if ( self::accepts_marketing( $status, $opt_in ) ) {
            return null;
        }
        return ConsentStore::UNSUBSCRIBED === $status
            ? __( 'The customer unsubscribed from these emails.', 'yaymatik-automation-for-woocommerce' )
            : __( 'The customer hasn’t opted in to marketing emails.', 'yaymatik-automation-for-woocommerce' );
    }

    /**
     * Why a cart's reminders don't reach its shopper; null = they may. Cart reminders are always marketing.
     *
     * @param string $email
     * @throws ConsentUnavailable When the read fails.
     */
    public static function marketing_block( string $email ): ?string {
        $status = ConsentStore::status( $email );
        if ( self::accepts_marketing( $status, OptIn::on() ) ) {
            return null;
        }
        return ConsentStore::UNSUBSCRIBED === $status ? Cancellation::unsubscribed() : __( 'The shopper hasn’t opted in to marketing emails.', 'yaymatik-automation-for-woocommerce' );
    }

    /**
     * Whether marketing email may reach an address: not unsubscribed, and opted in while opt-in mode applies.
     *
     * @param string|null $status `ConsentStore::status()` of the address.
     * @param bool        $opt_in
     */
    public static function accepts_marketing( ?string $status, bool $opt_in ): bool {
        return ConsentStore::UNSUBSCRIBED !== $status && ( ! $opt_in || ConsentStore::SUBSCRIBED === $status );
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
