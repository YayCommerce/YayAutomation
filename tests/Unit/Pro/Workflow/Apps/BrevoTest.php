<?php
namespace YayMatik\Tests\Unit\Pro\Workflow\Apps;

use PHPUnit\Framework\TestCase;
use YayMatik\Pro\Workflow\Apps\Brevo;

require_once dirname( __DIR__, 4 ) . '/Support/http-stubs.php';

/** Brevo by API key: the check names the account, an SMTP key is turned away, lists are read page by page. */
final class BrevoTest extends TestCase {

    // Built in parts: a made-up key, kept from looking like a real one to secret scanners.
    private const KEY = 'xkeysib-' . self::HEX . '-test';

    private const HEX = '0123456789abcdef';

    /** @var array[] [ url, args ] per call. */
    private $calls = [];

    protected function tearDown(): void {
        unset( $GLOBALS['yaymatik_http'] );
    }

    /**
     * Brevo answers each call with the next of `$answers`: [ status, body ].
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

    public function test_the_check_names_the_account_by_its_company(): void {
        $this->answer(
            [
                [
                    200,
                    [
                        'email'       => 'owner@example.com',
                        'companyName' => 'Acme Store',
                    ],
                ],
            ]
        );
        $check = ( new Brevo() )->check( self::KEY, [] );

        $this->assertTrue( $check['ok'] );
        $this->assertSame( 'Acme Store', $check['label'] );
        $this->assertSame( 'https://api.brevo.com/v3/account', $this->calls[0][0] );
        $this->assertSame( self::KEY, $this->calls[0][1]['headers']['api-key'] );
    }

    public function test_an_smtp_key_is_turned_away_without_a_call(): void {
        $this->answer( [] );
        $check = ( new Brevo() )->check( 'xsmtpsib-' . self::HEX, [] );

        $this->assertFalse( $check['ok'] );
        $this->assertStringContainsString( 'SMTP key', $check['message'] );
        $this->assertSame( [], $this->calls );
    }

    public function test_a_refused_key_asks_for_it_again(): void {
        $this->answer(
            [
                [
                    401,
                    [
                        'code'    => 'unauthorized',
                        'message' => 'Key not found',
                    ],
                ],
            ]
        );
        $check = ( new Brevo() )->check( self::KEY, [] );

        $this->assertFalse( $check['ok'] );
        $this->assertStringContainsString( 'Update it', $check['message'] );
    }

    public function test_lists_are_read_page_by_page_and_sorted_by_name(): void {
        $page = [];
        for ( $i = 1; $i <= 50; $i++ ) {
            $page[] = [
                'id'                => $i,
                'name'              => 'List ' . $i,
                'uniqueSubscribers' => $i,
            ];
        }
        $this->answer(
            [
                [
                    200,
                    [
                        'lists' => $page,
                        'count' => 51,
                    ],
                ],
                [
                    200,
                    [
                        'lists' => [
                            [
                                'id'                => 51,
                                'name'              => 'Customers',
                                'uniqueSubscribers' => 1200,
                            ],
                        ],
                        'count' => 51,
                    ],
                ],
            ]
        );
        $items = ( new Brevo() )->remote_list( 'lists', self::KEY, [] );

        $this->assertCount( 51, $items );
        $this->assertSame( 'https://api.brevo.com/v3/contacts/lists?limit=50&offset=50', $this->calls[1][0] );
        $this->assertSame(
            [
                'value' => '51',
                'label' => 'Customers',
                'hint'  => '1,200',
            ],
            $items[0]
        );
    }
}
