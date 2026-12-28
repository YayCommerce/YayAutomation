<?php
namespace YayMatik\Tests\Unit\Core\Templates;

use PHPUnit\Framework\TestCase;
use YayMatik\Workflow\Core\Definition\GraphSchema;
use YayMatik\Workflow\Core\Definition\Validator;
use YayMatik\Workflow\Core\Templates\TemplateRegistry;
use YayMatik\Workflow\Extension\Register\Declaration;
use YayMatik\Workflow\ModuleRegistry;
use YayMatik\Workflow\Modules\WoocommerceModule;
use YayMatik\Workflow\Modules\YayMatikModule;

require_once dirname( __DIR__, 3 ) . '/Support/woocommerce-stubs.php';
require_once dirname( __DIR__, 3 ) . '/Support/order-util-stub.php';

/** The core templates are the ones in tests/fixtures/core-templates-*.json, and each saves and activates as is. */
final class CoreTemplatesTest extends TestCase {

    protected function setUp(): void {
        // Cart triggers ask for cart tracking before Activate.
        $GLOBALS['yaymatik_test_options'] = [ 'yaymatik_settings' => [ 'cart_tracking' => true ] ];
    }

    protected function tearDown(): void {
        $GLOBALS['yaymatik_test_options'] = [];
    }

    /** The loaded modules' templates: YayMatik Pro's 20 with its license, the free 9 in the free edition. */
    public function test_the_catalog_sends_the_golden_templates_of_its_edition(): void {
        $this->assertSame( self::golden( YAYMATIK_TEST_LITE ? 'lite' : 'pro' ), self::canonical( TemplateRegistry::core( ModuleRegistry::modules() ) ) );
    }

    public function test_the_free_modules_send_the_free_golden_templates(): void {
        $this->assertSame( self::golden( 'lite' ), self::canonical( TemplateRegistry::core( self::free() ) ) );
    }

    public function test_each_template_saves_and_can_be_activated_as_is(): void {
        foreach ( [ ModuleRegistry::modules(), self::free() ] as $modules ) {
            $templates = TemplateRegistry::core( $modules );
            $ids       = array_column( $templates, 'id' );
            $this->assertSame( array_unique( $ids ), $ids );
            foreach ( $templates as $template ) {
                $graph = GraphSchema::prepare( json_decode( (string) wp_json_encode( $template['graph'] ), true ) );
                $this->assertIsArray( $graph, $template['id'] );
                $this->assertSame(
                    [],
                    Validator::errors(
                        [
                            'name'   => $template['name'],
                            'status' => 'inactive',
                            'graph'  => $graph,
                        ]
                    ),
                    $template['id']
                );
                $this->assertContains( $template['category'], Declaration::TEMPLATE_CATEGORIES, $template['id'] );
                $this->assertMatchesRegularExpression( '/^[a-z_]+$/', $template['workflow'], $template['id'] );
            }
        }
    }

    private static function free(): array {
        return ModuleRegistry::from( [ YayMatikModule::class, WoocommerceModule::class ] );
    }

    /**
     * @param string $edition
     */
    private static function golden( string $edition ): string {
        return self::encode( json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . "/fixtures/core-templates-{$edition}.json" ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file.
    }

    /**
     * JSON as the app reads it, keys sorted.
     *
     * @param array $templates
     */
    private static function canonical( array $templates ): string {
        return self::encode( json_decode( (string) wp_json_encode( $templates ) ) );
    }

    /**
     * @param mixed $value Decoded JSON: objects stay objects, so `{}` and `[]` differ.
     */
    private static function encode( $value ): string {
        return (string) wp_json_encode( self::sorted( $value ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private static function sorted( $value ) {
        if ( is_array( $value ) ) {
            return array_map( [ self::class, 'sorted' ], $value );
        }
        if ( ! $value instanceof \stdClass ) {
            return $value;
        }
        $keys = array_keys( get_object_vars( $value ) );
        sort( $keys, SORT_STRING );
        $sorted = new \stdClass();
        foreach ( $keys as $key ) {
            $sorted->$key = self::sorted( $value->$key );
        }
        return $sorted;
    }
}
