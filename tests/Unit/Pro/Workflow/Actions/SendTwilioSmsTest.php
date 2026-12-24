<?php
namespace YayMatik\Tests\Unit\Pro\Workflow\Actions;

use PHPUnit\Framework\TestCase;
use YayMatik\Pro\Workflow\Actions\SendTwilioSms;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Utils\SecretBox;
use YayMatik\Workflow\Core\Data\Scope;

require_once dirname( __DIR__, 4 ) . '/Support/http-stubs.php';

/** Send SMS (Twilio): a form POST from the picked number, the token hidden, STOP is a skip, refusals in plain words. */
final class SendTwilioSmsTest extends TestCase {

    // Built in parts: made-up values, kept from looking like real ones to secret scanners.
    private const SID = 'AC' . self::HEX . self::HEX;

    private const HEX = '0123456789abcdef';

    private const TOKEN = 'test-token-' . self::HEX;

    /** @var FakeWpdb */
    private $db;

    /** @var array[] [ url, args ] per request. */
    private $sent = [];

    /** @var string */
    private $sealed;

    protected function setUp(): void {
        $this->db                         = new FakeWpdb();
        $GLOBALS['wpdb']                  = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress here.
        $this->sealed                     = SecretBox::seal( self::TOKEN );
        $GLOBALS['yaymatik_test_options'] = [];
    }

    protected function tearDown(): void {
        $GLOBALS['wpdb'] = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the bootstrap's empty one.
        unset( $GLOBALS['yaymatik_http'], $GLOBALS['yaymatik_test_options'] );
    }

    /**
     * Twilio answers the message with `$answer` and `$status`.
     *
     * @param int   $status
     * @param array $answer
     */
    private function twilio( int $status, array $answer ): void {
        $GLOBALS['yaymatik_http'] = function ( string $url, array $args ) use ( $status, $answer ) {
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

    private function account(): void {
        $this->db->results[] = [
            'id'         => '7',
            'app'        => 'twilio',
            'label'      => 'Acme texts',
            'secret'     => $this->sealed,
            'meta'       => wp_json_encode( [ 'sid' => self::SID ] ),
            'created_at' => '2026-12-01 10:00:00',
            'updated_at' => '2026-12-01 10:00:00',
        ];
    }

    /**
     * @param array $config
     */
    private static function config( array $config = [] ): array {
        return ( new SendTwilioSms() )->sanitize(
            $config + [
                'account' => 7,
                'from'    => [
                    'value' => '+14155550100',
                    'label' => '+14155550100',
                ],
                'to'      => '+1 (415) 555-0123',
                'message' => 'Your order is on its way & it’s 100% packed',
            ]
        );
    }

    public function test_the_text_is_a_form_post_from_the_picked_number_with_the_token_hidden(): void {
        $this->twilio(
            201,
            [
                'sid'    => 'SM1',
                'status' => 'queued',
            ]
        );
        $this->account();
        $result = ( new SendTwilioSms() )->run( new Scope( [] ), self::config() );

        $this->assertSame( 'ok', $result->status() );
        $this->assertSame( 'https://api.twilio.com/2010-04-01/Accounts/' . self::SID . '/Messages.json', $this->sent[0][0] );
        parse_str( $this->sent[0][1]['body'], $body );
        $this->assertSame(
            [
                'To'   => '+14155550123',
                'From' => '+14155550100',
                'Body' => 'Your order is on its way & it’s 100% packed',
            ],
            $body
        );
        $this->assertSame( 'application/x-www-form-urlencoded', $this->sent[0][1]['headers']['Content-Type'] );
        $this->assertStringNotContainsString( base64_encode( self::SID . ':' . self::TOKEN ), (string) wp_json_encode( $result->detail() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP basic auth.
    }

    public function test_no_phone_number_is_a_skip_without_a_call(): void {
        $this->twilio( 201, [] );
        $result = ( new SendTwilioSms() )->run( new Scope( [] ), self::config( [ 'to' => '  ' ] ) );

        $this->assertSame( 'skipped', $result->status() );
        $this->assertSame( [], $this->sent );
    }

    public function test_someone_who_replied_stop_is_skipped(): void {
        $this->twilio(
            400,
            [
                'code'    => 21610,
                'message' => 'Attempt to send to unsubscribed recipient',
            ]
        );
        $this->account();
        $step   = new SendTwilioSms();
        $result = $step->run( new Scope( [] ), self::config() );

        $this->assertSame( 'skipped', $result->status() );
        $this->assertStringContainsString( 'STOP', $result->message() );
        $this->assertSame( $result->message(), $result->detail()['line'] );

        // The same step's next run, with a number that can't be one, fails for that reason.
        $this->account();
        $next = $step->run( new Scope( [] ), self::config( [ 'to' => '+0' ] ) );
        $this->assertSame( 'failed', $next->status() );
        $this->assertStringContainsString( 'isn’t a phone number', $next->message() );
    }

    public function test_a_test_run_skips_a_customer_without_a_phone_as_a_live_run_would(): void {
        $this->assertSame( 'skipped', ( new SendTwilioSms() )->test( new Scope( [] ), self::config( [ 'to' => '' ] ) )->status() );
    }

    public function test_a_refused_token_is_kept_and_marked(): void {
        $this->twilio(
            401,
            [
                'code'    => 20003,
                'message' => 'Authenticate',
            ]
        );
        $this->account();
        $result = ( new SendTwilioSms() )->run( new Scope( [] ), self::config() );

        $this->assertSame( 'failed', $result->status() );
        $this->assertStringContainsString( 'Update them', $result->message() );
        $this->assertCount( 1, preg_grep( '/^yaymatik_refused_account_\d+$/', array_keys( $GLOBALS['yaymatik_test_options'] ?? [] ) ) );
    }

    public function test_a_trial_account_texting_an_unverified_number_says_how_to_fix_it(): void {
        $this->twilio(
            400,
            [
                'code'    => 21608,
                'message' => 'The number is unverified.',
            ]
        );
        $this->account();
        $result = ( new SendTwilioSms() )->run( new Scope( [] ), self::config() );

        $this->assertSame( 'failed', $result->status() );
        $this->assertStringContainsString( 'trial account', $result->message() );
        $this->assertFalse( $result->retry() );
    }

    public function test_a_phone_number_becomes_e164(): void {
        $this->assertSame( '+447700900123', SendTwilioSms::e164( '+44 7700 900123', '' ) );
        $this->assertSame( '+447700900123', SendTwilioSms::e164( '0044 7700 900123', '' ) );
        $this->assertSame( '', SendTwilioSms::e164( '+0123', '' ) );
        $this->assertSame( '', SendTwilioSms::e164( 'call me', '' ) );
    }
}
