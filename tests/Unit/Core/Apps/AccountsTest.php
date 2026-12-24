<?php
namespace YayMatik\Tests\Unit\Core\Apps;

use PHPUnit\Framework\TestCase;
use YayMatik\Engine\API\IntegrationRoutes;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Utils\SecretBox;
use YayMatik\Workflow\Core\Apps\Accounts;
use YayMatik\Workflow\Core\Apps\AppType;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Steps\Action;
use YayMatik\Workflow\Core\Steps\Field;
use YayMatik\Workflow\Core\Steps\StepRegistry;
use YayMatik\Workflow\Core\Steps\StepResult;

/** Saved accounts: the secret box, "Re-enter the key" after a site move, no secret in any answer, and delete while in use. */
final class AccountsTest extends TestCase {

    private const SECRET = 'sk_live_0123456789abcdef';

    /** @var FakeWpdb */
    private $db;

    /** @var callable */
    private $types;

    /** @var \ReflectionProperty */
    private $steps;

    /** @var array */
    private $before;

    protected function setUp(): void {
        $this->db        = new FakeWpdb();
        $GLOBALS['wpdb'] = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress here.
        $this->types     = fn( array $types ) => array_merge( $types, [ new TestApp() ] );
        add_filter( 'yaymatik_app_types', $this->types );
        $this->steps = new \ReflectionProperty( StepRegistry::class, 'steps' );
        $this->steps->setAccessible( true );
        $this->before = StepRegistry::all();
        $this->steps->setValue( null, $this->before + [ 'test_send' => new TestAccountStep() ] );
    }

    protected function tearDown(): void {
        remove_filter( 'yaymatik_app_types', $this->types );
        $this->steps->setValue( null, $this->before );
        $GLOBALS['wpdb'] = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the bootstrap's empty one.
        unset( $GLOBALS['yaymatik_test_salt'] );
    }

    private static function row( string $sealed, int $id = 7 ): array {
        return [
            'id'         => (string) $id,
            'app'        => 'test_app',
            'label'      => 'Shipping API',
            'secret'     => $sealed,
            'meta'       => '{"header":"X-API-Key"}',
            'created_at' => '2026-12-01 10:00:00',
            'updated_at' => '2026-12-01 10:00:00',
        ];
    }

    /**
     * A workflows-table row whose live graph has the test step set to an account.
     *
     * @param int    $account
     * @param string $name
     */
    private static function workflow( int $account, string $name ): array {
        return [
            'id'           => '3',
            'name'         => $name,
            'status'       => 'active',
            'live_graph'   => wp_json_encode( self::graph( $account ) ),
            'live_layout'  => null,
            'updated_at'   => '2026-12-01 10:00:00',
            'activated_at' => '2026-12-01 10:00:00',
            'settings'     => null,
        ];
    }

    /**
     * @param int    $account
     * @param string $step
     */
    private static function graph( int $account, string $step = 'test_send' ): array {
        return [
            'nodes' => [
                [
                    'id'   => 'n1',
                    'kind' => 'action',
                    'data' => [
                        'block'  => $step,
                        'config' => [ 'account' => $account ],
                    ],
                ],
            ],
            'edges' => [],
        ];
    }

    public function test_a_sealed_secret_opens_to_the_same_text_and_shows_only_its_last_4(): void {
        $sealed = SecretBox::seal( self::SECRET );

        $this->assertStringNotContainsString( self::SECRET, $sealed );
        $this->assertSame( self::SECRET, SecretBox::open( $sealed ) );
        $this->assertSame( 'cdef', SecretBox::last4( self::SECRET ) );
        $this->assertSame( '', SecretBox::last4( 'short' ), 'a short secret shows nothing' );
    }

    public function test_after_the_salts_change_the_account_says_re_enter_the_key(): void {
        $sealed                        = SecretBox::seal( self::SECRET );
        $GLOBALS['yaymatik_test_salt'] = 'moved-site';
        $this->db->results             = [ [ self::row( $sealed ) ], [] ];

        $account = IntegrationRoutes::get_instance()->list_accounts( new \WP_REST_Request( [ 'app' => 'test_app' ] ) )[0];

        $this->assertNull( SecretBox::open( $sealed ) );
        $this->assertSame( 'reenter', $account['status'] );
        $this->assertSame( '', $account['last4'] );
    }

    public function test_no_answer_carries_the_secret(): void {
        $body = [
            'app'    => 'test_app',
            'label'  => 'Shipping API',
            'secret' => self::SECRET,
            'fields' => [ 'header' => 'X-API-Key' ],
        ];
        $routes = IntegrationRoutes::get_instance();

        $this->db->results = [ self::row( SecretBox::seal( self::SECRET ) ) ];
        $created           = $routes->create_account( new \WP_REST_Request( $body ) );
        $sealed            = $this->db->calls[0][2]['secret'];
        $this->assertSame( self::SECRET, SecretBox::open( $sealed ), 'stored sealed' );

        $this->db->results = [ [ self::row( $sealed ) ], [] ];
        $listed            = $routes->list_accounts( new \WP_REST_Request( [ 'app' => 'test_app' ] ) );
        $this->db->results = [ self::row( $sealed ), self::row( $sealed ), [] ];
        $updated           = $routes->update_account( new \WP_REST_Request( [ 'id' => 7 ] + $body ) );
        $this->db->results = [ self::row( $sealed ) ];
        $checked           = $routes->check_account( new \WP_REST_Request( [ 'id' => 7 ] ) );

        foreach ( [ $created, $listed, $updated, $checked ] as $answer ) {
            $json = (string) wp_json_encode( $answer );
            $this->assertStringNotContainsString( self::SECRET, $json );
            $this->assertStringNotContainsString( $sealed, $json );
        }
        $this->assertSame( 'cdef', $listed[0]['last4'] );
        $this->assertTrue( $checked['ok'] );
    }

    public function test_a_blank_name_takes_the_one_the_check_gives(): void {
        $this->db->results = [ self::row( SecretBox::seal( self::SECRET ) ) ];
        Accounts::create(
            [
                'app'    => 'test_app',
                'label'  => ' ',
                'secret' => self::SECRET,
                'fields' => [ 'header' => 'X-API-Key' ],
            ]
        );
        $this->assertSame( 'Named by the app', $this->db->calls[0][2]['label'] );

        $refused = Accounts::create(
            [
                'app'    => 'test_app',
                'secret' => self::SECRET,
            ]
        );
        $this->assertSame( 'yaymatik_account_check_failed', $refused->get_error_code(), 'a failed check says why before the name is asked for' );
    }

    public function test_a_refused_key_shows_needs_updating_until_a_check_takes_it(): void {
        $sealed = SecretBox::seal( self::SECRET );
        Accounts::refused( 7, $sealed );
        $this->db->results = [ [ self::row( $sealed ) ], [] ];
        $this->assertSame( 'refused', Accounts::all()[0]['status'] );

        $this->db->results = [ self::row( $sealed ) ];
        Accounts::check( [ 'fields' => [ 'header' => 'X-API-Key' ] ], 7 );
        $this->assertFalse( get_option( 'yaymatik_refused_account_7' ) );
    }

    public function test_an_account_in_use_is_not_deleted_and_the_workflows_are_named(): void {
        $this->db->results = [ self::row( SecretBox::seal( self::SECRET ) ), [ self::workflow( 7, 'Order alert' ) ] ];

        $deleted = IntegrationRoutes::get_instance()->delete_account( new \WP_REST_Request( [ 'id' => 7 ] ) );

        $this->assertInstanceOf( \WP_Error::class, $deleted );
        $this->assertSame( 409, $deleted->get_error_data()['status'] );
        $this->assertStringContainsString( 'Order alert', $deleted->get_error_message() );
        $this->assertSame(
            [
				[
					'id'   => '3',
					'name' => 'Order alert',
				],
			],
            $deleted->get_error_data()['workflows']
        );
        $this->assertSame( [], array_filter( $this->db->calls, fn( array $call ) => 'delete' === $call[0] ), 'nothing deleted' );
    }

    public function test_an_account_only_a_waiting_run_still_uses_is_not_deleted(): void {
        $pinned            = [
            'workflow_id' => '3',
            'graph'       => wp_json_encode( self::graph( 7 ) ),
        ];
        $this->db->results = [ self::row( SecretBox::seal( self::SECRET ) ), [ self::workflow( 8, 'Order alert' ) ], [ $pinned ] ];

        $deleted = IntegrationRoutes::get_instance()->delete_account( new \WP_REST_Request( [ 'id' => 7 ] ) );

        $this->assertInstanceOf( \WP_Error::class, $deleted );
        $this->assertSame( 'Order alert', $deleted->get_error_data()['workflows'][0]['name'] );
    }

    public function test_a_step_whose_plugin_is_off_still_holds_its_account(): void {
        $row               = [ 'live_graph' => wp_json_encode( self::graph( 7, 'gone_step' ) ) ] + self::workflow( 8, 'Old alert' );
        $this->db->results = [ self::row( SecretBox::seal( self::SECRET ) ), [ $row ] ];

        $deleted = IntegrationRoutes::get_instance()->delete_account( new \WP_REST_Request( [ 'id' => 7 ] ) );

        $this->assertInstanceOf( \WP_Error::class, $deleted );
    }

    public function test_a_rename_alone_keeps_the_saved_fields(): void {
        $row               = self::row( SecretBox::seal( self::SECRET ) );
        $this->db->results = [ $row, $row, [] ];

        IntegrationRoutes::get_instance()->update_account(
            new \WP_REST_Request(
                [
                    'id'    => 7,
                    'label' => 'Renamed',
                ]
            )
        );

        $update = array_values( array_filter( $this->db->calls, fn( array $call ) => 'update' === $call[0] ) )[0];
        $this->assertSame( 'Renamed', $update[2]['label'] );
        $this->assertSame( '{"header":"X-API-Key"}', $update[2]['meta'] );
        $this->assertArrayNotHasKey( 'secret', $update[2], 'the key is kept' );
    }

    public function test_an_account_its_step_hides_is_not_in_use(): void {
        $graph                                      = self::graph( 7 );
        $graph['nodes'][0]['data']['config']['via'] = 'url';
        $this->db->results                          = [ self::row( SecretBox::seal( self::SECRET ) ), [ [ 'live_graph' => wp_json_encode( $graph ) ] + self::workflow( 7, 'Order alert' ) ] ];

        $this->assertSame( [ 'deleted' => true ], IntegrationRoutes::get_instance()->delete_account( new \WP_REST_Request( [ 'id' => 7 ] ) ) );
    }

    public function test_an_account_no_workflow_uses_is_deleted(): void {
        $this->db->results = [ self::row( SecretBox::seal( self::SECRET ) ), [ self::workflow( 8, 'Other' ) ] ];

        $deleted = IntegrationRoutes::get_instance()->delete_account( new \WP_REST_Request( [ 'id' => 7 ] ) );

        $this->assertSame( [ 'deleted' => true ], $deleted );
    }

    public function test_an_account_field_takes_only_an_account_of_its_app(): void {
        $field = Field::account( 'Account', 'test_app' );

        $this->assertNull( $field->sanitize( '' ) );
        $this->assertSame( 7, $field->sanitize( '7' ) );
        $this->db->results = [ self::row( 'x' ) ];
        $this->assertNull( $field->validate( 7 ) );
        $this->db->results = [ [ 'app' => 'other_app' ] + self::row( 'x' ) ];
        $this->assertNotNull( $field->validate( 7 ) );
        $this->assertSame( 'test_app', $field->to_array()['app'] );
    }
}

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- the test's own app and step.

/** An app whose check needs a header name. */
final class TestApp extends AppType {

    public function id(): string {
        return 'test_app';
    }

    public function label(): string {
        return 'Test app';
    }

    public function description(): string {
        return '';
    }

    public function icon(): string {
        return 'key-round';
    }

    public function kind(): string {
        return self::KIND_API;
    }

    public function used_in(): string {
        return '';
    }

    public function secret_label(): string {
        return 'API key';
    }

    public function fields(): array {
        return [ 'header' => [ 'label' => 'Key header' ] ];
    }

    public function check( string $secret, array $meta ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- same signature as the app type.
        return [
            'ok'      => '' !== ( $meta['header'] ?? '' ),
            'message' => 'Checked.',
            'label'   => 'Named by the app',
        ];
    }
}

/** An action that signs in with a test app account. */
final class TestAccountStep extends Action {

    public function id(): string {
        return 'test_send';
    }

    public function label(): string {
        return 'Send';
    }

    public function description(): string {
        return '';
    }

    public function icon(): string {
        return 'send';
    }

    public function fields(): array {
        return [
            Field::select(
                'via',
                'Via',
                [
                    'account' => 'Account',
                    'url'     => 'URL',
                ]
            ),
            Field::account( 'Account', 'test_app' )->show_if( 'via', [ null, '', 'account' ] ),
        ];
    }

    public function summary(): string {
        return '';
    }

    public function category(): string {
        return self::CATEGORY_ORDER;
    }

    public function requires(): array {
        return [];
    }

    public function run( Scope $scope, array $config ): StepResult { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- never run.
        return StepResult::ok( [] );
    }
}
