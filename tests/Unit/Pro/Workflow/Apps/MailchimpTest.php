<?php
namespace YayMatik\Tests\Unit\Pro\Workflow\Apps;

use PHPUnit\Framework\TestCase;
use YayMatik\Pro\Workflow\Apps\Mailchimp;

require_once dirname( __DIR__, 4 ) . '/Support/http-stubs.php';

/** Mailchimp by API key: the data center from the key, the check names the account, audiences with their size. */
final class MailchimpTest extends TestCase {

    // Built in parts: a made-up key, kept from looking like a real one to secret scanners.
    private const KEY = self::HEX . self::HEX . '-us21';

    private const HEX = '0123456789abcdef';

    /** @var array[] [ url, args ] per call. */
    private $calls = [];

    protected function tearDown(): void {
        unset( $GLOBALS['yaymatik_http'] );
    }

    /**
     * Mailchimp answers each call with the next of `$answers`: [ status, body ].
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

    public function test_the_contact_is_known_by_the_md5_of_its_lowercased_email(): void {
        $this->assertSame( md5( 'ann@example.com' ), Mailchimp::subscriber_hash( ' Ann@Example.COM ' ) );
    }

    public function test_the_data_center_comes_from_the_key_and_only_in_its_own_shape(): void {
        $this->assertSame( 'us21', Mailchimp::data_center( self::KEY ) );
        $this->assertSame( 'https://us21.api.mailchimp.com/3.0/ping', Mailchimp::url( self::KEY, 'ping' ) );
        $this->assertSame( '', Mailchimp::data_center( self::HEX . self::HEX . '-evil.com/x' ) );
        $this->assertSame( '', Mailchimp::data_center( self::HEX . self::HEX ) );
    }

    public function test_the_check_pings_then_names_the_account_with_its_data_center(): void {
        $this->answer(
            [
                [ 200, [ 'health_status' => 'Everything\'s Chimpy!' ] ],
                [ 200, [ 'account_name' => 'main' ] ],
            ]
        );
        $check = ( new Mailchimp() )->check( self::KEY, [] );

        $this->assertTrue( $check['ok'] );
        $this->assertSame( 'main (us21)', $check['label'] );
        $this->assertSame( 'https://us21.api.mailchimp.com/3.0/ping', $this->calls[0][0] );
        $this->assertSame( 'Basic ' . base64_encode( 'yaymatik:' . self::KEY ), $this->calls[0][1]['headers']['Authorization'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP basic auth.
    }

    public function test_a_key_without_a_data_center_is_refused_without_a_call(): void {
        $this->answer( [] );
        $this->assertFalse( ( new Mailchimp() )->check( self::HEX, [] )['ok'] );
        $this->assertSame( [], $this->calls );
    }

    public function test_a_refused_key_asks_for_it_again(): void {
        $this->answer(
            [
                [
                    401,
                    [
                        'title'  => 'API Key Invalid',
                        'status' => 401,
                        'detail' => 'Your API key may be invalid, or you\'ve attempted to access the wrong datacenter.',
                    ],
                ],
            ]
        );
        $check = ( new Mailchimp() )->check( self::KEY, [] );

        $this->assertFalse( $check['ok'] );
        $this->assertStringContainsString( 'Re-enter it', $check['message'] );
    }

    public function test_audiences_are_listed_by_name_with_their_size(): void {
        $this->answer(
            [
                [
                    200,
                    [
                        'lists' => [
                            [
                                'id'    => 'b2',
                                'name'  => 'Store customers',
                                'stats' => [ 'member_count' => 4812 ],
                            ],
                            [
                                'id'    => 'a1',
                                'name'  => 'Newsletter',
                                'stats' => [ 'member_count' => 12040 ],
                            ],
                        ],
                    ],
                ],
            ]
        );
        $this->assertSame(
            [
                [
                    'value' => 'a1',
                    'label' => 'Newsletter',
                    'hint'  => '12,040',
                ],
                [
                    'value' => 'b2',
                    'label' => 'Store customers',
                    'hint'  => '4,812',
                ],
            ],
            ( new Mailchimp() )->remote_list( 'audiences', self::KEY, [] )
        );
    }
}
