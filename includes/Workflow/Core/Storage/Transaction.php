<?php
namespace YayMatik\Workflow\Core\Storage;

use YayMatik\Utils\Logger;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/** START TRANSACTION … COMMIT around a store's writes. */
final class Transaction {

    /**
     * Runs `$writes` in one transaction; when it returns false, everything it wrote is rolled back and the error logged.
     *
     * @param callable $writes Returns false when a write failed.
     * @param string   $what   For the log, e.g. `save a workflow`.
     */
    public static function run( callable $writes, string $what ): bool {
        global $wpdb;
        try {
            if ( false !== $wpdb->query( 'START TRANSACTION' ) && $writes() && false !== $wpdb->query( 'COMMIT' ) ) {
                return true;
            }
        } catch ( \Throwable $e ) {
            // Left open, the transaction would swallow every later write in this request.
            $wpdb->query( 'ROLLBACK' );
            throw $e;
        }
        $error = $wpdb->last_error;
        $wpdb->query( 'ROLLBACK' );
        Logger::error( "Could not {$what}: {$error}" );
        return false;
    }
}
