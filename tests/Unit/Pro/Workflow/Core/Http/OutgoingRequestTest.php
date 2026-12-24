<?php
namespace YayMatik\Tests\Unit\Pro\Workflow\Core\Http;

use PHPUnit\Framework\TestCase;
use YayMatik\Pro\Workflow\Core\Http\OutgoingRequest;

require_once dirname( __DIR__, 5 ) . '/Support/http-stubs.php';

/** What run history keeps of a request: secrets masked, bodies cut at 10 KB; which failures retry. */
final class OutgoingRequestTest extends TestCase {

    /** @var array[] The requests sent: `url`, `args`. */
    private $sent = [];

    protected function tearDown(): void {
        unset( $GLOBALS['yaymatik_http'] );
    }

    /**
     * @param array|\WP_Error $response
     */
    private function answer( $response ): void {
        $this->sent               = [];
        $GLOBALS['yaymatik_http'] = function ( string $url, array $args ) use ( $response ) {
            $this->sent[] = [
                'url'  => $url,
                'args' => $args,
            ];
            return $response;
        };
    }

    public function test_the_signed_in_key_and_authorization_are_masked(): void {
        $text = OutgoingRequest::describe_request(
            'POST',
            'https://crm.example.test/api/leads?order=1042',
            [
                'X-API-Key'     => 'sk_live_1234567890a71c',
                'authorization' => 'Bearer abcdefghij9f2e',
                'X-Source'      => 'yaymatik',
            ],
            '{"total":249}',
            [ 'X-API-Key' ]
        );
        $this->assertSame(
            "POST https://crm.example.test/api/leads?order=1042\nX-API-Key: •••• a71c\nauthorization: •••• 9f2e\nX-Source: yaymatik\n\n{\"total\":249}",
            $text
        );
        $this->assertSame( '••••', OutgoingRequest::mask( 'short' ) );
    }

    public function test_a_typed_header_named_like_a_secret_is_masked(): void {
        $text = OutgoingRequest::describe_request(
            'GET',
            'https://crm.example.test/api',
            [
                'X-Token'             => 'tok_1234567890b3d4',
                'X-Webhook-Signature' => 'sig_1234567890e5f6',
                'X-Source'            => 'yaymatik',
            ],
            null,
            []
        );
        $this->assertSame( "GET https://crm.example.test/api\nX-Token: •••• b3d4\nX-Webhook-Signature: •••• e5f6\nX-Source: yaymatik", $text );
    }

    public function test_bodies_are_cut_at_10_kb_on_a_character_boundary(): void {
        $this->assertSame( 'small', OutgoingRequest::cap( 'small' ) );
        $cut = OutgoingRequest::cap( str_repeat( 'a', OutgoingRequest::CAP - 1 ) . 'ééé' );
        $this->assertStringStartsWith( str_repeat( 'a', OutgoingRequest::CAP - 1 ) . "\n", $cut );
        $this->assertStringEndsWith( 'cut at 10 KB', $cut );
        $this->assertSame( 1, preg_match( '//u', $cut ) );
    }

    public function test_a_2xx_answer_is_ok_with_its_line(): void {
        $this->answer(
            [
                'response' => [
                    'code'    => 201,
                    'message' => 'Created',
                ],
                'body'     => '{"id":"crm_5521"}',
            ]
        );
        $sent = OutgoingRequest::send( 'POST', 'https://crm.example.test/api/leads/?x=1', [ 'Content-Type' => 'application/json' ], '{}', [] );
        $this->assertTrue( $sent['ok'] );
        $this->assertSame( 201, $sent['status'] );
        $this->assertMatchesRegularExpression( '/^POST crm\.example\.test\/api\/leads → 201 in \d+ ms$/', $sent['detail']['line'] );
        $this->assertSame( "201 Created\n\n{\"id\":\"crm_5521\"}", $sent['detail']['response'] );
        $this->assertSame( 15, $this->sent[0]['args']['timeout'] );
        $this->assertSame( 0, $this->sent[0]['args']['redirection'], 'a redirect would resend the key' );
        $this->assertSame( '{}', $this->sent[0]['args']['body'] );
    }

    public function test_a_busy_server_retries_and_a_refusal_does_not(): void {
        foreach ( [
            500 => true,
            503 => true,
            429 => true,
            404 => false,
            401 => false,
        ] as $status => $retry ) {
            $this->answer(
                [
                    'response' => [
                        'code'    => $status,
                        'message' => 'Nope',
                    ],
                    'body'     => '',
                ]
            );
            $sent = OutgoingRequest::send( 'GET', 'https://api.example.test/x', [], null, [] );
            $this->assertFalse( $sent['ok'] );
            $this->assertSame( $retry, $sent['retry'], (string) $status );
            $this->assertSame( "GET api.example.test/x → $status Nope", $sent['message'] );
            $this->assertArrayNotHasKey( 'body', $this->sent[0]['args'] );
        }
    }

    public function test_no_answer_retries(): void {
        $this->answer( new \WP_Error( 'http_request_failed', 'Operation timed out' ) );
        $sent = OutgoingRequest::send( 'POST', 'https://api.example.test/x', [ 'X-Key' => 'secret-secret-1234' ], '{}', [ 'X-Key' ] );
        $this->assertFalse( $sent['ok'] );
        $this->assertTrue( $sent['retry'] );
        $this->assertSame( 'POST api.example.test/x → no answer: Operation timed out', $sent['message'] );
        $this->assertStringContainsString( 'X-Key: •••• 1234', $sent['detail']['request'] );
    }
}
