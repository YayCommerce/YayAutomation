<?php
namespace YayMatik\Tests\Unit\Pro\Workflow\Apps;

use PHPUnit\Framework\TestCase;
use YayMatik\Pro\Workflow\Apps\Slack;

require_once dirname( __DIR__, 4 ) . '/Support/http-stubs.php';

/** Slack by bot token: the check names the workspace, lists read every page, errors read as plain words. */
final class SlackTest extends TestCase {

    /** @var array[] [ url, args ] per call. */
    private $calls = [];

    protected function tearDown(): void {
        unset( $GLOBALS['yaymatik_http'] );
    }

    /**
     * Slack answers each call with the next of `$answers`.
     *
     * @param array[] $answers
     */
    private function answer( array $answers ): void {
        $GLOBALS['yaymatik_http'] = function ( string $url, array $args ) use ( &$answers ) {
            $this->calls[] = [ $url, $args ];
            return [
                'response' => [
                    'code'    => 200,
                    'message' => 'OK',
                ],
                'body'     => wp_json_encode( array_shift( $answers ) ),
            ];
        };
    }

    public function test_the_check_names_the_workspace_and_sends_the_token_as_bearer(): void {
        $this->answer(
            [
                [
                    'ok'   => true,
                    'team' => 'Acme',
                    'user' => 'yaymatik',
                ],
            ]
        );
        $check = ( new Slack() )->check( 'xoxb-test-1', [] );

        $this->assertTrue( $check['ok'] );
        $this->assertSame( 'Acme', $check['label'] );
        $this->assertSame( 'Connected to Acme as @yaymatik.', $check['message'] );
        $this->assertSame( 'https://slack.com/api/auth.test', $this->calls[0][0] );
        $this->assertSame( 'Bearer xoxb-test-1', $this->calls[0][1]['headers']['Authorization'] );
    }

    public function test_a_token_that_is_not_a_bot_token_is_refused_without_a_call(): void {
        $this->answer( [] );
        $this->assertFalse( ( new Slack() )->check( 'xoxp-user', [] )['ok'] );
        $this->assertSame( [], $this->calls );
    }

    public function test_a_refused_token_reads_as_plain_words(): void {
        $this->answer(
            [
                [
                    'ok'    => false,
                    'error' => 'invalid_auth',
                ],
            ]
        );
        $check = ( new Slack() )->check( 'xoxb-test-1', [] );
        $this->assertFalse( $check['ok'] );
        $this->assertStringContainsString( 'Re-enter it in Integrations › Slack', $check['message'] );
    }

    public function test_channels_come_from_every_page_and_private_ones_say_so(): void {
        $this->answer(
            [
                [
                    'ok'                => true,
                    'channels'          => [
                        [
                            'id'   => 'C1',
                            'name' => 'orders',
                        ],
                    ],
                    'response_metadata' => [ 'next_cursor' => 'next' ],
                ],
                [
                    'ok'                => true,
                    'channels'          => [
                        [
                            'id'         => 'G2',
                            'name'       => 'vip',
                            'is_private' => true,
                        ],
                    ],
                    'response_metadata' => [ 'next_cursor' => '' ],
                ],
            ]
        );
        $this->assertSame(
            [
                [
                    'value' => 'C1',
                    'label' => '#orders',
                    'hint'  => '',
                ],
                [
                    'value' => 'G2',
                    'label' => '#vip',
                    'hint'  => 'private',
                ],
            ],
            ( new Slack() )->remote_list( 'channels', 'xoxb-test-1', [] )
        );
        $this->assertSame( 'next', $this->calls[1][1]['body']['cursor'] );
    }

    public function test_people_leave_out_bots_slackbot_and_who_left(): void {
        $this->answer(
            [
                [
                    'ok'      => true,
                    'members' => [
                        [
                            'id'        => 'U1',
                            'name'      => 'anna',
                            'real_name' => 'Anna Lee',
                        ],
                        [
                            'id'     => 'U2',
                            'name'   => 'bot',
                            'is_bot' => true,
                        ],
                        [
                            'id'      => 'U3',
                            'name'    => 'gone',
                            'deleted' => true,
                        ],
                        [
                            'id'   => 'USLACKBOT',
                            'name' => 'slackbot',
                        ],
                    ],
                ],
            ]
        );
        $this->assertSame(
            [
                [
                    'value' => 'U1',
                    'label' => 'Anna Lee',
                    'hint'  => '@anna',
                ],
            ],
            ( new Slack() )->remote_list( 'people', 'xoxb-test-1', [] )
        );
    }

    public function test_a_list_error_is_a_wp_error_the_field_shows(): void {
        $this->answer(
            [
                [
                    'ok'    => false,
                    'error' => 'missing_scope',
                ],
            ]
        );
        $error = ( new Slack() )->remote_list( 'channels', 'xoxb-test-1', [] );
        $this->assertInstanceOf( \WP_Error::class, $error );
        $this->assertSame( 400, $error->get_error_data()['status'] );
        $this->assertStringContainsString( 'missing a permission', $error->get_error_message() );
    }

    public function test_the_create_link_carries_the_manifest(): void {
        $link = ( new Slack() )->setup()[0]['link']['url'];
        parse_str( (string) wp_parse_url( $link, PHP_URL_QUERY ), $query );
        $manifest = json_decode( $query['manifest_json'], true );

        $this->assertStringStartsWith( 'https://api.slack.com/apps?new_app=1&', $link );
        $this->assertContains( 'chat:write', $manifest['oauth_config']['scopes']['bot'] );
        $this->assertSame( Slack::manifest(), ( new Slack() )->setup()[0]['copy']['text'] );
    }
}
