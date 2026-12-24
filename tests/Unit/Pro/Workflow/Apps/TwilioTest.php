<?php
namespace YayMatik\Tests\Unit\Pro\Workflow\Apps;

use PHPUnit\Framework\TestCase;
use YayMatik\Pro\Workflow\Apps\Twilio;

require_once dirname( __DIR__, 4 ) . '/Support/http-stubs.php';

/** Twilio by Account SID and Auth Token: the check names the account, numbers that can text are listed. */
final class TwilioTest extends TestCase {

    // Built in parts: made-up values, kept from looking like real ones to secret scanners.
    private const SID = 'AC' . self::HEX . self::HEX;

    private const HEX = '0123456789abcdef';

    private const TOKEN = 'test-token-' . self::HEX;

    /** @var array[] [ url, args ] per call. */
    private $calls = [];

    protected function tearDown(): void {
        unset( $GLOBALS['yaymatik_http'] );
    }

    /**
     * Twilio answers each call with the next of `$answers`: [ status, body ].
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

    public function test_the_check_names_the_account_signed_in_with_sid_and_token(): void {
        $this->answer(
            [
                [
                    200,
                    [
                        'friendly_name' => 'Acme texts',
                        'status'        => 'active',
                    ],
                ],
            ]
        );
        $check = ( new Twilio() )->check( self::TOKEN, [ 'sid' => self::SID ] );

        $this->assertTrue( $check['ok'] );
        $this->assertSame( 'Acme texts', $check['label'] );
        $this->assertSame( Twilio::API . self::SID . '.json', $this->calls[0][0] );
        $this->assertSame( 'Basic ' . base64_encode( self::SID . ':' . self::TOKEN ), $this->calls[0][1]['headers']['Authorization'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP basic auth.
    }

    public function test_a_sid_in_another_shape_is_refused_without_a_call(): void {
        $this->answer( [] );
        $this->assertFalse( ( new Twilio() )->check( self::TOKEN, [ 'sid' => 'AC12/../x' ] )['ok'] );
        $this->assertSame( [], $this->calls );
    }

    public function test_a_suspended_account_and_a_refused_token_say_so(): void {
        $this->answer(
            [
                [
                    200,
                    [
                        'friendly_name' => 'Acme texts',
                        'status'        => 'suspended',
                    ],
                ],
                [
                    401,
                    [
                        'code'    => 20003,
                        'message' => 'Authenticate',
                    ],
                ],
            ]
        );
        $this->assertStringContainsString( 'suspended', ( new Twilio() )->check( self::TOKEN, [ 'sid' => self::SID ] )['message'] );
        $this->assertStringContainsString( 'Update them', ( new Twilio() )->check( self::TOKEN, [ 'sid' => self::SID ] )['message'] );
    }

    public function test_only_numbers_that_can_text_are_listed(): void {
        $this->answer(
            [
                [
                    200,
                    [
                        'incoming_phone_numbers' => [
                            [
                                'phone_number'  => '+14155550100',
                                'friendly_name' => 'Store line',
                                'capabilities'  => [ 'sms' => true ],
                            ],
                            [
                                'phone_number'  => '+14155550101',
                                'friendly_name' => '+14155550101',
                                'capabilities'  => [ 'sms' => true ],
                            ],
                            [
                                'phone_number'  => '+14155550102',
                                'friendly_name' => 'Voice only',
                                'capabilities'  => [ 'sms' => false ],
                            ],
                        ],
                    ],
                ],
            ]
        );
        $items = ( new Twilio() )->remote_list( 'numbers', self::TOKEN, [ 'sid' => self::SID ] );

        $this->assertSame(
            [
                [
                    'value' => '+14155550100',
                    'label' => '+14155550100',
                    'hint'  => 'Store line',
                ],
                [
                    'value' => '+14155550101',
                    'label' => '+14155550101',
                    'hint'  => '',
                ],
            ],
            $items
        );
    }
}
