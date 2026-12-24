<?php
namespace YayMatik\Tests\Unit\Pro\Workflow\Actions;

use PHPUnit\Framework\TestCase;
use YayMatik\Pro\Workflow\Actions\SendTelegramMessage;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Utils\SecretBox;
use YayMatik\Workflow\Core\Data\Scope;

require_once dirname( __DIR__, 4 ) . '/Support/http-stubs.php';

/** Send Telegram message: sendMessage to the picked chat, the token hidden in run history, Telegram's refusals in plain words. */
final class SendTelegramMessageTest extends TestCase {

    private const TOKEN = '123456:TEST-secret-token-abcdefghijkl';

    /** @var FakeWpdb */
    private $db;

    /** @var array[] [ url, args ] per request. */
    private $sent = [];

    /** @var string The account's token, sealed once as the row keeps it. */
    private $sealed;

    protected function setUp(): void {
        $this->db        = new FakeWpdb();
        $GLOBALS['wpdb'] = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress here.
        $this->sealed    = SecretBox::seal( self::TOKEN );
    }

    protected function tearDown(): void {
        $GLOBALS['wpdb'] = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the bootstrap's empty one.
        unset( $GLOBALS['yaymatik_http'] );
    }

    /**
     * Telegram answers every message with `$answer` and `$status`.
     *
     * @param array $answer
     * @param int   $status
     */
    private function telegram( array $answer, int $status = 200 ): void {
        $GLOBALS['yaymatik_http'] = function ( string $url, array $args ) use ( $answer, $status ) {
            $this->sent[] = [ $url, $args ];
            return [
                'response' => [
                    'code'    => $status,
                    'message' => '',
                ],
                'body'     => wp_json_encode( $answer ),
            ];
        };
    }

    /**
     * The account row AccountStore::find() reads next.
     *
     * @param string|null $secret
     */
    private function account( ?string $secret = null ): void {
        $this->db->results[] = [
            'id'         => '7',
            'app'        => 'telegram',
            'label'      => 'Store alerts bot',
            'secret'     => $secret ?? $this->sealed,
            'meta'       => '{}',
            'created_at' => '2026-12-01 10:00:00',
            'updated_at' => '2026-12-01 10:00:00',
        ];
    }

    private static function config(): array {
        return ( new SendTelegramMessage() )->sanitize(
            [
                'account' => 7,
                'chat'    => [
                    'value' => '-1002231',
                    'label' => 'Acme store team',
                ],
                'message' => 'New order <b>#1042</b>',
            ]
        );
    }

    public function test_the_bot_posts_plain_text_to_the_picked_chat_with_its_token_hidden(): void {
        $this->telegram(
            [
                'ok'     => true,
                'result' => [ 'message_id' => 5 ],
            ]
        );
        $this->account();
        $result = ( new SendTelegramMessage() )->run( new Scope( [] ), self::config() );

        $this->assertSame( 'ok', $result->status() );
        $this->assertSame( 'https://api.telegram.org/bot' . self::TOKEN . '/sendMessage', $this->sent[0][0] );
        $this->assertSame(
            [
                'chat_id' => '-1002231',
                'text'    => 'New order <b>#1042</b>',
            ],
            json_decode( $this->sent[0][1]['body'], true )
        );
        $this->assertStringNotContainsString( 'secret-token', (string) wp_json_encode( $result->detail() ) );
    }

    public function test_a_refusal_with_an_error_status_reads_as_plain_words(): void {
        $this->telegram(
            [
                'ok'          => false,
                'error_code'  => 400,
                'description' => 'Bad Request: chat not found',
            ],
            400
        );
        $this->account();
        $result = ( new SendTelegramMessage() )->run( new Scope( [] ), self::config() );

        $this->assertSame( 'failed', $result->status() );
        $this->assertStringContainsString( 'can’t find this chat', $result->message() );
        $this->assertStringNotContainsString( 'secret-token', (string) wp_json_encode( $result->detail() ) );
    }

    public function test_a_refused_token_is_kept_and_marked(): void {
        $this->telegram(
            [
                'ok'          => false,
                'error_code'  => 401,
                'description' => 'Unauthorized',
            ],
            401
        );
        $this->account();
        $this->account();
        ( new SendTelegramMessage() )->run( new Scope( [] ), self::config() );
        // The key stays, so the next run tries it again; the account only shows "Key needs updating".
        $this->assertSame( [], array_filter( $this->db->calls, fn( array $call ) => 'update' === $call[0] ) );
        $this->assertCount( 1, preg_grep( '/^yaymatik_refused_account_\d+$/', array_keys( $GLOBALS['yaymatik_test_options'] ?? [] ) ) );
    }

    public function test_a_long_message_is_cut_at_telegrams_length_counting_an_emoji_as_two(): void {
        $this->telegram( [ 'ok' => true ] );
        $this->account();
        $config            = self::config();
        $config['message'] = str_repeat( 'a', 4095 ) . "\u{1F600}b";
        ( new SendTelegramMessage() )->run( new Scope( [] ), $config );

        $this->assertSame( str_repeat( 'a', 4095 ), json_decode( $this->sent[0][1]['body'], true )['text'] );
    }

    public function test_a_busy_telegram_is_tried_again(): void {
        $this->telegram(
            [
                'ok'          => false,
                'error_code'  => 429,
                'description' => 'Too Many Requests: retry after 5',
            ],
            429
        );
        $this->account();
        $sent = ( new SendTelegramMessage() )->run( new Scope( [] ), self::config() );

        $this->assertTrue( $sent->retry() );
    }
}
