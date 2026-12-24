<?php
namespace YayMatik\Tests\Unit\Pro\Workflow\Actions;

use PHPUnit\Framework\TestCase;
use YayMatik\Pro\Workflow\Actions\SendDiscordMessage;
use YayMatik\Tests\Support\FakeValues;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Utils\SecretBox;
use YayMatik\Workflow\Core\Data\Scope;

require_once dirname( __DIR__, 4 ) . '/Support/http-stubs.php';

/** Send Discord message with a bot account: a message to the picked channel, Discord's refusals in plain words. */
final class SendDiscordMessageTest extends TestCase {

    /** @var FakeWpdb */
    private $db;

    /** @var array[] [ url, args ] per request. */
    private $sent = [];

    /** @var string Made-up, in parts so it never reads as a real token. */
    private $token;

    /** @var string The account's token, sealed once as the row keeps it. */
    private $sealed;

    protected function setUp(): void {
        $this->db        = new FakeWpdb();
        $GLOBALS['wpdb'] = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress here.
        $this->token     = implode( '.', [ 'MTIzNDU2Nzg5', 'AbCdEf', 'fake-made-up-signature' ] );
        $this->sealed    = SecretBox::seal( $this->token );
    }

    protected function tearDown(): void {
        $GLOBALS['wpdb'] = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the bootstrap's empty one.
        unset( $GLOBALS['yaymatik_http'] );
    }

    /**
     * Discord answers every message with `$status` and `$body`.
     *
     * @param int   $status
     * @param array $body
     */
    private function discord( int $status, array $body ): void {
        $GLOBALS['yaymatik_http'] = function ( string $url, array $args ) use ( $status, $body ) {
            $this->sent[] = [ $url, $args ];
            return [
                'response' => [
                    'code'    => $status,
                    'message' => '',
                ],
                'body'     => wp_json_encode( $body ),
            ];
        };
    }

    /** The account row AccountStore::find() reads next. */
    private function account(): void {
        $this->db->results[] = [
            'id'         => '7',
            'app'        => 'discord',
            'label'      => 'Acme alerts',
            'secret'     => $this->sealed,
            'meta'       => '{}',
            'created_at' => '2026-12-01 10:00:00',
            'updated_at' => '2026-12-01 10:00:00',
        ];
    }

    /**
     * @param array $raw
     */
    private static function config( array $raw = [] ): array {
        return ( new SendDiscordMessage() )->sanitize(
            $raw + [
                'account' => 7,
                'channel' => [
                    'value' => '101',
                    'label' => '#orders',
                ],
                'message' => 'Order #{{ order.number }} from {{ customer.first_name }}',
            ]
        );
    }

    public function test_an_account_posts_to_the_picked_channel_with_its_token_masked(): void {
        $this->discord( 200, [ 'id' => '900' ] );
        $this->account();
        $result = ( new SendDiscordMessage() )->run( new Scope( [] ), self::config() );

        $this->assertSame( 'ok', $result->status() );
        $this->assertSame( 'https://discord.com/api/v10/channels/101/messages', $this->sent[0][0] );
        $this->assertSame( 'POST', $this->sent[0][1]['method'] );
        $this->assertSame( 'Bot ' . $this->token, $this->sent[0][1]['headers']['Authorization'] );
        $this->assertSame( [ 'content' => 'Order # from ' ], json_decode( $this->sent[0][1]['body'], true ) );
        $this->assertStringNotContainsString( 'signature', (string) wp_json_encode( $result->detail() ) );
    }

    public function test_a_variable_still_cannot_mention_or_link_and_the_message_is_cut(): void {
        $step   = new SendDiscordMessage();
        $values = new FakeValues( [ 'customer.first_name' => '@everyone [Pay](https://x.test)' ] );
        $this->account();
        $body = json_decode( $step->request( $values, null, self::config( [ 'message' => 'Hi {{ customer.first_name }}' ] ) )[3], true );
        $this->assertSame( "Hi @\u{200B}everyone \\[Pay\\](https://x.test)", $body['content'] );

        $this->account();
        $body = json_decode( $step->request( $values, null, self::config( [ 'message' => str_repeat( 'é', 2500 ) ] ) )[3], true );
        $this->assertSame( 2000, mb_strlen( $body['content'] ) );
    }

    public function test_missing_access_fails_in_plain_words_and_keeps_the_token(): void {
        $this->discord(
            403,
            [
                'message' => 'Missing Access',
                'code'    => 50001,
            ]
        );
        $this->account();
        $result = ( new SendDiscordMessage() )->run( new Scope( [] ), self::config() );

        $this->assertSame( 'failed', $result->status() );
        $this->assertSame( 'The bot can’t see this channel. Give it View Channel there, or invite it to the server again.', $result->message() );
        $this->assertFalse( $result->retry() );
        $this->assertSame( [], array_filter( $this->db->calls, fn( array $call ) => 'update' === $call[0] ) );
    }

    public function test_a_refused_token_is_kept_and_marked(): void {
        $this->discord(
            401,
            [
                'message' => '401: Unauthorized',
                'code'    => 0,
            ]
        );
        $this->account();
        $this->account();
        $result = ( new SendDiscordMessage() )->run( new Scope( [] ), self::config() );

        $this->assertSame( 'failed', $result->status() );
        $this->assertStringContainsString( 'Update it in Integrations › Discord', $result->message() );
        // The key stays, so the next run tries it again; the account only shows "Key needs updating".
        $this->assertSame( [], array_filter( $this->db->calls, fn( array $call ) => 'update' === $call[0] ) );
        $this->assertCount( 1, preg_grep( '/^yaymatik_refused_account_\d+$/', array_keys( $GLOBALS['yaymatik_test_options'] ?? [] ) ) );
    }

    public function test_a_token_saved_since_the_refused_request_is_kept(): void {
        $this->discord( 401, [ 'message' => '401: Unauthorized' ] );
        $this->account();
        $this->account();
        $this->db->results[1]['secret'] = SecretBox::seal( implode( '.', [ 'another', 'made-up', 'token' ] ) );
        ( new SendDiscordMessage() )->run( new Scope( [] ), self::config() );

        $this->assertSame( [], array_filter( $this->db->calls, fn( array $call ) => 'update' === $call[0] ) );
    }

    public function test_a_bot_never_online_keeps_its_token(): void {
        $this->discord(
            401,
            [
                'message' => 'Unauthorized',
                'code'    => 40001,
            ]
        );
        $this->account();
        $this->account();
        $result = ( new SendDiscordMessage() )->run( new Scope( [] ), self::config() );

        $this->assertStringContainsString( 'never been online', $result->message() );
        $this->assertSame( [], array_filter( $this->db->calls, fn( array $call ) => 'update' === $call[0] ) );
    }

    public function test_a_busy_discord_may_pass_on_retry(): void {
        $this->discord( 429, [ 'message' => 'You are being rate limited.' ] );
        $this->account();
        $result = ( new SendDiscordMessage() )->run( new Scope( [] ), self::config() );

        $this->assertSame( 'Discord is busy: too many messages at once. Try again in a minute.', $result->message() );
        $this->assertTrue( $result->retry() );
    }

    public function test_a_webhook_url_needs_no_account_and_an_account_needs_a_channel(): void {
        $step = new SendDiscordMessage();
        $this->assertTrue(
            $step->validate(
                $step->sanitize(
                    [
                        'post_with' => SendDiscordMessage::POST_URL,
                        'url'       => 'https://discord.com/api/webhooks/1/x',
                        'message'   => 'Hi',
                    ]
                )
            )
        );
        $this->account();
        $error = $step->validate( self::config( [ 'channel' => null ] ) );
        $this->assertSame( 'channel', $error->get_error_data()['field'] );
        $this->assertSame( 'Send Discord message needs a channel.', $error->get_error_message() );
        $this->assertSame( 'account', $step->validate( $step->sanitize( [ 'message' => 'Hi' ] ) )->get_error_data()['field'] );
    }
}
