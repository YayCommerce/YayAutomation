<?php
namespace YayMatik\Engine\API;

use YayMatik\Engine\FEPages\UnsubscribePage;
use YayMatik\Utils\SingletonTrait;
use YayMatik\Workflow\Core\Definition\Validator;
use YayMatik\Workflow\Core\Email\EmailStep;
use YayMatik\Workflow\Core\Steps\StepRegistry;
use YayMatik\Workflow\Core\Storage\ConsentStore;
use YayMatik\Workflow\Core\Storage\Settings;
use YayMatik\Workflow\Core\Storage\WorkflowStore;

defined( 'ABSPATH' ) || exit;

/** GET / PUT /settings, keys in camelCase. */
class SettingsRoutes {

    use SingletonTrait;

    protected function __construct() {
        add_action( 'rest_api_init', [ $this, 'register_routes' ] );
    }

    public function register_routes() {
        register_rest_route(
            RestAPI::REST_NAMESPACE,
            '/settings',
            [
                [
                    'methods'             => \WP_REST_Server::READABLE,
                    'callback'            => [ $this, 'get_settings' ],
                    'permission_callback' => [ RestAPI::get_instance(), 'can_manage' ],
                ],
                [
                    'methods'             => \WP_REST_Server::EDITABLE,
                    'callback'            => [ $this, 'update_settings' ],
                    'permission_callback' => [ RestAPI::get_instance(), 'can_manage' ],
                ],
            ]
        );
        register_rest_route(
            RestAPI::REST_NAMESPACE,
            '/settings/opt-in-impact',
            [
                'methods'             => \WP_REST_Server::READABLE,
                'callback'            => [ $this, 'opt_in_impact' ],
                'permission_callback' => [ RestAPI::get_instance(), 'can_manage' ],
            ]
        );
    }

    /**
     * What turning opt-in mode on holds back: `workflows` (active, emailing customers, not transactional-only),
     * `cartWorkflows` (active cart workflows), `optedIn` (addresses opted in so far; null when unreadable).
     */
    public function opt_in_impact() {
        $active = WorkflowStore::active();
        if ( null === $active ) {
            return new \WP_Error( 'yaymatik_db_error', __( 'Couldn’t read the workflows.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 500 ] );
        }
        $workflows = [];
        $carts     = [];
        foreach ( $active as $workflow ) {
            $row = [
                'id'   => (string) $workflow['id'],
                'name' => (string) $workflow['name'],
            ];
            if ( Validator::has_cart_trigger( $workflow['graph'] ) ) {
                $carts[] = $row;
            } elseif ( ! $workflow['settings']['transactional'] && self::emails_customers( $workflow['graph'] ) ) {
                $workflows[] = $row;
            }
        }
        return rest_ensure_response(
            [
                'workflows'     => $workflows,
                'cartWorkflows' => $carts,
                'optedIn'       => ConsentStore::subscribed_count(),
            ]
        );
    }

    /**
     * Whether a step of the graph emails the run's customer.
     *
     * @param array $graph
     */
    private static function emails_customers( array $graph ): bool {
        foreach ( $graph['nodes'] ?? [] as $node ) {
            $step = is_string( $node['data']['block'] ?? null ) ? StepRegistry::get( $node['data']['block'] ) : null;
            if ( $step instanceof EmailStep && EmailStep::AUDIENCE_CUSTOMER === $step->email_audience() ) {
                return true;
            }
        }
        return false;
    }

    public function get_settings() {
        return rest_ensure_response( self::present( Settings::all() ) );
    }

    /**
     * Partial body; keys left out keep their value.
     *
     * @param \WP_REST_Request $request
     */
    public function update_settings( \WP_REST_Request $request ) {
        $body = $request->get_json_params();
        if ( ! is_array( $body ) ) {
            return new \WP_Error( 'yaymatik_invalid_body', __( 'Send the settings as a JSON object.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 400 ] );
        }
        $changes = [];
        foreach ( array_keys( Settings::defaults() ) as $key ) {
            if ( array_key_exists( self::camel( $key ), $body ) ) {
                $changes[ $key ] = $body[ self::camel( $key ) ];
            }
        }

        $result = Settings::update( $changes );
        if ( is_wp_error( $result ) ) {
            $data           = $result->get_error_data();
            $data['errors'] = array_map(
                fn( $error ) => [ 'field' => self::camel( $error['field'] ) ] + $error,
                $data['errors']
            );
            return new \WP_Error( $result->get_error_code(), $result->get_error_message(), $data );
        }
        return rest_ensure_response( self::present( $result ) );
    }

    /**
     * @param array $settings
     */
    private static function present( array $settings ): array {
        $out = [];
        foreach ( $settings as $key => $value ) {
            $out[ self::camel( $key ) ] = $value;
        }
        $out['unsubscribeDefault'] = UnsubscribePage::default_done_body();
        return $out;
    }

    /**
     * @param string $key
     */
    private static function camel( string $key ): string {
        return lcfirst( str_replace( '_', '', ucwords( $key, '_' ) ) );
    }
}
