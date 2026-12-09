<?php
namespace YayMatik\Workflow\Core\Data;

defined( 'ABSPATH' ) || exit;

/** A list read a page at a time, keyset: the cursor names the last item read. */
interface ListSource {

    /**
     * Up to `$size` items after `$cursor` (null = from the start), and the cursor to read the next page from (null = none left).
     *
     * @param string|null $cursor
     * @param int         $size
     * @return array{items: Ref[], cursor: string|null}
     */
    public function page( ?string $cursor, int $size ): array;
}
