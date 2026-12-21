<?php
namespace YayMatik\Workflow\Core\Tags;

defined( 'ABSPATH' ) || exit;

/** Tag names and the ASCII key a name makes: names that differ only in case, spaces, accents or punctuation are one tag. */
final class TagKey {

    public const MAX_NAME = 100;

    /** What graphs and rules may store as a tag key. */
    public const PATTERN = '/^[a-z0-9][a-z0-9-]{0,99}$/';

    private const MAX_SLUG = 60;

    /**
     * The name as stored: sanitized, spaces collapsed; an error when empty or too long (never cut).
     *
     * @param string $raw
     * @return string|\WP_Error
     */
    public static function name( string $raw ) {
        $name = trim( (string) preg_replace( '/\s+/u', ' ', sanitize_text_field( $raw ) ) );
        if ( '' === $name ) {
            return new \WP_Error( 'yaymatik_tag_name', __( 'Enter a tag name.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 400 ] );
        }
        if ( mb_strlen( $name ) > self::MAX_NAME ) {
            return new \WP_Error( 'yaymatik_tag_name', __( 'A tag name can have up to 100 characters.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 400 ] );
        }
        return $name;
    }

    /**
     * The key of a name from `name()`.
     *
     * @param string $name
     */
    public static function from( string $name ): string {
        if ( class_exists( \Normalizer::class ) ) {
            $name = (string) \Normalizer::normalize( $name, \Normalizer::FORM_C );
        }
        // remove_accents() misses marks it gets decomposed (NFD) on a site without intl.
        $ascii = (string) preg_replace( '/\p{Mn}+/u', '', remove_accents( mb_strtolower( $name ) ) );
        $slug  = trim( (string) preg_replace( '/[^a-z0-9]+/', '-', $ascii ), '-' );
        $lossy = '' === $slug || strlen( $slug ) > self::MAX_SLUG || preg_match( '/[^\x00-\x7F]/', $ascii );
        if ( ! $lossy ) {
            return $slug;
        }
        // A key that kept only part of the name (letters outside ASCII, or a cut) gets a hash of the name as the key reads it
        // (no case, accents or punctuation), so "Đại lý 日本" and "Dai ly 日本" stay one tag and "日本 VIP" and "中国 VIP" two.
        $hash = substr( hash( 'sha256', trim( (string) preg_replace( '/[^\p{L}\p{N}]+/u', '-', $ascii ), '-' ) ), 0, 8 );
        $slug = rtrim( substr( $slug, 0, self::MAX_SLUG ), '-' );
        return ( '' === $slug ? 'tag' : $slug ) . '-' . $hash;
    }
}
