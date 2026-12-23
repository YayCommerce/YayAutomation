<?php
namespace YayMatik\Tests\Unit\Pro\Workflow\Apps;

use PHPUnit\Framework\TestCase;
use YayMatik\Pro\Workflow\Apps\Discord;

require_once dirname( __DIR__, 4 ) . '/Support/http-stubs.php';

/** Discord by bot token: the check names the bot, channels come from every server it is in, refusals read as plain words. */
final class DiscordTest extends TestCase {

    /** @var array[] [ url, args ] per call. */
    private $calls = [];

    /** @var string Made-up, in parts so it never reads as a real token. */
    private $token;

    protected function setUp(): void {
        $this->token = implode( '.', [ 'MTIzNDU2Nzg5', 'AbCdEf', 'fake-made-up-signature' ] );
    }

    protected function tearDown(): void {
        unset( $GLOBALS['yaymatik_http'] );
    }

    /**
     * Discord answers each call with the next of `$answers`: [ status, body ].
     *
     * @param array[] $answers
     */
    private function answer( array $answers ): void {
        $GLOBALS['yaymatik_http'] = function ( string $url, array $args ) use ( &$answers ) {
            $this->calls[]          = [ $url, $args ];
            list( $status, $body ) = array_shift( $answers );
            return [
                'response' => [
                    'code'    => $status,
                    'message' => '',
                ],
                'body'     => wp_json_encode( $body ),
            ];
        };
    }

    public function test_the_check_names_the_bot_and_sends_the_token_as_bot(): void {
        $this->answer(
            [
                [
                    200,
                    [
                        'id'       => '1',
                        'username' => 'Acme alerts',
                        'bot'      => true,
                    ],
                ],
            ]
        );
        $check = ( new Discord() )->check( $this->token, [] );

        $this->assertTrue( $check['ok'] );
        $this->assertSame( 'Acme alerts', $check['label'] );
        $this->assertSame( 'Connected as Acme alerts.', $check['message'] );
        $this->assertSame( 'https://discord.com/api/v10/users/@me', $this->calls[0][0] );
        $this->assertSame( 'GET', $this->calls[0][1]['method'] );
        $this->assertSame( 'Bot ' . $this->token, $this->calls[0][1]['headers']['Authorization'] );
        $this->assertStringStartsWith( 'DiscordBot (', $this->calls[0][1]['headers']['User-Agent'] );
    }

    public function test_something_that_is_not_a_bot_token_is_refused_without_a_call(): void {
        $this->answer( [] );
        $this->assertFalse( ( new Discord() )->check( 'https://discord.com/api/webhooks/1/abc', [] )['ok'] );
        $this->assertSame( [], $this->calls );
    }

    public function test_a_refused_token_reads_as_plain_words(): void {
        $this->answer(
            [
                [
                    401,
                    [
                        'message' => '401: Unauthorized',
                        'code'    => 0,
                    ],
                ],
            ]
        );
        $check = ( new Discord() )->check( $this->token, [] );
        $this->assertFalse( $check['ok'] );
        $this->assertSame( 'Discord rejected the bot token. Update it in Integrations › Discord.', $check['message'] );
    }

    public function test_channels_are_the_text_ones_of_every_server_with_the_server_as_hint(): void {
        $this->answer(
            [
                [
                    200,
                    [
                        [
                            'id'   => '20',
                            'name' => 'Warehouse',
                        ],
                        [
                            'id'   => '10',
                            'name' => 'Acme store',
                        ],
                    ],
                ],
                [
                    200,
                    [
                        [
                            'id'       => '102',
                            'name'     => 'sales',
                            'type'     => 0,
                            'position' => 2,
                        ],
                        [
                            'id'       => '100',
                            'name'     => 'General',
                            'type'     => 4,
                            'position' => 0,
                        ],
                        [
                            'id'       => '101',
                            'name'     => 'orders',
                            'type'     => 0,
                            'position' => 1,
                        ],
                        [
                            'id'       => '103',
                            'name'     => 'voice',
                            'type'     => 2,
                            'position' => 3,
                        ],
                        [
                            'id'       => '104',
                            'name'     => 'news',
                            'type'     => 5,
                            'position' => 4,
                        ],
                    ],
                ],
                [
                    200,
                    [
                        [
                            'id'       => '201',
                            'name'     => 'orders',
                            'type'     => 0,
                            'position' => 0,
                        ],
                    ],
                ],
            ]
        );
        $this->assertSame(
            [
                [
                    'value' => '101',
                    'label' => '#orders',
                    'hint'  => 'Acme store',
                ],
                [
                    'value' => '102',
                    'label' => '#sales',
                    'hint'  => 'Acme store',
                ],
                [
                    'value' => '104',
                    'label' => '#news',
                    'hint'  => 'Acme store',
                ],
                [
                    'value' => '201',
                    'label' => '#orders',
                    'hint'  => 'Warehouse',
                ],
            ],
            ( new Discord() )->remote_list( 'channels', $this->token, [] )
        );
        $this->assertSame( 'https://discord.com/api/v10/users/@me/guilds?limit=200', $this->calls[0][0] );
        $this->assertSame( 'https://discord.com/api/v10/guilds/10/channels', $this->calls[1][0] );
    }

    public function test_a_refused_list_says_why_with_its_status(): void {
        $this->answer(
            [
                [
                    401,
                    [
                        'message' => '401: Unauthorized',
                        'code'    => 0,
                    ],
                ],
            ]
        );
        $error = ( new Discord() )->remote_list( 'channels', $this->token, [] );
        $this->assertInstanceOf( \WP_Error::class, $error );
        $this->assertSame( 400, $error->get_error_data()['status'] );
        $this->assertStringContainsString( 'Update it', $error->get_error_message() );
    }

    public function test_channels_follow_their_category_and_a_refused_server_is_left_out(): void {
        $this->answer(
            [
                [
                    200,
                    [
                        [
                            'id'   => '10',
                            'name' => 'Acme store',
                        ],
                        [
                            'id'   => '20',
                            'name' => 'Gone',
                        ],
                    ],
                ],
                [
                    200,
                    [
                        [
                            'id'       => 'cat-b',
                            'name'     => 'B',
                            'type'     => 4,
                            'position' => 1,
                        ],
                        [
                            'id'       => 'cat-a',
                            'name'     => 'A',
                            'type'     => 4,
                            'position' => 0,
                        ],
                        [
                            'id'        => 'b1',
                            'name'      => 'b1',
                            'type'      => 0,
                            'position'  => 0,
                            'parent_id' => 'cat-b',
                        ],
                        [
                            'id'        => 'a2',
                            'name'      => 'a2',
                            'type'      => 0,
                            'position'  => 1,
                            'parent_id' => 'cat-a',
                        ],
                        [
                            'id'        => 'a1',
                            'name'      => 'a1',
                            'type'      => 0,
                            'position'  => 0,
                            'parent_id' => 'cat-a',
                        ],
                        [
                            'id'       => 'top',
                            'name'     => 'top',
                            'type'     => 0,
                            'position' => 5,
                        ],
                    ],
                ],
                [
                    403,
                    [
                        'message' => 'Missing Access',
                        'code'    => 50001,
                    ],
                ],
            ]
        );
        $list = ( new Discord() )->remote_list( 'channels', $this->token, [] );
        $this->assertSame( [ 'top', 'a1', 'a2', 'b1' ], array_column( $list, 'value' ) );
    }

    public function test_an_unknown_list_is_refused(): void {
        $this->assertInstanceOf( \WP_Error::class, ( new Discord() )->remote_list( 'people', $this->token, [] ) );
    }

    public function test_errors_read_as_plain_words(): void {
        $this->assertSame( 'The bot can’t see this channel. Give it View Channel there, or invite it to the server again.', Discord::error_message( 403, 50001, 'Missing Access' ) );
        $this->assertSame( 'The bot can’t post in this channel. Give it Send Messages there.', Discord::error_message( 403, 50013, 'Missing Permissions' ) );
        $this->assertSame( 'Discord can’t find this channel: it was deleted. Click Refresh and choose another.', Discord::error_message( 404, 10003, 'Unknown Channel' ) );
        $this->assertSame( 'Discord is busy: too many messages at once. Try again in a minute.', Discord::error_message( 429, 0, 'You are being rate limited.' ) );
        $this->assertSame( 'Discord answered 503. Try again later.', Discord::error_message( 503, 0, '' ) );
        $this->assertSame( 'Discord refused it: Cannot send an empty message', Discord::error_message( 400, 50006, 'Cannot send an empty message' ) );
        $this->assertSame( 'Discord answered 400 with no reason.', Discord::error_message( 400, 0, '' ) );
        $this->assertStringContainsString( 'never been online', Discord::error_message( 401, 40001, 'Unauthorized' ) );
    }
}
