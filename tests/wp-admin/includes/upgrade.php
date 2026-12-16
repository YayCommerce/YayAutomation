<?php
/**
 * A stand-in for WordPress's upgrade.php: Schema::install() requires it, and dbDelta() only records what it was given.
 *
 * @package YayMatik
 */

if ( ! function_exists( 'dbDelta' ) ) {
    function dbDelta( $queries ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.FunctionNameInvalid -- WordPress's own name.
        $GLOBALS['yaymatik_test_dbdelta'][] = $queries;
        return [];
    }
}
