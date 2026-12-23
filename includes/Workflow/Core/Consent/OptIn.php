<?php
namespace YayMatik\Workflow\Core\Consent;

use YayMatik\Utils\Logger;
use YayMatik\Workflow\Core\Email\UnsubscribeLink;
use YayMatik\Workflow\Core\Storage\ConsentStore;
use YayMatik\Workflow\Core\Storage\Settings;

defined( 'ABSPATH' ) || exit;

/** The checkout's marketing opt-in checkbox while opt-in mode is on: block field, classic field, the order's record of it. */
final class OptIn {

    /** The block checkout's additional field. */
    public const FIELD = 'yaymatik/marketing-opt-in';

    /** Where WooCommerce stores the block field on the order; the classic checkout saves the same key and values. */
    public const META = '_wc_other/' . self::FIELD;

    private const CLASSIC = 'yaymatik_marketing_opt_in';

    /** @var int[] Accounts created in this request: the checkout made them, so their address is unproven. */
    private static $created = [];

    /** @var int[] Orders this request places through the block checkout. */
    private static $placing = [];

    /** Not behind cart tracking: the checkbox is about email, not carts. */
    public static function boot(): void {
        add_action( 'woocommerce_init', [ self::class, 'register_field' ] );
        // Outside the order review: WooCommerce redraws that part on every checkout update and would untick the box.
        add_action( 'woocommerce_after_checkout_billing_form', [ self::class, 'classic_field' ] );
        add_action( 'woocommerce_checkout_order_created', [ self::class, 'classic_order' ] );
        add_action( 'woocommerce_created_customer', [ self::class, 'created_customer' ] );
        add_action( 'woocommerce_store_api_checkout_update_order_from_request', [ self::class, 'block_request' ] );
        add_action( 'woocommerce_store_api_checkout_order_processed', [ self::class, 'block_order' ] );
        add_filter( 'woocommerce_admin_shipping_fields', [ self::class, 'admin_fields' ], 20 );
        add_action( 'woocommerce_admin_order_data_after_order_details', [ self::class, 'order_line' ] );
    }

    /** Opt-in mode: marketing email only to customers who opted in. */
    public static function on(): bool {
        return (bool) Settings::get( 'marketing_opt_in' );
    }

    private static function label(): string {
        $label = (string) Settings::get( 'opt_in_label' );
        return '' !== $label ? $label : __( 'Email me news and offers', 'yaymatik-automation-for-woocommerce' );
    }

    public static function register_field(): void {
        if ( ! self::on() || ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
            return;
        }
        try {
            // `order`, not `contact`: a contact field is saved to the customer and comes back ticked on their next checkout.
            woocommerce_register_additional_checkout_field(
                [
                    'id'       => self::FIELD,
                    'label'    => self::label(),
                    'location' => 'order',
                    'type'     => 'checkbox',
                ]
            );
        } catch ( \Throwable $e ) {
            Logger::error( 'Could not add the marketing opt-in checkbox to the checkout: ' . $e->getMessage() );
        }
    }

    public static function classic_field(): void {
        if ( ! self::on() ) {
            return;
        }
        woocommerce_form_field(
            self::CLASSIC,
            [
                'type'  => 'checkbox',
                'class' => [ 'form-row-wide' ],
                'label' => esc_html( self::label() ),
            ],
            false
        );
    }

    /**
     * Saves the tick as the block checkout does, then records the opt-in.
     *
     * @param \WC_Order $order
     */
    public static function classic_order( $order ): void {
        if ( ! self::on() || ! $order instanceof \WC_Order ) {
            return;
        }
        // Read inside WooCommerce's checkout processing, after it checked its nonce.
        $ticked = ! empty( $_POST[ self::CLASSIC ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
        self::guarded(
            function () use ( $order, $ticked ) {
                $order->update_meta_data( self::META, $ticked ? '1' : '0' );
                $order->save_meta_data();
                self::record( $order, $ticked );
            }
        );
    }

    /**
     * @param int $customer_id
     */
    public static function created_customer( $customer_id ): void {
        self::$created[] = (int) $customer_id;
    }

    /**
     * Only a draft is being placed: paying an existing order goes through the same hooks and would replay its old tick.
     *
     * @param \WC_Order $order
     */
    public static function block_request( $order ): void {
        if ( $order instanceof \WC_Order && 'checkout-draft' === $order->get_status() ) {
            self::$placing[] = $order->get_id();
        }
    }

    /**
     * @param \WC_Order $order
     */
    public static function block_order( $order ): void {
        if ( ! self::on() || ! $order instanceof \WC_Order || ! in_array( $order->get_id(), self::$placing, true ) ) {
            return;
        }
        self::guarded( fn() => self::record( $order, '1' === $order->get_meta( self::META ) ) );
    }

    /**
     * Ticked: the logged-in account's own address, lifting an unsubscribe of it; the billing email when it's another
     * address, never over an unsubscribe. Not ticked: nothing changes. An account this checkout created proves nothing
     * about its address, so it writes as a guest.
     *
     * @param \WC_Order $order
     * @param bool      $ticked
     */
    public static function record( \WC_Order $order, bool $ticked ): void {
        if ( ! $ticked ) {
            return;
        }
        $id      = (int) $order->get_customer_id();
        $user    = $id && get_current_user_id() === $id && ! in_array( $id, self::$created, true ) ? get_userdata( $id ) : null;
        $account = $user ? UnsubscribeLink::normalize( (string) $user->user_email ) : '';
        $billing = UnsubscribeLink::normalize( (string) $order->get_billing_email() );
        $writes  = [];
        if ( '' !== $account ) {
            $writes[ $account ] = true;
        }
        if ( '' !== $billing && $billing !== $account ) {
            $writes[ $billing ] = false;
        }
        foreach ( $writes as $email => $lift ) {
            if ( ! ConsentStore::subscribe( $email, 'checkout', $lift ) ) {
                Logger::error( 'Could not save the marketing opt-in of order ' . $order->get_id() . '.', [ 'order_id' => $order->get_id() ] );
            }
        }
    }

    /**
     * Without WooCommerce's editable input for the field: consent changes only at checkout, on the unsubscribe page or by a workflow.
     *
     * @param array $fields
     */
    public static function admin_fields( $fields ) {
        if ( is_array( $fields ) ) {
            unset( $fields[ self::FIELD ] );
        }
        return $fields;
    }

    /**
     * The tick, read-only, on orders placed while opt-in mode was on.
     *
     * @param \WC_Order $order
     */
    public static function order_line( $order ): void {
        $value = $order instanceof \WC_Order ? $order->get_meta( self::META ) : '';
        if ( '' === $value ) {
            return;
        }
        echo '<p class="form-field form-field-wide yaymatik-opt-in">'
            . esc_html( '1' === $value ? __( 'Marketing emails: opted in at checkout', 'yaymatik-automation-for-woocommerce' ) : __( 'Marketing emails: not ticked at checkout', 'yaymatik-automation-for-woocommerce' ) )
            . '</p>';
    }

    /**
     * A failure here is logged; it never fails the order.
     *
     * @param callable $work
     */
    private static function guarded( callable $work ): void {
        try {
            $work();
        } catch ( \Throwable $e ) {
            Logger::error( 'Could not record the marketing opt-in: ' . $e->getMessage() );
        }
    }
}
