<?php
namespace YayMatik\Workflow\Core\Data;

defined( 'ABSPATH' ) || exit;

/**
 * Refs already in hand, in their own order (an order's lines, a cart's), paged by a cursor on the last item read.
 */
final class RefList implements ListSource {

    /** @var Ref[] */
    private $refs;

    /**
     * @param Ref[] $refs
     */
    public function __construct( array $refs ) {
        $this->refs = array_values( $refs );
    }

    public function page( ?string $cursor, int $size ): array {
        $from  = null === $cursor ? 0 : $this->after( $cursor );
        $items = array_slice( $this->refs, $from, max( 1, $size ) );
        $last  = $from + count( $items ) - 1;
        return [
            'items'  => $items,
            'cursor' => $items && $last < count( $this->refs ) - 1 ? $last . '|' . $this->refs[ $last ]->key() : null,
        ];
    }

    /**
     * Where the page after a cursor (`<position>|<ref key>` of the last item read) starts.
     *
     * @param string $cursor
     */
    private function after( string $cursor ): int {
        // A list read again after a Wait may have lost or gained items: the page starts after the last item read, and at
        // its position only when that item itself is gone.
        list( $at, $key ) = array_pad( explode( '|', $cursor, 2 ), 2, '' );
        foreach ( $this->refs as $i => $ref ) {
            if ( $ref->key() === $key ) {
                return $i + 1;
            }
        }
        return max( 0, (int) $at );
    }
}
