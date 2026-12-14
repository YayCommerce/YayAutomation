<?php
namespace YayMatik\Workflow\Core\Query;

defined( 'ABSPATH' ) || exit;

/** The pieces of one query as the compiler adds them: joins by alias, one placeholder list per clause. */
final class Sql {

    /** @var string[] Alias => JOIN clause. */
    private $joins = [];

    /** @var array[] Alias => its values. */
    private $join_params = [];

    /** @var string[] */
    private $where = [];

    /** @var array */
    private $where_params = [];

    /** @var string[] `owner|key` => alias. */
    private $metas = [];

    /**
     * Adds a join once per alias.
     *
     * @param string $alias
     * @param string $sql
     * @param array  $params
     */
    public function join( string $alias, string $sql, array $params = [] ): void {
        if ( ! isset( $this->joins[ $alias ] ) ) {
            $this->joins[ $alias ]       = $sql;
            $this->join_params[ $alias ] = $params;
        }
    }

    /**
     * A join to one meta row of the row being read; the alias is shared by every use of the same key.
     *
     * @param Entity $entity
     * @param string $key
     * @return string The alias, whose value column is `$entity->meta_table()['value']`.
     */
    public function meta( Entity $entity, string $key ): string {
        $id = strtolower( $key );
        if ( ! isset( $this->metas[ $id ] ) ) {
            $table              = $entity->meta_table();
            $alias              = 'm' . ( count( $this->metas ) + 1 );
            $this->metas[ $id ] = $alias;
            $this->join(
                $alias,
                "LEFT JOIN %i {$alias} ON {$alias}.{$table['owner']} = b.{$entity->id_column()} AND {$alias}.{$table['key']} = %s",
                [ $table['table'], $key ]
            );
        }
        return $this->metas[ $id ];
    }

    /** Whether a join to a meta table can repeat a row (a key stored twice), so ids need DISTINCT. */
    public function has_meta(): bool {
        return (bool) $this->metas;
    }

    /**
     * @param string $sql
     * @param array  $params
     */
    public function where( string $sql, array $params = [] ): void {
        $this->where[]      = $sql;
        $this->where_params = array_merge( $this->where_params, $params );
    }

    /** The joins' SQL. */
    public function joins_sql(): string {
        return $this->joins ? ' ' . implode( ' ', $this->joins ) : '';
    }

    /** The WHERE clause, '' without conditions. */
    public function where_sql(): string {
        return $this->where ? ' WHERE ' . implode( ' AND ', $this->where ) : '';
    }

    /** The joins' values, then the conditions'. */
    public function params(): array {
        return array_merge( ...array_values( $this->join_params ), ...[ $this->where_params ] );
    }
}
