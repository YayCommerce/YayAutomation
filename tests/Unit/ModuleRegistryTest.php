<?php
namespace YayMatik\Tests\Unit;

use PHPUnit\Framework\TestCase;
use YayMatik\Tests\Support\FakeCondition;
use YayMatik\Tests\Support\FakeModule;
use YayMatik\Tests\Support\YayMatikModuleCopy;
use YayMatik\Workflow\Conditions\Criteria;
use YayMatik\Workflow\Core\Data\DataRegistry;
use YayMatik\Workflow\Core\Definition\ProCatalog;
use YayMatik\Workflow\DataItems\SiteData;
use YayMatik\Workflow\Extension\Health\Diagnostics;
use YayMatik\Workflow\ModuleRegistry;
use YayMatik\Workflow\Modules\Module;
use YayMatik\Workflow\Modules\WoocommerceModule;
use YayMatik\Workflow\Modules\YayMatikModule;
use YayMatik\Workflow\Core\Steps\StepRegistry;

require_once dirname( __DIR__ ) . '/Support/woocommerce-stubs.php';

/** Which modules load, what they register, and their logos. */
final class ModuleRegistryTest extends TestCase {

    private const FREE = [ YayMatikModule::class, WoocommerceModule::class ];

    private const STEPS = [
        'interval',
        'run_failed',
        'called_by',
        'manual',
        'order_created',
        'order_status_changed',
        'order_paid',
        'order_refunded',
        'order_note_added',
        'cart_abandoned',
        'checkout_abandoned',
        'customer_account_created',
        'customer_tag_added',
        'review_posted',
        'product_low_stock',
        'product_out_of_stock',
        'product_back_in_stock',
        'send_email',
        'send_internal_email',
        'change_order_status',
        'add_order_note',
        'add_order_tag',
        'remove_order_tag',
        'add_customer_tag',
        'remove_customer_tag',
        'unsubscribe_customer',
        'generate_coupon',
        'find_coupon',
        'get_coupons',
        'get_customers',
        'get_orders',
        'get_products',
        'condition',
        'wait',
        'call_workflow',
        'set_variable',
        'stop',
        'switch',
        'for_each',
        'stop_waiting_runs',
    ];

    /** @var callable|null */
    private $filter = null;

    protected function tearDown(): void {
        if ( $this->filter ) {
            remove_filter( 'yaymatik_modules', $this->filter );
        }
    }

    public function test_free_set_registers_todays_steps_and_data(): void {
        $modules = ModuleRegistry::from( self::FREE );

        $this->assertSame( [ 'yaymatik', 'woocommerce' ], array_keys( $modules ) );
        $this->assertEqualsCanonicalizing( self::STEPS, array_keys( ModuleRegistry::steps( $modules ) ) );
        $this->assertSame( [ 'site', 'order', 'cart', 'customer', 'refund', 'review', 'note', 'order_item', 'cart_item', 'product', 'coupon' ], array_keys( ModuleRegistry::data( $modules ) ) );
        $plugins = ModuleRegistry::plugins( $modules );
        $this->assertSame( 'yaymatik', $plugins['condition'] );
        $this->assertSame(
            [
                'yaymatik'    => 12,
                'woocommerce' => 28,
            ],
            array_count_values( $plugins )
        );
    }

    public function test_the_registries_read_the_loaded_modules(): void {
        $this->assertSame( ModuleRegistry::plugins( ModuleRegistry::modules() ), ModuleRegistry::plugins( ModuleRegistry::from( ModuleRegistry::classes() ) ) );
        $this->assertEqualsCanonicalizing( array_merge( self::STEPS, YAYMATIK_TEST_LITE ? [] : array_keys( ProCatalog::STEPS ) ), array_keys( StepRegistry::all() ) );
        $this->assertSame( [ 'site', 'order', 'cart', 'customer', 'refund', 'review', 'note', 'product' ], array_keys( DataRegistry::items() ), 'order_item only through order.items' );
        $this->assertArrayHasKey( 'order_item', DataRegistry::entities() );
    }

    public function test_the_loaded_modules_build_their_steps_once(): void {
        $modules = ModuleRegistry::modules();
        ModuleRegistry::plugins( $modules );

        $this->assertSame( StepRegistry::all(), ModuleRegistry::steps( $modules ) );
        $this->assertNotSame( StepRegistry::all()['condition'], ModuleRegistry::steps( ModuleRegistry::from( self::FREE ) )['condition'], 'another set is built on its own' );
    }

    public function test_a_filter_adds_a_module_whose_steps_name_it(): void {
        $this->filter = fn( array $modules ) => array_merge( $modules, [ FakeModule::class ] );
        add_filter( 'yaymatik_modules', $this->filter );

        $modules = ModuleRegistry::from( ModuleRegistry::classes() );

        $this->assertSame( [ 'yaymatik', 'woocommerce', 'fake' ], array_keys( $modules ) );
        $this->assertSame( 'fake', ModuleRegistry::plugins( $modules )['fake_condition'] );
        $this->assertInstanceOf( FakeCondition::class, ModuleRegistry::steps( $modules )['fake_condition'] );
    }

    public function test_anything_but_a_module_subclass_is_ignored(): void {
        $modules = ModuleRegistry::from( [ \stdClass::class, Module::class, 'No\\Such\\Module', 42, null, YayMatikModule::class ] );

        $this->assertSame( [ 'yaymatik' ], array_keys( $modules ) );
    }

    public function test_a_taken_id_keeps_its_first_owner(): void {
        $modules = ModuleRegistry::from( [ YayMatikModule::class, YayMatikModuleCopy::class, FakeModule::class ] );
        $this->assertInstanceOf( YayMatikModule::class, $modules['yaymatik'] );
        $this->assertNotInstanceOf( YayMatikModuleCopy::class, $modules['yaymatik'] );

        $steps   = ModuleRegistry::steps( $modules );
        $plugins = ModuleRegistry::plugins( $modules );
        $this->assertInstanceOf( Criteria::class, $steps['condition'] );
        $this->assertSame( 'yaymatik', $plugins['condition'], 'Criteria stays with the module that listed it first' );
        $this->assertSame( 'fake', $plugins['fake_condition'], 'a condition listed under actions is left out, not registered twice' );
        $this->assertInstanceOf( SiteData::class, ModuleRegistry::data( $modules )['site'] );
        $this->assertCount( 1, ModuleRegistry::data( $modules ) );
    }

    public function test_a_second_claim_is_a_diagnostic_of_the_refused_module(): void {
        $GLOBALS['yaymatik_test_options'] = [];
        $modules                          = ModuleRegistry::from( [ YayMatikModule::class, YayMatikModuleCopy::class, FakeModule::class ] );
        ModuleRegistry::steps( $modules );
        ModuleRegistry::data( $modules );

        $this->assertEqualsCanonicalizing(
            [
                YayMatikModuleCopy::class . ' module yaymatik' => 'Module id "yaymatik" is already taken by another module; this one was left out.',
                'fake step condition' => 'Step id "condition" is already taken by another module; this one was left out.',
                'fake data item site' => 'Data item id "site" is already taken by another module; this one was left out.',
            ],
            array_column(
                array_map( fn( array $entry ) => $entry + [ 'key' => $entry['module'] . ' ' . $entry['callback'] ], Diagnostics::recent( 24 ) ),
                'message',
                'key'
            )
        );
    }

    public function test_to_client_keeps_its_keys(): void {
        $plugins = array_column( ModuleRegistry::to_client(), null, 'id' );

        $this->assertSame( [ 'yaymatik', 'woocommerce' ], array_keys( $plugins ) );
        foreach ( $plugins as $id => $plugin ) {
            $this->assertSame( [ 'id', 'label', 'description', 'active', 'logo' ], array_keys( $plugin ) );
            $this->assertStringStartsWith( 'data:image/svg+xml,%3Csvg', $plugin['logo'], $id );
        }
        $this->assertTrue( $plugins['yaymatik']['active'], 'always active' );
    }

    public function test_each_core_logo_is_an_inline_one_colour_svg(): void {
        foreach ( ModuleRegistry::from( self::FREE ) as $id => $module ) {
            $prefix = 'data:image/svg+xml,';
            $this->assertStringStartsWith( $prefix, $module->logo(), $id );
            $svg = rawurldecode( substr( $module->logo(), strlen( $prefix ) ) );
            $this->assertMatchesRegularExpression( '/^<svg [^>]*viewBox="0 0 24 24"[^>]*stroke="currentColor"/', $svg, $id );
        }
    }
}
