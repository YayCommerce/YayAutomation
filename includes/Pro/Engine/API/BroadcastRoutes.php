<?php
namespace YayMatik\Pro\Engine\API;

use YayMatik\Engine\API\RestAPI;
use YayMatik\Pro\Workflow\Core\Broadcasts\BroadcastStore;
use YayMatik\Pro\Workflow\Core\Broadcasts\Broadcasts;
use YayMatik\Pro\Workflow\Core\Segments\Segments;
use YayMatik\Workflow\Core\Email\TestRecipient;

defined( 'ABSPATH' ) || exit;

/** /broadcasts: one-time emails to a segment, their audience, preview, test, send and report. */
final class BroadcastRoutes {

    public static function register(): void {
        add_action( 'rest_api_init', [ self::class, 'register_routes' ] );
    }

    public static function register_routes(): void {
        // Broadcasts read customers' emails and send store email, as segments and Send test do.
        $can    = [ RestAPI::get_instance(), 'can_test' ];
        $id     = [
            'id' => [
                'type'     => 'integer',
                'required' => true,
                'minimum'  => 1,
            ],
        ];
        $routes = [
            '/broadcasts'                  => [
                [ \WP_REST_Server::READABLE, 'list' ],
                [ \WP_REST_Server::CREATABLE, 'create' ],
            ],
            '/broadcasts/audience'         => [ [ \WP_REST_Server::READABLE, 'audience' ] ],
            '/broadcasts/preview'          => [ [ \WP_REST_Server::CREATABLE, 'preview' ] ],
            '/broadcasts/send-test'        => [ [ \WP_REST_Server::CREATABLE, 'send_test' ] ],
            '/broadcasts/(?P<id>\d+)'      => [
                [ \WP_REST_Server::READABLE, 'get', $id ],
                [ \WP_REST_Server::EDITABLE, 'update', $id ],
                [ \WP_REST_Server::DELETABLE, 'delete', $id ],
            ],
            '/broadcasts/(?P<id>\d+)/send' => [ [ \WP_REST_Server::CREATABLE, 'send', $id ] ],
            '/broadcasts/(?P<id>\d+)/copy' => [ [ \WP_REST_Server::CREATABLE, 'copy', $id ] ],
        ];
        foreach ( $routes as $path => $methods ) {
            register_rest_route(
                RestAPI::REST_NAMESPACE,
                $path,
                array_map(
                    fn( array $method ) => [
                        'methods'             => $method[0],
                        'callback'            => [ self::class, $method[1] ],
                        'permission_callback' => $can,
                        'args'                => $method[2] ?? [],
                    ],
                    $methods
                )
            );
        }
    }

    public static function list() {
        return rest_ensure_response( Broadcasts::rows() );
    }

    /**
     * @param \WP_REST_Request $request
     */
    public static function get( \WP_REST_Request $request ) {
        $broadcast = BroadcastStore::find( (int) $request['id'] );
        return $broadcast ? rest_ensure_response( Broadcasts::detail( $broadcast ) ) : self::not_found();
    }

    /**
     * @param \WP_REST_Request $request
     */
    public static function create( \WP_REST_Request $request ) {
        return self::respond( Broadcasts::create( $request->get_json_params() ) );
    }

    /**
     * @param \WP_REST_Request $request
     */
    public static function update( \WP_REST_Request $request ) {
        return self::respond( Broadcasts::save( (int) $request['id'], $request->get_json_params() ) );
    }

    /**
     * `{ sendAt? }`: a store time `Y-m-d H:i` schedules it; none sends now.
     *
     * @param \WP_REST_Request $request
     */
    public static function send( \WP_REST_Request $request ) {
        $at = $request->get_param( 'sendAt' );
        if ( null === $at ) {
            return self::respond( Broadcasts::send( (int) $request['id'], null ) );
        }
        $time = is_string( $at ) ? \DateTimeImmutable::createFromFormat( '!Y-m-d H:i', $at, wp_timezone() ) : false;
        if ( ! $time ) {
            return new \WP_Error( 'yaymatik_broadcast_time', __( 'Choose a date and time.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 400 ] );
        }
        return self::respond( Broadcasts::send( (int) $request['id'], $time->getTimestamp() ) );
    }

    /**
     * @param \WP_REST_Request $request
     */
    public static function copy( \WP_REST_Request $request ) {
        return self::respond( Broadcasts::duplicate( (int) $request['id'] ) );
    }

    /**
     * @param \WP_REST_Request $request
     */
    public static function delete( \WP_REST_Request $request ) {
        $deleted = Broadcasts::delete( (int) $request['id'] );
        return is_wp_error( $deleted ) ? $deleted : rest_ensure_response( [ 'deleted' => true ] );
    }

    /**
     * `?segment=<id>`: `{ total, unsubscribed }`.
     *
     * @param \WP_REST_Request $request
     */
    public static function audience( \WP_REST_Request $request ) {
        $off = Segments::off();
        if ( null !== $off ) {
            return new \WP_Error( 'yaymatik_segments_off', $off, [ 'status' => 400 ] );
        }
        $audience = Broadcasts::audience( (int) $request->get_param( 'segment' ) );
        return null === $audience
            ? new \WP_Error( 'yaymatik_segment_unreadable', __( 'This segment can’t be loaded. Open it to check its rules.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 400 ] )
            : rest_ensure_response( $audience );
    }

    /**
     * `{ segmentId, email }`, unsaved.
     *
     * @param \WP_REST_Request $request
     */
    public static function preview( \WP_REST_Request $request ) {
        return rest_ensure_response( Broadcasts::preview( $request->get_json_params() ) );
    }

    /**
     * `{ segmentId, email, to }`: `to` is kept as this user's test address.
     *
     * @param \WP_REST_Request $request
     */
    public static function send_test( \WP_REST_Request $request ) {
        $to = TestRecipient::save( get_current_user_id(), $request->get_param( 'to' ) );
        return is_wp_error( $to ) ? $to : self::respond( Broadcasts::send_test( $request->get_json_params(), $to ) );
    }

    /**
     * A broadcast as `detail()` gives it, or the result as is.
     *
     * @param mixed $result
     */
    private static function respond( $result ) {
        if ( is_wp_error( $result ) ) {
            return $result;
        }
        if ( isset( $result['workflowId'] ) ) {
            return rest_ensure_response( Broadcasts::detail( $result ) );
        }
        return rest_ensure_response( $result );
    }

    private static function not_found(): \WP_Error {
        return new \WP_Error( 'yaymatik_broadcast_not_found', __( 'This broadcast no longer exists.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 404 ] );
    }
}
