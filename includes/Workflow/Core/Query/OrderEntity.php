<?php
namespace YayMatik\Workflow\Core\Query;

use YayMatik\Workflow\Core\Data\MetaKeys;
use YayMatik\Workflow\Core\Data\Ref;
use YayMatik\Workflow\DataItems\OrderData;

defined( 'ABSPATH' ) || exit;

/** Orders, in WooCommerce's own tables or in posts: the same columns either way. */
final class OrderEntity implements Entity {

    /** @var bool */
    private $hpos;

    /** @var array From `OrderTables::names()`. */
    private $tables;

    /** @var string[] Statuses with their `wc-` prefix. */
    private $statuses;

    /** @var string The store's currency: the one an order's total is read in. */
    private $currency;

    /** @var callable fn( string $key ): bool */
    private $blocked;

    /**
     * @param bool     $hpos
     * @param array    $tables
     * @param string[] $statuses
     * @param string   $currency
     * @param callable $blocked
     */
    public function __construct( bool $hpos, array $tables, array $statuses, string $currency, callable $blocked ) {
        $this->hpos     = $hpos;
        $this->tables   = $tables;
        $this->statuses = $statuses;
        $this->currency = $currency;
        $this->blocked  = $blocked;
    }

    /** The orders of this site, read now: the store in use and the statuses WooCommerce knows. */
    public static function current(): self {
        return new self(
            OrderTables::hpos(),
            OrderTables::names(),
            // The status list holds the draft a block checkout keeps while it is filled in.
            array_values( array_diff( array_keys( wc_get_order_statuses() ), [ 'wc-checkout-draft' ] ) ),
            get_woocommerce_currency(),
            fn( string $key ) => MetaKeys::order_blocked( new \WC_Order(), $key )
        );
    }

    public function type(): string {
        return OrderData::ID;
    }

    public function ref( int $id ): Ref {
        return new Ref( OrderData::ID, $id );
    }

    public function table(): string {
        return $this->hpos ? $this->tables['orders'] : $this->tables['posts'];
    }

    public function id_column(): string {
        return $this->hpos ? 'id' : 'ID';
    }

    public function base( Sql $q ): void {
        $in = implode( ',', array_fill( 0, count( $this->statuses ), '%s' ) );
        if ( $this->hpos ) {
            $q->where( "b.type = 'shop_order' AND b.status IN ({$in})", $this->statuses );
            return;
        }
        $q->where( "b.post_type = 'shop_order' AND b.post_status IN ({$in})", $this->statuses );
    }

    public function column( string $name, Sql $q ): ?array {
        return $this->hpos ? $this->hpos_column( $name, $q ) : $this->posts_column( $name, $q );
    }

    public function meta_table(): array {
        return $this->hpos
            ? [
                'table' => $this->tables['meta'],
                'owner' => 'order_id',
                'key'   => 'meta_key',
                'value' => 'meta_value',
            ]
            : [
                'table' => $this->tables['postmeta'],
                'owner' => 'post_id',
                'key'   => 'meta_key',
                'value' => 'meta_value',
            ];
    }

    public function meta_blocked( string $key ): bool {
        return ( $this->blocked )( $key );
    }

    /**
     * @param string $name
     * @param Sql    $q
     */
    private function hpos_column( string $name, Sql $q ): ?array {
        switch ( $name ) {
            case 'total':
                return $this->col( $this->total( 'b.total_amount', 'b.currency', $q ), 'number' );
            case 'status':
                return $this->col( 'b.status', 'string', self::status_value() );
            case 'payment_method':
                return $this->col( 'b.payment_method', 'string' );
            case 'created_date':
                return $this->col( 'b.date_created_gmt', 'datetime' );
            case 'paid_date':
            case 'completed_date':
                $q->join( 'op', 'LEFT JOIN %i op ON op.order_id = b.id', [ $this->tables['operational'] ] );
                return $this->col( 'paid_date' === $name ? 'op.date_paid_gmt' : 'op.date_completed_gmt', 'datetime' );
            case 'billing_country':
            case 'shipping_country':
                $alias = 'billing_country' === $name ? 'ba' : 'sa';
                $type  = 'billing_country' === $name ? 'billing' : 'shipping';
                $q->join( $alias, "LEFT JOIN %i {$alias} ON {$alias}.order_id = b.id AND {$alias}.address_type = '{$type}'", [ $this->tables['addresses'] ] );
                return $this->col( "{$alias}.country", 'string' );
            case 'customer_note':
                return $this->col( 'b.customer_note', 'string' );
            case 'is_guest':
                return $this->col( '(b.customer_id = 0)', 'bool' );
        }
        return null;
    }

    /**
     * @param string $name
     * @param Sql    $q
     */
    private function posts_column( string $name, Sql $q ): ?array {
        $meta = fn( string $key ) => $q->meta( $this, $key ) . '.meta_value';
        switch ( $name ) {
            case 'total':
                return $this->col( $this->total( 'CAST(' . $meta( '_order_total' ) . ' AS DECIMAL(26,8))', $meta( '_order_currency' ), $q ), 'number' );
            case 'status':
                return $this->col( 'b.post_status', 'string', self::status_value() );
            case 'payment_method':
                return $this->col( $meta( '_payment_method' ), 'string' );
            case 'created_date':
                return $this->col( 'b.post_date_gmt', 'datetime' );
            case 'paid_date':
                return $this->col( $meta( '_date_paid' ), 'unix' );
            case 'completed_date':
                return $this->col( $meta( '_date_completed' ), 'unix' );
            case 'billing_country':
                return $this->col( $meta( '_billing_country' ), 'string' );
            case 'shipping_country':
                return $this->col( $meta( '_shipping_country' ), 'string' );
            case 'customer_note':
                return $this->col( 'b.post_excerpt', 'string' );
            case 'is_guest':
                return $this->col( "(COALESCE(NULLIF({$meta( '_customer_user' )}, ''), '0') = '0')", 'bool' );
        }
        return null;
    }

    /**
     * An order's total in the store's currency: the figure as stored, divided by the rate a currency plugin saved on
     * the order when the order is in another currency. Both rates convert the store's currency into the order's, so
     * the store's amount is the total over the rate: WOOCS `back_convert()` (classes/woocs.php, `(1 / rate) * amount`,
     * used by classes/reports.php for orders not in its base currency) and YayCurrency
     * (`Helper::revert_*_to_default()`, `amount / order_rate`, not for orders in its default currency). A rate that
     * is missing, 0 or not a number leaves the total as stored. CURCY keeps a serialized rate and is not read.
     *
     * @param string $stored   SQL of the total as stored.
     * @param string $currency SQL of the order's currency.
     * @param Sql    $q
     */
    private function total( string $stored, string $currency, Sql $q ): string {
        $rate = fn( string $key ) => 'CAST(NULLIF(' . $q->meta( $this, $key ) . ".meta_value, '') AS DECIMAL(26,8))";
        $base = $q->meta( $this, '_woocs_order_base_currency' ) . '.meta_value';
        // The store's currency is a value: it joins as a one-row table, so it goes through prepare().
        $q->join( 'sc', 'JOIN (SELECT %s AS code) sc', [ $this->currency ] );
        $wc  = $rate( '_woocs_order_rate' );
        $yay = $rate( 'yay_currency_order_rate' );
        return "(CASE WHEN {$wc} > 0 AND COALESCE({$base}, '') <> '' AND {$currency} <> {$base} THEN {$stored} / {$wc}"
            . " WHEN {$yay} > 0 AND COALESCE({$currency}, '') <> '' AND {$currency} <> sc.code THEN {$stored} / {$yay}"
            . " ELSE {$stored} END)";
    }

    /** A status slug as the table stores it. */
    private static function status_value(): callable {
        return fn( string $slug ) => 'wc-' . $slug;
    }

    /**
     * @param string        $expr
     * @param string        $kind
     * @param callable|null $map
     */
    private function col( string $expr, string $kind, ?callable $map = null ): array {
        return [
            'expr' => $expr,
            'kind' => $kind,
            'map'  => $map,
        ];
    }
}
