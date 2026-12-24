<?php
namespace YayMatik\Tests\Unit\Pro\Workflow\Actions;

use PHPUnit\Framework\TestCase;
use YayMatik\Pro\Workflow\Actions\SendSlackMessage;
use YayMatik\Tests\Support\FakeOrder;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Utils\SecretBox;
use YayMatik\Workflow\Core\Data\Ref;
use YayMatik\Workflow\Core\Data\RefResolver;
use YayMatik\Workflow\Core\Data\Scope;

require_once dirname( __DIR__, 4 ) . '/Support/http-stubs.php';
require_once dirname( __DIR__, 4 ) . '/Support/woocommerce-stubs.php';
require_once dirname( __DIR__, 4 ) . '/Support/fake-wc.php';

/** Send Slack message with an account: chat.postMessage to a channel or person, one thread per order, Slack's errors in plain words. */
final class SendSlackMessageTest extends TestCase {

    /** @var FakeWpdb */
    private $db;

    /** @var array[] [ url, args ] per request. */
    private $sent = [];

    /** @var string The account's token, sealed once as the row keeps it. */
    private $sealed;

    protected function setUp(): void {
        $this->db        = new FakeWpdb();
        $GLOBALS['wpdb'] = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress here.
        $this->sealed    = SecretBox::seal( 'xoxb-test-secret-token' );
    }

    protected function tearDown(): void {
        $GLOBALS['wpdb'] = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the bootstrap's empty one.
        unset( $GLOBALS['yaymatik_http'] );
    }

    /**
     * Slack answers every message with `$answer`.
     *
     * @param array $answer
     */
    private function slack( array $answer ): void {
        $GLOBALS['yaymatik_http'] = function ( string $url, array $args ) use ( $answer ) {
            $this->sent[] = [ $url, $args ];
            return [
                'response' => [
                    'code'    => 200,
                    'message' => 'OK',
                ],
                'body'     => wp_json_encode( $answer ),
            ];
        };
    }

    /** The account row AccountStore::find() reads next. */
    private function account(): void {
        $this->db->results[] = [
            'id'         => '7',
            'app'        => 'slack',
            'label'      => 'Acme workspace',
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
        return ( new SendSlackMessage() )->sanitize(
            $raw + [
                'account' => 7,
                'channel' => [
                    'value' => 'C1',
                    'label' => '#orders',
                ],
                'message' => 'Order #{{ order.number }}',
                'thread'  => true,
            ]
        );
    }

    private static function scope(): Scope {
        $order = new FakeOrder(
            [
                'id'           => 12,
                'order_number' => '1012',
            ]
        );
        return new Scope(
            [ 'trigger' => [ 'order' => new Ref( 'order', 12 ) ] ],
            new RefResolver( [ 'order' => fn() => $order ] )
        );
    }

    public function test_an_account_posts_to_the_picked_channel_with_its_token_masked(): void {
        $this->slack(
            [
                'ok'      => true,
                'channel' => 'C1',
                'ts'      => '1700000000.000100',
            ]
        );
        $this->account();
        $result = ( new SendSlackMessage() )->run( new Scope( [] ), self::config( [ 'thread' => false ] ) );

        $this->assertSame( 'ok', $result->status() );
        $this->assertSame( 'https://slack.com/api/chat.postMessage', $this->sent[0][0] );
        $this->assertSame( 'Bearer xoxb-test-secret-token', $this->sent[0][1]['headers']['Authorization'] );
        $this->assertSame(
            [
                'channel' => 'C1',
                'text'    => 'Order #',
            ],
            json_decode( $this->sent[0][1]['body'], true )
        );
        $this->assertStringNotContainsString( 'secret-token', (string) wp_json_encode( $result->detail() ) );
    }

    public function test_a_person_gets_a_direct_message(): void {
        $this->slack( [ 'ok' => true ] );
        $this->account();
        ( new SendSlackMessage() )->run(
            new Scope( [] ),
            self::config(
                [
                    'send_to' => 'person',
                    'person'  => [
                        'value' => 'U9',
                        'label' => 'Anna Lee',
                    ],
                ]
            )
        );
        $this->assertSame( 'U9', json_decode( $this->sent[0][1]['body'], true )['channel'] );
    }

    public function test_the_first_message_about_an_order_is_remembered_and_later_ones_reply_under_it(): void {
        $this->slack(
            [
                'ok'      => true,
                'channel' => 'C1',
                'ts'      => '1700000000.000100',
            ]
        );
        $this->db->results[] = null;
        $this->account();
        ( new SendSlackMessage() )->run( self::scope(), self::config() );

        $insert = array_values( array_filter( $this->db->calls, fn( array $call ) => 'insert' === $call[0] ) );
        $this->assertSame( 'wp_yaymatik_slack_threads', $insert[0][1] );
        $this->assertSame(
            [ 7, 'C1', 12, 'C1', '1700000000.000100' ],
            [ $insert[0][2]['account_id'], $insert[0][2]['target'], $insert[0][2]['order_id'], $insert[0][2]['channel'], $insert[0][2]['ts'] ]
        );
        $this->assertArrayNotHasKey( 'thread_ts', json_decode( $this->sent[0][1]['body'], true ) );

        $this->db->calls     = [];
        $this->db->results[] = [
            'channel' => 'C1',
            'ts'      => '1700000000.000100',
        ];
        $this->account();
        ( new SendSlackMessage() )->run( self::scope(), self::config() );

        $this->assertSame( '1700000000.000100', json_decode( $this->sent[1][1]['body'], true )['thread_ts'] );
        $this->assertStringContainsString( 'order_id = 12', $this->db->calls[0][1] );
        $this->assertSame( [], array_filter( $this->db->calls, fn( array $call ) => 'insert' === $call[0] ), 'the thread is kept, not added again' );
    }

    public function test_threads_off_or_no_order_posts_on_its_own(): void {
        $this->slack(
            [
                'ok' => true,
                'ts' => '1',
            ]
        );
        $this->account();
        ( new SendSlackMessage() )->run( new Scope( [] ), self::config() );

        $this->assertSame( [ 'get_row' ], array_column( $this->db->calls, 0 ), 'only the account is read' );
    }

    public function test_not_in_channel_fails_in_plain_words_and_keeps_the_token(): void {
        $this->slack(
            [
                'ok'    => false,
                'error' => 'not_in_channel',
            ]
        );
        $this->account();
        $result = ( new SendSlackMessage() )->run( new Scope( [] ), self::config( [ 'thread' => false ] ) );

        $this->assertSame( 'failed', $result->status() );
        $this->assertSame( 'The app isn’t in this channel. Invite it there with /invite @YayMatik.', $result->message() );
        $this->assertFalse( $result->retry() );
        $this->assertSame( [], array_filter( $this->db->calls, fn( array $call ) => 'update' === $call[0] ) );
    }

    public function test_a_refused_token_is_kept_and_marked(): void {
        $this->slack(
            [
                'ok'    => false,
                'error' => 'invalid_auth',
            ]
        );
        $this->account();
        $this->account();
        $result = ( new SendSlackMessage() )->run( new Scope( [] ), self::config( [ 'thread' => false ] ) );

        $this->assertSame( 'failed', $result->status() );
        $this->assertStringContainsString( 'Update it in Integrations › Slack', $result->message() );
        // The key stays, so the next run tries it again; the account only shows "Key needs updating".
        $this->assertSame( [], array_filter( $this->db->calls, fn( array $call ) => 'update' === $call[0] ) );
        $this->assertCount( 1, preg_grep( '/^yaymatik_refused_account_\d+$/', array_keys( $GLOBALS['yaymatik_test_options'] ?? [] ) ) );
    }

    public function test_a_token_slack_takes_again_is_no_longer_marked(): void {
        $GLOBALS['yaymatik_test_options']['yaymatik_refused_account_7'] = $this->sealed;
        $this->slack(
            [
                'ok'      => true,
                'channel' => 'C1',
                'ts'      => '1700000000.000100',
            ]
        );
        $this->account();
        ( new SendSlackMessage() )->run( new Scope( [] ), self::config( [ 'thread' => false ] ) );

        $this->assertFalse( get_option( 'yaymatik_refused_account_7' ) );
    }

    public function test_a_thread_slack_no_longer_takes_is_dropped_and_the_message_starts_a_new_one(): void {
        $answers                  = [
            [
                'ok'    => false,
                'error' => 'thread_not_found',
            ],
            [
                'ok'      => true,
                'channel' => 'C1',
                'ts'      => '2.0',
            ],
        ];
        $GLOBALS['yaymatik_http'] = function ( string $url, array $args ) use ( &$answers ) {
            $this->sent[] = [ $url, $args ];
            return [
                'response' => [
                    'code'    => 200,
                    'message' => 'OK',
                ],
                'body'     => wp_json_encode( array_shift( $answers ) ),
            ];
        };
        $this->db->results[]      = [
            'channel' => 'C1',
            'ts'      => '1.0',
        ];
        $this->account();
        $this->account();
        $result = ( new SendSlackMessage() )->run( self::scope(), self::config() );

        $this->assertSame( 'ok', $result->status() );
        $this->assertArrayNotHasKey( 'thread_ts', json_decode( $this->sent[1][1]['body'], true ) );
        $this->assertSame( [ 'delete', 'insert' ], array_values( array_filter( array_column( $this->db->calls, 0 ), fn( string $call ) => in_array( $call, [ 'delete', 'insert' ], true ) ) ) );
    }

    public function test_a_token_saved_since_the_refused_request_is_kept(): void {
        $this->slack(
            [
                'ok'    => false,
                'error' => 'invalid_auth',
            ]
        );
        $this->account();
        $this->account();
        $this->db->results[1]['secret'] = SecretBox::seal( 'xoxb-test-new-token' );
        ( new SendSlackMessage() )->run( new Scope( [] ), self::config( [ 'thread' => false ] ) );

        $this->assertSame( [], array_filter( $this->db->calls, fn( array $call ) => 'update' === $call[0] ) );
    }

    public function test_a_webhook_url_needs_no_channel_and_an_account_needs_one(): void {
        $step = new SendSlackMessage();
        $this->assertTrue(
            $step->validate(
                $step->sanitize(
                    [
                        'post_with' => SendSlackMessage::POST_URL,
                        'url'       => 'https://hooks.slack.com/services/T/B/x',
                        'message'   => 'Hi',
                    ]
                )
            ),
            'the hidden Send to keeps its channel unchecked'
        );
        $this->account();
        $error = $step->validate( self::config( [ 'channel' => null ] ) );
        $this->assertSame( 'channel', $error->get_error_data()['field'] );
        $this->assertSame( 'Send Slack message needs a channel.', $error->get_error_message() );
    }
}
