<?php
namespace YayMatik\Tests\Unit\Pro\Workflow\Actions;

use PHPUnit\Framework\TestCase;
use YayMatik\Pro\Workflow\Actions\SendChatMessage;
use YayMatik\Pro\Workflow\Actions\SendDiscordMessage;
use YayMatik\Pro\Workflow\Actions\SendGoogleChatMessage;
use YayMatik\Pro\Workflow\Actions\SendSlackMessage;
use YayMatik\Tests\Support\FakeValues;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Definition\GraphSchema;

require_once dirname( __DIR__, 4 ) . '/Support/http-stubs.php';

/** Slack, Discord and Google Chat messages: one sender, each app's body, the webhook URL sealed and hidden. */
final class SendChatMessageTest extends TestCase {

    private const URL = 'https://hooks.slack.com/services/T000/B000/XXsecretXk2';

    protected function tearDown(): void {
        unset( $GLOBALS['yaymatik_http'] );
    }

    /**
     * @param SendChatMessage $step
     * @param string          $message
     * @param array           $values
     */
    private static function body( SendChatMessage $step, string $message, array $values = [] ): array {
        $request = $step->request(
            new FakeValues( $values ),
            null,
            $step->sanitize(
                [
                    'post_with' => SendSlackMessage::POST_URL,
                    'url'       => self::URL,
                    'message'   => $message,
                ]
            )
        );
        return json_decode( $request[3], true );
    }

    public function test_each_app_shapes_its_own_body(): void {
        $this->assertSame( [ 'text' => 'New order #1042' ], self::body( new SendSlackMessage(), 'New order #{{ order.number }}', [ 'order.number' => '1042' ] ) );
        $this->assertSame( [ 'content' => 'New order #1042' ], self::body( new SendDiscordMessage(), 'New order #{{ order.number }}', [ 'order.number' => '1042' ] ) );
        $this->assertSame( [ 'text' => 'New order #1042' ], self::body( new SendGoogleChatMessage(), 'New order #{{ order.number }}', [ 'order.number' => '1042' ] ) );

        $step    = new SendSlackMessage();
        $request = $step->request(
            new FakeValues( [] ),
            null,
            $step->sanitize(
                [
                    'post_with' => SendSlackMessage::POST_URL,
                    'url'       => self::URL,
                    'message'   => 'Hi',
                ]
            )
        );
        $this->assertSame( [ 'POST', self::URL, [ 'Content-Type' => 'application/json' ], '{"text":"Hi"}', [], true ], $request );
    }

    public function test_a_variable_cannot_mention_anyone_but_typed_text_can(): void {
        $name = [ 'customer.first_name' => '<!channel> & @everyone <@123> <users/all>' ];
        $this->assertSame( '<!here> &lt;!channel&gt; &amp; @everyone &lt;@123&gt; &lt;users/all&gt;', self::body( new SendSlackMessage(), '<!here> {{ customer.first_name }}', $name )['text'] );
        $this->assertSame( "@here <!channel> & @\u{200B}everyone <\u{200B}@123> <users/all>", self::body( new SendDiscordMessage(), '@here {{ customer.first_name }}', $name )['content'] );
        $this->assertSame( "<users/all> <\u{200B}!channel> & @everyone <\u{200B}@123> <\u{200B}users/all>", self::body( new SendGoogleChatMessage(), '<users/all> {{ customer.first_name }}', $name )['text'] );
    }

    public function test_a_variable_cannot_make_a_discord_link(): void {
        $this->assertSame( '\\[Pay\\](https://x.test)', self::body( new SendDiscordMessage(), '{{ order.note }}', [ 'order.note' => '[Pay](https://x.test)' ] )['content'] );
    }

    public function test_the_url_keeps_its_percent_encoding(): void {
        $url = 'https://chat.googleapis.com/v1/spaces/AAA/messages?key=k&token=abc%3D';
        $this->assertSame( $url, ( new SendGoogleChatMessage() )->sanitize( [ 'url' => $url ] )['url'] );
    }

    public function test_discord_gets_at_most_2000_characters(): void {
        $this->assertSame( 2000, mb_strlen( self::body( new SendDiscordMessage(), str_repeat( 'é', 2500 ) )['content'] ) );
    }

    public function test_it_needs_a_whole_url_and_a_message(): void {
        $step = new SendDiscordMessage();
        $this->assertTrue(
            $step->validate(
                $step->sanitize(
                    [
                        'post_with' => SendDiscordMessage::POST_URL,
                        'url'       => self::URL,
                        'message'   => 'Hi',
                    ]
                )
            )
        );
        $this->assertSame(
            'url',
            $step->validate(
                $step->sanitize(
                    [
                        'post_with' => SendDiscordMessage::POST_URL,
                        'message'   => 'Hi',
                    ]
                )
            )->get_error_data()['field']
        );
        $this->assertSame(
            'url',
            $step->validate(
                $step->sanitize(
                    [
                        'post_with' => SendDiscordMessage::POST_URL,
                        'url'       => 'discord.com/api/webhooks/1',
                        'message'   => 'Hi',
                    ]
                )
            )->get_error_data()['field']
        );
        $this->assertSame(
            'url',
            $step->validate(
                $step->sanitize(
                    [
                        'post_with' => SendDiscordMessage::POST_URL,
                        'url'       => self::URL . '{{ order.number }}',
                        'message'   => 'Hi',
                    ]
                )
            )->get_error_data()['field']
        );
        $this->assertSame(
            'message',
            $step->validate(
                $step->sanitize(
                    [
                        'post_with' => SendDiscordMessage::POST_URL,
                        'url'       => self::URL,
                    ]
                )
            )->get_error_data()['field']
        );
    }

    public function test_an_empty_message_once_filled_is_not_sent(): void {
        $step = new SendGoogleChatMessage();
        $this->assertIsString(
            $step->request(
                new FakeValues( [] ),
                null,
                $step->sanitize(
                    [
                        'url'     => self::URL,
                        'message' => '{{ order.number }}',
                    ]
                )
            )
        );
    }

    public function test_the_url_is_sealed_in_storage_and_hidden_in_run_history(): void {
        $graph  = [
            'nodes' => [
                [
                    'id'   => 'a',
                    'data' => [
                        'block'  => SendSlackMessage::ID,
                        'config' => [
                            'url'     => self::URL,
                            'message' => 'Hi',
                        ],
                    ],
                ],
            ],
            'edges' => [],
        ];
        $sealed = GraphSchema::sealed( $graph );
        $this->assertStringNotContainsString( 'XXsecret', (string) wp_json_encode( $sealed ) );
        $this->assertSame( self::URL, ( new SendSlackMessage() )->sanitize( $sealed['nodes'][0]['data']['config'] )['url'] );

        $GLOBALS['yaymatik_http'] = fn() => [
            'response' => [
                'code'    => 200,
                'message' => 'OK',
            ],
            'body'     => 'ok',
        ];
        $step                     = new SendSlackMessage();
        $result                   = $step->run(
            new Scope( [], null, [] ),
            $step->sanitize(
                [
                    'post_with' => SendSlackMessage::POST_URL,
                    'url'       => self::URL,
                    'message'   => 'Hi',
                ]
            )
        );
        $this->assertStringNotContainsString( 'XXsecret', (string) wp_json_encode( $result->detail() ) );
        $this->assertStringContainsString( 'POST hooks.slack.com/•••• tXk2', $result->detail()['line'] );
    }
}
