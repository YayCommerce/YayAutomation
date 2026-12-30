<?php
namespace YayMatik;

use YayMatik\Utils\SingletonTrait;

defined( 'ABSPATH' ) || exit;

/** Boots the plugin. */
final class YayMatik {
    use SingletonTrait;

    protected function __construct() {
        \YayMatik\Engine\Register\RegisterFacade::get_instance();
        \YayMatik\Engine\BEPages\AdminPage::get_instance();
        \YayMatik\Engine\API\RestAPI::get_instance();
        \YayMatik\Engine\API\SettingsRoutes::get_instance();
        \YayMatik\Engine\FEPages\UnsubscribePage::get_instance();
        \YayMatik\Workflow\Core\Storage\Schema::maybe_install();
        \YayMatik\Workflow\Core\Runtime\Runtime::boot();
        \YayMatik\Workflow\Core\Cart\CartTracker::boot();
        \YayMatik\Workflow\Core\Consent\OptIn::boot();
        // Not in CartTracker::boot(): links in emails already sent work while tracking is off.
        \YayMatik\Engine\FEPages\RestoreCart::get_instance();
        // Not behind cart tracking either: carts saved before it was turned off still expire and can be erased.
        \YayMatik\Workflow\Core\Runtime\Cleanup::boot();
        \YayMatik\Workflow\Core\Cart\CartSweep::boot();
        \YayMatik\Workflow\Core\Runtime\IntervalJob::boot();
        \YayMatik\Workflow\Core\Runtime\DueSweep::boot();
        \YayMatik\Workflow\Core\Runtime\DueChanges::boot();
        \YayMatik\Engine\Privacy\PersonalData::get_instance();
        \YayMatik\Workflow\Core\Tags\TagStore::register();
        \YayMatik\Engine\BEPages\OrderTagsBox::register();
        \YayMatik\Engine\API\HealthRoutes::get_instance();
        \YayMatik\Engine\API\SearchRoutes::get_instance();
        \YayMatik\Engine\API\TagRoutes::get_instance();
        \YayMatik\Engine\API\QueryRoutes::get_instance();
        \YayMatik\Engine\API\IntegrationRoutes::get_instance();
        \YayMatik\Mati\Routes::boot();
        if ( defined( 'WP_CLI' ) && WP_CLI ) {
            \WP_CLI::add_command( 'yaymatik extension check', \YayMatik\Workflow\Extension\Health\CheckCommand::class );
        }

        // Orders are only read through WC_Order, so HPOS (custom order tables) is safe.
        add_action( 'before_woocommerce_init', [ $this, 'before_woocommerce_init' ] );
    }

    public function before_woocommerce_init() {
        if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
            \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', YAYMATIK_FILE, true );
        }
    }

    /** YayMatik Pro registers its own menu and its modules before anything reads them. */
    public static function initialize() {
        if ( class_exists( \YayMatik\Pro\Boot::class ) ) {
            \YayMatik\Pro\Boot::register();
            // Before Action Scheduler's init (priority 1), where Cleanup schedules the daily jobs.
            add_action( 'init', [ \YayMatik\Pro\Boot::class, 'boot' ], 0 );
        } else {
            \YayMatikScoped\YayCommerce\AdminShell\AdminShell::register_plugin( new YayMatikMenuAdapter() );
        }
        if ( ! self::is_prod() ) {
            add_action( 'plugins_loaded', [ self::class, 'load_dev_ecosystem' ], 20 );
        }
        self::get_instance();
    }

    /** The extension scaffolds in dev/ecosystem, loaded as a later plugin would be; the zip has no dev/. */
    public static function load_dev_ecosystem() {
        $off   = defined( 'YAYMATIK_DEV_ECOSYSTEM_OFF' ) ? array_map( 'trim', explode( ',', strtolower( (string) YAYMATIK_DEV_ECOSYSTEM_OFF ) ) ) : [];
        $files = glob( YAYMATIK_PLUGIN_DIR . 'dev/ecosystem/*/load.php' );
        foreach ( $files ? $files : [] as $file ) {
            if ( ! in_array( basename( dirname( $file ) ), $off, true ) ) {
                require_once $file;
            }
        }
    }

    public static function is_prod() {
        return ! defined( 'YAYMATIK_IS_DEVELOPMENT' ) || YAYMATIK_IS_DEVELOPMENT !== true;
    }
}
