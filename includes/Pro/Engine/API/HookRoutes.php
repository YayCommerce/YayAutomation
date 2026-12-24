<?php
namespace YayMatik\Pro\Engine\API;

use YayMatik\Engine\API\RestAPI;
use YayMatik\Pro\Workflow\Core\Hooks\IncomingHooks;
use YayMatik\Pro\Workflow\Triggers\WebhookReceived;
use YayMatik\Workflow\Core\Runtime\RepositoryWorkflows;
use YayMatik\Workflow\Core\Runtime\Runtime;

defined( 'ABSPATH' ) || exit;

/** POST /hooks/<token>: the public incoming webhook. /hooks and /workflows/<id>/hook: the admin's list, URL and secret, and listening for a test call. */
final class HookRoutes {

    public static function register(): void {
        add_action( 'rest_api_init', [ self::class, 'register_routes' ] );
    }

    public static function register_routes(): void {
        $can = [ RestAPI::get_instance(), 'can_manage' ];
        register_rest_route(
            RestAPI::REST_NAMESPACE,
            '/hooks/(?P<token>[A-Za-z0-9]{1,64})',
            [
                'methods'             => \WP_REST_Server::CREATABLE,
                'callback'            => [ self::class, 'receive' ],
                // The caller signs in with the hook's secret, checked in `receive()`.
                'permission_callback' => '__return_true',
            ]
        );
        register_rest_route(
            RestAPI::REST_NAMESPACE,
            '/hooks',
            [
                'methods'             => \WP_REST_Server::READABLE,
                'callback'            => fn() => rest_ensure_response( IncomingHooks::all() ),
                'permission_callback' => $can,
            ]
        );
        register_rest_route(
            RestAPI::REST_NAMESPACE,
            '/workflows/(?P<id>\d+)/hook',
            [
                'methods'             => \WP_REST_Server::READABLE,
                'callback'            => fn( \WP_REST_Request $request ) => self::answer( IncomingHooks::present( (int) $request['id'] ) ),
                'permission_callback' => $can,
            ]
        );
        register_rest_route(
            RestAPI::REST_NAMESPACE,
            '/workflows/(?P<id>\d+)/hook/listen',
            [
                [
                    'methods'             => \WP_REST_Server::CREATABLE,
                    'callback'            => fn( \WP_REST_Request $request ) => self::answer( IncomingHooks::listen( (int) $request['id'], true ) ),
                    'permission_callback' => $can,
                ],
                [
                    'methods'             => \WP_REST_Server::DELETABLE,
                    'callback'            => fn( \WP_REST_Request $request ) => self::answer( IncomingHooks::listen( (int) $request['id'], false ) ),
                    'permission_callback' => $can,
                ],
            ]
        );
        register_rest_route(
            RestAPI::REST_NAMESPACE,
            '/workflows/(?P<id>\d+)/hook/secret',
            [
                'methods'             => \WP_REST_Server::CREATABLE,
                'callback'            => fn( \WP_REST_Request $request ) => self::answer( IncomingHooks::rotate( (int) $request['id'] ) ),
                'permission_callback' => $can,
            ]
        );
    }

    /**
     * @param \WP_REST_Request $request
     */
    public static function receive( \WP_REST_Request $request ): \WP_REST_Response {
        $hooks  = new IncomingHooks(
            new RepositoryWorkflows(),
            function ( array $workflow, WebhookReceived $trigger, array $args ): int {
                $dispatcher = Runtime::dispatcher();
                return $dispatcher ? $dispatcher->start( $workflow, $trigger, $args ) : 0;
            }
        );
        $secret = (string) $request->get_header( 'X-YayMatik-Secret' );
        if ( '' === $secret ) {
            $secret = (string) ( $request->get_query_params()['secret'] ?? '' );
        }
        list( $status, $data ) = $hooks->receive( (string) $request['token'], $secret, (string) $request->get_body(), (array) $request->get_body_params() );
        return new \WP_REST_Response( $data, $status );
    }

    /**
     * @param array|null $hook
     */
    private static function answer( ?array $hook ) {
        return $hook ? rest_ensure_response( $hook ) : new \WP_Error( 'yaymatik_not_found', __( 'Workflow not found.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 404 ] );
    }
}
