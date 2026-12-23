<?php
namespace YayMatik\Workflow\Core\Data;

use YayMatik\Workflow\DataItems\CustomerData;

defined( 'ABSPATH' ) || exit;

/**
 * One kind of data a trigger can supply (order, customer, …); its fields are condition variables and merge tags.
 *
 * Field definition (`define()`):
 * - `label`       string
 * - `type`        TYPE_*: picks the condition operators
 * - `value_type`  Type, default from `type`; `entity` or `list<entity>` holds Refs (a relation)
 * - `value`       fn( $object ): mixed: float, `Y-m-d`, slug, bool, string, string[] (list), or Ref(s)
 * - `display`     fn( $object, bool $html ): string; default the value (an enum's option label; money a price, `money()`)
 * - `currency`    fn( $object ): string, a money field's currency code; default the shop's
 * - `options`     fn(): array value => label, enum and list
 * - `timestamp`   fn( $object ): ?int, the moment behind a date, for "in the last N hours"; without it a date counts as 00:00 store time
 * - `help`        string shown under a rule on this field
 * - `search`      `product`, `category`, `coupon` or `tag`: a list searched through REST, its values never in `yayMatikMeta`
 * - `meta`        fn( $object, string $key ): string, a custom field; for `TYPE_META`, which compares key + value
 * - `meta_blocked` fn( string $key ): bool, keys a rule can't read
 * - `merge_tag`   bool, default true; false = not offered by "Insert variable" and not a known tag
 * - `conditional` bool, default true; false = display only
 * - `block`       bool, default false; a ready-made email block (HTML display), inserted on its own line
 * - `for_each`    bool, default false; a `list<entity>` field For each may run over (core's own; other plugins' lists are not sources)
 * - `query`       array, only in core's and Pro's own `define()`: how a filter reads it in SQL. `[ 'column' => name in the entity ]`, `[ 'meta' => '<custom field key>' ]`, `[ 'meta' => true ]` (the key comes from the rule), `[ 'tags' => 'customer'|'order' ]` (the row's tag links, for entities whose `tags()` says how), or for a list `[ 'has' => fn( string $value, Entity $entity ): [ sql, params ] ]` (a predicate per value of the rule); optional `kind` (`unix`, `bool`), `default` (a number for a missing one), `fallback` (a declaration used when this one is blank). The SQL must equal `value()`; a field without it can't filter a Get data step
 *
 * @internal Experimental: may change before Extension API v1.
 */
abstract class DataItem {

    public const TYPE_NUMBER  = 'number';
    public const TYPE_STRING  = 'string';
    public const TYPE_ENUM    = 'enum';
    public const TYPE_DATE    = 'date';
    public const TYPE_BOOLEAN = 'boolean';
    public const TYPE_LIST    = 'list';
    public const TYPE_META    = 'meta';

    /** @var array[]|null */
    private $fields = null;

    abstract public function id(): string;

    abstract public function label(): string;

    /** One line for the "Insert variable" list. */
    abstract public function description(): string;

    /** Its tile in the "Insert variable" list: a name from `StepIcons::NAMES`. */
    public function icon(): string {
        return 'database';
    }

    /** @return array[] Field definitions keyed by field key. */
    abstract protected function define(): array;

    /** Whether this item's fields may declare `query`: core's and Pro's, not another plugin's. */
    public function declares_query(): bool {
        return true;
    }

    /** False for an entity reached only through a relation (`order.items`): no trigger supplies it. */
    public function standalone(): bool {
        return true;
    }

    /**
     * Preview values: field key => value, or [ 'value', 'text', 'html'? ] when it reads differently. Relations use their item's own.
     */
    public function sample(): array {
        return [];
    }

    /** @return array[] Field definitions keyed by field key, with defaults filled in. */
    public function fields(): array {
        if ( null === $this->fields ) {
            /**
             * Filters one data item's raw field definitions before defaults are applied.
             *
             * The dynamic portion is the data item id, for example
             * `yaymatik_data_item_site_fields`.
             *
             * @internal Not the Extension API: other plugins use `yaymatik_register`.
             * @param array[]  $definitions Field definitions keyed by field key.
             * @param DataItem $item        The data item being built.
             */
            $defined      = $this->define();
            $definitions  = (array) apply_filters( "yaymatik_data_item_{$this->id()}_fields", $defined, $this );
            $this->fields = [];
            foreach ( $definitions as $key => $definition ) {
                // From `define()`; a filter or another plugin's declaration may name a custom field key, never anything else that maps to SQL.
                $definition['query']  = $this->declares_query() ? ( $defined[ $key ]['query'] ?? $this->meta_query( $definition['query'] ?? null ) ) : null;
                $this->fields[ $key ] = self::with_defaults( $definition );
            }
        }
        return $this->fields;
    }

    /**
     * A query that names an account's custom field YayMatik may read, and nothing else, or null.
     *
     * @param mixed $query
     */
    private function meta_query( $query ): ?array {
        $ok = CustomerData::ID === $this->id() && is_array( $query ) && [ 'meta' ] === array_keys( $query ) && is_string( $query['meta'] ) && '' !== $query['meta'] && ! MetaKeys::user_blocked( $query['meta'] );
        return $ok ? $query : null;
    }

    /**
     * A field definition with the keys it leaves out.
     *
     * @param array $field
     */
    public static function with_defaults( array $field ): array {
        return $field + [
            'options'      => null,
            'conditional'  => true,
            'block'        => false,
            'for_each'     => false,
            'query'        => null,
            'display'      => null,
            'timestamp'    => null,
            'help'         => null,
            'search'       => null,
            'meta'         => null,
            'meta_blocked' => null,
            'merge_tag'    => true,
            'value_type'   => Type::from_condition_type( $field['type'] ),
        ];
    }

    /**
     * Plain text, or the same escaped for HTML.
     *
     * @param string $text
     * @param bool   $html
     */
    protected static function text( string $text, bool $html ): string {
        return $html ? esc_html( $text ) : $text;
    }

    /**
     * Plain or safe HTML text of a field.
     *
     * @param array $field From `fields()`.
     * @param mixed $item_object
     * @param bool  $html
     */
    public static function display( array $field, $item_object, bool $html ): string {
        if ( $field['display'] ) {
            return (string) ( $field['display'] )( $item_object, $html );
        }
        $value = ( $field['value'] )( $item_object );
        // A relation (Ref or list of Refs) has no text of its own; its fields do.
        if ( ! is_scalar( $value ) ) {
            return '';
        }
        if ( is_numeric( $value ) && ( $field['value_type'] ?? null ) instanceof Type && $field['value_type']->is( Type::MONEY ) ) {
            return self::money( (float) $value, isset( $field['currency'] ) ? (string) ( $field['currency'] )( $item_object ) : '', $html );
        }
        $text = (string) $value;
        if ( is_bool( $value ) ) {
            $text = $value ? __( 'Yes', 'yaymatik-automation-for-woocommerce' ) : __( 'No', 'yaymatik-automation-for-woocommerce' );
        } elseif ( self::TYPE_ENUM === $field['type'] ) {
            $text = (string) ( ( $field['options'] )()[ $text ] ?? $text );
        }
        return $html ? esc_html( $text ) : $text;
    }

    /**
     * An amount as `wc_price()` prints it; '' = the shop's currency.
     *
     * @param float  $amount
     * @param string $currency
     * @param bool   $html
     */
    public static function money( float $amount, string $currency, bool $html ): string {
        $price = wc_price( $amount, '' !== $currency ? [ 'currency' => $currency ] : [] );
        return $html ? $price : html_entity_decode( wp_strip_all_tags( $price ), ENT_QUOTES, 'UTF-8' );
    }

    /**
     * A field's or fact's preview value: an enum sample that isn't an option becomes the first option.
     *
     * @param array $field
     * @param mixed $value
     * @return mixed
     */
    public static function sample_value( array $field, $value ) {
        if ( self::TYPE_ENUM !== $field['type'] || ! is_scalar( $value ) ) {
            return $value;
        }
        $options = ( $field['options'] )();
        return ! $options || isset( $options[ (string) $value ] ) ? $value : (string) array_key_first( $options );
    }
}
