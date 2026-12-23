<?php
namespace YayMatik\Pro\Workflow\Core\Segments;

use YayMatik\Workflow\Core\Storage\Schema;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/** Segments over the `segments` table: a name and the rules of Get customers, `{ id, name, match, rules, templateId }`. */
final class SegmentStore {

    /** @var array[]|null Read once per request: a rule on segments reads them for every customer. */
    private static $all = null;

    /** @return array[] Newest first. */
    public static function all(): array {
        if ( null === self::$all ) {
            global $wpdb;
            $rows      = $wpdb->get_results( $wpdb->prepare( 'SELECT id, name, rules, template_id FROM %i ORDER BY id DESC', self::table() ), ARRAY_A );
            self::$all = array_map( [ self::class, 'to_array' ], (array) $rows );
        }
        return self::$all;
    }

    /**
     * @param int $id
     */
    public static function find( int $id ): ?array {
        foreach ( self::all() as $segment ) {
            if ( $segment['id'] === $id ) {
                return $segment;
            }
        }
        return null;
    }

    /** Id => name, for the rule on segments. */
    public static function names(): array {
        return array_column( self::all(), 'name', 'id' );
    }

    /**
     * @param string $name
     * @param array  $criteria `match` and `rules`, checked.
     * @param string $template
     * @return int The new id; 0 when the write failed.
     */
    public static function create( string $name, array $criteria, string $template ): int {
        global $wpdb;
        $now       = current_time( 'mysql', true );
        $done      = $wpdb->insert(
            self::table(),
            [
                'name'        => $name,
                'rules'       => wp_json_encode( self::criteria( $criteria ) ),
                'template_id' => $template,
                'created_at'  => $now,
                'updated_at'  => $now,
            ]
        );
        self::$all = null;
        return $done ? (int) $wpdb->insert_id : 0;
    }

    /**
     * @param int    $id
     * @param string $name
     * @param array  $criteria `match` and `rules`, checked.
     */
    public static function update( int $id, string $name, array $criteria ): bool {
        global $wpdb;
        $done      = $wpdb->update(
            self::table(),
            [
                'name'       => $name,
                'rules'      => wp_json_encode( self::criteria( $criteria ) ),
                'updated_at' => current_time( 'mysql', true ),
            ],
            [ 'id' => $id ]
        );
        self::$all = null;
        return false !== $done;
    }

    /**
     * @param int $id
     */
    public static function delete( int $id ): bool {
        global $wpdb;
        $done      = $wpdb->delete( self::table(), [ 'id' => $id ] );
        self::$all = null;
        return (bool) $done;
    }

    /**
     * @param array $criteria
     */
    private static function criteria( array $criteria ): array {
        return [
            'match' => $criteria['match'],
            'rules' => $criteria['rules'],
        ];
    }

    /**
     * @param array $row
     */
    private static function to_array( array $row ): array {
        $criteria = json_decode( (string) $row['rules'], true );
        return [
            'id'         => (int) $row['id'],
            'name'       => (string) $row['name'],
            'match'      => 'any' === ( $criteria['match'] ?? '' ) ? 'any' : 'all',
            'rules'      => is_array( $criteria['rules'] ?? null ) ? $criteria['rules'] : [],
            'templateId' => (string) $row['template_id'],
        ];
    }

    private static function table(): string {
        return Schema::table( Schema::SEGMENTS );
    }
}
