<?php
namespace YayMatik\Tests\Unit\Pro\Workflow\Actions;

use PHPUnit\Framework\TestCase;
use YayMatik\Pro\Workflow\Actions\SendHttpRequest;
use YayMatik\Pro\Workflow\Triggers\WebhookReceived;
use YayMatik\Tests\Support\FakeValues;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Storage\RunStepStore;

require_once dirname( __DIR__, 4 ) . '/Support/http-stubs.php';

/** The request a step sends, its checks, and what later steps and run history get back. */
final class SendHttpRequestTest extends TestCase {

    /** @var array[] */
    private $sent = [];

    protected function setUp(): void {
        $this->sent               = [];
        $GLOBALS['yaymatik_http'] = function ( string $url, array $args ) {
            $this->sent[] = [
                'url'  => $url,
                'args' => $args,
            ];
            return [
                'response' => [
                    'code'    => 200,
                    'message' => 'OK',
                ],
                'body'     => '{"id":"crm_5521","score":7,"owner":{"email":"a@b.c"},"tags":["x"]}',
            ];
        };
    }

    protected function tearDown(): void {
        unset( $GLOBALS['yaymatik_http'] );
    }

    /**
     * @param array $config
     */
    private function config( array $config ): array {
        return ( new SendHttpRequest() )->sanitize( $config + [ 'url' => 'https://crm.example.test/api/leads' ] );
    }

    /**
     * @param array $config
     * @return string|null The field the error is about.
     */
    private function error_field( array $config ): ?string {
        $error = ( new SendHttpRequest() )->validate( $this->config( $config ) );
        return true === $error ? null : (string) $error->get_error_data()['field'];
    }

    public function test_the_server_is_typed_and_custom_json_must_parse(): void {
        $this->assertNull( $this->error_field( [] ) );
        $this->assertNull( $this->error_field( [ 'url' => 'https://crm.example.test/leads/{{ order.id }}?x={{ order.total }}' ] ) );
        $this->assertSame( 'url', $this->error_field( [ 'url' => '{{ trigger.url }}/leads' ] ) );
        $this->assertSame( 'url', $this->error_field( [ 'url' => 'https://{{ trigger.host }}/leads' ] ) );
        $this->assertSame( 'url', $this->error_field( [ 'url' => 'ftp://example.test' ] ) );
        $this->assertNull(
            $this->error_field(
                [
                    'body' => 'custom',
                    'json' => '{ "email": "{{ customer.email }}", "total": {{ order.total }} }',
                ]
            )
        );
        $this->assertSame(
            'json',
            $this->error_field(
                [
                    'body' => 'custom',
                    'json' => '{ "email": }',
                ]
            )
        );
        $this->assertSame(
            'headers',
            $this->error_field(
                [
                    'headers' => [
                        [
                            'name'  => 'Bad name',
                            'value' => 'x',
                        ],
                    ],
                ]
            )
        );
    }

    public function test_variables_are_escaped_where_they_land(): void {
        $values  = new FakeValues(
            [
                'customer.note' => 'Say "hi"',
                'order.total'   => 249,
                'order.id'      => 'a/b?c',
            ]
        );
        $request = ( new SendHttpRequest() )->request(
            $values,
            null,
            $this->config(
                [
                    'method'  => 'PUT',
                    'url'     => 'https://crm.example.test/leads/{{ order.id }}',
                    'body'    => 'custom',
                    'json'    => '{ "note": "{{ customer.note }}", "total": {{ order.total }} }',
                    'headers' => [
                        [
                            'name'  => 'X-Source',
                            'value' => 'yaymatik',
                        ],
                        [
                            'name'  => '',
                            'value' => '',
                        ],
                    ],
                ]
            )
        );
        $this->assertSame(
            [
                'PUT',
                'https://crm.example.test/leads/a%2Fb%3Fc',
                [
                    'X-Source'     => 'yaymatik',
                    'Content-Type' => 'application/json',
                ],
                '{ "note": "Say \"hi\"", "total": 249 }',
                [],
            ],
            $request
        );
    }

    public function test_a_variable_outside_quotes_is_quoted_unless_it_is_a_number(): void {
        $values  = new FakeValues(
            [
                'customer.email' => 'a@b.test',
                'order.total'    => '12.50',
                'order.paid'     => 'true',
                'order.note'     => '',
                'order.code'     => '007',
            ]
        );
        $request = ( new SendHttpRequest() )->request(
            $values,
            null,
            $this->config(
                [
                    'body' => 'custom',
                    'json' => '{ "a\\\\": {{ customer.email }}, "b": {{ order.total }}, "c": {{ order.paid }}, "d": {{ order.note }}, "e": {{ order.code }}, "f": "x {{ customer.email }}" }',
                ]
            )
        );
        $this->assertIsArray( $request );
        $this->assertSame(
            [
                'a\\' => 'a@b.test',
                'b'   => 12.5,
                'c'   => true,
                'd'   => null,
                'e'   => '007',
                'f'   => 'x a@b.test',
            ],
            json_decode( $request[3], true )
        );
    }

    public function test_get_sends_no_body_and_all_trigger_data_is_the_webhook_body(): void {
        $get = ( new SendHttpRequest() )->request( new FakeValues( [] ), null, $this->config( [ 'method' => 'GET' ] ) );
        $this->assertNull( $get[3] );
        $this->assertSame( [], $get[2] );

        $trigger = ( new WebhookReceived() )->configured(
            [
                'fields' => [
                    [
                        'key'    => 'customer.email',
                        'type'   => 'email',
                        'sample' => 'mia@example.com',
                    ],
                    [
                        'key'    => 'points',
                        'type'   => 'number',
                        'sample' => '5',
                    ],
                ],
            ]
        );
        $scope   = new Scope(
            [
                'trigger' => [
                    'customer' => [ 'email' => 'tom@example.com' ],
                    'points'   => 250,
                    'extra'    => 'not learned',
                ],
            ],
            null,
            []
        );
        $scope->set_trigger( $trigger );
        $all = ( new SendHttpRequest() )->request( $scope, $trigger, $this->config( [] ) );
        $this->assertSame( '{"customer":{"email":"tom@example.com"},"points":250}', $all[3] );
    }

    public function test_outputs_are_the_status_and_learned_top_level_fields(): void {
        $config = $this->config(
            [
                'fields' => [
                    [
                        'key'    => 'id',
                        'type'   => 'text',
                        'sample' => 'crm_1',
                    ],
                    [
                        'key'    => 'score',
                        'type'   => 'number',
                        'sample' => '3',
                    ],
                    [
                        'key'    => 'owner.email',
                        'type'   => 'email',
                        'sample' => 'a@b.c',
                    ],
                ],
            ]
        );
        $step   = new SendHttpRequest();
        $this->assertSame( [ 'status', 'body_id', 'body_score' ], array_keys( $step->outputs( $config ) ) );
        $this->assertSame(
            [
                'status'     => 200,
                'body_id'    => 'crm_1',
                'body_score' => 3,
            ],
            $step->sample_outputs( $config )
        );

        $result = $step->run( new Scope( [], null, [] ), $config );
        $this->assertTrue( $result->is_ok() );
        $this->assertSame(
            [
                'status'     => 200,
                'body_id'    => 'crm_5521',
                'body_score' => 7,
            ],
            $result->outputs()
        );
        $this->assertSame( [ 'line', 'request', 'response' ], array_keys( $result->detail() ) );
        $this->assertSame( 'https://crm.example.test/api/leads', $this->sent[0]['url'] );
        $this->assertSame( 'run-detail', RunStepStore::DETAIL );
    }

    public function test_a_failure_keeps_its_detail_and_says_whether_to_retry(): void {
        $GLOBALS['yaymatik_http'] = fn() => [
            'response' => [
                'code'    => 503,
                'message' => 'Service Unavailable',
            ],
            'body'     => 'busy',
        ];
        $result                   = ( new SendHttpRequest() )->run( new Scope( [], null, [] ), $this->config( [ 'body' => 'none' ] ) );
        $this->assertTrue( $result->is_failed() );
        $this->assertTrue( $result->retry() );
        $this->assertSame( 'POST crm.example.test/api/leads → 503 Service Unavailable', $result->message() );
        $this->assertSame( "503 Service Unavailable\n\nbusy", $result->detail()['response'] );
    }
}
