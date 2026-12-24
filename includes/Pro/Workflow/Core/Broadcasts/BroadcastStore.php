<?php
namespace YayMatik\Pro\Workflow\Core\Broadcasts;

use YayMatik\Workflow\Core\Storage\Schema;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/** Broadcasts over the `broadcasts` table: `{ id, workflowId, segmentId, email, sendAt, runId, createdAt, updatedAt }`, dates in GMT `Y-m-d H:i:s`. */
final class BroadcastStore {

    /** @return array[] Newest first. */
    public static function all(): array {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC', self::table() ), ARRAY_A );
        return array_map( [ self::class, 'to_array' ], (array) $rows );
    }

    /**
     * @param int $id
     */
    public static function find( int $id ): ?array {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), $id ), ARRAY_A );
        return $row ? self::to_array( $row ) : null;
    }

    /**
     * @param int   $segment_id
     * @param array $email `subject`, `preheader`, `heading`, `message`.
     * @return int The new id; 0 when the write failed.
     */
    public static function create( int $segment_id, array $email ): int {
        global $wpdb;
        $now  = current_time( 'mysql', true );
        $done = $wpdb->insert(
            self::table(),
            [
                'segment_id' => $segment_id,
                'email'      => wp_json_encode( $email ),
                'created_at' => $now,
                'updated_at' => $now,
            ]
        );
        return $done ? (int) $wpdb->insert_id : 0;
    }

    /**
     * @param int   $id
     * @param array $fields Columns: `workflow_id`, `segment_id`, `email` (array), `send_at` (GMT or null), `run_id`.
     */
    public static function update( int $id, array $fields ): bool {
        global $wpdb;
        if ( isset( $fields['email'] ) ) {
            $fields['email'] = wp_json_encode( $fields['email'] );
        }
        return false !== $wpdb->update( self::table(), $fields + [ 'updated_at' => current_time( 'mysql', true ) ], [ 'id' => $id ] );
    }

    /**
     * @param int $id
     */
    public static function delete( int $id ): bool {
        global $wpdb;
        return (bool) $wpdb->delete( self::table(), [ 'id' => $id ] );
    }

    /**
     * Segment id => how many broadcasts send to it.
     *
     * @return int[]
     */
    public static function per_segment(): array {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare( 'SELECT segment_id, COUNT(*) AS n FROM %i GROUP BY segment_id', self::table() ), ARRAY_A );
        return array_map( 'intval', array_column( (array) $rows, 'n', 'segment_id' ) );
    }

    /**
     * @param array $row
     */
    private static function to_array( array $row ): array {
        $email = json_decode( (string) $row['email'], true );
        $email = is_array( $email ) ? $email : [];
        return [
            'id'         => (int) $row['id'],
            'workflowId' => (int) $row['workflow_id'],
            'segmentId'  => (int) $row['segment_id'],
            'email'      => [
                'subject'   => (string) ( $email['subject'] ?? '' ),
                'preheader' => (string) ( $email['preheader'] ?? '' ),
                'heading'   => (string) ( $email['heading'] ?? '' ),
                'message'   => (string) ( $email['message'] ?? '' ),
            ],
            'sendAt'     => null === $row['send_at'] ? null : (string) $row['send_at'],
            'runId'      => (int) $row['run_id'],
            'createdAt'  => (string) $row['created_at'],
            'updatedAt'  => (string) $row['updated_at'],
        ];
    }

    private static function table(): string {
        return Schema::table( Schema::BROADCASTS );
    }
}
