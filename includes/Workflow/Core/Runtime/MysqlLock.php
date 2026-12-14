<?php
namespace YayMatik\Workflow\Core\Runtime;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/** `Lock` over MySQL's `GET_LOCK()`, held by the connection. */
final class MysqlLock implements Lock {

    public function take( string $name ): bool {
        global $wpdb;
        // Names are global to the MySQL server; multisite sub-sites share it and reuse workflow ids.
        return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 0 )', $wpdb->prefix . $name ) );
    }

    public function release( string $name ): void {
        global $wpdb;
        $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $wpdb->prefix . $name ) );
    }
}
