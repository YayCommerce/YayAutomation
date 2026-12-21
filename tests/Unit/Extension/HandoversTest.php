<?php
namespace YayMatik\Tests\Unit\Extension;

use PHPUnit\Framework\TestCase;
use YayMatik\Extension\YayMatik;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Workflow\Core\Definition\WorkflowSettings;
use YayMatik\Workflow\Core\Steps\StepRegistry;
use YayMatik\Workflow\Extension\Register\Extensions;
use YayMatik\Workflow\Extension\Run\Handovers;
use YayMatik\Workflow\ModuleRegistry;

require_once dirname( __DIR__, 2 ) . '/Support/woocommerce-stubs.php';

/** Plugin features handed over to workflows: the map built on workflow change, and `YayMatik::is_replaced()` over it. check-extension covers a real site. */
final class HandoversTest extends TestCase {

    private const KEY = 'acme_points_expiring';

    /** @var array Class => property => value, put back after. */
    private $saved = [
        ModuleRegistry::class => [ 'modules', 'built' ],
        StepRegistry::class   => [ 'steps' ],
        Handovers::class      => [ 'hash', 'rebuilt', 'features', 'emails' ],
    ];

    /** @var mixed */
    private $wpdb;

    protected function setUp(): void {
        $GLOBALS['yaymatik_test_options'] = [];
        $this->wpdb                       = $GLOBALS['wpdb'] ?? null;
        $GLOBALS['wpdb']                  = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress here.
        foreach ( $this->saved as $class => $names ) {
            $this->saved[ $class ] = [];
            foreach ( $names as $name ) {
                $this->saved[ $class ][ $name ] = self::get( $class, $name );
            }
        }
        $core    = ModuleRegistry::modules();
        $modules = [];
        foreach ( Extensions::collect( array_keys( $core ), [ self::class, 'register' ] ) as $module ) {
            $modules[ $module->id() ] = $module;
        }
        self::set( ModuleRegistry::class, 'modules', $core + $modules );
        self::set( ModuleRegistry::class, 'built', null );
        self::set( StepRegistry::class, 'steps', null );
        self::set( Handovers::class, 'hash', null );
        self::set( Handovers::class, 'rebuilt', false );
        self::set( Handovers::class, 'features', null );
        self::set( Handovers::class, 'emails', null );
    }

    protected function tearDown(): void {
        foreach ( $this->saved as $class => $values ) {
            foreach ( $values as $name => $value ) {
                self::set( $class, $name, $value );
            }
        }
        $GLOBALS['wpdb']                  = $this->wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress here.
        $GLOBALS['yaymatik_test_options'] = [];
    }

    /**
     * Acme declares "points expiring", sent on its own trigger.
     *
     * @param object $registrar
     */
    public static function register( $registrar ): void {
        $module = $registrar->module(
            [
                'id'    => 'acme',
                'label' => 'Acme Rewards',
            ]
        );
        $module->trigger(
            'acme_points_expiring',
            [
                'label'       => 'Points expiring',
                'description' => 'Starts a week before a customer\'s points expire.',
                'category'    => 'customer',
                'provides'    => [ 'customer' ],
            ]
        );
        $module->feature(
            self::KEY,
            [
                'label'        => 'Points expiring email',
                'triggers'     => [ 'acme_points_expiring' ],
                'settings_url' => 'https://example.com/wp-admin/admin.php?page=acme',
                'draft'        => fn() => [
                    [
                        'id'   => 'trigger',
                        'step' => 'acme_points_expiring',
                    ],
                    [
                        'id'     => 'email',
                        'step'   => 'send_email',
                        'config' => [
                            'to'      => '{{ customer.email }}',
                            'subject' => 'Your points expire soon',
                        ],
                    ],
                ],
                'ideas'        => [ 'Send VIPs a bigger reminder' ],
            ]
        );
    }

    public function test_a_workflow_sends_the_feature_once_handed_over(): void {
        $map = Handovers::build( [ self::workflow( 1, [ self::KEY ] ), self::workflow( 2, [] ) ] );

        $this->assertSame( [ self::KEY => [ 1 ] ], $map['features'] );
    }

    public function test_two_workflows_both_send_it(): void {
        $map = Handovers::build( [ self::workflow( 1, [ self::KEY ] ), self::workflow( 2, [ self::KEY ] ) ] );

        $this->assertSame( [ self::KEY => [ 1, 2 ] ], $map['features'] );
    }

    public function test_a_workflow_edited_so_it_no_longer_sends_gives_the_feature_back(): void {
        $staff_only = self::workflow( 1, [ self::KEY ], 'acme_points_expiring', 'send_internal_email' );
        $other_tick = self::workflow( 2, [ self::KEY ], 'order_created' );

        $this->assertSame( [], Handovers::build( [ $staff_only, $other_tick ] )['features'] );
        $this->assertSame( [], Handovers::overlaps( $staff_only['graph'] ) );
        $this->assertSame( [ self::KEY ], Handovers::overlaps( self::workflow( 3, [] )['graph'] ) );
    }

    public function test_a_workflow_with_a_step_of_a_plugin_that_is_off_does_not_send_it(): void {
        $workflow                                       = self::workflow( 1, [ self::KEY ] );
        $workflow['graph']['nodes'][1]['data']['block'] = 'yayx_send_points_email';

        $this->assertSame( [], Handovers::build( [ $workflow ] )['features'] );
    }

    public function test_a_map_the_lock_is_busy_for_lets_the_plugin_send(): void {
        $GLOBALS['wpdb']->results = [ '0' ];

        $this->assertFalse( YayMatik::is_replaced( self::KEY ) );
    }

    public function test_is_replaced_reads_the_map_with_no_query(): void {
        update_option( Handovers::OPTION, Handovers::build( [ self::workflow( 1, [ self::KEY ] ) ] ) );

        $this->assertTrue( YayMatik::is_replaced( self::KEY ) );
        $this->assertFalse( YayMatik::is_replaced( 'acme_birthday' ) );
        $this->assertSame( [], $GLOBALS['wpdb']->calls );
    }

    public function test_a_map_built_for_other_features_is_rebuilt_from_the_active_workflows(): void {
        $map         = Handovers::build( [ self::workflow( 1, [ self::KEY ] ) ] );
        $map['hash'] = 'from an older version of the plugin';
        update_option( Handovers::OPTION, $map );
        $GLOBALS['wpdb']->results = [ '1', [ self::row( 4, [ self::KEY ] ) ] ];

        $this->assertTrue( YayMatik::is_replaced( self::KEY ) );
        $this->assertSame( [ self::KEY => [ 4 ] ], get_option( Handovers::OPTION )['features'] );
    }

    public function test_a_map_that_cannot_be_built_lets_the_plugin_send(): void {
        $GLOBALS['wpdb']->results    = [ '1' ];
        $GLOBALS['wpdb']->result     = [];
        $GLOBALS['wpdb']->last_error = 'Table is gone.';

        $this->assertFalse( YayMatik::is_replaced( self::KEY ) );
        $this->assertFalse( get_option( Handovers::OPTION ) );
    }

    public function test_a_feature_needs_a_label_and_its_triggers(): void {
        $declared = null;
        Extensions::collect(
            [],
            function ( $registrar ) use ( &$declared ) {
                $module   = $registrar->module(
                    [
                        'id'    => 'acme',
                        'label' => 'Acme Rewards',
                    ]
                );
                $declared = [
                    $module->feature( 'acme_birthday', [ 'label' => 'Birthday email' ] ),
                    $module->feature(
                        'birthday',
                        [
                            'label'    => 'Birthday email',
                            'triggers' => [ 'acme_birthday' ],
                        ]
                    ),
                    $module->feature(
                        'acme_birthday',
                        [
                            'label'    => 'Birthday email',
                            'triggers' => [ 'acme_birthday' ],
                        ]
                    ),
                ];
            }
        );

        $this->assertSame( [ false, false, true ], $declared );
    }

    public function test_upgrade_builds_the_draft_from_the_plugin(): void {
        $graph = Handovers::draft( self::KEY );

        $this->assertSame( [ 'acme_points_expiring', 'send_email' ], array_map( fn( array $node ) => $node['data']['block'], $graph['nodes'] ) );
        $this->assertSame( [ self::KEY ], Handovers::overlaps( $graph ) );
        $this->assertSame( 'unknown', Handovers::draft( 'acme_birthday' ) );
    }

    public function test_an_email_behind_a_condition_reaches_only_some_customers(): void {
        $only_vips = self::workflow( 1, [], 'acme_points_expiring', 'send_email', [ 'then' ] );
        $both      = self::workflow( 1, [], 'acme_points_expiring', 'send_email', [ 'then', 'otherwise' ] );

        $this->assertTrue( Handovers::of_workflow( $only_vips )[0]['conditional'] );
        $this->assertFalse( Handovers::of_workflow( $both )[0]['conditional'] );
        $this->assertFalse( Handovers::of_workflow( self::workflow( 1, [] ) )[0]['conditional'] );
        $this->assertSame( [ 'Send VIPs a bigger reminder' ], Handovers::of_workflow( $both )[0]['ideas'] );
    }

    public function test_settings_keep_the_run_limit_when_replaces_change(): void {
        $json = WorkflowSettings::with_replaces( '{"runLimit":{"perHour":5,"perDay":null}}', [ self::KEY, self::KEY ] );

        $this->assertSame(
            [
                'runLimit' => [
                    'perHour' => 5,
                    'perDay'  => null,
                ],
                'replaces' => [ self::KEY ],
            ],
            WorkflowSettings::read( $json )
        );
        $this->assertSame( [], WorkflowSettings::read( null )['replaces'] );
    }

    /**
     * An active workflow as `WorkflowStore::active()` gives it: the trigger, then one step.
     *
     * @param int      $id
     * @param string[] $replaces
     * @param string   $trigger
     * @param string   $step
     * @param string[] $branches A condition first, with the email on these branches.
     */
    private static function workflow( int $id, array $replaces, string $trigger = 'acme_points_expiring', string $step = 'send_email', array $branches = [] ): array {
        return [
            'id'       => (string) $id,
            'name'     => "Workflow {$id}",
            'status'   => 'active',
            'graph'    => $branches ? self::branched( $branches ) : self::graph( $trigger, $step ),
            'settings' => WorkflowSettings::read( wp_json_encode( [ 'replaces' => $replaces ] ) ),
        ];
    }

    /**
     * The same workflow as its table row.
     *
     * @param int      $id
     * @param string[] $replaces
     */
    private static function row( int $id, array $replaces ): array {
        return [
            'id'              => (string) $id,
            'name'            => "Workflow {$id}",
            'status'          => 'active',
            'live_graph'      => wp_json_encode( self::graph( 'acme_points_expiring', 'send_email' ) ),
            'live_layout'     => null,
            'settings'        => wp_json_encode( [ 'replaces' => $replaces ] ),
            'updated_at'      => '2026-12-21 10:00:00',
            'activated_at'    => '2026-12-21 10:00:00',
            'last_version_at' => null,
        ];
    }

    /**
     * @param string $trigger
     * @param string $step
     */
    private static function graph( string $trigger, string $step ): array {
        $node = fn( string $id, string $kind, string $block, array $config ) => [
            'id'       => $id,
            'kind'     => $kind,
            'position' => [
                'x' => 0,
                'y' => 0,
            ],
            'data'     => [
                'block'  => $block,
                'config' => $config,
            ],
        ];
        return [
            'nodes' => [
                $node( 't', 'trigger', $trigger, [] ),
                $node(
                    'e',
                    'action',
                    $step,
                    [
                        'to'      => '{{ customer.email }}',
                        'subject' => 'Your points expire soon',
                    ]
                ),
            ],
            'edges' => [
                [
                    'id'     => 't-e',
                    'source' => 't',
                    'target' => 'e',
                ],
            ],
        ];
    }

    /**
     * Trigger → condition → an email on each of `$branches`.
     *
     * @param string[] $branches
     */
    private static function branched( array $branches ): array {
        $graph                       = self::graph( 'acme_points_expiring', 'send_email' );
        $email                       = $graph['nodes'][1];
        $graph['nodes'][1]           = [
            'id'       => 'c',
            'kind'     => 'condition',
            'position' => $email['position'],
            'data'     => [
                'block'  => 'condition',
                'config' => [
                    'match' => 'all',
                    'rules' => [],
                ],
            ],
        ];
        $graph['edges'][0]['target'] = 'c';
        foreach ( $branches as $branch ) {
            $graph['nodes'][] = [ 'id' => "e-{$branch}" ] + $email;
            $graph['edges'][] = [
                'id'           => "c-{$branch}",
                'source'       => 'c',
                'target'       => "e-{$branch}",
                'sourceHandle' => $branch,
            ];
        }
        return $graph;
    }

    /**
     * @param string $class_name
     * @param string $name
     */
    private static function get( string $class_name, string $name ) {
        $property = new \ReflectionProperty( $class_name, $name );
        $property->setAccessible( true );
        return $property->getValue();
    }

    /**
     * @param string $class_name
     * @param string $name
     * @param mixed  $value
     */
    private static function set( string $class_name, string $name, $value ): void {
        $property = new \ReflectionProperty( $class_name, $name );
        $property->setAccessible( true );
        $property->setValue( null, $value );
    }
}
