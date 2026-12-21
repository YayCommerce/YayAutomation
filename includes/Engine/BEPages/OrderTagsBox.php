<?php
namespace YayMatik\Engine\BEPages;

use YayMatik\Workflow\Core\Storage\Schema;
use YayMatik\Workflow\Core\Tags\TagKey;
use YayMatik\Workflow\Core\Tags\TagsNotReady;
use YayMatik\Workflow\Core\Tags\TagStore;

defined( 'ABSPATH' ) || exit;

/** The order screen's Tags box, on the posts store and HPOS; for anyone WooCommerce lets edit the order, shop managers too. */
final class OrderTagsBox {

    private const NONCE   = 'yaymatik_order_tags';
    private const FIELD   = 'yaymatik_order_tags';
    private const SHOWN   = 'yaymatik_order_tags_shown';
    private const MARKER  = 'yaymatik_order_tags_box';
    private const SEARCH  = 'yaymatik_search_tags';
    private const HANDLE  = 'yaymatik-order-tags';
    private const NEW_TAG = 'new:';

    public static function register(): void {
        add_action( 'add_meta_boxes', [ self::class, 'add' ] );
        add_action( 'admin_enqueue_scripts', [ self::class, 'enqueue' ] );
        add_action( 'woocommerce_process_shop_order_meta', [ self::class, 'save' ], 10, 2 );
        add_action( 'wp_ajax_' . self::SEARCH, [ self::class, 'search' ] );
    }

    public static function add(): void {
        if ( self::on_order_screen() ) {
            add_meta_box( self::HANDLE, __( 'Tags', 'yaymatik-automation-for-woocommerce' ), [ self::class, 'render' ], self::screen(), 'side', 'default' );
        }
    }

    public static function enqueue(): void {
        if ( ! self::on_order_screen() ) {
            return;
        }
        // selectWoo is WooCommerce's own, already on the order screen.
        wp_enqueue_script( self::HANDLE, YAYMATIK_PLUGIN_URL . 'assets/js/order-tags.js', [ 'jquery', 'selectWoo' ], YAYMATIK_VERSION, true );
        wp_localize_script(
            self::HANDLE,
            'yayMatikOrderTags',
            [
                'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
                'action'      => self::SEARCH,
                'nonce'       => wp_create_nonce( self::NONCE ),
                'newPrefix'   => self::NEW_TAG,
                'placeholder' => __( 'Add a tag', 'yaymatik-automation-for-woocommerce' ),
                /* translators: %s: the tag name the user typed */
                'create'      => __( 'Create “%s”', 'yaymatik-automation-for-woocommerce' ),
            ]
        );
    }

    /**
     * The box: the order's tags in a multi-select, the keys it showed, and a marker that this form had the box.
     *
     * @param \WP_Post|\WC_Order $post_or_order
     */
    public static function render( $post_or_order ): void {
        $order = $post_or_order instanceof \WC_Order ? $post_or_order : wc_get_order( $post_or_order->ID ?? 0 );
        if ( ! $order ) {
            return;
        }
        try {
            $tags = TagStore::order_tags( (int) $order->get_id() );
        } catch ( TagsNotReady $e ) {
            echo '<p>' . esc_html__( 'Tags are being set up; reload in a minute.', 'yaymatik-automation-for-woocommerce' ) . '</p>';
            return;
        }
        wp_nonce_field( self::NONCE, self::NONCE . '_nonce' );
        echo '<input type="hidden" name="' . esc_attr( self::MARKER ) . '" value="1" />';
        echo '<input type="hidden" name="' . esc_attr( self::SHOWN ) . '" value="' . esc_attr( implode( ',', array_keys( $tags ) ) ) . '" />';
        echo '<select multiple name="' . esc_attr( self::FIELD ) . '[]" class="yaymatik-order-tags" style="width:100%" aria-label="' . esc_attr__( 'Tags', 'yaymatik-automation-for-woocommerce' ) . '">';
        foreach ( $tags as $key => $name ) {
            echo '<option value="' . esc_attr( $key ) . '" selected="selected">' . esc_html( $name ) . '</option>';
        }
        echo '</select>';
    }

    /**
     * Saves what changed in the box since the page loaded.
     *
     * @param int                     $order_id
     * @param \WC_Order|\WP_Post|null $order_or_post
     */
    public static function save( $order_id, $order_or_post = null ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WooCommerce's signature.
        // A diff, not a replace: a tag a workflow added while the page was open is in neither list and stays. Without the box's
        // marker (another form, a REST save) nothing is touched.
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- the nonce is checked right below, before anything is read.
        if ( empty( $_POST[ self::MARKER ] ) || ! isset( $_POST[ self::NONCE . '_nonce' ] ) ) {
            return;
        }
        if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE . '_nonce' ] ) ), self::NONCE ) ) {
            return;
        }
        // phpcs:enable
        $order = wc_get_order( (int) $order_id );
        if ( ! $order || ! self::can_edit( $order ) || ! Schema::tags_ready() ) {
            return;
        }
        $shown     = array_filter( explode( ',', sanitize_text_field( wp_unslash( $_POST[ self::SHOWN ] ?? '' ) ) ), fn( string $key ) => (bool) preg_match( TagKey::PATTERN, $key ) );
        $submitted = [];
        // An empty multi-select posts nothing: with the marker, that is "no tags".
        foreach ( (array) wp_unslash( $_POST[ self::FIELD ] ?? [] ) as $value ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each value is sanitized below.
            $value = sanitize_text_field( (string) $value );
            if ( 0 === strpos( $value, self::NEW_TAG ) ) {
                $tag = TagStore::find_or_create( substr( $value, strlen( self::NEW_TAG ) ) );
                if ( is_wp_error( $tag ) ) {
                    self::notice( $tag->get_error_message() );
                    continue;
                }
                $submitted[ $tag['tag_key'] ] = $tag;
            } elseif ( preg_match( TagKey::PATTERN, $value ) ) {
                $submitted[ $value ] = null;
            }
        }
        $id = (int) $order->get_id();
        foreach ( array_diff( array_keys( $submitted ), $shown ) as $key ) {
            $tag = $submitted[ $key ] ?? TagStore::find( (string) $key );
            if ( $tag ) {
                TagStore::add_order( $id, $tag );
            }
        }
        foreach ( array_diff( $shown, array_keys( $submitted ) ) as $key ) {
            TagStore::remove_order( $id, $key );
        }
    }

    /** AJAX: tags whose name holds `term`, for the box: `{ items: [ { key, name } ] }`. */
    public static function search(): void {
        if ( ! check_ajax_referer( self::NONCE, 'nonce', false ) || ! self::can_edit_orders() ) {
            wp_send_json_error( null, 403 );
        }
        try {
            $rows = TagStore::search( sanitize_text_field( wp_unslash( $_GET['term'] ?? '' ) ), 20, 0 );
        } catch ( TagsNotReady $e ) {
            wp_send_json_error( null, 503 );
        }
        wp_send_json(
            [
                'items' => array_map(
                    fn( array $row ) => [
                        'key'  => (string) $row['tag_key'],
                        'name' => (string) $row['name'],
                    ],
                    $rows
                ),
            ]
        );
    }

    /**
     * As WooCommerce's order screen: the order type's `edit_post` on this order, or `manage_woocommerce`.
     *
     * @param \WC_Order $order
     */
    private static function can_edit( \WC_Order $order ): bool {
        $type = get_post_type_object( $order->get_type() );
        return ( $type && current_user_can( $type->cap->edit_post, $order->get_id() ) ) || current_user_can( 'manage_woocommerce' );
    }

    private static function can_edit_orders(): bool {
        $type = get_post_type_object( 'shop_order' );
        return ( $type && current_user_can( $type->cap->edit_posts ) ) || current_user_can( 'manage_woocommerce' );
    }

    /**
     * Shown on the order screen after the save, as WooCommerce's own box errors.
     *
     * @param string $message
     */
    private static function notice( string $message ): void {
        if ( class_exists( \WC_Admin_Meta_Boxes::class ) ) {
            \WC_Admin_Meta_Boxes::add_error( $message );
        }
    }

    private static function screen(): string {
        return function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';
    }

    private static function on_order_screen(): bool {
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        return $screen && self::screen() === $screen->id;
    }
}
