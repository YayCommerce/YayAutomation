<?php
namespace YayMatik\Pro\Workflow\DataItems;

use YayMatik\Pro\Workflow\Core\Cart\CartActivity;
use YayMatik\Pro\Workflow\Core\Segments\SegmentStore;
use YayMatik\Pro\Workflow\Core\Segments\Segments;
use YayMatik\Workflow\Core\Cart\CartCustomer;
use YayMatik\Workflow\Core\Data\CustomerStats;
use YayMatik\Workflow\Core\Data\MetaKeys;
use YayMatik\Workflow\Core\Data\Type;
use YayMatik\Workflow\Core\Query\CustomerEntity;
use YayMatik\Workflow\DataItems\CustomerData;

defined( 'ABSPATH' ) || exit;

/** The customer in YayMatik Pro: the free fields plus order history, account and custom fields. */
final class CustomerProData extends CustomerData {

    /** Field order in the pickers: Pro's sit beside the free fields they belong with. */
    private const ORDER = [ 'email', 'first_name', 'last_name', 'full_name', 'username', 'display_name', 'phone', 'billing_country', 'is_first_order', 'paid_order_count', 'total_spent', 'last_order_date', 'last_added_to_cart', 'cart_item_count', 'registered_date', 'role', 'is_guest', 'has_account', 'segments', 'purchased_product_ids', 'meta', 'unsubscribed', 'subscribed', 'accepts_marketing', 'tags' ];


    /** @var callable fn( int $user_id, string $email ): array, as `CustomerStats::totals()`. */
    private $stats;

    /** @var object|null The customer `$memo_stats` belongs to. A new object per slice, so a Wait reads fresh numbers. */
    private $memo_customer = null;

    /** @var array */
    private $memo_stats = [];


    /**
     * @param callable|null $paid_orders fn( array $query ): int[]; null = `find_paid_orders()`.
     * @param callable|null $consent     fn( string $email ): ?string; null = the stored status.
     * @param callable|null $stats       fn( int $user_id, string $email ): array; null = `CustomerStats::totals()`.
     */
    public function __construct( ?callable $paid_orders = null, ?callable $consent = null, ?callable $stats = null ) {
        parent::__construct( $paid_orders, $consent );
        $this->stats = $stats ?? [ CustomerStats::class, 'totals' ];
    }

    /** Role slug => name; empty without WordPress. */
    public static function roles(): array {
        return function_exists( 'wp_roles' ) ? array_map( 'translate_user_role', wp_roles()->get_names() ) : [];
    }


    protected function define(): array {
        $fields = parent::define() + [
            'paid_order_count'      => [
                'label' => __( 'Paid order count', 'yaymatik-automation-for-woocommerce' ),
                'type'  => self::TYPE_NUMBER,
                'query' => [ 'column' => 'paid_order_count' ],
                'value' => fn( $customer ) => (float) $this->stats_of( $customer )['count'],
            ],
            'total_spent'           => [
                'label'      => __( 'Total spent', 'yaymatik-automation-for-woocommerce' ),
                'help'       => __( 'Orders in other currencies are added as stored, not converted.', 'yaymatik-automation-for-woocommerce' ),
                'type'       => self::TYPE_NUMBER,
                'value_type' => Type::money(),
                'query'      => [ 'column' => 'total_spent' ],
                'value'      => fn( $customer ) => (float) $this->stats_of( $customer )['spent'],
                'display'    => fn( $customer, bool $html ) => self::money_text( (float) $this->stats_of( $customer )['spent'], $html ),
            ],
            'last_order_date'       => [
                'label'     => __( 'Last order date', 'yaymatik-automation-for-woocommerce' ),
                'help'      => __( 'The newest paid order; pending and failed orders don’t count.', 'yaymatik-automation-for-woocommerce' ),
                'type'      => self::TYPE_DATE,
                'query'     => [ 'column' => 'last_order_date' ],
                'value'     => fn( $customer ) => self::day( $this->stats_of( $customer )['last_paid'] ),
                'timestamp' => fn( $customer ) => $this->stats_of( $customer )['last_paid'],
                'display'   => fn( $customer, bool $html ) => self::date_text( $this->stats_of( $customer )['last_paid'], $html ),
            ],
            'last_added_to_cart'    => [
                'label'     => __( 'Last added to cart', 'yaymatik-automation-for-woocommerce' ),
                'help'      => __( 'When the signed-in customer last added a product or raised a quantity. Never earlier than when YayMatik Pro last started tracking it.', 'yaymatik-automation-for-woocommerce' ),
                'type'      => self::TYPE_DATE,
                'merge_tag' => false,
                'value'     => fn( $customer ) => self::day( CartActivity::last_added( self::user_id( $customer ) ) ),
                'timestamp' => fn( $customer ) => CartActivity::last_added( self::user_id( $customer ) ),
            ],
            'cart_item_count'       => [
                'label' => __( 'Items in cart', 'yaymatik-automation-for-woocommerce' ),
                'help'  => __( 'Items in the signed-in customer’s cart that isn’t ordered yet. Needs Track carts.', 'yaymatik-automation-for-woocommerce' ),
                'type'  => self::TYPE_NUMBER,
                'value' => fn( $customer ) => CartActivity::item_count( self::user_id( $customer ) ),
            ],
            'registered_date'       => [
                'label'     => __( 'Registered date', 'yaymatik-automation-for-woocommerce' ),
                'type'      => self::TYPE_DATE,
                'query'     => [ 'column' => 'registered' ],
                'value'     => fn( $customer ) => self::day( self::registered_at( $customer ) ),
                'timestamp' => [ self::class, 'registered_at' ],
                'display'   => fn( $customer, bool $html ) => self::date_text( self::registered_at( $customer ), $html ),
            ],
            'role'                  => [
                'label'   => __( 'Role', 'yaymatik-automation-for-woocommerce' ),
                'type'    => self::TYPE_LIST,
                'query'   => [ 'has' => fn( string $role, CustomerEntity $customers ) => $customers->has_role( $role ) ],
                'value'   => [ self::class, 'roles_of' ],
                'display' => fn( $customer, bool $html ) => self::text(
                    implode( ', ', array_map( fn( string $role ) => self::roles()[ $role ] ?? $role, self::roles_of( $customer ) ) ),
                    $html
                ),
                'options' => [ self::class, 'roles' ],
            ],
            'segments'              => [
                'label'     => __( 'Segments', 'yaymatik-automation-for-woocommerce' ),
                'help'      => __( 'Checked against the segment’s rules each time the step runs.', 'yaymatik-automation-for-woocommerce' ),
                'type'      => self::TYPE_LIST,
                'query'     => [ 'has' => [ Segments::class, 'has' ] ],
                'value'     => [ Segments::class, 'of' ],
                'options'   => [ SegmentStore::class, 'names' ],
                'merge_tag' => false,
            ],
            'purchased_product_ids' => [
                'label'   => __( 'Products bought', 'yaymatik-automation-for-woocommerce' ),
                'type'    => self::TYPE_LIST,
                'search'  => 'product',
                'query'   => [ 'has' => fn( string $product_id, CustomerEntity $customers ) => $customers->bought( $product_id ) ],
                'value'   => [ self::class, 'purchased' ],
                'display' => fn( $customer, bool $html ) => self::text( implode( ', ', array_filter( array_map( fn( string $id ) => (string) get_post_field( 'post_title', (int) $id, 'raw' ), self::purchased( $customer ) ) ) ), $html ),
            ],
            'meta'                  => [
                'label'        => __( 'Custom field', 'yaymatik-automation-for-woocommerce' ),
                'type'         => self::TYPE_META,
                'query'        => [ 'meta' => true ],
                'value'        => fn() => '',
                'merge_tag'    => false,
                'meta'         => [ self::class, 'custom_field' ],
                'meta_blocked' => [ MetaKeys::class, 'user_blocked' ],
            ],
        ];
        return array_merge( array_intersect_key( array_flip( self::ORDER ), $fields ), $fields );
    }

    public function sample(): array {
        return parent::sample() + [
            'paid_order_count'      => 1.0,
            'total_spent'           => [
                'value' => 54.0,
                'text'  => html_entity_decode( wp_strip_all_tags( wc_price( 54.0 ) ), ENT_QUOTES, 'UTF-8' ),
                'html'  => wc_price( 54.0 ),
            ],
            'last_order_date'       => [
                'value' => wp_date( 'Y-m-d' ),
                'text'  => wp_date( (string) get_option( 'date_format', 'F j, Y' ) ),
            ],
            'cart_item_count'       => 2.0,
            'registered_date'       => [
                'value' => wp_date( 'Y-m-d' ),
                'text'  => wp_date( (string) get_option( 'date_format', 'F j, Y' ) ),
            ],
            'role'                  => [
                'value' => [ 'customer' ],
                'text'  => self::roles()['customer'] ?? __( 'Customer', 'yaymatik-automation-for-woocommerce' ),
            ],
            'purchased_product_ids' => [
                'value' => [ '1' ],
                'text'  => __( 'Sample product', 'yaymatik-automation-for-woocommerce' ),
            ],
        ];
    }

    /**
     * The person's totals, read once per customer object: most rules and tags read several of them.
     *
     * @param \WC_Order|\WC_Customer|CartCustomer $customer
     */
    private function stats_of( $customer ): array {
        if ( $this->memo_customer !== $customer ) {
            $this->memo_stats    = ( $this->stats )( self::user_id( $customer ), (string) $customer->get_billing_email() );
            $this->memo_customer = $customer;
        }
        return $this->memo_stats;
    }

    /**
     * @param \WC_Order|\WC_Customer|CartCustomer $customer
     * @return string[]
     */
    public static function roles_of( $customer ): array {
        $user = get_userdata( self::user_id( $customer ) );
        return $user ? array_values( $user->roles ) : [];
    }

    /**
     * Unix time the account was made; null for a guest.
     *
     * @param \WC_Order|\WC_Customer|CartCustomer $customer
     */
    public static function registered_at( $customer ): ?int {
        $user = get_userdata( self::user_id( $customer ) );
        return $user ? (int) strtotime( $user->user_registered . ' UTC' ) : null;
    }

    /**
     * Read only when a rule or tag asks: it scans the person's order items.
     *
     * @param \WC_Order|\WC_Customer|CartCustomer $customer
     * @return string[]
     */
    public static function purchased( $customer ): array {
        return CustomerStats::product_ids( self::user_id( $customer ), (string) $customer->get_billing_email() );
    }

    /**
     * A custom field as text; '' for a guest, a blocked key, or an array or object value.
     *
     * @param \WC_Order|\WC_Customer|CartCustomer $customer
     * @param string                              $key
     */
    public static function custom_field( $customer, string $key ): string {
        $user_id = self::user_id( $customer );
        if ( ! $user_id || MetaKeys::user_blocked( $key ) ) {
            return '';
        }
        $value = get_user_meta( $user_id, $key, true );
        return is_scalar( $value ) ? (string) $value : '';
    }

    private static function day( ?int $at ): string {
        return null === $at ? '' : wp_date( 'Y-m-d', $at );
    }

    private static function date_text( ?int $at, bool $html ): string {
        return self::text( null === $at ? '' : wp_date( (string) get_option( 'date_format', 'F j, Y' ), $at ), $html );
    }

    private static function money_text( float $amount, bool $html ): string {
        $price = wc_price( $amount );
        return $html ? $price : html_entity_decode( wp_strip_all_tags( $price ), ENT_QUOTES, 'UTF-8' );
    }
}
