<?php
namespace YayMatik\Tests\Unit\Core\Apps;

use PHPUnit\Framework\TestCase;
use YayMatik\Engine\API\IntegrationRoutes;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Utils\SecretBox;
use YayMatik\Workflow\Core\Apps\AppType;
use YayMatik\Workflow\Core\Apps\RemoteLists;

/** A service's lists for a step's dropdown: cached an hour per account, Refresh asks again, errors aren't kept. */
final class RemoteListsTest extends TestCase {

    /** @var FakeWpdb */
    private $db;

    /** @var callable */
    private $types;

    /** @var ListApp */
    private $app;

    protected function setUp(): void {
        $this->db        = new FakeWpdb();
        $GLOBALS['wpdb'] = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress here.
        $this->app       = new ListApp();
        $this->types     = fn( array $types ) => array_merge( $types, [ $this->app ] );
        add_filter( 'yaymatik_app_types', $this->types );
        $GLOBALS['yaymatik_test_transients'] = [];
    }

    protected function tearDown(): void {
        remove_filter( 'yaymatik_app_types', $this->types );
        $GLOBALS['wpdb']                     = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the bootstrap's empty one.
        $GLOBALS['yaymatik_test_transients'] = [];
    }

    /**
     * The account row AccountStore::find() reads next.
     *
     * @param string $updated_at
     * @param string $app
     */
    private function account( string $updated_at = '2026-12-01 10:00:00', string $app = 'list_app' ): void {
        $this->db->results[] = [
            'id'         => '7',
            'app'        => $app,
            'label'      => 'Acme workspace',
            'secret'     => SecretBox::seal( 'xoxb-token' ),
            'meta'       => '{}',
            'created_at' => '2026-12-01 10:00:00',
            'updated_at' => $updated_at,
        ];
    }

    public function test_the_list_is_read_once_an_hour_until_refresh(): void {
        $this->account();
        $first = RemoteLists::get( 'list_app', 'channels', 7 );
        $this->account();
        $again = RemoteLists::get( 'list_app', 'channels', 7 );

        $this->assertSame(
            [
                [
                    'value' => 'C1',
                    'label' => '#orders',
                    'hint'  => '12 members',
                ],
                [
                    'value' => 'C2',
                    'label' => 'C2',
                    'hint'  => '',
                ],
            ],
            $first,
            'items without a value are dropped; no label reads as the value'
        );
        $this->assertSame( $first, $again );
        $this->assertSame( 1, $this->app->calls, 'the second read comes from the cache' );
        $this->assertSame( [ 'xoxb-token' ], $this->app->secrets, 'the app gets the opened secret' );

        $this->account();
        RemoteLists::get( 'list_app', 'channels', 7, true );
        $this->assertSame( 2, $this->app->calls, 'Refresh asks the service again' );
    }

    public function test_an_account_saved_since_reads_the_list_again(): void {
        $this->account();
        RemoteLists::get( 'list_app', 'channels', 7 );
        $this->account( '2026-12-02 09:00:00' );
        RemoteLists::get( 'list_app', 'channels', 7 );

        $this->assertSame( 2, $this->app->calls );
    }

    public function test_a_refused_read_says_why_and_is_not_kept(): void {
        $this->app->fail = true;
        $this->account();
        $error = RemoteLists::get( 'list_app', 'channels', 7 );

        $this->assertInstanceOf( \WP_Error::class, $error );
        $this->assertSame( 'The bot has a webhook set.', $error->get_error_message() );
        $this->assertSame( [], $GLOBALS['yaymatik_test_transients'] );
    }

    public function test_an_unknown_list_or_another_apps_account_is_refused(): void {
        $this->account();
        $unknown = RemoteLists::get( 'list_app', 'nope', 7 );
        $this->account( '2026-12-01 10:00:00', 'other_app' );
        $other = RemoteLists::get( 'list_app', 'channels', 7 );

        $this->assertSame( 'yaymatik_unknown_list', $unknown->get_error_code() );
        $this->assertSame( 'yaymatik_account_not_found', $other->get_error_code() );
        $this->assertSame( 0, $this->app->calls );
    }

    public function test_the_route_passes_app_list_account_and_refresh(): void {
        $this->account();
        $items = IntegrationRoutes::get_instance()->remote_list(
            new \WP_REST_Request(
                [
                    'app'     => 'list_app',
                    'list'    => 'channels',
                    'account' => '7',
                    'refresh' => '1',
                ]
            )
        );

        $this->assertSame( 'C1', $items[0]['value'] );
        $this->assertSame( 1, $this->app->calls );
    }
}

/** An app with one list, `channels`, that counts its reads. */
final class ListApp extends AppType {

    /** @var int */
    public $calls = 0;

    /** @var string[] */
    public $secrets = [];

    /** @var bool */
    public $fail = false;

    public function id(): string {
        return 'list_app';
    }

    public function label(): string {
        return 'List app';
    }

    public function description(): string {
        return '';
    }

    public function icon(): string {
        return 'hash';
    }

    public function kind(): string {
        return 'service';
    }

    public function used_in(): string {
        return '';
    }

    public function secret_label(): string {
        return 'Bot token';
    }

    public function check( string $secret, array $meta ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- same signature as the app type.
        return [
            'ok'      => true,
            'message' => '',
        ];
    }

    /**
     * @param string $list
     * @param string $secret
     * @param array  $meta
     */
    public function remote_list( string $list, string $secret, array $meta ) {
        if ( 'channels' !== $list ) {
            return parent::remote_list( $list, $secret, $meta );
        }
        ++$this->calls;
        $this->secrets[] = $secret;
        if ( $this->fail ) {
            return new \WP_Error( 'list_failed', 'The bot has a webhook set.' );
        }
        return [
            [
                'value' => 'C1',
                'label' => '#orders',
                'hint'  => '12 members',
            ],
            [ 'value' => 'C2' ],
            [ 'label' => 'No value' ],
        ];
    }
}
