<?php
namespace YayMatik\Workflow\Core\Storage;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table; a call reads its row by token, fresh.

/** Rows of the `hooks` table (incoming webhooks), `secret` still sealed and `sample` decoded; dates in GMT. */
final class HookStore {

    public const STATUS_OK      = 'ok';
    public const STATUS_LIMITED = 'limited';

    public static function all(): array {
        global $wpdb;
        return array_map( [ self::class, 'decode' ], (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id', self::table() ), ARRAY_A ) );
    }

    /**
     * @param int $workflow_id
     */
    public static function for_workflow( int $workflow_id ): ?array {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE workflow_id = %d', self::table(), $workflow_id ), ARRAY_A );
        return $row ? self::decode( $row ) : null;
    }

    /**
     * @param string $token
     */
    public static function by_token( string $token ): ?array {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE token = %s', self::table(), $token ), ARRAY_A );
        return $row ? self::decode( $row ) : null;
    }

    /**
     * A new row; `secret` already sealed. Fails when the workflow has one already.
     *
     * @param int    $workflow_id
     * @param string $token
     * @param string $secret
     */
    public static function insert( int $workflow_id, string $token, string $secret ): bool {
        global $wpdb;
        return (bool) $wpdb->insert(
            self::table(),
            [
                'workflow_id' => $workflow_id,
                'token'       => $token,
                'secret'      => $secret,
                'created_at'  => current_time( 'mysql', true ),
            ],
            [ '%d', '%s', '%s', '%s' ]
        );
    }

    /**
     * @param int    $id
     * @param string $secret Sealed.
     */
    public static function save_secret( int $id, string $secret ): bool {
        return self::write( $id, [ 'secret' => $secret ] );
    }

    /**
     * Listens until the time given, the last sample cleared; null stops listening and keeps the sample.
     *
     * @param int      $id
     * @param int|null $until
     */
    public static function listen( int $id, ?int $until ): bool {
        if ( null === $until ) {
            return self::write( $id, [ 'listen_until' => null ] );
        }
        return self::write(
            $id,
            [
                'listen_until' => gmdate( 'Y-m-d H:i:s', $until ),
                'sample'       => null,
                'sampled_at'   => null,
            ]
        );
    }

    /**
     * The fields of a test call; listening stops.
     *
     * @param int     $id
     * @param array[] $fields
     */
    public static function save_sample( int $id, array $fields ): bool {
        return self::write(
            $id,
            [
                'sample'       => wp_json_encode( $fields ),
                'sampled_at'   => current_time( 'mysql', true ),
                'listen_until' => null,
            ]
        );
    }

    /**
     * One call, counted on the store date.
     *
     * @param int    $id
     * @param string $status
     */
    public static function note_call( int $id, string $status ): bool {
        global $wpdb;
        $today = wp_date( 'Y-m-d' );
        return false !== $wpdb->query(
            $wpdb->prepare(
                'UPDATE %i SET last_call_at = %s, last_status = %s, calls_today = IF(calls_day = %s, calls_today + 1, 1), calls_day = %s WHERE id = %d',
                self::table(),
                current_time( 'mysql', true ),
                $status,
                $today,
                $today,
                $id
            )
        );
    }

    /**
     * @param int $workflow_id
     */
    public static function delete_for_workflow( int $workflow_id ): bool {
        global $wpdb;
        return false !== $wpdb->delete( self::table(), [ 'workflow_id' => $workflow_id ], [ '%d' ] );
    }

    /**
     * @param int   $id
     * @param array $fields
     */
    private static function write( int $id, array $fields ): bool {
        global $wpdb;
        return false !== $wpdb->update( self::table(), $fields, [ 'id' => $id ], null, [ '%d' ] );
    }

    /**
     * @param array $row
     */
    private static function decode( array $row ): array {
        $sample = null === $row['sample'] ? null : json_decode( (string) $row['sample'], true );
        return [
            'id'           => (int) $row['id'],
            'workflow_id'  => (int) $row['workflow_id'],
            'token'        => (string) $row['token'],
            'secret'       => (string) $row['secret'],
            'listen_until' => null === $row['listen_until'] ? 0 : (int) strtotime( $row['listen_until'] . ' UTC' ),
            'sample'       => is_array( $sample ) ? $sample : null,
            'sampled_at'   => $row['sampled_at'],
            'last_call_at' => $row['last_call_at'],
            'last_status'  => (string) $row['last_status'],
            'calls_today'  => wp_date( 'Y-m-d' ) === $row['calls_day'] ? (int) $row['calls_today'] : 0,
        ];
    }

    private static function table(): string {
        return Schema::table( Schema::HOOKS );
    }
}
