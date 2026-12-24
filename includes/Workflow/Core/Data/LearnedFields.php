<?php
namespace YayMatik\Workflow\Core\Data;

defined( 'ABSPATH' ) || exit;

/** Fields learned from a sample body: nested keys flattened with dots (`customer.email`), each with a type and a sample. */
final class LearnedFields {

    private const MAX = 50;

    public const TYPE_TEXT    = 'text';
    public const TYPE_NUMBER  = 'number';
    public const TYPE_BOOLEAN = 'boolean';
    public const TYPE_EMAIL   = 'email';

    private const DEPTH      = 5;
    private const SAMPLE_MAX = 100;

    // A merge tag's path segment (`Template::PATH`): other keys can't be read by a tag, so they aren't learned.
    private const SEGMENT = '/^[A-Za-z0-9_-]+$/D';

    /**
     * Each scalar in the body; a list is learned by its first item (`items.0.sku`).
     *
     * @param array $body
     * @return array[] `key`, `type`, `sample`, in body order.
     */
    public static function of( array $body ): array {
        $fields = [];
        self::walk( $body, '', 1, $fields );
        return $fields;
    }

    /**
     * @param array   $value
     * @param string  $prefix
     * @param int     $depth
     * @param array[] $fields
     */
    private static function walk( array $value, string $prefix, int $depth, array &$fields ): void {
        $list = array_keys( $value ) === range( 0, count( $value ) - 1 );
        foreach ( $value as $key => $item ) {
            if ( count( $fields ) >= self::MAX || ( $list && 0 !== $key ) ) {
                return;
            }
            $key = (string) $key;
            if ( ! preg_match( self::SEGMENT, $key ) ) {
                continue;
            }
            $path = '' === $prefix ? $key : $prefix . '.' . $key;
            if ( is_array( $item ) ) {
                if ( $depth < self::DEPTH ) {
                    self::walk( $item, $path, $depth + 1, $fields );
                }
                continue;
            }
            $fields[] = [
                'key'    => $path,
                'type'   => self::type_of( $item ),
                'sample' => self::sample_of( $item ),
            ];
        }
    }

    /**
     * @param mixed $value
     */
    private static function type_of( $value ): string {
        if ( is_bool( $value ) ) {
            return self::TYPE_BOOLEAN;
        }
        if ( is_int( $value ) || is_float( $value ) ) {
            return self::TYPE_NUMBER;
        }
        return is_string( $value ) && is_email( $value ) ? self::TYPE_EMAIL : self::TYPE_TEXT;
    }

    /**
     * @param mixed $value
     */
    private static function sample_of( $value ): string {
        if ( is_bool( $value ) ) {
            return $value ? 'true' : 'false';
        }
        return is_scalar( $value ) ? mb_substr( (string) $value, 0, self::SAMPLE_MAX ) : '';
    }

    /**
     * Stored fields as `of()` makes them; anything else is dropped.
     *
     * @param mixed $raw
     * @return array[]
     */
    public static function sanitize( $raw ): array {
        $fields = [];
        foreach ( is_array( $raw ) ? $raw : [] as $entry ) {
            $key = is_array( $entry ) && is_string( $entry['key'] ?? null ) ? $entry['key'] : '';
            if ( count( $fields ) >= self::MAX || '' === $key || isset( $fields[ $key ] ) || ! self::valid_key( $key ) ) {
                continue;
            }
            $type           = (string) ( $entry['type'] ?? '' );
            $fields[ $key ] = [
                'key'    => $key,
                'type'   => in_array( $type, [ self::TYPE_TEXT, self::TYPE_NUMBER, self::TYPE_BOOLEAN, self::TYPE_EMAIL ], true ) ? $type : self::TYPE_TEXT,
                'sample' => is_scalar( $entry['sample'] ?? null ) ? mb_substr( (string) $entry['sample'], 0, self::SAMPLE_MAX ) : '',
            ];
        }
        return array_values( $fields );
    }

    /**
     * @param string $key
     */
    private static function valid_key( string $key ): bool {
        $segments = explode( '.', $key );
        return count( $segments ) <= self::DEPTH && count( $segments ) === count( preg_grep( self::SEGMENT, $segments ) );
    }

    /**
     * The fields as a trigger's facts, labelled by their key.
     *
     * @param array[] $fields From `sanitize()`.
     * @return array[] Key => data field definition.
     */
    public static function facts( array $fields ): array {
        $types = [
            self::TYPE_NUMBER  => DataItem::TYPE_NUMBER,
            self::TYPE_BOOLEAN => DataItem::TYPE_BOOLEAN,
        ];
        $facts = [];
        foreach ( $fields as $field ) {
            $facts[ $field['key'] ] = DataItem::with_defaults(
                [
                    'label' => $field['key'],
                    'type'  => $types[ $field['type'] ] ?? DataItem::TYPE_STRING,
                ]
            );
        }
        return $facts;
    }

    /**
     * The samples nested again, typed: a body like the one they were learned from.
     *
     * @param array[] $fields From `sanitize()`.
     */
    public static function body( array $fields ): array {
        $body = [];
        foreach ( $fields as $field ) {
            $node = &$body;
            foreach ( explode( '.', $field['key'] ) as $segment ) {
                if ( isset( $node[ $segment ] ) && ! is_array( $node[ $segment ] ) ) {
                    unset( $node );
                    continue 2;
                }
                $node = &$node[ $segment ];
            }
            $sample = $field['sample'];
            if ( self::TYPE_NUMBER === $field['type'] && is_numeric( $sample ) ) {
                $node = $sample + 0;
            } elseif ( self::TYPE_BOOLEAN === $field['type'] ) {
                $node = 'true' === $sample;
            } else {
                $node = $sample;
            }
            unset( $node );
        }
        return $body;
    }

    /**
     * A body from outside with every `__ref` key dropped: a run's trigger section reads that shape as a link to a store record.
     *
     * @param array $body
     */
    public static function clean( array $body ): array {
        unset( $body['__ref'] );
        foreach ( $body as $key => $value ) {
            if ( is_array( $value ) ) {
                $body[ $key ] = self::clean( $value );
            }
        }
        return $body;
    }
}
