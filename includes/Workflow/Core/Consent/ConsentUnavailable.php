<?php
namespace YayMatik\Workflow\Core\Consent;

defined( 'ABSPATH' ) || exit;

/** A consent read that failed, or came while another load installs the table: never read as "no record". */
final class ConsentUnavailable extends \RuntimeException {

    /** What a step that met it shows. */
    public static function step_message(): string {
        return __( 'Couldn’t check the customer’s email consent.', 'yaymatik-automation-for-woocommerce' );
    }
}
