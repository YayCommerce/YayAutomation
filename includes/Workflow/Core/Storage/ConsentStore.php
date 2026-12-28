<?php
namespace YayMatik\Workflow\Core\Storage;

use YayMatik\Workflow\Core\Consent\ConsentUnavailable;
use YayMatik\Workflow\Core\Email\UnsubscribeLink;

defined( 'ABSPATH' ) || exit;

/** Consent per address and channel, in `unsubscribes`; addresses normalized by `UnsubscribeLink::normalize()`. */
final class ConsentStore {

    public const EMAIL = 'email';

    public const UNSUBSCRIBED = 'unsubscribed';

    public const SUBSCRIBED = 'subscribed';

    /** Longer addresses aren't stored: the column would cut them, and a read of the whole address would find nothing. */
    public const MAX_EMAIL = 190;

    /**
     * The address's status on the channel; null = no row.
     *
     * @param string $email   Any case.
     * @param string $channel
     * @throws ConsentUnavailable When the table isn't ready or the read fails.
     */
    public static function status( string $email, string $channel = self::EMAIL ): ?string {
        $email = UnsubscribeLink::normalize( $email );
        if ( '' === $email ) {
            return null;
        }
        self::ready();
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, read before each customer email.
        $rows = self::rows( $wpdb->query( $wpdb->prepare( 'SELECT status FROM %i WHERE email = %s AND channel = %s', self::table(), $email, $channel ) ) );
        return $rows ? (string) $rows[0]->status : null;
    }

    /**
     * Every channel's row of the address.
     *
     * @param string $email Any case.
     * @return array[] `channel`, `status`, `source`, `created_at`, `updated_at` (GMT, may be null).
     * @throws ConsentUnavailable When the table isn't ready or the read fails.
     */
    public static function find( string $email ): array {
        $email = UnsubscribeLink::normalize( $email );
        if ( '' === $email ) {
            return [];
        }
        self::ready();
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, read before each customer email.
        return array_map( fn( $row ) => (array) $row, self::rows( $wpdb->query( $wpdb->prepare( 'SELECT channel, status, source, created_at, updated_at FROM %i WHERE email = %s ORDER BY id', self::table(), $email ) ) ) );
    }

    /**
     * Records an unsubscribe over any row of the address; one already unsubscribed keeps its source and dates.
     *
     * @param string $email   Any case.
     * @param string $source  `link` or `workflow`.
     * @param string $channel
     * @return bool False when it isn't an email, is longer than MAX_EMAIL, the table isn't ready or the write failed.
     */
    public static function unsubscribe( string $email, string $source, string $channel = self::EMAIL ): bool {
        $email = UnsubscribeLink::normalize( $email );
        if ( '' === $email || strlen( $email ) > self::MAX_EMAIL || ! Schema::consent_ready() ) {
            return false;
        }
        global $wpdb;
        $now = current_time( 'mysql', true );
        // An upsert: INSERT IGNORE would leave a `subscribed` row as it is. MySQL applies the assignments left to right, so `status` goes last.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, a write.
        $done = $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO %i (email, channel, status, source, created_at, updated_at) VALUES (%s, %s, %s, %s, %s, %s)
                ON DUPLICATE KEY UPDATE source = IF(status = %s, source, %s), updated_at = IF(status = %s, updated_at, %s), status = %s',
                self::table(),
                $email,
                $channel,
                self::UNSUBSCRIBED,
                $source,
                $now,
                $now,
                self::UNSUBSCRIBED,
                $source,
                self::UNSUBSCRIBED,
                $now,
                self::UNSUBSCRIBED
            )
        );
        return false !== $done;
    }

    /**
     * Deletes the address's opt-ins; its unsubscribes stay.
     *
     * @param string $email
     * @return int|false Rows deleted; false when the table isn't ready or the delete failed.
     */
    public static function delete_subscribed( string $email ) {
        $email = UnsubscribeLink::normalize( $email );
        if ( '' === $email ) {
            return 0;
        }
        if ( ! Schema::consent_ready() ) {
            return false;
        }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table.
        $deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE email = %s AND status = %s', self::table(), $email, self::SUBSCRIBED ) );
        return false === $deleted ? false : (int) $deleted;
    }

    /**
     * Records an opt-in where the address has no row or a subscribed one; with `$lift`, over an unsubscribe too.
     *
     * @param string $email   Any case.
     * @param string $source  `checkout` or `link`.
     * @param bool   $lift    Only for proof the address is the person's: their account's own address, or their signed link.
     * @param string $channel
     * @return bool False when it isn't an email, is longer than MAX_EMAIL, the table isn't ready or the write failed.
     */
    public static function subscribe( string $email, string $source, bool $lift, string $channel = self::EMAIL ): bool {
        $email = UnsubscribeLink::normalize( $email );
        if ( '' === $email || strlen( $email ) > self::MAX_EMAIL || ! Schema::consent_ready() ) {
            return false;
        }
        global $wpdb;
        $now = current_time( 'mysql', true );
        if ( $lift ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, a write.
            $done = $wpdb->query(
                $wpdb->prepare(
                    'INSERT INTO %i (email, channel, status, source, created_at, updated_at) VALUES (%s, %s, %s, %s, %s, %s)
                    ON DUPLICATE KEY UPDATE source = IF(status = %s, source, %s), updated_at = IF(status = %s, updated_at, %s), status = %s',
                    self::table(),
                    $email,
                    $channel,
                    self::SUBSCRIBED,
                    $source,
                    $now,
                    $now,
                    self::SUBSCRIBED,
                    $source,
                    self::SUBSCRIBED,
                    $now,
                    self::SUBSCRIBED
                )
            );
        } else {
            // Anyone can type an address at checkout: an unsubscribe of it stays.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, a write.
            $done = $wpdb->query(
                $wpdb->prepare(
                    'INSERT INTO %i (email, channel, status, source, created_at, updated_at) VALUES (%s, %s, %s, %s, %s, %s)
                    ON DUPLICATE KEY UPDATE status = status',
                    self::table(),
                    $email,
                    $channel,
                    self::SUBSCRIBED,
                    $source,
                    $now,
                    $now
                )
            );
        }
        return false !== $done;
    }

    /**
     * Addresses opted in on the channel; null when the table can't be read.
     *
     * @param string $channel
     */
    public static function subscribed_count( string $channel = self::EMAIL ): ?int {
        if ( ! Schema::consent_ready() ) {
            return null;
        }
        global $wpdb;
        try {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table.
            $rows = self::rows( $wpdb->query( $wpdb->prepare( 'SELECT COUNT(*) AS n FROM %i WHERE channel = %s AND status = %s', self::table(), $channel, self::SUBSCRIBED ) ) );
        } catch ( ConsentUnavailable $e ) {
            return null;
        }
        return (int) ( $rows[0]->n ?? 0 );
    }

    /**
     * The rows of the read `query()` just ran, as objects.
     *
     * @param int|bool $done What `query()` returned.
     * @throws ConsentUnavailable When the query failed.
     */
    private static function rows( $done ): array {
        global $wpdb;
        // get_var() and get_results() read a failed query as no row; query() returns false for an error, a query a filter
        // dropped and a lost connection alike.
        if ( false === $done ) {
            throw new ConsentUnavailable( esc_html( $wpdb->last_error ) );
        }
        return is_array( $wpdb->last_result ) ? $wpdb->last_result : [];
    }

    /**
     * @throws ConsentUnavailable When another load is still installing.
     */
    private static function ready(): void {
        if ( ! Schema::consent_ready() ) {
            throw new ConsentUnavailable( 'The consent table is being upgraded.' );
        }
    }

    private static function table(): string {
        return Schema::table( Schema::UNSUBSCRIBES );
    }
}
