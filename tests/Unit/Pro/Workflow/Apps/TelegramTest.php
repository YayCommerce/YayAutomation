<?php
namespace YayMatik\Tests\Unit\Pro\Workflow\Apps;

use PHPUnit\Framework\TestCase;
use YayMatik\Pro\Workflow\Apps\Telegram;

require_once dirname( __DIR__, 4 ) . '/Support/http-stubs.php';

/** Telegram by bot token: the check names the bot, chats are kept as found, a webhook set on the bot says so. */
final class TelegramTest extends TestCase {

    private const TOKEN = '123456:TEST-token-abcdefghijklmnopqrstuv';

    /** @var array[] [ url, args ] per call. */
    private $calls = [];

    protected function tearDown(): void {
        unset( $GLOBALS['yaymatik_http'], $GLOBALS['yaymatik_test_options'] );
    }

    /**
     * Telegram answers each call with the next of `$answers`: [ status, body ].
     *
     * @param array[] $answers
     */
    private function answer( array $answers ): void {
        $GLOBALS['yaymatik_http'] = function ( string $url, array $args ) use ( &$answers ) {
            $this->calls[]           = [ $url, $args ];
            list( $status, $answer ) = array_shift( $answers );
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
     * @param array[] $updates
     */
    private static function updates( array $updates ): array {
        return [
            200,
            [
                'ok'     => true,
                'result' => $updates,
            ],
        ];
    }

    private static function chats(): array {
        return ( new Telegram() )->remote_list( 'chats', self::TOKEN, [] );
    }

    public function test_the_check_names_the_bot(): void {
        $this->answer(
            [
                [
                    200,
                    [
                        'ok'     => true,
                        'result' => [ 'username' => 'acme_store_bot' ],
                    ],
                ],
            ]
        );
        $check = ( new Telegram() )->check( self::TOKEN, [] );

        $this->assertTrue( $check['ok'] );
        $this->assertSame( '@acme_store_bot', $check['label'] );
        $this->assertSame( 'https://api.telegram.org/bot' . self::TOKEN . '/getMe', $this->calls[0][0] );
    }

    public function test_a_token_that_is_not_a_bot_token_is_refused_without_a_call(): void {
        $this->answer( [] );
        $this->assertFalse( ( new Telegram() )->check( 'xoxb-not-telegram', [] )['ok'] );
        $this->assertSame( [], $this->calls );
    }

    public function test_a_refused_token_reads_as_plain_words(): void {
        $this->answer(
            [
                [
                    401,
                    [
                        'ok'          => false,
                        'error_code'  => 401,
                        'description' => 'Unauthorized',
                    ],
                ],
            ]
        );
        $check = ( new Telegram() )->check( self::TOKEN, [] );
        $this->assertFalse( $check['ok'] );
        $this->assertStringContainsString( 'Re-enter it in Integrations › Telegram', $check['message'] );
    }

    public function test_chats_from_updates_are_listed_by_name_with_their_kind(): void {
        $this->answer(
            [
                self::updates(
                    [
                        [
                            'update_id' => 10,
                            'message'   => [
                                'chat' => [
                                    'id'         => 5512093,
                                    'type'       => 'private',
                                    'first_name' => 'Anna',
                                    'last_name'  => 'Lee',
                                ],
                            ],
                        ],
                        [
                            'update_id'      => 11,
                            'my_chat_member' => [
                                'chat'            => [
                                    'id'    => -1002231,
                                    'type'  => 'supergroup',
                                    'title' => 'Acme store team',
                                ],
                                'new_chat_member' => [ 'status' => 'member' ],
                            ],
                        ],
                    ]
                ),
            ]
        );

        $this->assertSame(
            [
                [
                    'value' => '-1002231',
                    'label' => 'Acme store team',
                    'hint'  => 'group',
                ],
                [
                    'value' => '5512093',
                    'label' => 'Anna Lee',
                    'hint'  => 'private',
                ],
            ],
            self::chats()
        );
        $this->assertArrayNotHasKey( 'offset', $this->calls[0][1]['body'] );
    }

    public function test_chats_are_kept_between_reads(): void {
        $this->answer(
            [
                self::updates(
                    [
                        [
                            'update_id' => 41,
                            'message'   => [
                                'chat' => [
                                    'id'    => -1009917,
                                    'type'  => 'group',
                                    'title' => 'Warehouse',
                                ],
                            ],
                        ],
                    ]
                ),
                self::updates( [] ),
            ]
        );
        self::chats();
        $again = self::chats();

        $this->assertSame( [ 'Warehouse' ], array_column( $again, 'label' ) );
    }

    public function test_a_chat_that_removed_the_bot_is_dropped(): void {
        $chat = [
            'id'    => -1009917,
            'type'  => 'group',
            'title' => 'Warehouse',
        ];
        $this->answer(
            [
                self::updates(
                    [
                        [
                            'update_id' => 1,
                            'message'   => [ 'chat' => $chat ],
                        ],
                        [
                            'update_id'      => 2,
                            'my_chat_member' => [
                                'chat'            => $chat,
                                'new_chat_member' => [ 'status' => 'kicked' ],
                            ],
                        ],
                    ]
                ),
            ]
        );
        $this->assertSame( [], self::chats() );
    }

    public function test_a_group_whose_service_message_says_the_bot_left_is_dropped(): void {
        $chat = [
            'id'    => -1009917,
            'type'  => 'group',
            'title' => 'Warehouse',
        ];
        $this->answer(
            [
                self::updates(
                    [
                        [
                            'update_id' => 1,
                            'message'   => [ 'chat' => $chat ],
                        ],
                        [
                            'update_id' => 2,
                            'message'   => [
                                'chat'             => $chat,
                                'left_chat_member' => [ 'id' => 123456 ],
                            ],
                        ],
                    ]
                ),
            ]
        );
        $this->assertSame( [], self::chats() );
    }

    public function test_another_app_polling_the_bot_is_not_called_a_webhook(): void {
        $this->assertStringContainsString( 'Another app is reading', Telegram::error_message( 409, 'Conflict: terminated by other getUpdates request; make sure that only one bot instance is running' ) );
    }

    public function test_a_bot_with_a_webhook_set_says_so(): void {
        $this->answer(
            [
                [
                    409,
                    [
                        'ok'          => false,
                        'error_code'  => 409,
                        'description' => 'Conflict: can\'t use getUpdates method while webhook is active; use deleteWebhook to delete the webhook first',
                    ],
                ],
            ]
        );
        $error = ( new Telegram() )->remote_list( 'chats', self::TOKEN, [] );

        $this->assertInstanceOf( \WP_Error::class, $error );
        $this->assertStringContainsString( 'This bot has a webhook set', $error->get_error_message() );
        $this->assertSame( 409, $error->get_error_data()['status'] );
    }

    public function test_errors_read_as_plain_words(): void {
        $this->assertStringContainsString( 'can’t find this chat', Telegram::error_message( 400, 'Bad Request: chat not found' ) );
        $this->assertSame( 'This person blocked the bot.', Telegram::error_message( 403, 'Forbidden: bot was blocked by the user' ) );
        $this->assertSame( 'Telegram refused it: Bad Request: message text is empty', Telegram::error_message( 400, 'Bad Request: message text is empty' ) );
    }
}
