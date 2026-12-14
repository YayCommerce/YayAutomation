<?php
namespace YayMatik\Workflow\Core\Query;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- the compiler's SQL has placeholders only; its values go through prepare() here.

/** `Runner` on `$wpdb`. */
final class WpdbRunner implements Runner {

    public function col( string $sql, array $params ): array {
        global $wpdb;
        $rows = $wpdb->get_col( $wpdb->prepare( $sql, $params ) );
        $this->check();
        return array_map( 'strval', (array) $rows );
    }

    public function value( string $sql, array $params ) {
        global $wpdb;
        $value = $wpdb->get_var( $wpdb->prepare( $sql, $params ) );
        $this->check();
        return null === $value ? null : (string) $value;
    }

    /** @throws \RuntimeException When the last query failed. */
    private function check(): void {
        global $wpdb;
        if ( '' !== $wpdb->last_error ) {
            throw new \RuntimeException( esc_html( 'Could not read the store data: ' . $wpdb->last_error ) );
        }
    }
}
