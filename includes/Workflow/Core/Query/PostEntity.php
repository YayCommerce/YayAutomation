<?php
namespace YayMatik\Workflow\Core\Query;

use YayMatik\Workflow\Core\Data\Ref;

defined( 'ABSPATH' ) || exit;

/** Products or coupons: posts of one type, their custom fields in post meta. */
final class PostEntity implements Entity {

    /** @var string The data item id (`product`). */
    private $type;

    /** @var string */
    private $post_type;

    /** @var string */
    private $posts;

    /** @var string */
    private $postmeta;

    /** @var array Column name => [ expr, kind ]. */
    private $columns;

    /** @var string The product lookup table: one row per product; '' for other post types. */
    private $lookup;

    /**
     * @param string $type
     * @param string $post_type
     * @param string $posts
     * @param string $postmeta
     * @param array  $columns
     * @param string $lookup
     */
    public function __construct( string $type, string $post_type, string $posts, string $postmeta, array $columns, string $lookup = '' ) {
        $this->type      = $type;
        $this->post_type = $post_type;
        $this->posts     = $posts;
        $this->postmeta  = $postmeta;
        $this->columns   = $columns;
        $this->lookup    = $lookup;
    }

    /** The products of this site. */
    public static function products(): self {
        global $wpdb;
        return new self(
            'product',
            'product',
            $wpdb->posts,
            $wpdb->postmeta,
            [
                'name'         => [ 'b.post_title', 'string' ],
                'status'       => [ 'b.post_status', 'string' ],
                'created'      => [ 'b.post_date_gmt', 'datetime' ],
                // wc_product_meta_lookup has one row per product; a `_price` join has one per variation.
                'price'        => [ 'pl.min_price', 'number', true, '_price' ],
                'sku'          => [ 'pl.sku', 'string', true ],
                'stock'        => [ 'pl.stock_quantity', 'number', true ],
                'stock_status' => [ 'pl.stock_status', 'string', true ],
            ],
            $wpdb->prefix . 'wc_product_meta_lookup'
        );
    }

    /** The coupons of this site. */
    public static function coupons(): self {
        global $wpdb;
        return new self( 'coupon', 'shop_coupon', $wpdb->posts, $wpdb->postmeta, [ 'code' => [ 'b.post_title', 'string' ] ] );
    }

    public function type(): string {
        return $this->type;
    }

    public function ref( int $id ): Ref {
        return new Ref( $this->type, $id );
    }

    public function source(): array {
        return [ '%i', [ $this->posts ] ];
    }

    public function id_column(): string {
        return 'ID';
    }

    public function base( Sql $q ): void {
        $q->where( "b.post_type = %s AND b.post_status NOT IN ('trash', 'auto-draft')", [ $this->post_type ] );
    }

    public function column( string $name, Sql $q ): ?array {
        if ( ! isset( $this->columns[ $name ] ) ) {
            return null;
        }
        if ( ! empty( $this->columns[ $name ][2] ) ) {
            $q->join( 'pl', "LEFT JOIN %i pl ON pl.product_id = b.{$this->id_column()}", [ $this->lookup ] );
        }
        $expr = $this->columns[ $name ][0];
        if ( isset( $this->columns[ $name ][3] ) ) {
            // The lookup stores 0 for a product with no price, and value() says none.
            $expr = "CASE WHEN NULLIF({$q->meta( $this, $this->columns[ $name ][3] )}.meta_value, '') IS NULL THEN NULL ELSE {$expr} END";
        }
        return [
            'expr' => $expr,
            'kind' => $this->columns[ $name ][1],
            'map'  => null,
        ];
    }

    public function meta_table(): array {
        return [
            'table' => $this->postmeta,
            'owner' => 'post_id',
            'key'   => 'meta_key',
            'value' => 'meta_value',
        ];
    }

    public function meta_blocked( string $key ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- the interface's signature.
        return true;
    }

    public function tags(): ?array {
        return null;
    }
}
