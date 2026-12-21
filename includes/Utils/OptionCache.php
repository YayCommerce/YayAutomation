<?php
namespace YayMatik\Utils;

defined( 'ABSPATH' ) || exit;

/** Drops this request's cached copy of an option, so the next read and `update_option()` see what another request wrote. */
final class OptionCache {

    /**
     * @param string $name
     */
    public static function forget( string $name ): void {
        wp_cache_delete( 'alloptions', 'options' );
        wp_cache_delete( 'notoptions', 'options' );
        wp_cache_delete( $name, 'options' );
    }
}
