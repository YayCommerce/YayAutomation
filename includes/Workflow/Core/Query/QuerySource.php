<?php
namespace YayMatik\Workflow\Core\Query;

use YayMatik\Workflow\Core\Data\ListSource;

defined( 'ABSPATH' ) || exit;

/** A stored query read a page at a time: the cursor is the last id read, never a position. */
final class QuerySource implements ListSource {

    /** @var Entity */
    private $entity;

    /** @var Compiler */
    private $compiler;

    /** @var Runner */
    private $runner;

    /** @var array */
    private $query;

    /**
     * @param Entity   $entity
     * @param Compiler $compiler
     * @param Runner   $runner
     * @param array    $query
     */
    public function __construct( Entity $entity, Compiler $compiler, Runner $runner, array $query ) {
        $this->entity   = $entity;
        $this->compiler = $compiler;
        $this->runner   = $runner;
        $this->query    = $query;
    }

    /**
     * @param string|null $cursor
     * @param int         $size
     * @throws InvalidQuery When the stored query breaks the whitelist.
     * @throws \RuntimeException When a query fails.
     */
    public function page( ?string $cursor, int $size ): array {
        $size = max( 1, $size );
        // One more than a page says whether there is another.
        list( $sql, $params ) = $this->compiler->ids( $this->query, $cursor, $size + 1 );
        $ids                  = $this->runner->col( $sql, $params );
        $more                 = count( $ids ) > $size;
        $ids                  = array_slice( $ids, 0, $size );
        return [
            'items'  => array_map( fn( string $id ) => $this->entity->ref( (int) $id ), $ids ),
            'cursor' => $more && $ids ? (string) end( $ids ) : null,
        ];
    }
}
