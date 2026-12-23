<?php
namespace YayMatik\Workflow\Core\Query;

use YayMatik\Workflow\Core\Data\DataItem;
use YayMatik\Workflow\Core\Data\Operators;
use YayMatik\Workflow\Core\Storage\Schema;
use YayMatik\Workflow\Core\Tags\TagsNotReady;

defined( 'ABSPATH' ) || exit;

/**
 * A stored query (`match`, `rules`, `sort`, `max_id`, `as_of`) to SQL with placeholders. Columns and meta keys come
 * from the entity and the fields' `query` declarations, never from the query itself; values only as placeholders.
 */
final class Compiler {

    public const MAX_RULES = 10;

    public const MAX_LIST = 50;

    /** "Matches all of" tags: one subquery per key. */
    public const MAX_ALL_TAGS = 10;

    private const MAX_KEY = 191;

    /** @var Entity */
    private $entity;

    /** @var callable fn( string $key ): ?array A field definition by full key. */
    private $fields;

    /** @var \DateTimeZone The store's: a rule's day starts there. */
    private $zone;

    /**
     * @param Entity        $entity
     * @param callable      $fields
     * @param \DateTimeZone $zone
     */
    public function __construct( Entity $entity, callable $fields, \DateTimeZone $zone ) {
        $this->entity = $entity;
        $this->fields = $fields;
        $this->zone   = $zone;
    }

    /**
     * One page of ids: up to `$limit` after `$cursor` in the query's order.
     *
     * @param array       $query
     * @param string|null $cursor The last id read.
     * @param int         $limit
     * @return array [ string $sql, array $params ]
     * @throws InvalidQuery When the query breaks a rule of the whitelist.
     */
    public function ids( array $query, ?string $cursor, int $limit ): array {
        $q    = $this->filtered( $query );
        $desc = 'asc' !== ( $query['sort'] ?? 'desc' );
        $id   = "b.{$this->entity->id_column()}";
        if ( null !== $cursor ) {
            // A guest's id is negative.
            if ( ! preg_match( '/^-?[0-9]+$/', $cursor ) ) {
                throw new InvalidQuery( 'queryField' );
            }
            $q->where( "{$id} " . ( $desc ? '<' : '>' ) . ' %d', [ (int) $cursor ] );
        }
        list( $from, $args ) = $this->entity->source();
        $sql                 = ( $q->has_meta() ? "SELECT DISTINCT {$id}" : "SELECT {$id}" ) . " FROM {$from} b" . $q->joins_sql() . $q->where_sql();
        $args                = array_merge( $args, $q->params(), [ max( 1, $limit ) ] );
        return [ "{$sql} ORDER BY {$id} " . ( $desc ? 'DESC' : 'ASC' ) . ' LIMIT %d', $args ];
    }

    /**
     * How many rows match, exactly.
     *
     * @param array $query
     * @return array [ string $sql, array $params ]
     * @throws InvalidQuery When the query breaks a rule of the whitelist.
     */
    public function count( array $query ): array {
        $q                   = $this->filtered( $query );
        list( $from, $args ) = $this->entity->source();
        return [
            "SELECT COUNT(DISTINCT b.{$this->entity->id_column()}) FROM {$from} b" . $q->joins_sql() . $q->where_sql(),
            array_merge( $args, $q->params() ),
        ];
    }

    /**
     * The ids of the rows that match, unordered: a subquery for `IN ( … )`.
     *
     * @param array $query
     * @return array [ string $sql, array $params ]
     * @throws InvalidQuery When the query breaks a rule of the whitelist.
     */
    public function id_set( array $query ): array {
        $q                   = $this->filtered( $query );
        list( $from, $args ) = $this->entity->source();
        return [
            "SELECT b.{$this->entity->id_column()} FROM {$from} b" . $q->joins_sql() . $q->where_sql(),
            array_merge( $args, $q->params() ),
        ];
    }

    /**
     * The sum of a number column over the rows that match: the same expression a filter on that column reads.
     *
     * @param array  $query
     * @param string $column A number column of the entity.
     * @return array [ string $sql, array $params ]
     * @throws InvalidQuery When the query breaks a rule of the whitelist.
     */
    public function sum( array $query, string $column ): array {
        $q    = $this->filtered( $query );
        $expr = $this->entity->column( $column, $q );
        if ( ! $expr || 'number' !== $expr['kind'] ) {
            throw new InvalidQuery( 'queryField' );
        }
        $id                  = "b.{$this->entity->id_column()}";
        list( $from, $args ) = $this->entity->source();
        return [
            "SELECT COALESCE(SUM(t.v), 0) FROM ( SELECT DISTINCT {$id} AS id, {$expr['expr']} AS v FROM {$from} b" . $q->joins_sql() . $q->where_sql() . ' ) t',
            array_merge( $args, $q->params() ),
        ];
    }

    /**
     * How many rows match, up to `$cap`: the preview's count, which doesn't read past it.
     *
     * @param array $query
     * @param int   $cap
     * @return array [ string $sql, array $params ]
     * @throws InvalidQuery When the query breaks a rule of the whitelist.
     */
    public function capped_count( array $query, int $cap ): array {
        $q                   = $this->filtered( $query );
        $id                  = "b.{$this->entity->id_column()}";
        list( $from, $args ) = $this->entity->source();
        return [
            "SELECT COUNT(*) FROM ( SELECT DISTINCT {$id} FROM {$from} b" . $q->joins_sql() . $q->where_sql() . ' LIMIT %d ) t',
            array_merge( $args, $q->params(), [ max( 1, $cap ) ] ),
        ];
    }

    /**
     * The newest id of the entity's rows, to bound the list a Wait reads again.
     *
     * @return array [ string $sql, array $params ]
     */
    public function max_id(): array {
        $q = new Sql();
        $this->entity->base( $q );
        list( $from, $args ) = $this->entity->source();
        return [ "SELECT MAX(b.{$this->entity->id_column()}) FROM {$from} b" . $q->joins_sql() . $q->where_sql(), array_merge( $args, $q->params() ) ];
    }

    /**
     * Checks a query without building SQL.
     *
     * @param array $query
     * @throws InvalidQuery When the query breaks a rule of the whitelist.
     */
    public function validate( array $query ): void {
        $this->filtered( $query );
    }

    /**
     * The base predicate, the rules and the frozen upper bound as one query.
     *
     * @param array $query
     * @throws InvalidQuery When the query breaks a rule of the whitelist.
     */
    private function filtered( array $query ): Sql {
        $q = new Sql();
        $this->entity->base( $q );
        $rules = is_array( $query['rules'] ?? null ) ? $query['rules'] : [];
        if ( self::leaves( $rules ) > self::MAX_RULES ) {
            throw new InvalidQuery( 'queryRules' );
        }
        $now = (int) ( $query['as_of'] ?? time() );
        $sql = $this->group( $q, self::glue( $query ), $rules, $now, 0 );
        if ( null !== $sql ) {
            $q->where( $sql[0], $sql[1] );
        }
        if ( isset( $query['max_id'] ) ) {
            $q->where( "b.{$this->entity->id_column()} <= %d", [ (int) $query['max_id'] ] );
        }
        return $q;
    }

    /**
     * Rules, and groups of rules one level deep, joined by `$glue`; null when there are none.
     *
     * @param Sql    $q
     * @param string $glue AND or OR.
     * @param array  $items
     * @param int    $now
     * @param int    $depth
     * @return array|null [ string $sql, array $params ]
     */
    private function group( Sql $q, string $glue, array $items, int $now, int $depth ): ?array {
        $parts  = [];
        $params = [];
        foreach ( $items as $item ) {
            $item = is_array( $item ) ? $item : [];
            if ( isset( $item['rules'] ) ) {
                if ( $depth > 0 ) {
                    throw new InvalidQuery( 'queryRules' );
                }
                $inner = $this->group( $q, self::glue( $item ), (array) $item['rules'], $now, 1 );
                if ( $inner ) {
                    $parts[] = $inner[0];
                    $params  = array_merge( $params, $inner[1] );
                }
                continue;
            }
            $rule    = $this->rule( $q, $item, $now );
            $parts[] = $rule[0];
            $params  = array_merge( $params, $rule[1] );
        }
        return $parts ? [ '( ' . implode( " {$glue} ", $parts ) . ' )', $params ] : null;
    }

    /**
     * The SQL word for a `match` of `all` or `any`.
     *
     * @param array $group
     */
    private static function glue( array $group ): string {
        return 'any' === ( $group['match'] ?? 'all' ) ? 'OR' : 'AND';
    }

    /**
     * @param array $items
     */
    private static function leaves( array $items ): int {
        $count = 0;
        foreach ( $items as $item ) {
            $count += is_array( $item ) && isset( $item['rules'] ) ? self::leaves( (array) $item['rules'] ) : 1;
        }
        return $count;
    }

    /**
     * One rule's predicate.
     *
     * @param Sql   $q
     * @param array $rule
     * @param int   $now
     * @return array [ string $sql, array $params ]
     */
    private function rule( Sql $q, array $rule, int $now ): array {
        $field    = ( $this->fields )( (string) ( $rule['field'] ?? '' ) );
        $declared = $field['query'] ?? null;
        if ( ! $field || ! is_array( $declared ) || ! $field['conditional'] ) {
            throw new InvalidQuery( 'queryField' );
        }
        $operator = (string) ( $rule['operator'] ?? '' );
        if ( ! Operators::supports( $field['type'], $operator ) ) {
            throw new InvalidQuery( 'ruleComparison' );
        }
        if ( 'value' !== ( $rule['valueType'] ?? 'value' ) ) {
            throw new InvalidQuery( 'queryValue' );
        }
        if ( isset( $declared['has'] ) ) {
            return $this->has( $declared['has'], $operator, $rule['value'] ?? [], $now );
        }
        if ( isset( $declared['tags'] ) ) {
            return $this->tags( (string) $declared['tags'], $operator, $rule['value'] ?? [] );
        }
        $column = $this->column( $q, $declared, $field['type'], $rule );
        $value  = $rule['value'] ?? '';
        if ( Operators::takes_list( $operator ) ) {
            $value = array_values( array_map( 'strval', (array) $value ) );
            if ( ! $value || count( $value ) > self::MAX_LIST ) {
                throw new InvalidQuery( 'queryList' );
            }
            // One column holds one value: IN reads "any of", not "all of" or "none of".
            if ( ! in_array( $operator, [ 'matches_any', 'is_any_of' ], true ) ) {
                throw new InvalidQuery( 'ruleComparison' );
            }
            return $this->in( $column, $value );
        }
        if ( Operators::is_relative( $operator ) ) {
            return $this->relative( $column, $operator, (int) $value, (string) ( $rule['unit'] ?? '' ), $now );
        }
        $value = (string) $value;
        switch ( $column['kind'] ) {
            case 'number':
                return $this->number( $column, $operator, $value );
            case 'datetime':
            case 'unix':
                return $this->date( $column, $operator, $value );
            case 'bool':
                return [ 'is_true' === $operator ? "COALESCE({$column['expr']}, 0)" : "NOT COALESCE({$column['expr']}, 0)", [] ];
        }
        if ( DataItem::TYPE_META === $field['type'] ) {
            return $this->meta_text( $column, $operator, $value );
        }
        return $this->text( $column, $operator, $column['map'] ? ( $column['map'] )( $value ) : $value );
    }

    /**
     * A list rule on a field that declares `has`: one predicate per value of the rule.
     *
     * @param callable $has fn( string $value, Entity $entity, int $now ): array, [ string $sql, array $params ].
     * @param string   $operator
     * @param mixed    $value
     * @param int      $now The query's `as_of`.
     * @return array [ string $sql, array $params ]
     */
    private function has( callable $has, string $operator, $value, int $now ): array {
        $values = array_values( array_map( 'strval', (array) $value ) );
        if ( ! $values || count( $values ) > self::MAX_LIST ) {
            throw new InvalidQuery( 'queryList' );
        }
        $parts  = [];
        $params = [];
        foreach ( $values as $one ) {
            list( $sql, $more ) = $has( $one, $this->entity, $now );
            $parts[]            = $sql;
            $params             = array_merge( $params, $more );
        }
        switch ( $operator ) {
            case 'matches_any':
                return [ '(' . implode( ' OR ', $parts ) . ')', $params ];
            case 'matches_all':
                return [ '(' . implode( ' AND ', $parts ) . ')', $params ];
            case 'matches_none':
                return [ 'NOT (' . implode( ' OR ', $parts ) . ')', $params ];
        }
        throw new InvalidQuery( 'ruleComparison' );
    }

    /**
     * The SQL expression a field's declaration stands for.
     *
     * @param Sql    $q
     * @param array  $declared The field's `query`.
     * @param string $type     The field's condition type.
     * @param array  $rule
     * @return array { expr: string, kind: string, map: callable|null }
     */
    private function column( Sql $q, array $declared, string $type, array $rule ): array {
        if ( isset( $declared['column'] ) ) {
            $column = $this->entity->column( (string) $declared['column'], $q );
        } elseif ( is_string( $declared['meta'] ?? null ) ) {
            $column = $this->meta( $q, $declared['meta'], $declared, $type );
        } elseif ( true === ( $declared['meta'] ?? null ) ) {
            $key = (string) ( $rule['key'] ?? '' );
            if ( '' === $key || strlen( $key ) > self::MAX_KEY || $this->entity->meta_blocked( $key ) ) {
                throw new InvalidQuery( 'ruleMetaKey' );
            }
            $column = $this->meta( $q, $key, [], $type );
        } else {
            $column = null;
        }
        if ( ! $column ) {
            throw new InvalidQuery( 'queryField' );
        }
        if ( isset( $declared['fallback'] ) ) {
            $fallback       = $this->column( $q, (array) $declared['fallback'], $type, $rule );
            $column['expr'] = "COALESCE(NULLIF({$column['expr']}, ''), {$fallback['expr']})";
        }
        return $column;
    }

    /**
     * A custom field of the row as a column.
     *
     * @param Sql    $q
     * @param string $key
     * @param array  $declared
     * @param string $type
     */
    private function meta( Sql $q, string $key, array $declared, string $type ): array {
        $expr = $q->meta( $this->entity, $key ) . ".{$this->entity->meta_table()['value']}";
        $kind = $declared['kind'] ?? ( DataItem::TYPE_NUMBER === $type ? 'number' : ( DataItem::TYPE_DATE === $type ? 'datetime' : 'string' ) );
        if ( 'number' === $kind ) {
            // A blank value is no number, not 0.
            $expr = "CAST(NULLIF({$expr}, '') AS DECIMAL(26,8))";
            if ( isset( $declared['default'] ) ) {
                $expr = "COALESCE({$expr}, " . (int) $declared['default'] . ')';
            }
        } elseif ( 'bool' === $kind ) {
            $expr = "({$expr} IN ('1', 'yes', 'true', 'on'))";
        }
        return [
            'expr' => $expr,
            'kind' => $kind,
            'map'  => null,
        ];
    }

    /**
     * @param array  $column
     * @param string $operator
     * @param string $value
     */
    private function text( array $column, string $operator, string $value ): array {
        $e = $column['expr'];
        switch ( $operator ) {
            case 'equal':
            case 'is':
                return [ "{$e} = %s", [ $value ] ];
            case 'not_equal':
            case 'is_not':
                return [ "({$e} IS NULL OR {$e} <> %s)", [ $value ] ];
            case 'contains':
                return '' === $value ? [ '1=1', [] ] : [ "{$e} LIKE %s", [ '%' . self::like( $value ) . '%' ] ];
            case 'not_contains':
                return '' === $value ? [ '1=0', [] ] : [ "({$e} IS NULL OR {$e} NOT LIKE %s)", [ '%' . self::like( $value ) . '%' ] ];
            case 'starts_with':
                return '' === $value ? [ '1=1', [] ] : [ "{$e} LIKE %s", [ self::like( $value ) . '%' ] ];
            case 'ends_with':
                return '' === $value ? [ '1=1', [] ] : [ "{$e} LIKE %s", [ '%' . self::like( $value ) ] ];
            case 'is_empty':
                return [ "({$e} IS NULL OR TRIM({$e}) = '')", [] ];
            case 'is_not_empty':
                return [ "({$e} IS NOT NULL AND TRIM({$e}) <> '')", [] ];
        }
        throw new InvalidQuery( 'ruleComparison' );
    }

    /**
     * A custom field compares as numbers when both sides are, else as text.
     *
     * @param array  $column
     * @param string $operator
     * @param string $value
     */
    private function meta_text( array $column, string $operator, string $value ): array {
        $e       = $column['expr'];
        $numeric = "{$e} REGEXP '^-?[0-9]+([.][0-9]+)?$'";
        $symbols = [
            'equal'            => '=',
            'greater_than'     => '>',
            'greater_or_equal' => '>=',
            'less_than'        => '<',
            'less_or_equal'    => '<=',
        ];
        if ( isset( $symbols[ $operator ] ) ) {
            if ( ! is_numeric( $value ) ) {
                return 'equal' === $operator ? $this->text( $column, $operator, $value ) : [ '1=0', [] ];
            }
            $compare = "({$numeric} AND CAST({$e} AS DECIMAL(26,8)) {$symbols[ $operator ]} CAST(%s AS DECIMAL(26,8)))";
            return 'equal' === $operator ? [ "({$e} = %s OR {$compare})", [ $value, $value ] ] : [ $compare, [ $value ] ];
        }
        if ( 'not_equal' === $operator ) {
            $same = $this->meta_text( $column, 'equal', $value );
            return [ "({$e} IS NULL OR NOT {$same[0]})", $same[1] ];
        }
        return $this->text( $column, $operator, $value );
    }

    /**
     * @param array  $column
     * @param string $operator
     * @param string $value
     */
    private function number( array $column, string $operator, string $value ): array {
        $symbols = [
            'equal'            => '=',
            'not_equal'        => '<>',
            'greater_than'     => '>',
            'greater_or_equal' => '>=',
            'less_than'        => '<',
            'less_or_equal'    => '<=',
        ];
        if ( ! isset( $symbols[ $operator ] ) || ! is_numeric( $value ) ) {
            throw new InvalidQuery( 'ruleNumber' );
        }
        return [ "{$column['expr']} {$symbols[ $operator ]} CAST(%s AS DECIMAL(26,8))", [ $value ] ];
    }

    /**
     * A date rule: `before` and `after` take a day in the store's time zone.
     *
     * @param array  $column
     * @param string $operator
     * @param string $value
     */
    private function date( array $column, string $operator, string $value ): array {
        $e   = 'unix' === $column['kind'] ? "CAST(NULLIF({$column['expr']}, '') AS UNSIGNED)" : $column['expr'];
        $set = 'unix' === $column['kind'] ? "({$e} IS NOT NULL AND {$e} > 0)" : "({$e} IS NOT NULL AND {$e} > '1000-01-01')";
        if ( 'is_set' === $operator ) {
            return [ $set, [] ];
        }
        if ( 'is_not_set' === $operator ) {
            return [ "NOT {$set}", [] ];
        }
        $day = \DateTimeImmutable::createFromFormat( '!Y-m-d', $value, $this->zone );
        if ( ! $day || $day->format( 'Y-m-d' ) !== $value ) {
            throw new InvalidQuery( 'ruleDate' );
        }
        if ( 'before' === $operator ) {
            return [ "({$set} AND {$e} < " . $this->bound( $column ) . ')', [ $this->moment( $column, $day->getTimestamp() ) ] ];
        }
        if ( 'after' === $operator ) {
            return [ "({$set} AND {$e} >= " . $this->bound( $column ) . ')', [ $this->moment( $column, $day->modify( '+1 day' )->getTimestamp() ) ] ];
        }
        throw new InvalidQuery( 'ruleComparison' );
    }

    /**
     * "In the last N hours or days": from `as_of` back, so every page reads the same range.
     *
     * @param array  $column
     * @param string $operator
     * @param int    $amount
     * @param string $unit
     * @param int    $now
     */
    private function relative( array $column, string $operator, int $amount, string $unit, int $now ): array {
        if ( $amount < 1 || ! in_array( $unit, Operators::units(), true ) || ! in_array( $column['kind'], [ 'datetime', 'unix' ], true ) ) {
            throw new InvalidQuery( 'ruleAmount' );
        }
        $e     = 'unix' === $column['kind'] ? "CAST(NULLIF({$column['expr']}, '') AS UNSIGNED)" : $column['expr'];
        $start = $now - $amount * ( 'hours' === $unit ? 3600 : 86400 );
        if ( 'in_last' === $operator ) {
            return [ "({$e} >= " . $this->bound( $column ) . " AND {$e} <= " . $this->bound( $column ) . ')', [ $this->moment( $column, $start ), $this->moment( $column, $now ) ] ];
        }
        return [ "({$e} IS NOT NULL AND {$e} < " . $this->bound( $column ) . ')', [ $this->moment( $column, $start ) ] ];
    }

    /**
     * A placeholder for a moment, in the column's kind.
     *
     * @param array $column
     */
    private function bound( array $column ): string {
        return 'unix' === $column['kind'] ? '%d' : '%s';
    }

    /**
     * A Unix time as the column stores it.
     *
     * @param array $column
     * @param int   $timestamp
     * @return int|string
     */
    private function moment( array $column, int $timestamp ) {
        return 'unix' === $column['kind'] ? $timestamp : gmdate( 'Y-m-d H:i:s', $timestamp );
    }

    /**
     * A rule on a row's tags: EXISTS per key set, never a join, so no row repeats.
     *
     * @param string $type  The field's `query['tags']`.
     * @param string $operator
     * @param mixed  $value Tag keys.
     */
    private function tags( string $type, string $operator, $value ): array {
        // Before `tags()`: a customer's reads the links table's collation.
        if ( ! Schema::tags_ready() ) {
            throw new TagsNotReady();
        }
        $own = $this->entity->tags();
        if ( ! $own || $own['type'] !== $type ) {
            throw new InvalidQuery( 'queryField' );
        }
        $keys = array_values( array_unique( array_map( 'strval', (array) $value ) ) );
        if ( ! $keys || count( $keys ) > ( 'matches_all' === $operator ? self::MAX_ALL_TAGS : self::MAX_LIST ) ) {
            throw new InvalidQuery( 'queryList' );
        }
        if ( 'matches_all' === $operator ) {
            $parts  = [];
            $params = [];
            foreach ( $keys as $key ) {
                list( $sql, $args ) = $this->tagged( $own, [ $key ] );
                $parts[]            = $sql;
                $params             = array_merge( $params, $args );
            }
            return [ '( ' . implode( ' AND ', $parts ) . ' )', $params ];
        }
        $any = $this->tagged( $own, $keys );
        return 'matches_none' === $operator ? [ "NOT {$any[0]}", $any[1] ] : $any;
    }

    /**
     * Whether the row has any of the keys: its own links, or its email's (an account's account email, a guest's billing email), as the run reads them.
     *
     * @param array    $own  From `Entity::tags()`.
     * @param string[] $keys
     */
    private function tagged( array $own, array $keys ): array {
        $in     = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
        $exists = "EXISTS ( SELECT 1 FROM %i l JOIN %i t ON t.id = l.tag_id WHERE t.tag_key IN ({$in}) AND l.object_type = %s AND ";
        $tables = [ Schema::table( Schema::TAG_LINKS ), Schema::table( Schema::TAGS ) ];
        $parts  = [ $exists . "l.object_id = {$own['id']} AND l.email = '' )" ];
        $params = array_merge( $tables, $keys, [ $own['type'] ] );
        if ( null !== $own['email'] ) {
            $parts[] = $exists . "l.object_id = 0 AND l.email = {$own['email']} )";
            $params  = array_merge( $params, $tables, $keys, [ $own['type'] ] );
        }
        return [ '( ' . implode( ' OR ', $parts ) . ' )', $params ];
    }

    /**
     * @param array    $column
     * @param string[] $values
     */
    private function in( array $column, array $values ): array {
        if ( $column['map'] ) {
            $values = array_map( $column['map'], $values );
        }
        return [ "{$column['expr']} IN (" . implode( ',', array_fill( 0, count( $values ), '%s' ) ) . ')', $values ];
    }

    /**
     * A value as the inside of a LIKE pattern.
     *
     * @param string $value
     */
    private static function like( string $value ): string {
        return addcslashes( $value, '\\%_' );
    }
}
