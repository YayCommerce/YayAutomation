<?php
namespace YayMatik\Engine\API;

use YayMatik\Utils\SingletonTrait;
use YayMatik\Workflow\Core\Tags\TagsNotReady;
use YayMatik\Workflow\Core\Tags\TagStore;
use YayMatik\Workflow\Core\Tags\TagUsage;

defined( 'ABSPATH' ) || exit;

/** GET /tags (the Tags page), POST /tags (find or create by name), PATCH and DELETE /tags/<key>. */
class TagRoutes {

    use SingletonTrait;

    private const PER_PAGE = 20;

    protected function __construct() {
        add_action( 'rest_api_init', [ $this, 'register_routes' ] );
    }

    public function register_routes() {
        $can = [ RestAPI::get_instance(), 'can_manage' ];
        register_rest_route(
            RestAPI::REST_NAMESPACE,
            '/tags',
            [
                [
                    'methods'             => \WP_REST_Server::READABLE,
                    'callback'            => [ $this, 'page' ],
                    'permission_callback' => $can,
                    'args'                => [
                        'term' => [
                            'type'              => 'string',
                            'default'           => '',
                            'sanitize_callback' => 'sanitize_text_field',
                        ],
                        'page' => [
                            'type'    => 'integer',
                            'minimum' => 1,
                            'default' => 1,
                        ],
                    ],
                ],
                [
                    'methods'             => \WP_REST_Server::CREATABLE,
                    'callback'            => [ $this, 'create' ],
                    'permission_callback' => $can,
                    'args'                => [
                        'name' => [
                            'required' => true,
                            'type'     => 'string',
                        ],
                    ],
                ],
            ]
        );
        register_rest_route(
            RestAPI::REST_NAMESPACE,
            '/tags/(?P<key>[a-z0-9][a-z0-9-]{0,99})',
            [
                [
                    'methods'             => 'PATCH',
                    'callback'            => [ $this, 'rename' ],
                    'permission_callback' => $can,
                    'args'                => [
                        'name' => [
                            'required' => true,
                            'type'     => 'string',
                        ],
                    ],
                ],
                [
                    'methods'             => \WP_REST_Server::DELETABLE,
                    'callback'            => [ $this, 'delete' ],
                    'permission_callback' => $can,
                ],
            ]
        );
    }

    /**
     * One page by name: `{ items: [ { key, name, customers, orders, usedIn: [ { id, name } ] } ], hasMore }`.
     *
     * @param \WP_REST_Request $request
     */
    public function page( \WP_REST_Request $request ) {
        try {
            $rows   = TagStore::search( (string) $request['term'], self::PER_PAGE + 1, ( (int) $request['page'] - 1 ) * self::PER_PAGE );
            $more   = count( $rows ) > self::PER_PAGE;
            $rows   = array_slice( $rows, 0, self::PER_PAGE );
            $counts = TagStore::counts( array_map( fn( array $row ) => (int) $row['id'], $rows ) );
        } catch ( TagsNotReady $e ) {
            return self::not_ready();
        }
        return rest_ensure_response(
            [
                'items'   => array_map(
                    fn( array $row ) => [
                        'key'       => (string) $row['tag_key'],
                        'name'      => (string) $row['name'],
                        'customers' => $counts[ (int) $row['id'] ][ TagStore::CUSTOMER ] ?? 0,
                        'orders'    => $counts[ (int) $row['id'] ][ TagStore::ORDER ] ?? 0,
                        'usedIn'    => TagUsage::of( (string) $row['tag_key'] ),
                    ],
                    $rows
                ),
                'hasMore' => $more,
            ]
        );
    }

    /**
     * `{ key, name }`; 409 when another tag has the name.
     *
     * @param \WP_REST_Request $request
     */
    public function rename( \WP_REST_Request $request ) {
        return self::answer( fn() => TagStore::rename( (string) $request['key'], (string) $request['name'] ) );
    }

    /**
     * The tag and its links; workflows keep the key and make the tag again when they add it.
     *
     * @param \WP_REST_Request $request
     */
    public function delete( \WP_REST_Request $request ) {
        try {
            $deleted = TagStore::delete( (string) $request['key'] );
        } catch ( TagsNotReady $e ) {
            return self::not_ready();
        }
        return $deleted
            ? rest_ensure_response( [ 'deleted' => true ] )
            : new \WP_Error( 'yaymatik_tag_delete_failed', __( 'Couldn’t delete the tag. Try again.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 500 ] );
    }

    /**
     * `{ key, name }`.
     *
     * @param \WP_REST_Request $request
     */
    public function create( \WP_REST_Request $request ) {
        return self::answer( fn() => TagStore::find_or_create( (string) $request['name'] ) );
    }

    /**
     * A tag as the app reads it, or the store's error; 503 while the tables are being installed.
     *
     * @param callable $read
     */
    private static function answer( callable $read ) {
        try {
            $tag = $read();
        } catch ( TagsNotReady $e ) {
            return self::not_ready();
        }
        return is_wp_error( $tag ) ? $tag : rest_ensure_response(
            [
                'key'  => (string) $tag['tag_key'],
                'name' => (string) $tag['name'],
            ]
        );
    }

    private static function not_ready(): \WP_Error {
        return new \WP_Error( 'yaymatik_tags_not_ready', __( 'Tags are being set up; reload in a minute.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 503 ] );
    }
}
