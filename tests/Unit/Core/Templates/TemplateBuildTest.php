<?php
namespace YayMatik\Tests\Unit\Core\Templates;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\SpyTemplate;
use YayMatik\Tests\Support\SpyTemplateModule;
use YayMatik\Workflow\Core\Data\DataRegistry;
use YayMatik\Workflow\Core\Definition\GraphSchema;
use YayMatik\Workflow\Core\Definition\Validator;
use YayMatik\Workflow\Core\Steps\StepRegistry;
use YayMatik\Workflow\Core\Templates\SimilarWorkflows;
use YayMatik\Workflow\Core\Templates\TemplateRegistry;
use YayMatik\Workflow\Extension\Health\StepIndex;
use YayMatik\Workflow\ModuleRegistry;

require_once dirname( __DIR__, 3 ) . '/Support/woocommerce-stubs.php';

/** A core template's chain is built only when the catalog is sent: never by a registry rebuild, create or the Activate warning. */
final class TemplateBuildTest extends TestCase {

    private const STATE = [
        ModuleRegistry::class => [ 'modules', 'built' ],
        StepRegistry::class   => [ 'steps' ],
        DataRegistry::class   => [ 'items', 'entities' ],
        StepIndex::class      => [ 'stored' ],
    ];

    /** @var array Class => property => value, put back after. */
    private $saved = [];

    /** @var array */
    private $filters;

    protected function setUp(): void {
        $this->filters = $GLOBALS['yaymatik_test_filters'] ?? [];
        foreach ( self::STATE as $class => $names ) {
            foreach ( $names as $name ) {
                $this->saved[ $class ][ $name ] = self::property( $class, $name )->getValue();
            }
        }
        add_filter( 'yaymatik_modules', fn( array $modules ) => array_merge( $modules, [ SpyTemplateModule::class ] ) );
        foreach ( self::STATE as $class => $names ) {
            foreach ( $names as $name ) {
                self::property( $class, $name )->setValue( null, null );
            }
        }
        SpyTemplate::$built = 0;
    }

    protected function tearDown(): void {
        foreach ( $this->saved as $class => $values ) {
            foreach ( $values as $name => $value ) {
                self::property( $class, $name )->setValue( null, $value );
            }
        }
        $GLOBALS['yaymatik_test_filters'] = $this->filters;
        $GLOBALS['yaymatik_test_options'] = [];
    }

    /**
     * @param string $class_name
     * @param string $name
     */
    private static function property( string $class_name, string $name ): \ReflectionProperty {
        $property = new \ReflectionProperty( $class_name, $name );
        $property->setAccessible( true );
        return $property;
    }

    public function test_only_the_catalog_builds_a_core_template(): void {
        // A rebuild: modules() also refreshes the step index.
        $this->assertArrayHasKey( 'spy', ModuleRegistry::modules() );
        StepRegistry::all();
        $this->assertSame(
            [
                'workflow' => 'spy',
                'together' => false,
            ],
            TemplateRegistry::group( SpyTemplate::ID )
        );
        $this->assertSame( SpyTemplate::ID, Validator::prepare_new( [ 'template' => SpyTemplate::ID ] )['template'] );
        $workflow = [
            'id'       => '1',
            'status'   => 'active',
            'settings' => [ 'template' => SpyTemplate::ID ],
            'graph'    => GraphSchema::blank(),
        ];
        $this->assertSame( [ '2' ], array_column( SimilarWorkflows::among( $workflow, [ [ 'id' => '2' ] + $workflow ] ), 'id' ) );
        $this->assertSame( 0, SpyTemplate::$built );

        $this->assertContains( SpyTemplate::ID, array_column( TemplateRegistry::to_client(), 'id' ) );
        $this->assertSame( 1, SpyTemplate::$built );
    }
}
