<?php
namespace YayMatik\Tests\Unit\Pro\Workflow\Actions;

use PHPUnit\Framework\TestCase;
use YayMatik\Pro\Workflow\Actions\AddMailchimpContact;
use YayMatik\Pro\Workflow\Actions\AddMailchimpTags;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Utils\SecretBox;
use YayMatik\Workflow\Core\Data\Scope;

require_once dirname( __DIR__, 4 ) . '/Support/http-stubs.php';

/** Add or update Mailchimp contact and Add Mailchimp tags: one contact by its hash, unsubscribed customers skipped, refusals in plain words. */
final class MailchimpActionsTest extends TestCase {

    // Built in parts: a made-up key, kept from looking like a real one to secret scanners.
    private const KEY = self::HEX . self::HEX . '-us21';

    private const HEX = '0123456789abcdef';

    private const MEMBER = 'https://us21.api.mailchimp.com/3.0/lists/a1b2c3/members/';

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
     * Mailchimp answers each request with the next of `$answers`: [ status, body ].
     *
     * @param array[] $answers
     */
    private function mailchimp( array $answers ): void {
        $GLOBALS['yaymatik_http'] = function ( string $url, array $args ) use ( &$answers ) {
            $this->sent[]            = [ $url, $args ];
            list( $status, $answer ) = array_shift( $answers );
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
        $this->account();
    }

    private function account(): void {
        $this->db->results[] = [
            'id'         => '7',
            'app'        => 'mailchimp',
            'label'      => 'main (us21)',
            'secret'     => $this->sealed,
            'meta'       => '{}',
            'created_at' => '2026-12-01 10:00:00',
            'updated_at' => '2026-12-01 10:00:00',
        ];
    }

    /**
     * @param array $config
     */
    private static function contact( array $config = [] ): array {
        return ( new AddMailchimpContact() )->sanitize(
            $config + [
                'account'    => 7,
                'audience'   => [
                    'value' => 'a1b2c3',
                    'label' => 'Store customers',
                ],
                'email'      => 'Ann@Example.com',
                'first_name' => 'Ann',
                'last_name'  => 'Lee',
                'tags'       => [ 'vip', ' woo-customer ', 'VIP', '' ],
            ]
        );
    }

    public function test_the_contact_is_put_by_its_hash_then_tagged_with_the_key_hidden(): void {
        $this->mailchimp( [ [ 200, [ 'id' => 'x' ] ], [ 204, null ] ] );
        $this->store();
        $result = ( new AddMailchimpContact() )->run( new Scope( [] ), self::contact() );

        $this->assertSame( 'ok', $result->status() );
        $this->assertSame( self::MEMBER . md5( 'ann@example.com' ), $this->sent[0][0] );
        $this->assertSame( 'PUT', $this->sent[0][1]['method'] );
        $this->assertSame(
            [
                'email_address' => 'Ann@Example.com',
                'status_if_new' => 'subscribed',
                'merge_fields'  => [
                    'FNAME' => 'Ann',
                    'LNAME' => 'Lee',
                ],
            ],
            json_decode( $this->sent[0][1]['body'], true )
        );
        $this->assertSame( self::MEMBER . md5( 'ann@example.com' ) . '/tags', $this->sent[1][0] );
        $this->assertSame( [ 'vip', 'woo-customer' ], array_column( json_decode( $this->sent[1][1]['body'], true )['tags'], 'name' ) );
        $this->assertStringNotContainsString( base64_encode( 'yaymatik:' . self::KEY ), (string) wp_json_encode( $result->detail() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP basic auth.
    }

    public function test_new_contacts_confirm_by_double_opt_in_and_a_blank_name_and_no_tags_send_nothing_more(): void {
        $this->mailchimp( [ [ 200, [ 'id' => 'x' ] ] ] );
        $this->store();
        ( new AddMailchimpContact() )->run(
            new Scope( [] ),
            self::contact(
                [
                    'double_opt_in' => true,
                    'last_name'     => '',
                    'tags'          => [],
                ]
            )
        );

        $this->assertCount( 1, $this->sent );
        $body = json_decode( $this->sent[0][1]['body'], true );
        $this->assertSame( 'pending', $body['status_if_new'] );
        $this->assertSame( [ 'FNAME' => 'Ann' ], $body['merge_fields'] );
    }

    public function test_a_customer_who_unsubscribed_from_the_store_is_skipped_without_a_call(): void {
        $this->mailchimp( [] );
        $this->store( true );
        $result = ( new AddMailchimpContact() )->run( new Scope( [] ), self::contact() );

        $this->assertSame( 'skipped', $result->status() );
        $this->assertStringContainsString( 'unsubscribed', $result->message() );
        $this->assertSame( [], $this->sent );
    }

    public function test_a_contact_mailchimp_wont_add_again_is_skipped(): void {
        $this->mailchimp(
            [
                [
                    400,
                    [
                        'title'  => 'Member In Compliance State',
                        'status' => 400,
                        'detail' => 'ann@example.com is already a list member in compliance state due to unsubscribe, bounce, or compliance review.',
                    ],
                ],
            ]
        );
        $this->store();
        $result = ( new AddMailchimpContact() )->run( new Scope( [] ), self::contact() );

        $this->assertSame( 'skipped', $result->status() );
        $this->assertCount( 1, $this->sent );
    }

    public function test_a_refused_key_is_kept_and_marked(): void {
        $this->mailchimp(
            [
                [
                    401,
                    [
                        'title'  => 'API Key Invalid',
                        'status' => 401,
                    ],
                ],
            ]
        );
        $this->store();
        $this->account();
        $result = ( new AddMailchimpContact() )->run( new Scope( [] ), self::contact() );

        $this->assertSame( 'failed', $result->status() );
        $this->assertStringContainsString( 'Update it', $result->message() );
        // The key stays, so the next run tries it again; the account only shows "Key needs updating".
        $this->assertSame( [], array_filter( $this->db->calls, fn( array $call ) => 'update' === $call[0] ) );
        $this->assertCount( 1, preg_grep( '/^yaymatik_refused_account_\d+$/', array_keys( $GLOBALS['yaymatik_test_options'] ?? [] ) ) );
    }

    public function test_a_busy_mailchimp_is_tried_again(): void {
        $this->mailchimp( [ [ 429, [ 'title' => 'Too Many Requests' ] ] ] );
        $this->store();
        $this->assertTrue( ( new AddMailchimpContact() )->run( new Scope( [] ), self::contact() )->retry() );
    }

    public function test_tags_need_the_contact_in_the_audience(): void {
        $this->mailchimp( [ [ 404, [ 'title' => 'Resource Not Found' ] ] ] );
        $this->store();
        $config = ( new AddMailchimpTags() )->sanitize( self::contact() );
        $result = ( new AddMailchimpTags() )->run( new Scope( [] ), $config );

        $this->assertSame( 'POST', $this->sent[0][1]['method'] );
        $this->assertSame( self::MEMBER . md5( 'ann@example.com' ) . '/tags', $this->sent[0][0] );
        $this->assertSame( 'failed', $result->status() );
        $this->assertStringContainsString( 'can’t find this email in the audience', $result->message() );
    }

    public function test_a_removed_account_says_so(): void {
        $this->mailchimp( [] );
        $this->db->results[] = null;
        $this->db->results[] = null;
        $result              = ( new AddMailchimpContact() )->run( new Scope( [] ), self::contact( [ 'email' => ' ann@example.com ' ] ) );

        $this->assertStringContainsString( 'connection was deleted', $result->message() );
        $this->assertSame( [], $this->sent );
    }

    public function test_adding_tags_needs_a_tag(): void {
        $config = ( new AddMailchimpTags() )->sanitize( self::contact( [ 'tags' => [ ' ' ] ] ) );
        $this->account();
        $this->assertSame( 'tags', ( new AddMailchimpTags() )->validate( $config )->get_error_data()['field'] ?? null );
    }
}
