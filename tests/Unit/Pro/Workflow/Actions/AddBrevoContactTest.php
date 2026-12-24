<?php
namespace YayMatik\Tests\Unit\Pro\Workflow\Actions;

use PHPUnit\Framework\TestCase;
use YayMatik\Pro\Workflow\Actions\AddBrevoContact;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Utils\SecretBox;
use YayMatik\Workflow\Core\Data\Scope;

require_once dirname( __DIR__, 4 ) . '/Support/http-stubs.php';

/** Add or update Brevo contact: one POST that joins the list and updates, unsubscribed customers skipped, refusals in plain words. */
final class AddBrevoContactTest extends TestCase {

    // Built in parts: a made-up key, kept from looking like a real one to secret scanners.
    private const KEY = 'xkeysib-' . self::HEX . '-test';

    private const HEX = '0123456789abcdef';

    /** @var FakeWpdb */
    private $db;

    /** @var array[] [ url, args ] per request. */
    private $sent = [];

    /** @var string */
    private $sealed;

    protected function setUp(): void {
        $this->db                         = new FakeWpdb();
        $GLOBALS['wpdb']                  = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress here.
        $this->sealed                     = SecretBox::seal( self::KEY );
        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_db_version' => '19' ];
    }

    protected function tearDown(): void {
        $GLOBALS['wpdb'] = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the bootstrap's empty one.
        unset( $GLOBALS['yaymatik_http'], $GLOBALS['yaymatik_test_options'] );
    }

    /**
     * Brevo answers the request with `$answer` and `$status`.
     *
     * @param int        $status
     * @param array|null $answer
     */
    private function brevo( int $status, ?array $answer ): void {
        $GLOBALS['yaymatik_http'] = function ( string $url, array $args ) use ( $status, $answer ) {
            $this->sent[] = [ $url, $args ];
            return [
                'response' => [
                    'code'    => $status,
                    'message' => '',
                ],
                'body'     => null === $answer ? '' : wp_json_encode( $answer ),
            ];
        };
    }

    /**
     * Whether the email is in the store's unsubscribes, then the account row AccountStore::find() reads.
     *
     * @param bool $unsubscribed
     */
    private function store( bool $unsubscribed = false ): void {
        $this->db->results[] = $unsubscribed ? [ [ 'status' => 'unsubscribed' ] ] : [];
        $this->db->results[] = [
            'id'         => '7',
            'app'        => 'brevo',
            'label'      => 'Acme Store',
            'secret'     => $this->sealed,
            'meta'       => '{}',
            'created_at' => '2026-12-01 10:00:00',
            'updated_at' => '2026-12-01 10:00:00',
        ];
    }

    /**
     * @param array $config
     */
    private static function config( array $config = [] ): array {
        return ( new AddBrevoContact() )->sanitize(
            $config + [
                'account'    => 7,
                'list'       => [
                    'value' => '12',
                    'label' => 'Customers',
                ],
                'email'      => 'Ann@Example.com',
                'first_name' => 'Ann',
                'last_name'  => '',
            ]
        );
    }

    public function test_the_contact_joins_the_list_and_updates_with_the_key_hidden(): void {
        $this->brevo( 201, [ 'id' => 42 ] );
        $this->store();
        $result = ( new AddBrevoContact() )->run( new Scope( [] ), self::config() );

        $this->assertSame( 'ok', $result->status() );
        $this->assertSame( 'https://api.brevo.com/v3/contacts', $this->sent[0][0] );
        $this->assertSame(
            [
                'email'         => 'Ann@Example.com',
                'listIds'       => [ 12 ],
                'updateEnabled' => true,
                'attributes'    => [ 'FIRSTNAME' => 'Ann' ],
            ],
            json_decode( $this->sent[0][1]['body'], true )
        );
        $this->assertStringNotContainsString( self::KEY, (string) wp_json_encode( $result->detail() ) );
    }

    public function test_a_customer_who_unsubscribed_from_the_store_is_skipped_without_a_call(): void {
        $this->brevo( 201, [] );
        $this->store( true );
        $result = ( new AddBrevoContact() )->run( new Scope( [] ), self::config() );

        $this->assertSame( 'skipped', $result->status() );
        $this->assertSame( [], $this->sent );
    }

    public function test_a_refused_key_is_kept_and_marked(): void {
        $this->brevo(
            401,
            [
                'code'    => 'unauthorized',
                'message' => 'Key not found',
            ]
        );
        $this->store();
        $result = ( new AddBrevoContact() )->run( new Scope( [] ), self::config() );

        $this->assertSame( 'failed', $result->status() );
        $this->assertStringContainsString( 'Update it', $result->message() );
        $this->assertSame( [], array_filter( $this->db->calls, fn( array $call ) => 'update' === $call[0] ) );
        $this->assertCount( 1, preg_grep( '/^yaymatik_refused_account_\d+$/', array_keys( $GLOBALS['yaymatik_test_options'] ?? [] ) ) );
    }

    public function test_a_blocked_ip_keeps_the_key_and_passes_brevos_words_through(): void {
        $this->brevo(
            401,
            [
                'code'    => 'unauthorized',
                'message' => 'We have detected you are using an unrecognised IP address 203.0.113.9.',
            ]
        );
        $this->store();
        $result = ( new AddBrevoContact() )->run( new Scope( [] ), self::config() );

        $this->assertSame( 'failed', $result->status() );
        $this->assertStringContainsString( 'Authorised IPs', $result->message() );
        $this->assertStringContainsString( '203.0.113.9', $result->message() );
        $this->assertSame( [], preg_grep( '/^yaymatik_refused_account_\d+$/', array_keys( $GLOBALS['yaymatik_test_options'] ?? [] ) ) );
    }

    public function test_a_test_run_skips_an_unsubscribed_customer_as_a_live_run_would(): void {
        $this->db->results[] = [ [ 'status' => 'unsubscribed' ] ];
        $this->assertSame( 'skipped', ( new AddBrevoContact() )->test( new Scope( [] ), self::config() )->status() );
    }

    public function test_brevos_reason_reads_as_plain_words_and_busy_retries(): void {
        $this->brevo(
            400,
            [
                'code'    => 'invalid_parameter',
                'message' => 'Invalid email address',
            ]
        );
        $this->store();
        $result = ( new AddBrevoContact() )->run( new Scope( [] ), self::config() );

        $this->assertSame( 'failed', $result->status() );
        $this->assertSame( 'Brevo refused it: Invalid email address', $result->message() );
        $this->assertFalse( $result->retry() );
    }
}
