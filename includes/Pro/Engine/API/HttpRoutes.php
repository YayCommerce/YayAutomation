<?php
namespace YayMatik\Pro\Engine\API;

use YayMatik\Engine\API\RestAPI;
use YayMatik\Pro\Workflow\Core\Http\HttpTest;
use YayMatik\Workflow\Core\Storage\WorkflowStore;

defined( 'ABSPATH' ) || exit;

/** POST /workflows/<id>/http-test: Send test of an HTTP request step. Body: { nodeId, config, graph? }, the editor's unsaved step and graph. */
final class HttpRoutes {

    public static function register(): void {
        add_action( 'rest_api_init', [ self::class, 'register_routes' ] );
    }

    public static function register_routes(): void {
        register_rest_route(
            RestAPI::REST_NAMESPACE,
            '/workflows/(?P<id>\d+)/http-test',
            [
                'methods'             => \WP_REST_Server::CREATABLE,
                'callback'            => [ self::class, 'send_test' ],
                'permission_callback' => [ RestAPI::get_instance(), 'can_manage' ],
            ]
        );
    }

    /**
     * @param \WP_REST_Request $request
     */
    public static function send_test( \WP_REST_Request $request ) {
        $workflow = WorkflowStore::find( (int) $request['id'] );
        if ( ! $workflow ) {
            return new \WP_Error( 'yaymatik_not_found', __( 'Workflow not found.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 404 ] );
        }
        $body   = (array) $request->get_json_params();
        $result = HttpTest::send( $body['graph'] ?? ( $workflow['draft'] ?? $workflow['graph'] ), is_string( $body['nodeId'] ?? null ) ? $body['nodeId'] : '', $body['config'] ?? [] );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }
}
