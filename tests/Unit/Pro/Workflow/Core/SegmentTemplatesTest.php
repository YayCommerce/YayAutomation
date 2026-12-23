<?php
namespace YayMatik\Tests\Unit\Pro\Workflow\Core;

use PHPUnit\Framework\TestCase;
use YayMatik\Pro\Workflow\Core\Segments\SegmentStore;
use YayMatik\Pro\Workflow\Core\Segments\SegmentTemplates;
use YayMatik\Tests\Support\FakeWpdb;
use YayMatik\Workflow\Core\Data\DataRegistry;
use YayMatik\Workflow\Core\Data\FieldSource;
use YayMatik\Workflow\Core\Query\Compiler;
use YayMatik\Workflow\Core\Query\CustomerEntity;
use YayMatik\Workflow\Core\Steps\StepRegistry;
use YayMatik\Workflow\Extension\Health\Diagnostics;
use YayMatik\Workflow\Extension\Register\Extensions;
use YayMatik\Workflow\ModuleRegistry;

require_once dirname( __DIR__, 4 ) . '/Support/woocommerce-stubs.php';
require_once dirname( __DIR__, 4 ) . '/Support/order-util-stub.php';

/** A plugin's segment templates: shown beside core's when their rules check, its own field filtered by the custom field it names. */
final class SegmentTemplatesTest extends TestCase {

    /** @var array Class => property => value, put back after. */
    private $saved = [
        ModuleRegistry::class => [ 'modules', 'built' ],
        StepRegistry::class   => [ 'steps' ],
        DataRegistry::class   => [ 'items', 'entities' ],
        SegmentStore::class   => [ 'all' ],
        Diagnostics::class    => [ 'recorded', 'cut' ],
    ];

    /** @var array */
    private $filters = [];

    /** @var mixed */
    private $wpdb;

    protected function setUp(): void {
        $GLOBALS['yaymatik_test_options'] = [];
        $this->filters                    = $GLOBALS['yaymatik_test_filters'] ?? [];
        $this->wpdb                       = $GLOBALS['wpdb'] ?? null;
        $GLOBALS['wpdb']                  = new FakeWpdb(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress here.
        $GLOBALS['wpdb']->result          = [];
        ( new \ReflectionProperty( CustomerEntity::class, 'collations' ) )->setValue( null, [ 'wp_wc_orders.billing_email' => 'utf8mb4_unicode_520_ci' ] );
        foreach ( $this->saved as $class => $names ) {
            $this->saved[ $class ] = [];
            foreach ( $names as $name ) {
                $this->saved[ $class ][ $name ] = self::get( $class, $name );
            }
        }
        self::set( Diagnostics::class, 'recorded', [] );
        $core    = ModuleRegistry::modules();
        $modules = [];
        foreach ( Extensions::collect( array_keys( $core ), [ self::class, 'register' ] ) as $module ) {
            $modules[ $module->id() ] = $module;
        }
        self::set( ModuleRegistry::class, 'modules', $core + $modules );
        self::set( ModuleRegistry::class, 'built', null );
        self::set( StepRegistry::class, 'steps', null );
        self::set( DataRegistry::class, 'items', null );
        self::set( DataRegistry::class, 'entities', null );
    }

    protected function tearDown(): void {
        ( new \ReflectionProperty( CustomerEntity::class, 'collations' ) )->setValue( null, [] );
        foreach ( $this->saved as $class => $values ) {
            foreach ( $values as $name => $value ) {
                self::set( $class, $name, $value );
            }
        }
        $GLOBALS['yaymatik_test_filters'] = $this->filters;
        $GLOBALS['wpdb']                  = $this->wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- no WordPress here.
        $GLOBALS['yaymatik_test_options'] = [];
    }

    /**
     * @param string $field
     * @param string $operator
     * @param string $value
     */
    private static function rule( string $field, string $operator, string $value ): array {
        return [
            'field'     => $field,
            'operator'  => $operator,
            'value'     => $value,
            'valueType' => 'value',
        ];
    }

    /**
     * Acme stores a tier in a custom field and offers a group on it, one on a field that isn't there, and one with no rules.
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
        $module->data_fields(
            'customer',
            [
                'acme_tier' => [
                    'label'     => 'Tier',
                    'type'      => 'string',
                    'value'     => fn() => 'gold',
                    'user_meta' => 'acme_tier',
                ],
                'acme_note' => [
                    'label' => 'Note',
                    'type'  => 'string',
                    'value' => fn() => '',
                ],
            ]
        );
        $module->segment_template(
            'acme_gold',
            [
                'label'       => 'Gold members',
                'description' => 'In the Gold tier.',
                'rules'       => [ self::rule( 'customer.acme_tier', 'equal', 'gold' ) ],
            ]
        );
        $module->segment_template(
            'acme_noted',
            [
                'label' => 'Noted',
                'rules' => [ self::rule( 'customer.acme_note', 'equal', 'x' ) ],
            ]
        );
        $module->segment_template( 'acme_empty', [ 'label' => 'Everyone' ] );
    }

    public function test_a_plugin_template_whose_rules_check_follows_cores(): void {
        $templates = SegmentTemplates::all();
        $this->assertSame( [ 'vip', 'lapsed', 'first_time', 'repeat', 'acme_gold' ], array_column( $templates, 'id' ) );
        $this->assertSame(
            [
                'id'          => 'acme_gold',
                'label'       => 'Gold members',
                'description' => 'In the Gold tier.',
                'plugin'      => 'Acme Rewards',
                'match'       => 'all',
                'rules'       => [ self::rule( 'customer.acme_tier', 'equal', 'gold' ) ],
            ],
            end( $templates )
        );
        $this->assertSame( '', $templates[0]['plugin'] );
    }

    public function test_a_template_with_no_rules_is_refused_when_declared(): void {
        $this->assertContains(
            [
                'module'   => 'acme',
                'callback' => 'segment template acme_empty',
                'message'  => '"rules" must be a list of rules.',
            ],
            array_map( fn( array $entry ) => array_intersect_key( $entry, array_flip( [ 'module', 'callback', 'message' ] ) ), Diagnostics::recorded() )
        );
    }

    public function test_a_field_with_user_meta_filters_on_that_custom_field_of_the_account(): void {
        $compiler             = new Compiler(
            new CustomerEntity( true, array_fill_keys( [ 'orders', 'addresses', 'operational', 'meta', 'posts', 'postmeta', 'users', 'usermeta' ], 'x' ), 'wp_capabilities', [], [], fn() => 'utf8mb4_unicode_520_ci' ),
            [ FieldSource::entity( 'customer' ), 'field' ],
            new \DateTimeZone( 'UTC' )
        );
        list( $sql, $params ) = $compiler->count( [ 'rules' => [ self::rule( 'customer.acme_tier', 'equal', 'gold' ) ] ] );
        $this->assertContains( 'acme_tier', $params );
        $this->assertContains( 'gold', $params );
        $this->assertStringContainsString( 'b.user_id', $sql );
    }

    /**
     * @param string $class_name
     * @param string $name
     * @return mixed
     */
    private static function get( string $class_name, string $name ) {
        return ( new \ReflectionProperty( $class_name, $name ) )->getValue();
    }

    /**
     * @param string $class_name
     * @param string $name
     * @param mixed  $value
     */
    private static function set( string $class_name, string $name, $value ): void {
        ( new \ReflectionProperty( $class_name, $name ) )->setValue( null, $value );
    }
}
