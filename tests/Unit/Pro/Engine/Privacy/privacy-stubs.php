<?php
/**
 * User lookups and meta deletes for the activity data tests, over `$GLOBALS['yaymatik_test_users']`.
 *
 * @package YayMatik
 */

if ( ! function_exists( 'delete_user_meta' ) ) {
    function delete_user_meta( $user_id, $meta_key ) {
        if ( ! isset( $GLOBALS['yaymatik_test_users'][ $user_id ]->meta[ $meta_key ] ) ) {
            return false;
        }
        unset( $GLOBALS['yaymatik_test_users'][ $user_id ]->meta[ $meta_key ] );
        return true;
    }
}
