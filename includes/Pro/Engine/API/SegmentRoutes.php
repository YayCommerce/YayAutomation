<?php
namespace YayMatik\Pro\Engine\API;

use YayMatik\Engine\API\RestAPI;
use YayMatik\Pro\Workflow\Core\Broadcasts\BroadcastStore;
use YayMatik\Pro\Workflow\Core\Segments\SegmentStore;
use YayMatik\Pro\Workflow\Core\Segments\SegmentTemplates;
use YayMatik\Pro\Workflow\Core\Segments\Segments;

defined( 'ABSPATH' ) || exit;

/** /segments: the saved groups of customers, their templates, and a preview of who matches. */
final class SegmentRoutes {

    public static function register(): void {
        add_action( 'rest_api_init', [ self::class, 'register_routes' ] );
    }

    public static function register_routes(): void {
        // Segments list customers' emails and order totals: a store manager's data as well as the page's.
        $can = [ RestAPI::get_instance(), 'can_test' ];
        $id  = [
            'id' => [
                'type'     => 'integer',
                'required' => true,
                'minimum'  => 1,
            ],
        ];
        register_rest_route(
            RestAPI::REST_NAMESPACE,
            '/segments',
            [
                [
                    'methods'             => \WP_REST_Server::READABLE,
                    'callback'            => [ self::class, 'list' ],
                    'permission_callback' => $can,
                ],
                [
                    'methods'             => \WP_REST_Server::CREATABLE,
                    'callback'            => [ self::class, 'create' ],
                    'permission_callback' => $can,
                ],
            ]
        );
        register_rest_route(
            RestAPI::REST_NAMESPACE,
            '/segments/templates',
            [
                'methods'             => \WP_REST_Server::READABLE,
                'callback'            => [ self::class, 'templates' ],
                'permission_callback' => $can,
            ]
        );
        register_rest_route(
            RestAPI::REST_NAMESPACE,
            '/segments/preview',
            [
                'methods'             => \WP_REST_Server::CREATABLE,
                'callback'            => [ self::class, 'preview' ],
                'permission_callback' => $can,
            ]
        );
        register_rest_route(
            RestAPI::REST_NAMESPACE,
            '/segments/(?P<id>\d+)/count',
            [
                'methods'             => \WP_REST_Server::READABLE,
                'callback'            => [ self::class, 'count' ],
                'permission_callback' => $can,
                'args'                => $id,
            ]
        );
        register_rest_route(
            RestAPI::REST_NAMESPACE,
            '/segments/(?P<id>\d+)',
            [
                [
                    'methods'             => \WP_REST_Server::READABLE,
                    'callback'            => [ self::class, 'get' ],
                    'permission_callback' => $can,
                    'args'                => $id,
                ],
                [
                    'methods'             => \WP_REST_Server::EDITABLE,
                    'callback'            => [ self::class, 'update' ],
                    'permission_callback' => $can,
                    'args'                => $id,
                ],
                [
                    'methods'             => \WP_REST_Server::DELETABLE,
                    'callback'            => [ self::class, 'delete' ],
                    'permission_callback' => $can,
                    'args'                => $id,
                ],
            ]
        );
    }

    /**
     * Every segment with how many match now (null when its rules no longer check; not counted on a slow store, where the page
     * asks for each count on its own) and how many workflows and broadcasts use it.
     */
    public static function list() {
        $used       = Segments::used_by();
        $broadcasts = BroadcastStore::per_segment();
        $slow       = null !== Segments::slow();
        $list       = [];
        foreach ( SegmentStore::all() as $segment ) {
            $list[] = $segment + [
                'count'      => $slow ? null : Segments::count( $segment ),
                'workflows'  => $used[ $segment['id'] ] ?? 0,
                'broadcasts' => $broadcasts[ $segment['id'] ] ?? 0,
            ];
        }
        return rest_ensure_response( $list );
    }

    /**
     * `{ count }`: null when its rules no longer check.
     *
     * @param \WP_REST_Request $request
     */
    public static function count( \WP_REST_Request $request ) {
        $segment = SegmentStore::find( (int) $request['id'] );
        return $segment ? rest_ensure_response( [ 'count' => Segments::count( $segment ) ] ) : self::not_found();
    }

    /**
     * @param \WP_REST_Request $request
     */
    public static function get( \WP_REST_Request $request ) {
        $segment = SegmentStore::find( (int) $request['id'] );
        return $segment ? rest_ensure_response( $segment ) : self::not_found();
    }

    /**
     * @param \WP_REST_Request $request
     */
    public static function create( \WP_REST_Request $request ) {
        $name     = self::name( $request );
        $criteria = Segments::check( $request->get_json_params() );
        if ( is_wp_error( $name ) || is_wp_error( $criteria ) ) {
            return is_wp_error( $name ) ? $name : $criteria;
        }
        $template = sanitize_key( (string) $request->get_param( 'templateId' ) );
        $id       = SegmentStore::create( $name, $criteria, $template );
        if ( ! $id ) {
            return self::write_failed();
        }
        return rest_ensure_response( SegmentStore::find( $id ) );
    }

    /**
     * @param \WP_REST_Request $request
     */
    public static function update( \WP_REST_Request $request ) {
        $id = (int) $request['id'];
        if ( ! SegmentStore::find( $id ) ) {
            return self::not_found();
        }
        $name     = self::name( $request );
        $criteria = Segments::check( $request->get_json_params(), $id );
        if ( is_wp_error( $name ) || is_wp_error( $criteria ) ) {
            return is_wp_error( $name ) ? $name : $criteria;
        }
        if ( ! SegmentStore::update( $id, $name, $criteria ) ) {
            return self::write_failed();
        }
        return rest_ensure_response( SegmentStore::find( $id ) );
    }

    /**
     * @param \WP_REST_Request $request
     */
    public static function delete( \WP_REST_Request $request ) {
        $id = (int) $request['id'];
        if ( ! SegmentStore::find( $id ) ) {
            return self::not_found();
        }
        if ( ! SegmentStore::delete( $id ) ) {
            return self::write_failed();
        }
        return rest_ensure_response( [ 'deleted' => true ] );
    }

    public static function templates() {
        return rest_ensure_response( SegmentTemplates::all() );
    }

    /**
     * @param \WP_REST_Request $request
     */
    public static function preview( \WP_REST_Request $request ) {
        $criteria = Segments::check( $request->get_json_params(), (int) $request->get_param( 'id' ) );
        if ( is_wp_error( $criteria ) ) {
            return $criteria;
        }
        $preview = Segments::preview( $criteria );
        return is_wp_error( $preview ) ? $preview : rest_ensure_response( $preview );
    }

    /**
     * The name sent, trimmed, or why it can't be saved.
     *
     * @param \WP_REST_Request $request
     * @return string|\WP_Error
     */
    private static function name( \WP_REST_Request $request ) {
        $name = trim( sanitize_text_field( (string) $request->get_param( 'name' ) ) );
        if ( '' === $name ) {
            return new \WP_Error( 'yaymatik_segment_name', __( 'Give the segment a name.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 400 ] );
        }
        return mb_substr( $name, 0, 190 );
    }

    private static function not_found(): \WP_Error {
        return new \WP_Error( 'yaymatik_segment_not_found', __( 'This segment no longer exists.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 404 ] );
    }

    private static function write_failed(): \WP_Error {
        return new \WP_Error( 'yaymatik_segment_not_saved', __( 'The segment couldn’t be saved. Try again.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 500 ] );
    }
}
