<?php
namespace YayMatik\Mati;

use YayMatik\Engine\API\RestAPI;

defined( 'ABSPATH' ) || exit;

/** POST /mati/explain and /mati/draft. Registered only when the provider is set up. */
final class Routes {


    /** @var Client */
    private $client;

    public static function boot(): void {
        $client = Client::configured();
        if ( ! $client ) {
            return;
        }
        add_action( 'rest_api_init', [ new self( $client ), 'register' ] );
    }

    /**
     * @param Client $client
     */
    private function __construct( Client $client ) {
        $this->client = $client;
    }

    public function register(): void {
        $can = [ RestAPI::get_instance(), 'can_manage' ];
        register_rest_route(
            RestAPI::REST_NAMESPACE,
            '/mati/explain',
            [
                'methods'             => \WP_REST_Server::CREATABLE,
                'callback'            => [ $this, 'explain' ],
                'permission_callback' => $can,
                'args'                => [
                    'run' => [
                        'required' => true,
                        'type'     => 'integer',
                        'minimum'  => 1,
                    ],
                ],
            ]
        );
        register_rest_route(
            RestAPI::REST_NAMESPACE,
            '/mati/draft',
            [
                'methods'             => \WP_REST_Server::CREATABLE,
                'callback'            => [ $this, 'draft' ],
                'permission_callback' => $can,
                'args'                => [
                    'text' => [
                        'required'  => true,
                        'type'      => 'string',
                        'minLength' => 3,
                        'maxLength' => 2000,
                    ],
                ],
            ]
        );
    }

    /**
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    public function explain( \WP_REST_Request $request ) {
        $answer = Explain::run( $this->client, (int) $request['run'] );
        return is_wp_error( $answer ) ? $answer : rest_ensure_response( $answer );
    }

    /**
     * @param \WP_REST_Request $request
     * @return \WP_REST_Response|\WP_Error
     */
    public function draft( \WP_REST_Request $request ) {
        $answer = Draft::run( $this->client, trim( wp_check_invalid_utf8( (string) $request['text'] ) ) );
        return is_wp_error( $answer ) ? $answer : rest_ensure_response( $answer );
    }
}
