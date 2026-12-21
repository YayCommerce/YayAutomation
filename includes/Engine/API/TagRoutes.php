<?php
namespace YayMatik\Engine\API;

use YayMatik\Utils\SingletonTrait;
use YayMatik\Workflow\Core\Tags\TagsNotReady;
use YayMatik\Workflow\Core\Tags\TagStore;

defined( 'ABSPATH' ) || exit;

/** POST /tags: the tag a typed name means, made when there is none. */
class TagRoutes {

    use SingletonTrait;

    protected function __construct() {
        add_action( 'rest_api_init', [ $this, 'register_routes' ] );
    }

    public function register_routes() {
        register_rest_route(
            RestAPI::REST_NAMESPACE,
            '/tags',
            [
                'methods'             => \WP_REST_Server::CREATABLE,
                'callback'            => [ $this, 'create' ],
                'permission_callback' => [ RestAPI::get_instance(), 'can_manage' ],
                'args'                => [
                    'name' => [
                        'required' => true,
                        'type'     => 'string',
                    ],
                ],
            ]
        );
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
            return new \WP_Error( 'yaymatik_tags_not_ready', __( 'Tags are being set up; reload in a minute.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 503 ] );
        }
        return is_wp_error( $tag ) ? $tag : rest_ensure_response(
            [
                'key'  => (string) $tag['tag_key'],
                'name' => (string) $tag['name'],
            ]
        );
    }
}
