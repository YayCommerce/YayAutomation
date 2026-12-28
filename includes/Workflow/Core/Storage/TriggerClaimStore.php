<?php
namespace YayMatik\Workflow\Core\Storage;

use YayMatik\Utils\Logger;

defined( 'ABSPATH' ) || exit;

/** "This workflow already started for this subject", kept for as long as the workflow exists; a trigger with a cooldown may claim it again later. */
final class TriggerClaimStore {

    /**
     * @param int         $workflow_id
     * @param string      $subject
     * @param int         $cooldown
     * @param string|null $expires_on Store date `Y-m-d` after which the daily cleanup deletes it; null = never.
     * @return bool True for the first claim, or for one older than `$cooldown` seconds (0 = never again); a failed write counts as refused, so no run starts.
     */
    public static function claim( int $workflow_id, string $subject, int $cooldown = 0, ?string $expires_on = null ): bool {
        global $wpdb;
        $now = time();
        if ( null === $expires_on ) {
            // No `expires_on` in the insert: while DB 21 installs, the column may not be there yet.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, a write; the unique key decides who wins.
            $done = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (workflow_id, subject, claimed_at) VALUES (%d, %s, %s)', self::table(), $workflow_id, $subject, gmdate( 'Y-m-d H:i:s', $now ) ) );
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, a write; the unique key decides who wins.
            $done = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (workflow_id, subject, claimed_at, expires_on) VALUES (%d, %s, %s, %s)', self::table(), $workflow_id, $subject, gmdate( 'Y-m-d H:i:s', $now ), $expires_on ) );
        }
        if ( 0 === $done && $cooldown > 0 ) {
            // The row lock decides between two requests: the second one reads the new claimed_at and changes nothing.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, a write; the affected row count decides who wins.
            $done = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET claimed_at = %s WHERE workflow_id = %d AND subject = %s AND claimed_at < %s', self::table(), gmdate( 'Y-m-d H:i:s', $now ), $workflow_id, $subject, gmdate( 'Y-m-d H:i:s', $now - $cooldown ) ) );
        }
        if ( false === $done ) {
            Logger::error( 'Could not claim a trigger subject: ' . $wpdb->last_error, [ 'workflow_id' => $workflow_id, 'subject' => $subject ] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
        }
        return 1 === $done;
    }

    /**
     * @param int    $workflow_id
     * @param string $subject
     */
    public static function release( int $workflow_id, string $subject ): void {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, a write.
        $done = $wpdb->delete(
            self::table(),
            [
                'workflow_id' => $workflow_id,
                'subject'     => $subject,
            ],
            [ '%d', '%s' ]
        );
        if ( false === $done ) {
            Logger::error( 'Could not release a trigger claim: ' . $wpdb->last_error, [ 'workflow_id' => $workflow_id, 'subject' => $subject ] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
        }
    }

    /**
     * Whether the workflow holds a claim under any of these keys.
     *
     * @param int      $workflow_id
     * @param string[] $keys
     * @throws \RuntimeException When the read fails, so a database error never reads as "no claim".
     */
    public static function any( int $workflow_id, array $keys ): bool {
        global $wpdb;
        $keys = array_values( array_unique( array_map( 'strval', $keys ) ) );
        if ( ! $keys ) {
            return false;
        }
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- own table; Schema::in() gives one %s per key.
        $found = $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE workflow_id = %d AND subject IN (' . Schema::in( count( $keys ), '%s' ) . ') LIMIT 1', array_merge( [ self::table(), $workflow_id ], $keys ) ) );
        if ( '' !== $wpdb->last_error ) {
            throw new \RuntimeException( esc_html( 'Could not read trigger claims: ' . $wpdb->last_error ) );
        }
        return null !== $found;
    }

    /**
     * A due item's claim key: always hashed, so it is one length, fits the subject column, and never holds a plain id or email.
     *
     * @param string $trigger_id
     * @param string $item_id
     * @param string $due_day Store date `Y-m-d`, or the year `YYYY` of a yearly item.
     */
    public static function due_key( string $trigger_id, string $item_id, string $due_day ): string {
        return 'due:' . hash( 'sha256', $trigger_id . '|' . $item_id . '|' . $due_day );
    }

    /**
     * Deletes claims that expired before `$today`; a NULL `expires_on` never matches.
     *
     * @param string $today Store date `Y-m-d`.
     * @param int    $limit
     * @return int How many went.
     */
    public static function delete_expired( string $today, int $limit ): int {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, daily cleanup.
        $done = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE expires_on < %s LIMIT %d', self::table(), $today, $limit ) );
        if ( false === $done ) {
            Logger::error( 'Could not delete expired trigger claims: ' . $wpdb->last_error );
        }
        return (int) $done;
    }

    /**
     * A guest's claim key: a hash, so no plain email is kept, and short enough for the subject column.
     *
     * @param string $email
     */
    public static function email_key( string $email ): string {
        return 'email:' . hash( 'sha256', strtolower( trim( $email ) ) );
    }

    /**
     * The claims kept for this email, for a personal data export.
     *
     * @param string $email
     * @return array[] [ 'workflow_id', 'claimed_at' ]
     */
    public static function find_keys( string $email ): array {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, a privacy export.
        return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT workflow_id, claimed_at FROM %i WHERE subject = %s ORDER BY claimed_at', self::table(), self::email_key( $email ) ), ARRAY_A );
    }

    /**
     * Deletes the claims kept for this email.
     *
     * @param string $email
     * @return int|false How many went; false when the delete failed.
     */
    public static function delete_keys( string $email ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, a privacy erase.
        $done = $wpdb->delete( self::table(), [ 'subject' => self::email_key( $email ) ], [ '%s' ] );
        if ( false === $done ) {
            Logger::error( 'Could not delete the trigger claims of an erased email: ' . $wpdb->last_error );
        }
        return $done;
    }

    /**
     * Claims of deleted workflows. Selected first, as MySQL has no LIMIT on a multi-table delete.
     *
     * @param int $limit
     * @return int How many went.
     */
    public static function delete_orphans( int $limit ): int {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own tables, daily cleanup.
        $ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT c.id FROM %i c LEFT JOIN %i w ON w.id = c.workflow_id WHERE w.id IS NULL LIMIT %d', self::table(), Schema::table( Schema::WORKFLOWS ), $limit ) ) );
        if ( ! $ids ) {
            return 0;
        }
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- own table; Schema::in() gives one %d per id.
        $done = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id IN (' . Schema::in( count( $ids ) ) . ')', array_merge( [ self::table() ], $ids ) ) );
        if ( false === $done ) {
            Logger::error( 'Could not delete claims of deleted workflows: ' . $wpdb->last_error );
        }
        return (int) $done;
    }

    private static function table(): string {
        return Schema::table( Schema::TRIGGER_CLAIMS );
    }
}
