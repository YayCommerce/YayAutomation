<?php
namespace YayMatik\Workflow\Core\Query;

use YayMatik\Workflow\Core\Data\Ref;

defined( 'ABSPATH' ) || exit;

/** What the compiler knows about one kind of row: its table, its columns, its meta, per store. */
interface Entity {

    /** The data item id whose fields declare queries (`order`). */
    public function type(): string;

    /**
     * The ref a row id stands for.
     *
     * @param int $id
     */
    public function ref( int $id ): Ref;

    /** The table rows are read from, aliased `b`. */
    public function table(): string;

    /** The id column of `table()`: the keyset column. */
    public function id_column(): string;

    /**
     * Adds what every query on this entity holds: real rows only.
     *
     * @param Sql $q
     */
    public function base( Sql $q ): void;

    /**
     * A column by its name in a field's `query` declaration, adding the joins it needs; null when the entity has none.
     *
     * @param string $name
     * @param Sql    $q
     * @return array|null { expr: string, kind: string, map?: callable }; `kind` is string, number, datetime (GMT), unix, or bool.
     */
    public function column( string $name, Sql $q ): ?array;

    /** @return array{table: string, owner: string, key: string, value: string} The meta table of its rows. */
    public function meta_table(): array;

    /**
     * Whether a rule may not read this custom field.
     *
     * @param string $key
     */
    public function meta_blocked( string $key ): bool;

    /**
     * How a row finds its tag links: `type` (`TagStore::CUSTOMER` or `ORDER`), `id` (its id expression) and `email` (its account
     * email, in the links' collation) or null; null when its rows have no tags.
     *
     * @return array{type: string, id: string, email: string|null}|null
     */
    public function tags(): ?array;
}
