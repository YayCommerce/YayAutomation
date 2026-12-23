<?php
namespace YayMatik\Engine\API;

use YayMatik\Utils\SingletonTrait;
use YayMatik\Workflow\Core\Apps\Accounts;
use YayMatik\Workflow\Core\Apps\AppTypes;
use YayMatik\Workflow\Core\Apps\RemoteLists;
use YayMatik\Workflow\Core\Steps\Field;
use YayMatik\Workflow\Core\Steps\StepRegistry;
use YayMatik\Workflow\Extension\Health\StepIndex;
use YayMatik\Workflow\ModuleRegistry;
use YayMatikScoped\YayCommerce\AdminShell\Pages\RecommendedPluginsPage;

defined( 'ABSPATH' ) || exit;

/** GET /apps; /accounts: list, create, update, delete, check; GET /remote-lists. No response carries a secret. */
class IntegrationRoutes {

    use SingletonTrait;

    /** Core's own modules: part of YayMatik, not something it connects to. */
    private const CORE_MODULES = [ 'yaymatik', 'woocommerce' ];

    /** Yay plugins that add steps, shown before they are installed: module id => plugin folder prefix, wordpress.org slug ('' when not there). */
    private const KNOWN_PLUGINS = [
        'yaymail'      => [ 'yaymail', 'yaymail' ],
        'yaymagic'     => [ 'yaymagic', '' ],
        'yaysmtp'      => [ 'yaysmtp', 'yaysmtp' ],
        'yaywholesale' => [ 'yay-wholesale-b2b', 'yay-wholesale-b2b' ],
        'yayloyalty'   => [ 'yayloyalty', '' ],
        'yaypricing'   => [ 'yaypricing', 'yaypricing' ],
    ];

    protected function __construct() {
        add_action( 'rest_api_init', [ $this, 'register_routes' ] );
    }

    public function register_routes() {
        $can = [ RestAPI::get_instance(), 'can_manage' ];
        register_rest_route(
            RestAPI::REST_NAMESPACE,
            '/apps',
            [
                'methods'             => \WP_REST_Server::READABLE,
                'callback'            => [ $this, 'apps' ],
                'permission_callback' => $can,
            ]
        );
        register_rest_route(
            RestAPI::REST_NAMESPACE,
            '/accounts',
            [
                [
                    'methods'             => \WP_REST_Server::READABLE,
                    'callback'            => [ $this, 'list_accounts' ],
                    'permission_callback' => $can,
                ],
                [
                    'methods'             => \WP_REST_Server::CREATABLE,
                    'callback'            => [ $this, 'create_account' ],
                    'permission_callback' => $can,
                ],
            ]
        );
        register_rest_route(
            RestAPI::REST_NAMESPACE,
            '/accounts/check',
            [
                'methods'             => \WP_REST_Server::CREATABLE,
                'callback'            => [ $this, 'check_account' ],
                'permission_callback' => $can,
            ]
        );
        register_rest_route(
            RestAPI::REST_NAMESPACE,
            '/accounts/(?P<id>\d+)',
            [
                [
                    'methods'             => \WP_REST_Server::EDITABLE,
                    'callback'            => [ $this, 'update_account' ],
                    'permission_callback' => $can,
                ],
                [
                    'methods'             => \WP_REST_Server::DELETABLE,
                    'callback'            => [ $this, 'delete_account' ],
                    'permission_callback' => $can,
                ],
            ]
        );
        register_rest_route(
            RestAPI::REST_NAMESPACE,
            '/accounts/(?P<id>\d+)/check',
            [
                'methods'             => \WP_REST_Server::CREATABLE,
                'callback'            => [ $this, 'check_account' ],
                'permission_callback' => $can,
            ]
        );
        register_rest_route(
            RestAPI::REST_NAMESPACE,
            '/remote-lists/(?P<app>[a-z0-9_]+)/(?P<list>[a-z0-9_-]+)',
            [
                'methods'             => \WP_REST_Server::READABLE,
                'callback'            => [ $this, 'remote_list' ],
                'permission_callback' => $can,
            ]
        );
    }

    /**
     * A list for a step's dropdown, read with `account`; `refresh=1` skips the hour's cache.
     *
     * @param \WP_REST_Request $request
     */
    public function remote_list( \WP_REST_Request $request ) {
        return rest_ensure_response(
            RemoteLists::get(
                (string) $request['app'],
                (string) $request['list'],
                (int) $request['account'],
                ! empty( $request['refresh'] )
            )
        );
    }

    /** The Integrations page's cards: app types and other plugins. */
    public function apps() {
        $counts = Accounts::counts();
        $steps  = [];
        foreach ( StepRegistry::all() as $step ) {
            foreach ( $step->fields() as $field ) {
                if ( Field::ACCOUNT === $field->type() ) {
                    $steps[ $field->app() ] = ( $steps[ $field->app() ] ?? 0 ) + 1;
                    break;
                }
            }
        }
        $apps = [];
        foreach ( AppTypes::all() as $id => $type ) {
            $apps[] = $type->to_client() + [
                'steps'    => $steps[ $id ] ?? 0,
                'accounts' => $counts[ $id ]['accounts'] ?? 0,
                'reenter'  => $counts[ $id ]['reenter'] ?? 0,
            ];
        }
        return rest_ensure_response(
            [
                'apps'    => $apps,
                'plugins' => self::plugins(),
            ]
        );
    }

    /**
     * @param \WP_REST_Request $request
     */
    public function list_accounts( \WP_REST_Request $request ) {
        return rest_ensure_response( Accounts::all( sanitize_key( (string) $request['app'] ) ) );
    }

    /**
     * @param \WP_REST_Request $request
     */
    public function create_account( \WP_REST_Request $request ) {
        return rest_ensure_response( Accounts::create( self::body( $request ) ) );
    }

    /**
     * @param \WP_REST_Request $request
     */
    public function update_account( \WP_REST_Request $request ) {
        return rest_ensure_response( Accounts::update( self::id( $request ), self::body( $request ) ) );
    }

    /**
     * @param \WP_REST_Request $request
     */
    public function delete_account( \WP_REST_Request $request ) {
        $deleted = Accounts::delete( self::id( $request ) );
        return rest_ensure_response( is_wp_error( $deleted ) ? $deleted : [ 'deleted' => true ] );
    }

    /**
     * A new account from the form, or a saved one at `/accounts/<id>/check`.
     *
     * @param \WP_REST_Request $request
     */
    public function check_account( \WP_REST_Request $request ) {
        $id = self::id( $request );
        return rest_ensure_response( Accounts::check( self::body( $request ), $id ? $id : null ) );
    }

    /**
     * The URL's id, never the body's; 0 for none.
     *
     * @param \WP_REST_Request $request
     */
    private static function id( \WP_REST_Request $request ): int {
        return (int) ( $request->get_url_params()['id'] ?? 0 );
    }

    /**
     * @param \WP_REST_Request $request
     */
    private static function body( \WP_REST_Request $request ): array {
        $body = $request->get_json_params();
        return is_array( $body ) ? $body : [];
    }

    /**
     * Other plugins with steps: active ones, then ones seen before and off now. A Yay plugin gets its wordpress.org icon.
     *
     * @return array[] `id`, `label`, `description`, `logo`, `icon` (URL or ''), `active`, `steps`; known Yay plugins not run yet add `installed` and `slug`.
     */
    private static function plugins(): array {
        $steps = array_count_values( ModuleRegistry::plugins( ModuleRegistry::modules() ) );
        $list  = [];
        foreach ( ModuleRegistry::to_client() as $plugin ) {
            if ( ! in_array( $plugin['id'], self::CORE_MODULES, true ) ) {
                $list[] = $plugin + [ 'steps' => $steps[ $plugin['id'] ] ?? 0 ];
            }
        }
        foreach ( StepIndex::inactive_plugins() as $id => $label ) {
            $list[] = [
                'id'          => (string) $id,
                'label'       => $label,
                'description' => '',
                'active'      => false,
                'logo'        => '',
                'steps'       => count( array_filter( StepIndex::all(), fn( array $step ) => ( $step['module'] ?? '' ) === (string) $id ) ),
            ];
        }
        $list  = array_merge( $list, self::known_plugins( array_column( $list, 'id' ) ) );
        $icons = self::wporg_icons( array_column( $list, 'id' ) );
        foreach ( $list as $i => $plugin ) {
            $list[ $i ]['icon'] = $icons[ $plugin['id'] ] ?? '';
        }
        return $list;
    }

    /**
     * The known Yay plugins not listed yet: installed but never run (off), or not installed.
     *
     * @param string[] $listed Module ids already listed.
     * @return array[] As `plugins()`, plus `installed` and `slug`.
     */
    private static function known_plugins( array $listed ): array {
        if ( ! function_exists( 'get_plugins' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $folders = array_map( fn( string $file ) => strtok( $file, '/' ), array_keys( get_plugins() ) );
        $list    = [];
        foreach ( self::KNOWN_PLUGINS as $id => [ $folder, $slug ] ) {
            if ( in_array( $id, $listed, true ) ) {
                continue;
            }
            $installed = (bool) array_filter( $folders, fn( string $name ) => 0 === strpos( $name, $folder ) );
            $about     = self::known_plugin_about( $id );
            $list[]    = [
                'id'          => $id,
                'label'       => $about[0],
                'description' => $about[1],
                'active'      => false,
                'installed'   => $installed,
                'slug'        => $slug,
                'logo'        => '',
                'steps'       => 0,
            ];
        }
        return $list;
    }

    /**
     * Name and what it adds to workflows.
     *
     * @param string $id
     * @return string[]
     */
    private static function known_plugin_about( string $id ): array {
        switch ( $id ) {
            case 'yaymail':
                return [ 'YayMail', __( 'Send emails you design in YayMail from any workflow.', 'yaymatik-automation-for-woocommerce' ) ];
            case 'yaymagic':
                return [ 'YayMagic', __( 'Send YayMagic emails from any workflow, with a live preview.', 'yaymatik-automation-for-woocommerce' ) ];
            case 'yaysmtp':
                return [ 'YaySMTP', __( 'Delivers your store’s emails reliably, and can start a workflow when one fails.', 'yaymatik-automation-for-woocommerce' ) ];
            case 'yaywholesale':
                return [ 'YayWholesale', __( 'Start workflows on wholesale requests and set wholesale roles.', 'yaymatik-automation-for-woocommerce' ) ];
            case 'yayloyalty':
                return [ 'YayLoyalty', __( 'Start workflows on points, tiers and expiring points, and award points.', 'yaymatik-automation-for-woocommerce' ) ];
            default:
                return [ 'YayPricing', __( 'Check which pricing rules and discounts an order got.', 'yaymatik-automation-for-woocommerce' ) ];
        }
    }

    /**
     * Icons of the Yay plugins the YayCommerce menu recommends, by module id.
     *
     * @param string[] $ids
     * @return string[]
     */
    private static function wporg_icons( array $ids ): array {
        $recommended = class_exists( RecommendedPluginsPage::class ) ? (array) RecommendedPluginsPage::get_other_plugins() : [];
        $icons       = [];
        foreach ( $ids as $id ) {
            foreach ( $recommended as $plugin ) {
                // A module id is the wordpress.org slug without dashes, or its start (`yaywholesale` for `yay-wholesale-b2b`).
                $slug = str_replace( '-', '', (string) ( $plugin['slug'] ?? '' ) );
                if ( strlen( $id ) > 3 && 0 === strpos( $slug, $id ) && ! empty( $plugin['icon'] ) ) {
                    $icons[ $id ] = esc_url_raw( (string) $plugin['icon'], [ 'https' ] );
                    break;
                }
            }
        }
        return $icons;
    }
}
