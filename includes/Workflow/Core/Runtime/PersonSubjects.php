<?php
namespace YayMatik\Workflow\Core\Runtime;

use YayMatik\Workflow\Core\Storage\CartStore;
use YayMatik\Workflow\ModuleRegistry;

defined( 'ABSPATH' ) || exit;

/** The run subjects that are about one person, found by email, for the personal data tools. */
final class PersonSubjects {

    /**
     * The person's own subjects, strictly: orders and carts with the address as their email, the account whose
     * login email it is (never one found by its billing email), reviews by the address or that account, and modules'.
     *
     * @param string $email Normalized.
     * @return string[]
     */
    public static function for_email( string $email ): array {
        $user = get_user_by( 'email', $email );
        return self::subjects( $email, $user ? [ (int) $user->ID ] : [] );
    }

    /**
     * `for_email()` plus accounts whose billing email is the address and their reviews: only to stop waiting runs,
     * which would mail the address when they wake.
     *
     * @param string $email Normalized.
     * @return string[]
     */
    public static function waiting_for_email( string $email ): array {
        $users = get_users(
            [
                'meta_key'   => 'billing_email', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
                'meta_value' => $email, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
                'fields'     => 'ID',
            ]
        );
        $user  = get_user_by( 'email', $email );
        if ( $user ) {
            $users[] = $user->ID;
        }
        return self::subjects( $email, array_values( array_unique( array_map( 'intval', $users ) ) ) );
    }

    /**
     * @param string $email
     * @param int[]  $users
     * @return string[]
     */
    private static function subjects( string $email, array $users ): array {
        $orders   = wc_get_orders(
            [
                'customer' => $email,
                'return'   => 'ids',
                'limit'    => -1,
                'type'     => 'shop_order',
            ]
        );
        $subjects = array_map( fn( $id ) => 'order:' . (int) $id, (array) $orders );
        foreach ( CartStore::for_email( $email ) as $cart ) {
            $subjects[] = 'cart:' . (int) $cart['id'];
        }
        foreach ( $users as $user_id ) {
            $subjects[] = 'user:' . $user_id;
        }
        // Reviews by the email typed, and by the accounts: a logged-in review stores the account's email at the time.
        $reviews = [ [ 'author_email' => $email ] ];
        foreach ( $users as $user_id ) {
            $reviews[] = [ 'user_id' => $user_id ];
        }
        foreach ( $reviews as $query ) {
            $ids = get_comments(
                $query + [
                    'type'   => 'review',
                    // 'all' leaves out spam and trash, which still hold the email.
                    'status' => [ 'approve', 'hold', 'spam', 'trash' ],
                    'fields' => 'ids',
                ]
            );
            foreach ( (array) $ids as $review_id ) {
                $subjects[] = 'review:' . (int) $review_id;
            }
        }
        foreach ( ModuleRegistry::modules() as $module ) {
            $subjects = array_merge( $subjects, $module->privacy_subjects( $email ) );
        }
        return array_values( array_unique( $subjects ) );
    }
}
