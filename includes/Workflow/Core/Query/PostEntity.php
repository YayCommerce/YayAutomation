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

    /**
     * @param string $type
     * @param string $post_type
     * @param string $posts
     * @param string $postmeta
     * @param array  $columns
     */
    public function __construct( string $type, string $post_type, string $posts, string $postmeta, array $columns ) {
        $this->type      = $type;
        $this->post_type = $post_type;
        $this->posts     = $posts;
        $this->postmeta  = $postmeta;
        $this->columns   = $columns;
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
                'name'    => [ 'b.post_title', 'string' ],
                'status'  => [ 'b.post_status', 'string' ],
                'created' => [ 'b.post_date_gmt', 'datetime' ],
            ]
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

    public function table(): string {
        return $this->posts;
    }

    public function id_column(): string {
        return 'ID';
    }

    public function base( Sql $q ): void {
        $q->where( "b.post_type = %s AND b.post_status NOT IN ('trash', 'auto-draft')", [ $this->post_type ] );
    }

    public function column( string $name, Sql $q ): ?array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- the interface's signature.
        if ( ! isset( $this->columns[ $name ] ) ) {
            return null;
        }
        return [
            'expr' => $this->columns[ $name ][0],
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
}
