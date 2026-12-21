<?php
namespace YayMatik\Tests\Unit\Core\Tags;

use PHPUnit\Framework\TestCase;
use YayMatik\Workflow\Core\Tags\TagKey;

/** One key per name up to case, spaces and accents; a hash when the key had to drop characters. */
final class TagKeyTest extends TestCase {

    /**
     * @param string $name
     */
    private static function hash( string $name ): string {
        return substr( hash( 'sha256', trim( (string) preg_replace( '/[^\p{L}\p{N}]+/u', '-', mb_strtolower( $name ) ), '-' ) ), 0, 8 );
    }

    public function test_ascii_names_stay_readable(): void {
        $this->assertSame( 'email-bounced', TagKey::from( 'Email bounced' ) );
        $this->assertSame( 'vip', TagKey::from( 'VIP' ) );
        $this->assertSame( 'vip', TagKey::from( 'vip' ) );
        $this->assertSame( 'vip-2', TagKey::from( 'VIP (2)' ) );
    }

    public function test_vietnamese_with_and_without_accents_is_one_key(): void {
        $nfc = 'Đại lý';
        $nfd = \Normalizer::normalize( $nfc, \Normalizer::FORM_D );
        $this->assertNotSame( $nfc, $nfd );
        foreach ( [ $nfc, $nfd, 'ĐẠI LÝ', 'đại lý', 'Dai ly' ] as $name ) {
            $this->assertSame( 'dai-ly', TagKey::from( $name ), $name );
        }
    }

    public function test_japanese_keeps_the_ascii_part_and_adds_a_hash_stable_across_case(): void {
        $this->assertSame( 'vip-' . self::hash( '日本 VIP' ), TagKey::from( '日本 VIP' ) );
        $this->assertSame( TagKey::from( '日本 VIP' ), TagKey::from( '日本 vip' ) );
        $this->assertNotSame( TagKey::from( '日本 VIP' ), TagKey::from( '中国 VIP' ) );
    }

    public function test_a_hashed_key_ignores_accents_and_punctuation_like_a_plain_one(): void {
        $this->assertSame( TagKey::from( 'Đại lý 日本' ), TagKey::from( 'Dai ly 日本' ) );
        $this->assertSame( TagKey::from( \Normalizer::normalize( 'Đại lý 日本', \Normalizer::FORM_D ) ), TagKey::from( 'Dai ly 日本' ) );
        $this->assertSame( TagKey::from( '日本 VIP!' ), TagKey::from( '日本 VIP' ) );
        $this->assertSame( TagKey::from( 'C++' ), TagKey::from( 'C' ), 'punctuation is not a different tag (T2)' );
    }

    public function test_a_name_with_no_ascii_letters_is_tag_and_a_hash(): void {
        $this->assertSame( 'tag-' . self::hash( '🔥' ), TagKey::from( '🔥' ) );
        $this->assertMatchesRegularExpression( TagKey::PATTERN, TagKey::from( '🔥' ) );
    }

    public function test_a_long_name_is_cut_at_60_with_a_hash(): void {
        $name = str_repeat( 'abcde ', 16 );
        $key  = TagKey::from( trim( $name ) );
        $this->assertSame( substr( str_repeat( 'abcde-', 10 ), 0, 59 ) . '-', substr( $key, 0, 60 ) );
        $this->assertStringEndsWith( '-' . self::hash( trim( $name ) ), $key );
        $this->assertMatchesRegularExpression( TagKey::PATTERN, $key );
    }

    public function test_names_are_sanitized_and_refused_when_empty_or_too_long(): void {
        $this->assertSame( 'Gold VIP', TagKey::name( "  Gold \t  VIP " ) );
        $this->assertSame( str_repeat( 'é', 100 ), TagKey::name( str_repeat( 'é', 100 ) ) );
        $this->assertSame( 'yaymatik_tag_name', TagKey::name( '   ' )->get_error_code() );
        $this->assertSame( 'A tag name can have up to 100 characters.', TagKey::name( str_repeat( 'é', 101 ) )->get_error_message() );
    }
}
