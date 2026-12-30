<?php
namespace YayMatik\Mati;

use YayMatik\Engine\API\RestAPI;

defined( 'ABSPATH' ) || exit;

/** POST /mati/explain, /mati/draft and /mati/feedback. Registered only when the provider is set up. */
final class Routes {

    /** Items the "Coming with Mati" cards and the two working screens report feedback for. */
    private const ITEMS = [ 'MT1', 'MT2', 'MT3', 'MT4', 'MT8', 'MT9', 'MT10', 'MT11', 'MT12', 'MT13' ];

    /** @var Client */
    private $client;

    public static function boot(): void {
        $client = Client::configured();
        if ( ! $client ) {
            return;
        }
        $routes = new self( $client );
        add_action( 'rest_api_init', [ $routes, 'register' ] );
        if ( defined( 'WP_CLI' ) && WP_CLI ) {
            \WP_CLI::add_command( 'yaymatik mati feedback', [ Feedback::class, 'command' ] );
        }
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
        register_rest_route(
            RestAPI::REST_NAMESPACE,
            '/mati/feedback',
            [
                'methods'             => \WP_REST_Server::CREATABLE,
                'callback'            => [ $this, 'feedback' ],
                'permission_callback' => $can,
                'args'                => [
                    'item' => [
                        'required' => true,
                        'type'     => 'string',
                        'enum'     => self::ITEMS,
                    ],
                    'yes'  => [
                        'required' => true,
                        'type'     => 'boolean',
                    ],
                    'note' => [
                        'type'      => 'string',
                        'default'   => '',
                        'maxLength' => 1000,
                    ],
                    'ref'  => [
                        'type'      => 'string',
                        'default'   => '',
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
        $answer = Draft::run( $this->client, sanitize_textarea_field( (string) $request['text'] ) );
        return is_wp_error( $answer ) ? $answer : rest_ensure_response( $answer );
    }

    /**
     * @param \WP_REST_Request $request
     */
    public function feedback( \WP_REST_Request $request ): \WP_REST_Response {
        Feedback::add( (string) $request['item'], (bool) $request['yes'], sanitize_textarea_field( (string) $request['note'] ), sanitize_textarea_field( (string) $request['ref'] ) );
        return rest_ensure_response( [ 'saved' => true ] );
    }
}
