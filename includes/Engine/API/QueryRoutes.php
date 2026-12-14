<?php
namespace YayMatik\Engine\API;

use YayMatik\Utils\SingletonTrait;
use YayMatik\Workflow\Actions\GetData;
use YayMatik\Workflow\Core\Steps\StepRegistry;

defined( 'ABSPATH' ) || exit;

/** POST /query/preview: the first rows and the count a Get data step would find, for its panel. */
class QueryRoutes {

    use SingletonTrait;

    protected function __construct() {
        add_action( 'rest_api_init', [ $this, 'register_routes' ] );
    }

    public function register_routes() {
        // Body: { step, config } — the step's id and its unsaved settings.
        register_rest_route(
            RestAPI::REST_NAMESPACE,
            '/query/preview',
            [
                'methods'             => \WP_REST_Server::CREATABLE,
                'callback'            => [ $this, 'preview' ],
                'permission_callback' => [ RestAPI::get_instance(), 'can_email' ],
            ]
        );
    }

    /**
     * `{ rows: [ { id, label } ], count }`; the count stops at 1,001.
     *
     * @param \WP_REST_Request $request
     */
    public function preview( \WP_REST_Request $request ) {
        $step = StepRegistry::get( (string) $request->get_param( 'step' ) );
        if ( ! $step instanceof GetData ) {
            return new \WP_Error( 'yaymatik_no_query', __( 'This step has no list to preview.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 400 ] );
        }
        $config = $step->sanitize( $request->get_param( 'config' ) );
        $valid  = $step->validate( $config );
        if ( is_wp_error( $valid ) ) {
            return new \WP_Error( $valid->get_error_code(), $valid->get_error_message(), [ 'status' => 400 ] );
        }
        $found = $step->preview( $config );
        return is_wp_error( $found ) ? $found : rest_ensure_response( $found );
    }
}
