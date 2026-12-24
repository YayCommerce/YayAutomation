<?php
/**
 * WordPress's HTTP functions, answering with `$GLOBALS['yaymatik_http']`: fn( string $url, array $args ) => response array or WP_Error.
 *
 * @package YayMatik
 */

// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter -- WordPress's signatures.

if ( ! function_exists( 'wp_remote_request' ) ) {
    function wp_remote_request( $url, $args = [] ) {
        return ( $GLOBALS['yaymatik_http'] )( $url, $args );
    }

    function wp_remote_post( $url, $args = [] ) {
        return ( $GLOBALS['yaymatik_http'] )( $url, [ 'method' => 'POST' ] + $args );
    }

    function wp_remote_retrieve_response_code( $response ) {
        return $response['response']['code'] ?? '';
    }

    function wp_remote_retrieve_response_message( $response ) {
        return $response['response']['message'] ?? '';
    }

    function wp_remote_retrieve_body( $response ) {
        return $response['body'] ?? '';
    }
}
