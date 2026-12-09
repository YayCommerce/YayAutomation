<?php
namespace YayMatik\Workflow\Core\Data;

defined( 'ABSPATH' ) || exit;

/** Refs already in hand, in their own order (an order's lines, a cart's); the cursor is a position in the list. */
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
        $from  = null === $cursor ? 0 : max( 0, (int) $cursor );
        $items = array_slice( $this->refs, $from, max( 1, $size ) );
        $to    = $from + count( $items );
        return [
            'items'  => $items,
            'cursor' => $to < count( $this->refs ) ? (string) $to : null,
        ];
    }
}
