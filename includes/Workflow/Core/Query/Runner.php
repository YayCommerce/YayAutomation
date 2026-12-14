<?php
namespace YayMatik\Workflow\Core\Query;

defined( 'ABSPATH' ) || exit;

/** Runs a compiled query. */
interface Runner {

    /**
     * The first column of every row.
     *
     * @param string $sql    With placeholders.
     * @param array  $params
     * @return string[]
     * @throws \RuntimeException When the query fails, so an error never reads as "no rows".
     */
    public function col( string $sql, array $params ): array;

    /**
     * The first value of the first row, null when there is none.
     *
     * @param string $sql
     * @param array  $params
     * @return string|null
     * @throws \RuntimeException When the query fails.
     */
    public function value( string $sql, array $params );
}
