<?php
namespace YayMatik\Workflow\DataItems;

use YayMatik\Workflow\Core\Cart\CartCustomer;
use YayMatik\Workflow\Core\Consent\Consent;
use YayMatik\Workflow\Core\Consent\OptIn;
use YayMatik\Workflow\Core\Data\DataItem;
use YayMatik\Workflow\Core\Storage\ConsentStore;
use YayMatik\Workflow\Core\Tags\TagStore;

defined( 'ABSPATH' ) || exit;

/**
 * The person behind the event: anything with WooCommerce billing getters (a \WC_Order or `CartCustomer`, so guests work too).
 */
class CustomerData extends DataItem {

    public const ID = 'customer';

    /** @var callable fn( array $query ): int[] */
    private $paid_orders;

    /** @var callable fn( string $email ): ?string */
    private $consent;

    /** @var callable fn(): bool */
    private $opt_in;

    /**
     * @param callable|null $paid_orders fn( array $query ): int[]; null = `find_paid_orders()`.
     * @param callable|null $consent     fn( string $email ): ?string, as `ConsentStore::status()`, which it defaults to. Throws `ConsentUnavailable` on a failed read.
     * @param callable|null $opt_in      fn(): bool, whether opt-in mode is on; null = `OptIn::on()`.
     */
    public function __construct( ?callable $paid_orders = null, ?callable $consent = null, ?callable $opt_in = null ) {
        $this->paid_orders = $paid_orders ?? [ self::class, 'find_paid_orders' ];
        $this->consent     = $consent ?? [ ConsentStore::class, 'status' ];
        $this->opt_in      = $opt_in ?? [ OptIn::class, 'on' ];
    }

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return __( 'Customer', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'The person behind the event, from their billing details. Works for guests too.', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'user';
    }

    /** Code => name; empty without WooCommerce. */
    public static function countries(): array {
        return function_exists( 'WC' ) ? WC()->countries->get_countries() : [];
    }

    /**
     * The account behind any customer object; 0 for a guest.
     *
     * @param \WC_Order|\WC_Customer|CartCustomer $customer
     */
    public static function user_id( $customer ): int {
        return (int) ( $customer instanceof \WC_Order ? $customer->get_customer_id() : $customer->get_id() );
    }

    /**
     * A field of the customer's account; '' for a guest or an account that's gone.
     *
     * @param \WC_Order|\WC_Customer|CartCustomer $customer
     * @param string                              $field
     */
    private static function account( $customer, string $field ): string {
        $user = self::user_id( $customer ) > 0 ? get_userdata( self::user_id( $customer ) ) : false;
        return $user ? (string) $user->{$field} : '';
    }

    protected function define(): array {
        return [
            'email'             => [
                'label' => __( 'Customer email', 'yaymatik-automation-for-woocommerce' ),
                'type'  => self::TYPE_STRING,
                'query' => [ 'column' => 'email' ],
                'value' => fn( $customer ) => $customer->get_billing_email(),
            ],
            'first_name'        => [
                'label' => __( 'Customer first name', 'yaymatik-automation-for-woocommerce' ),
                'type'  => self::TYPE_STRING,
                'query' => [ 'column' => 'first_name' ],
                'value' => fn( $customer ) => $customer->get_billing_first_name(),
            ],
            'last_name'         => [
                'label' => __( 'Customer last name', 'yaymatik-automation-for-woocommerce' ),
                'type'  => self::TYPE_STRING,
                'query' => [ 'column' => 'last_name' ],
                'value' => fn( $customer ) => $customer->get_billing_last_name(),
            ],
            'full_name'         => [
                'label' => __( 'Customer full name', 'yaymatik-automation-for-woocommerce' ),
                'type'  => self::TYPE_STRING,
                'value' => fn( $customer ) => trim( $customer->get_billing_first_name() . ' ' . $customer->get_billing_last_name() ),
            ],
            'username'          => [
                'label' => __( 'Customer username', 'yaymatik-automation-for-woocommerce' ),
                'type'  => self::TYPE_STRING,
                'value' => fn( $customer ) => self::account( $customer, 'user_login' ),
            ],
            'display_name'      => [
                'label' => __( 'Customer display name', 'yaymatik-automation-for-woocommerce' ),
                'type'  => self::TYPE_STRING,
                'value' => fn( $customer ) => self::account( $customer, 'display_name' ),
            ],
            'phone'             => [
                'label' => __( 'Customer phone', 'yaymatik-automation-for-woocommerce' ),
                'type'  => self::TYPE_STRING,
                'query' => [ 'column' => 'phone' ],
                'value' => fn( $customer ) => $customer->get_billing_phone(),
            ],
            'billing_country'   => [
                'label'   => __( 'Billing country', 'yaymatik-automation-for-woocommerce' ),
                'type'    => self::TYPE_ENUM,
                'query'   => [ 'column' => 'country' ],
                'value'   => fn( $customer ) => $customer->get_billing_country(),
                'options' => [ self::class, 'countries' ],
            ],
            'is_first_order'    => [
                'label' => __( 'Customer’s first order', 'yaymatik-automation-for-woocommerce' ),
                'type'  => self::TYPE_BOOLEAN,
                'value' => fn( $customer ) => $this->is_first_order( $customer ),
            ],
            'is_guest'          => [
                'label' => __( 'Is guest', 'yaymatik-automation-for-woocommerce' ),
                'type'  => self::TYPE_BOOLEAN,
                'value' => fn( $customer ) => 0 === self::user_id( $customer ),
            ],
            'has_account'       => [
                'label' => __( 'Has an account', 'yaymatik-automation-for-woocommerce' ),
                'type'  => self::TYPE_BOOLEAN,
                'query' => [ 'column' => 'has_account' ],
                'value' => fn( $customer ) => self::user_id( $customer ) > 0,
            ],
            'unsubscribed'      => [
                'label' => __( 'Customer unsubscribed', 'yaymatik-automation-for-woocommerce' ),
                'type'  => self::TYPE_BOOLEAN,
                'value' => fn( $customer ) => ConsentStore::UNSUBSCRIBED === ( $this->consent )( (string) $customer->get_billing_email() ),
            ],
            'subscribed'        => [
                'label' => __( 'Customer opted in to marketing emails', 'yaymatik-automation-for-woocommerce' ),
                'type'  => self::TYPE_BOOLEAN,
                'value' => fn( $customer ) => ConsentStore::SUBSCRIBED === ( $this->consent )( (string) $customer->get_billing_email() ),
            ],
            'accepts_marketing' => [
                'label' => __( 'Customer can receive marketing emails', 'yaymatik-automation-for-woocommerce' ),
                'help'  => __( 'No when they unsubscribed. With "Only email customers who opted in" on, yes only for customers who opted in; with it off, yes for everyone else.', 'yaymatik-automation-for-woocommerce' ),
                'type'  => self::TYPE_BOOLEAN,
                'value' => fn( $customer ) => Consent::accepts_marketing( ( $this->consent )( (string) $customer->get_billing_email() ), (bool) ( $this->opt_in )() ),
            ],
            'tags'              => [
                'label'   => __( 'Customer tags', 'yaymatik-automation-for-woocommerce' ),
                'type'    => self::TYPE_LIST,
                'search'  => 'tag',
                'query'   => [ 'tags' => TagStore::CUSTOMER ],
                'value'   => fn( $customer ) => array_keys( self::tags( $customer ) ),
                'display' => fn( $customer, bool $html ) => self::text( implode( ', ', self::tags( $customer ) ), $html ),
            ],
        ];
    }

    /** @return array Field key => value, or [ 'value', 'text' ] when it reads differently. */
    public function sample(): array {
        return [
            'email'             => 'jane.doe@example.com',
            'first_name'        => 'Jane',
            'last_name'         => 'Doe',
            'full_name'         => 'Jane Doe',
            'username'          => 'janedoe',
            'display_name'      => 'Jane Doe',
            'phone'             => '555-0100',
            'billing_country'   => [
                'value' => 'US',
                'text'  => self::countries()['US'] ?? 'United States (US)',
            ],
            'is_first_order'    => true,
            'is_guest'          => false,
            'has_account'       => true,
            'unsubscribed'      => false,
            'subscribed'        => true,
            'accepts_marketing' => true,
            'tags'              => [
                'value' => [ 'vip' ],
                'text'  => 'VIP',
            ],
        ];
    }

    /**
     * Key => name; throws while the tag tables are being installed, as "no tags" would match "has none of".
     *
     * @param \WC_Order|\WC_Customer|CartCustomer|\YayMatik\Workflow\Core\Data\EmailCustomer $customer
     */
    private static function tags( $customer ): array {
        $owner = TagStore::owner( $customer );
        return $owner ? TagStore::customer_tags( $owner ) : [];
    }

    /**
     * An order: no paid order besides this one, whatever its status. A cart: no paid order yet.
     *
     * @param \WC_Order|\WC_Customer|CartCustomer $customer
     */
    private function is_first_order( $customer ): bool {
        $ids = $this->paid_ids( $customer );
        if ( $customer instanceof CartCustomer ) {
            return ! $ids;
        }
        if ( ! $customer instanceof \WC_Order ) {
            // A customer trigger: exactly one paid order.
            return 1 === count( $ids );
        }
        return ! array_diff( $ids, [ (int) $customer->get_id() ] );
    }

    /**
     * Up to 2 of the customer's paid order ids per lookup, by account and by billing email, so a guest order with the same email counts too; enough to tell whether there's one besides this order.
     *
     * @param \WC_Order|\WC_Customer|CartCustomer $customer
     * @return int[]
     */
    private function paid_ids( $customer ): array {
        $user_id = self::user_id( $customer );
        $email   = strtolower( trim( (string) $customer->get_billing_email() ) );
        $ids     = [];
        if ( $user_id > 0 ) {
            $ids = array_merge(
                $ids,
                ( $this->paid_orders )(
                    [
                        'customer_id' => $user_id,
                        'limit'       => 2,
                    ]
                )
            );
        }
        if ( '' !== $email ) {
            $ids = array_merge(
                $ids,
                ( $this->paid_orders )(
                    [
                        'billing_email' => $email,
                        'limit'         => 2,
                    ]
                )
            );
        }
        return array_values( array_unique( array_map( 'intval', $ids ) ) );
    }

    /**
     * Paid order ids.
     *
     * @param array $query `customer_id` or `billing_email`, and `limit`.
     * @return int[]
     */
    public static function find_paid_orders( array $query ): array {
        if ( ! function_exists( 'wc_get_orders' ) ) {
            return [];
        }
        $ids = wc_get_orders(
            $query + [
                'type'   => 'shop_order',
                'status' => wc_get_is_paid_statuses(),
                'return' => 'ids',
            ]
        );
        return is_array( $ids ) ? array_map( 'intval', $ids ) : [];
    }
}
