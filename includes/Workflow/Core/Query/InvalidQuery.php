<?php
namespace YayMatik\Workflow\Core\Query;

use YayMatik\Workflow\Core\Definition\Messages;

defined( 'ABSPATH' ) || exit;

/** A filter or stored query the whitelist refuses; the message is one of `Messages`. */
final class InvalidQuery extends \RuntimeException {

    /**
     * @param string $message_key A key of `Messages::all()`.
     */
    public function __construct( string $message_key ) {
        parent::__construct( esc_html( Messages::get( $message_key ) ) );
    }
}
