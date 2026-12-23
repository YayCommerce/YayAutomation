<?php
namespace YayMatik\Workflow\Core\Apps;

use YayMatik\Utils\SecretBox;
use YayMatik\Workflow\Core\Storage\AccountStore;

defined( 'ABSPATH' ) || exit;

/** A service's lists for a step's dropdown, read with an account and kept for an hour. */
final class RemoteLists {

    private const CACHE = 'yaymatik_list_';

    /**
     * The list's items; `refresh` asks the service again.
     *
     * @param string $app
     * @param string $list
     * @param int    $account_id
     * @param bool   $refresh
     * @return array[]|\WP_Error `value`, `label`, `hint`.
     */
    public static function get( string $app, string $list, int $account_id, bool $refresh = false ) {
        $row  = AccountStore::find( $account_id );
        $type = AppTypes::get( $app );
        if ( ! $row || ! $type || $row['app'] !== $app ) {
            return new \WP_Error( 'yaymatik_account_not_found', __( 'Choose a connection first.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 404 ] );
        }
        $secret = SecretBox::open( $row['secret'] );
        if ( null === $secret ) {
            return new \WP_Error( 'yaymatik_account_reenter', __( 'Update this connection’s key in Integrations.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 400 ] );
        }
        $key    = self::CACHE . md5( $app . '|' . $list . '|' . $account_id );
        $cached = $refresh ? false : get_transient( $key );
        // A changed key or setting may reach another workspace, so its list is read again.
        if ( is_array( $cached ) && ( $cached['at'] ?? '' ) === $row['updated_at'] ) {
            return (array) $cached['items'];
        }
        $items = $type->remote_list( $list, $secret, $row['meta'] );
        if ( is_wp_error( $items ) ) {
            return $items;
        }
        $items = self::clean( (array) $items );
        set_transient(
            $key,
            [
                'at'    => $row['updated_at'],
                'items' => $items,
            ],
            HOUR_IN_SECONDS
        );
        return $items;
    }

    /**
     * Items with a value, as plain text.
     *
     * @param array $items
     */
    private static function clean( array $items ): array {
        $clean = [];
        foreach ( $items as $item ) {
            $value = is_array( $item ) && is_scalar( $item['value'] ?? null ) ? sanitize_text_field( (string) $item['value'] ) : '';
            if ( '' === $value ) {
                continue;
            }
            $label   = is_scalar( $item['label'] ?? null ) ? sanitize_text_field( (string) $item['label'] ) : '';
            $clean[] = [
                'value' => $value,
                'label' => '' === $label ? $value : $label,
                'hint'  => is_scalar( $item['hint'] ?? null ) ? sanitize_text_field( (string) $item['hint'] ) : '',
            ];
        }
        return $clean;
    }
}
