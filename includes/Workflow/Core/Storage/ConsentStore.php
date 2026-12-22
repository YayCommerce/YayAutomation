<?php
namespace YayMatik\Workflow\Core\Storage;

use YayMatik\Workflow\Core\Consent\ConsentUnavailable;
use YayMatik\Workflow\Core\Email\UnsubscribeLink;

defined( 'ABSPATH' ) || exit;

/** Consent per address and channel, in `unsubscribes`; addresses normalized by `UnsubscribeLink::normalize()`. */
final class ConsentStore {

    public const EMAIL = 'email';

    public const UNSUBSCRIBED = 'unsubscribed';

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
        $status = $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM %i WHERE email = %s AND channel = %s', self::table(), $email, $channel ) );
        // get_var() returns null for no row and for a failed query alike.
        if ( '' !== $wpdb->last_error ) {
            throw new ConsentUnavailable( esc_html( $wpdb->last_error ) );
        }
        return null === $status ? null : (string) $status;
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
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, a privacy export.
        $rows = $wpdb->get_results( $wpdb->prepare( 'SELECT channel, status, source, created_at, updated_at FROM %i WHERE email = %s ORDER BY id', self::table(), $email ), ARRAY_A );
        if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
            throw new ConsentUnavailable( esc_html( $wpdb->last_error ) );
        }
        return $rows;
    }

    /**
     * Records an unsubscribe over any row of the address; one already unsubscribed keeps its source and dates.
     *
     * @param string $email   Any case.
     * @param string $source  `link` or `workflow`.
     * @param string $channel
     * @return bool False when it isn't an email, the table isn't ready or the write failed.
     */
    public static function unsubscribe( string $email, string $source, string $channel = self::EMAIL ): bool {
        $email = UnsubscribeLink::normalize( $email );
        if ( '' === $email || ! Schema::consent_ready() ) {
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
