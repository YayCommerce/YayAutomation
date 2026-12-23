<?php
namespace YayMatik\Utils;

defined( 'ABSPATH' ) || exit;

/** Encrypts the keys and tokens the plugin saves for outside apps. The only code that reads them back. */
final class SecretBox {

    /**
     * Base64 of nonce and ciphertext.
     *
     * @param string $plain
     */
    public static function seal( string $plain ): string {
        $nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
        return base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, self::key() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- binary ciphertext stored as text.
    }

    /**
     * The plain text, or null when it can't be read (the site moved or its salts changed).
     *
     * @param string $sealed
     */
    public static function open( string $sealed ): ?string {
        $raw = base64_decode( $sealed, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- see seal().
        if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
            return null;
        }
        try {
            $plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), self::key() );
        } catch ( \SodiumException $e ) {
            return null;
        }
        return false === $plain ? null : $plain;
    }

    /**
     * What a screen may show of a secret: its last 4 characters, none when it is 8 or shorter.
     *
     * @param string $plain
     */
    public static function last4( string $plain ): string {
        return strlen( $plain ) > 8 ? substr( $plain, -4 ) : '';
    }

    // From the salts, not a saved option: with salts in wp-config, a copied database alone doesn't hand over the keys.
    private static function key(): string {
        return sodium_crypto_generichash( 'yaymatik-secret-box|' . wp_salt( 'auth' ), '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
    }
}
