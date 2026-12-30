<?php
namespace YayMatik\Tests\Unit\Mati;

use PHPUnit\Framework\TestCase;
use YayMatik\Mati\Client;

require_once dirname( __DIR__, 2 ) . '/Support/http-stubs.php';

/** The provider client: one request shape for all three providers, masked messages, a daily cap and plain-words errors. */
final class ClientTest extends TestCase {

    private const KEY = 'test-key-0123456789';

    /** @var array[] [ url, args ] per call. */
    private $calls = [];

    protected function tearDown(): void {
        unset( $GLOBALS['yaymatik_http'], $GLOBALS['yaymatik_test_transients'] );
    }

    /**
     * The provider answers with `$status` and `$body`, or the WP_Error given.
     *
     * @param int|\WP_Error $status
     * @param mixed         $body
     */
    private function answer( $status, $body = null ): void {
        $GLOBALS['yaymatik_http'] = function ( string $url, array $args ) use ( $status, $body ) {
            $this->calls[] = [ $url, $args ];
            if ( $status instanceof \WP_Error ) {
                return $status;
            }
            return [
                'response' => [
                    'code'    => $status,
                    'message' => '',
                ],
                'body'     => is_string( $body ) ? $body : wp_json_encode( $body ),
            ];
        };
    }

    /**
     * @param array $reply
     */
    private function replies( array $reply ): void {
        $this->answer(
            200,
            [
                'choices' => [ [ 'message' => [ 'content' => wp_json_encode( $reply ) ] ] ],
                'usage'   => [
                    'prompt_tokens'     => 1200,
                    'completion_tokens' => 80,
                ],
            ]
        );
    }

    /**
     * @param string $provider
     * @param string $content
     * @return array|\WP_Error
     */
    private function ask( string $provider = 'groq', string $content = 'Why did it fail?' ) {
        return ( new Client( $provider, 'some-model', self::KEY ) )->ask(
            'You explain failed runs.',
            [
                [
                    'role'    => 'user',
                    'content' => $content,
                ],
            ],
            'explain',
            [ 'type' => 'object' ]
        );
    }

    private function sent(): array {
        return json_decode( $this->calls[0][1]['body'], true );
    }

    public function test_each_provider_gets_the_same_request_at_its_own_endpoint(): void {
        $endpoints = [
            'gemini'     => 'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions',
            'groq'       => 'https://api.groq.com/openai/v1/chat/completions',
            'openrouter' => 'https://openrouter.ai/api/v1/chat/completions',
        ];
        foreach ( $endpoints as $provider => $endpoint ) {
            $this->calls = [];
            $this->replies( [ 'reason' => 'x' ] );
            $this->ask( $provider );

            $this->assertSame( $endpoint, $this->calls[0][0] );
            $this->assertSame( 'Bearer ' . self::KEY, $this->calls[0][1]['headers']['Authorization'] );
            $this->assertSame( 60, $this->calls[0][1]['timeout'] );
            $sent = $this->sent();
            $this->assertSame( 'some-model', $sent['model'] );
            $this->assertSame( [ 'system', 'user' ], array_column( $sent['messages'], 'role' ) );
            $this->assertSame(
                [
                    'type'        => 'json_schema',
                    'json_schema' => [
                        'name'   => 'explain',
                        'schema' => [ 'type' => 'object' ],
                    ],
                ],
                $sent['response_format']
            );
        }
    }

    public function test_the_reply_is_parsed_with_its_tokens(): void {
        $this->replies( [ 'reason' => 'The coupon step had no email.' ] );
        $this->assertSame(
            [
                'reply'  => [ 'reason' => 'The coupon step had no email.' ],
                'tokens' => [ 1200, 80 ],
            ],
            $this->ask()
        );
    }

    public function test_messages_leave_the_site_masked(): void {
        $this->replies( [] );
        $this->ask( 'groq', 'Run for jane.doe@example.com, phone +84 912 345 678, alt 0912345678, tel+84912345678.' );
        $this->assertSame( 'Run for <email>, phone <phone>, alt <phone>, tel<phone>.', $this->sent()['messages'][1]['content'] );
    }

    public function test_masking_keeps_dates_prices_and_ids(): void {
        $text = 'Order 1767052800 on 2026-12-30 10:00:00 for 1,234,567 or 1.234.567.890 VND from 192.168.100.200, (028) 3822 1234.';
        $this->assertSame( 'Order 1767052800 on 2026-12-30 10:00:00 for 1,234,567 or 1.234.567.890 VND from 192.168.100.200, <phone>.', Client::mask( $text ) );
    }

    public function test_the_daily_cap_stops_calls_before_they_are_sent(): void {
        $this->replies( [] );
        $GLOBALS['yaymatik_test_transients'][ 'yaymatik_mati_calls_' . gmdate( 'Ymd' ) ] = 199;

        $this->assertIsArray( $this->ask() );
        $refused = $this->ask();

        $this->assertInstanceOf( \WP_Error::class, $refused );
        $this->assertSame( 'yaymatik_mati_cap', $refused->get_error_code() );
        $this->assertCount( 1, $this->calls );
    }

    public function test_only_answered_calls_count_against_the_cap(): void {
        $this->answer( 401, [] );
        $this->ask();
        $this->replies( [] );
        $this->ask();

        $this->assertSame( 1, $GLOBALS['yaymatik_test_transients'][ 'yaymatik_mati_calls_' . gmdate( 'Ymd' ) ] );
    }

    public function test_an_error_with_no_words_says_only_the_status(): void {
        $this->answer( 502, '<html>Bad gateway</html>' );
        $this->assertSame( 'The AI provider answered 502.', $this->ask()->get_error_message() );
    }

    public function test_a_refused_key_says_which_setting_to_check(): void {
        $this->answer( 401, [ 'error' => [ 'message' => 'Invalid API Key ' . self::KEY ] ] );
        $this->assertStringContainsString( 'YAYMATIK_AI_KEY', $this->ask()->get_error_message() );
    }

    public function test_provider_errors_never_carry_the_key(): void {
        $this->answer( 503, [ [ 'error' => [ 'message' => 'Overloaded for key ' . self::KEY ] ] ] );
        $message = $this->ask()->get_error_message();

        $this->assertStringContainsString( '503', $message );
        $this->assertStringContainsString( 'Overloaded', $message );
        $this->assertStringNotContainsString( self::KEY, $message );
    }

    public function test_an_unreachable_provider_and_a_reply_that_is_not_json_are_errors(): void {
        $this->answer( new \WP_Error( 'http', 'Operation timed out' ) );
        $this->assertSame( 'yaymatik_mati_unreachable', $this->ask()->get_error_code() );

        $this->answer( 200, [ 'choices' => [ [ 'message' => [ 'content' => 'Sure! Here is why…' ] ] ] ] );
        $this->assertSame( 'yaymatik_mati_bad_reply', $this->ask()->get_error_code() );
    }

    public function test_no_client_without_the_constants(): void {
        $this->assertNull( Client::configured() );
    }
}
