<?php
/**
 * Tags on a real site (wp-cli). `store`: tables, tag rows and their suffix rules, customer links, the user delete;
 * `orders <store>`: order links and every order delete path on the current order store.
 *
 * @package YayMatik
 */

use YayMatik\Workflow\Core\Data\EmailCustomer;
use YayMatik\Workflow\Core\Storage\Schema;
use YayMatik\Workflow\Core\Tags\TagStore;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.GlobalVariablesOverride.Prohibited -- a dev check on a wp-env site.

const CHECK_TAGS_PREFIX = 'check-tags';

global $wpdb;
$mode  = (string) ( $args[0] ?? 'store' );
$store = (string) ( $args[1] ?? '' );
$fails = 0;
$ok    = function ( $pass, string $what ) use ( &$fails, $store ) {
    echo ( $pass ? 'PASS ' : 'FAIL ' ), $store ? "[{$store}] " : '', $what, "\n";
    $fails += $pass ? 0 : 1;
};
$links = Schema::table( Schema::TAG_LINKS );
$tags  = Schema::table( Schema::TAGS );
// Rows of one object, whatever the tag.
$count = fn( string $type, int $id, string $email = '' ) => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE object_type = %s AND object_id = %d AND email = %s', $links, $type, $id, $email ) );
$email = fn( string $who ) => CHECK_TAGS_PREFIX . "-{$who}@example.test";
$user  = function ( string $who ) use ( $email ): int {
    $id = wp_insert_user(
        [
            'user_login' => CHECK_TAGS_PREFIX . '-' . $who,
            'user_email' => $email( $who ),
            'user_pass'  => wp_generate_password(),
            'role'       => 'customer',
        ]
    );
    return is_wp_error( $id ) ? 0 : (int) $id;
};
$order = function ( string $who, int $customer = 0 ) use ( $email ): WC_Order {
    $order = wc_create_order( [ 'customer_id' => $customer ] );
    $order->set_billing_email( $email( $who ) );
    $order->save();
    return $order;
};
$fired = [];
add_action(
    TagStore::ADDED_HOOK,
    function ( array $event ) use ( &$fired ) {
        $fired[] = $event;
    }
);
$cleanup = function () use ( $wpdb, $tags, $email ) {
    foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT tag_key FROM %i WHERE tag_key LIKE %s', $tags, $wpdb->esc_like( CHECK_TAGS_PREFIX ) . '%' ) ) as $key ) {
        TagStore::delete( (string) $key );
    }
    require_once ABSPATH . 'wp-admin/includes/user.php';
    foreach ( get_users( [ 'search' => CHECK_TAGS_PREFIX . '-*' ] ) as $left ) {
        wp_delete_user( $left->ID );
    }
    foreach ( wc_get_orders(
        [
            'billing_email' => $email( 'order' ),
            'limit'         => -1,
        ]
    ) as $left ) {
        $left->delete( true );
    }
};

$cleanup();
try {
    if ( 'store' === $mode ) {
        $ok( Schema::tags_ready(), 'tags are ready (DB ' . get_option( 'yaymatik_db_version' ) . ')' );
        foreach ( [ $tags, $links ] as $table ) {
            $ok( $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ), "{$table} exists" );
        }

        // Names, keys and the suffix rules.
        $vip = TagStore::find_or_create( 'Check tags VIP' );
        $ok( ! is_wp_error( $vip ) && 'check-tags-vip' === $vip['tag_key'], 'a name makes its key' );
        $same = TagStore::find_or_create( '  check TAGS   vip ' );
        $ok( ! is_wp_error( $same ) && $same['id'] === $vip['id'] && 'Check tags VIP' === $same['name'], 'another spelling finds it; the first spelling stays' );
        $accents = TagStore::find_or_create( 'Check tags Đại lý' );
        $plain   = TagStore::find_or_create( 'check tags dai ly' );
        $ok( ! is_wp_error( $plain ) && $plain['id'] === $accents['id'] && 'check-tags-dai-ly' === $accents['tag_key'], 'accents-only differences are one tag' );
        $gold = TagStore::rename( 'check-tags-vip', 'Check tags Gold' );
        $ok( ! is_wp_error( $gold ) && 'Check tags Gold' === $gold['name'] && 'check-tags-vip' === $gold['tag_key'], 'rename keeps the key' );
        $vip2 = TagStore::find_or_create( 'Check tags VIP' );
        $ok( ! is_wp_error( $vip2 ) && 'check-tags-vip-2' === $vip2['tag_key'], 'a new tag named like the renamed one gets key -2 (' . ( $vip2['tag_key'] ?? '' ) . ')' );
        $taken = TagStore::rename( 'check-tags-vip-2', 'check tags gold' );
        $ok( is_wp_error( $taken ) && 409 === $taken->get_error_data()['status'], 'rename to a held name is 409' );
        $ok( ! is_wp_error( TagStore::rename( 'check-tags-vip-2', 'CHECK TAGS VIP' ) ), 'a case change of its own name is allowed' );
        $ok( TagStore::delete( 'check-tags-vip' ) && null === TagStore::find( 'check-tags-vip' ), 'delete' );
        $again = TagStore::ensure( 'check-tags-vip', 'Check tags VIP' );
        $ok( ! is_wp_error( $again ) && 'check-tags-vip' === $again['tag_key'] && 'Check tags VIP (2)' === $again['name'], 'a deleted key comes back with its key and a suffixed name (' . ( $again['name'] ?? '' ) . ')' );
        $ok( TagStore::ensure( 'check-tags-vip', 'Other' )['id'] === $again['id'], 'once it exists, the stored name is not used again' );
        $long = 'Check tags ' . str_repeat( 'x', 89 );
        TagStore::find_or_create( $long );
        $short = TagStore::ensure( 'check-tags-long', $long );
        $ok( ! is_wp_error( $short ) && 100 === mb_strlen( $short['name'] ) && ' (2)' === mb_substr( $short['name'], -4 ), 'a 100-character name with a suffix stays within 100' );

        // Customers: an account reads its own links and its account email's, a guest its billing email's.
        $ann = $user( 'ann' );
        $ok( $ann > 0, 'test user' );
        $account = TagStore::owner( new WC_Customer( $ann ) );
        $fired   = [];
        $ok( TagStore::add_customer( $account, $vip2 ) && ! TagStore::add_customer( $account, $vip2 ), 'add once; a second add changes nothing' );
        $ok( 1 === count( $fired ) && $ann === $fired[0]['user_id'] && '' === $fired[0]['email'], 'the hook fired once, for the account' );
        $bounce = TagStore::find_or_create( 'Check tags bounced' );
        TagStore::add_customer( TagStore::owner( new EmailCustomer( $email( 'ann' ) ) ), $bounce );
        $ok( 2 === count( $fired ) && 0 === $fired[1]['user_id'] && $email( 'ann' ) === $fired[1]['email'], 'a bounce by address writes an email link' );
        $other = TagStore::find_or_create( 'Check tags other' );
        TagStore::add_customer( TagStore::owner( new EmailCustomer( $email( 'typed' ) ) ), $other );
        $typed = new WC_Order();
        $typed->set_customer_id( $ann );
        $typed->set_billing_email( $email( 'typed' ) );
        $read = TagStore::customer_tags( TagStore::owner( $typed ) );
        $ok( [ 'check-tags-bounced', 'check-tags-vip-2' ] === array_keys( $read ), 'the account reads its link and its account email’s, not its order’s billing email (' . implode( ',', array_keys( $read ) ) . ')' );
        $ok( [ 'check-tags-bounced' ] === array_keys( TagStore::customer_tags( TagStore::owner( new EmailCustomer( $email( 'ann' ) ) ) ) ), 'a guest with that address reads the email link only' );
        $ok( ! TagStore::add_customer( $account, $bounce ), 'an account that reads a tag through its email gets no second link' );
        $ok( TagStore::remove_customer( $account, 'check-tags-bounced' ) && ! isset( TagStore::customer_tags( $account )['check-tags-bounced'] ), 'remove clears what the read returns' );
        TagStore::add_customer( $account, $other );
        require_once ABSPATH . 'wp-admin/includes/user.php';
        TagStore::add_customer( TagStore::owner( new EmailCustomer( $email( 'ann' ) ) ), $bounce );
        wp_delete_user( $ann );
        $ok( 0 === $count( TagStore::CUSTOMER, $ann ) && 1 === $count( TagStore::CUSTOMER, 0, $email( 'ann' ) ), 'a deleted user loses its account links; the email link stays' );
    } elseif ( 'orders' === $mode ) {
        $tag   = TagStore::find_or_create( 'Check tags rush' );
        $first = $order( 'order' );
        $ok( TagStore::add_order( $first->get_id(), $tag ) && ! TagStore::add_order( $first->get_id(), $tag ), 'order add once' );
        $ok( [ 'check-tags-rush' => 'Check tags rush' ] === TagStore::order_tags( $first->get_id() ), 'order read' );
        $id = $first->get_id();
        $first->delete( true );
        $ok( 0 === $count( TagStore::ORDER, $id ), '$order->delete( true ) drops the links' );

        $second = $order( 'order' );
        $id     = $second->get_id();
        TagStore::add_order( $id, $tag );
        if ( 'posts' === $store ) {
            wp_delete_post( $id, true );
            $ok( 0 === $count( TagStore::ORDER, $id ), 'wp_delete_post() (wp-admin’s Delete permanently) drops the links' );
        } else {
            // The sync copy on `hpos-sync`, the placeholder on `hpos`: the order itself stays.
            $post_type = (string) get_post_type( $id );
            wp_delete_post( $id, true );
            wc_get_container()->get( Automattic\WooCommerce\Caches\OrderCache::class )->remove( $id );
            $ok( 1 === $count( TagStore::ORDER, $id ) && wc_get_order( $id ), "deleting the {$post_type} post keeps the links of the order that still exists" );
            $kept = wc_get_order( $id );
            if ( $kept ) {
                $kept->delete( true );
            }
            $ok( 0 === $count( TagStore::ORDER, $id ), '$order->delete( true ) then drops them' );
        }
    } else {
        $ok( false, "unknown mode {$mode}" );
    }
} finally {
    $cleanup();
}
echo $fails ? "{$fails} failed\n" : "PASS done\n";
