<?php
namespace YayMatik\Workflow\Core\Storage;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, admin reads and writes.

/** Rows of the `accounts` table, `secret` still sealed and `meta` decoded; dates in GMT. */
final class AccountStore {

    /**
     * One app's accounts, or every app's for ''.
     *
     * @param string $app
     * @return array[] Oldest first.
     */
    public static function all( string $app = '' ): array {
        global $wpdb;
        $rows = '' === $app
            ? $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id', self::table() ), ARRAY_A )
            : $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE app = %s ORDER BY id', self::table(), $app ), ARRAY_A );
        return array_map( [ self::class, 'decode' ], (array) $rows );
    }

    /**
     * @param int $id
     */
    public static function find( int $id ): ?array {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), $id ), ARRAY_A );
        return $row ? self::decode( $row ) : null;
    }

    /**
     * A new row; `secret` already sealed.
     *
     * @param string $app
     * @param string $label
     * @param string $secret
     * @param array  $meta
     * @return int Row id; 0 when the insert failed.
     */
    public static function insert( string $app, string $label, string $secret, array $meta ): int {
        global $wpdb;
        $time = current_time( 'mysql', true );
        $ok   = $wpdb->insert(
            self::table(),
            [
                'app'        => $app,
                'label'      => $label,
                'secret'     => $secret,
                'meta'       => wp_json_encode( (object) $meta ),
                'created_at' => $time,
                'updated_at' => $time,
            ],
            [ '%s', '%s', '%s', '%s', '%s', '%s' ]
        );
        return $ok ? (int) $wpdb->insert_id : 0;
    }

    /**
     * A null `secret` keeps the saved one.
     *
     * @param int         $id
     * @param string      $label
     * @param array       $meta
     * @param string|null $secret
     */
    public static function update( int $id, string $label, array $meta, ?string $secret ): bool {
        global $wpdb;
        $data = [
            'label'      => $label,
            'meta'       => wp_json_encode( (object) $meta ),
            'updated_at' => current_time( 'mysql', true ),
        ];
        if ( null !== $secret ) {
            $data['secret'] = $secret;
        }
        return false !== $wpdb->update( self::table(), $data, [ 'id' => $id ], null, [ '%d' ] );
    }

    /**
     * @param int $id
     */
    public static function delete( int $id ): bool {
        global $wpdb;
        return false !== $wpdb->delete( self::table(), [ 'id' => $id ], [ '%d' ] );
    }

    /**
     * @param array $row
     */
    private static function decode( array $row ): array {
        $meta = json_decode( (string) ( $row['meta'] ?? '' ), true );
        return [
            'id'         => (int) $row['id'],
            'app'        => (string) $row['app'],
            'label'      => (string) $row['label'],
            'secret'     => (string) $row['secret'],
            'meta'       => is_array( $meta ) ? $meta : [],
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
        ];
    }

    private static function table(): string {
        return Schema::table( Schema::ACCOUNTS );
    }
}
