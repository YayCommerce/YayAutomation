<?php
namespace YayMatik\Extension;

defined( 'ABSPATH' ) || exit;

/** What `yaymatik_register` passes to a plugin, so it can add its module. */
final class Registrar {

    /** @var callable fn( array $args ): Module */
    private $module;

    /**
     * @param callable $module
     */
    private function __construct( callable $module ) {
        $this->module = $module;
    }

    /**
     * Adds the plugin's module and returns its handle. A refused module's handle does nothing, and its `ok()` returns false.
     *
     * @param array $args
     */
    public function module( array $args ): Module {
        return ( $this->module )( $args );
    }

    /** The Extension API version this site runs. */
    public function api_version(): string {
        return YayMatik::API_VERSION;
    }
}
