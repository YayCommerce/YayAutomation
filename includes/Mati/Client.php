<?php
namespace YayMatik\Mati;

defined( 'ABSPATH' ) || exit;

/** Mati's one way to ask a model: an OpenAI-compatible chat request that answers JSON in a given schema. */
final class Client {

    private const ENDPOINTS = [
        'gemini'     => 'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions',
        'groq'       => 'https://api.groq.com/openai/v1/chat/completions',
        'openrouter' => 'https://openrouter.ai/api/v1/chat/completions',
    ];

    private const DAILY_CAP = 200;

    /** @var string */
    private $provider;

    /** @var string */
    private $model;

    /** @var string */
    private $key;

    /**
     * @param string $provider
     * @param string $model
     * @param string $key
     */
    public function __construct( string $provider, string $model, string $key ) {
        $this->provider = $provider;
        $this->model    = $model;
        $this->key      = $key;
    }

    /** The client the wp-config constants describe, or null when Mati isn't set up. */
    public static function configured(): ?self {
        if ( ! defined( 'YAYMATIK_AI_PROVIDER' ) || ! defined( 'YAYMATIK_AI_MODEL' ) || ! defined( 'YAYMATIK_AI_KEY' ) ) {
            return null;
        }
        $provider = strtolower( (string) YAYMATIK_AI_PROVIDER );
        if ( ! isset( self::ENDPOINTS[ $provider ] ) || '' === (string) YAYMATIK_AI_MODEL || '' === (string) YAYMATIK_AI_KEY ) {
            return null;
        }
        return new self( $provider, (string) YAYMATIK_AI_MODEL, (string) YAYMATIK_AI_KEY );
    }

    /**
     * Ask the model; the reply is the parsed JSON plus tokens in and out.
     *
     * @param string  $system
     * @param array[] $messages
     * @param string  $name
     * @param array   $schema
     * @return array|\WP_Error
     */
    public function ask( string $system, array $messages, string $name, array $schema ) {
        if ( ! $this->calls_left() ) {
            return new \WP_Error( 'yaymatik_mati_cap', __( 'Mati has reached today’s limit of calls on this site. Try again tomorrow.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 429 ] );
        }
        $sent = [
            [
                'role'    => 'system',
                'content' => $system,
            ],
        ];
        foreach ( $messages as $message ) {
            $sent[] = [
                'role'    => $message['role'],
                'content' => self::mask( (string) $message['content'] ),
            ];
        }
        // A free-tier model can take most of the timeout; PHP's own limit is often 30 seconds.
        wc_set_time_limit( 90 );
        $response = wp_remote_post(
            self::ENDPOINTS[ $this->provider ],
            [
                'timeout' => 60,
                'headers' => [
                    'Authorization' => 'Bearer ' . $this->key,
                    'Content-Type'  => 'application/json',
                ],
                'body'    => wp_json_encode(
                    [
                        'model'           => $this->model,
                        'messages'        => $sent,
                        'response_format' => [
                            'type'        => 'json_schema',
                            'json_schema' => [
                                'name'   => $name,
                                'schema' => $schema,
                            ],
                        ],
                    ]
                ),
            ]
        );
        if ( is_wp_error( $response ) ) {
            return new \WP_Error(
                'yaymatik_mati_unreachable',
                /* translators: %s: why, e.g. "Operation timed out" */
                sprintf( __( 'The AI provider didn’t answer: %s', 'yaymatik-automation-for-woocommerce' ), $this->redact( $response->get_error_message() ) ),
                [ 'status' => 502 ]
            );
        }
        $status = (int) wp_remote_retrieve_response_code( $response );
        $answer = json_decode( (string) wp_remote_retrieve_body( $response ), true );
        if ( 200 !== $status ) {
            return $this->refused( $status, is_array( $answer ) ? $answer : [] );
        }
        $this->count_call();
        $content = $answer['choices'][0]['message']['content'] ?? null;
        $reply   = is_string( $content ) ? json_decode( $content, true ) : null;
        if ( ! is_array( $reply ) ) {
            return new \WP_Error( 'yaymatik_mati_bad_reply', __( 'The model’s reply wasn’t the JSON Mati asked for. Try again, or pick another model.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 502 ] );
        }
        return [
            'reply'  => $reply,
            'tokens' => [ (int) ( $answer['usage']['prompt_tokens'] ?? 0 ), (int) ( $answer['usage']['completion_tokens'] ?? 0 ) ],
        ];
    }

    /**
     * Emails and phone numbers become `<email>` and `<phone>`: free tiers may train on prompts.
     *
     * @param string $text
     */
    public static function mask( string $text ): string {
        $text = (string) preg_replace( '/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '<email>', $text );
        return (string) preg_replace_callback(
            '/(?<![\d.])\+?\(?\d[\d\s().-]{6,}\d(?![\w])/',
            static function ( array $hit ): string {
                $found  = $hit[0];
                $digits = strlen( (string) preg_replace( '/\D/', '', $found ) );
                // A bare digit run is an id or a timestamp unless it starts with 0, as local phone numbers do.
                $id = preg_match( '/^\d+$/', $found ) && '0' !== $found[0];
                // Dates, IP addresses and amounts grouped by dots carry as many digits as a phone number.
                $other = preg_match( '/^\d{4}-\d{2}-\d{2}|^\d{1,3}(\.\d{1,3}){3}$|^\d{1,3}(\.\d{3})+$/', $found );
                if ( $digits < 9 || $digits > 15 || $id || $other ) {
                    return $found;
                }
                return '<phone>';
            },
            $text
        );
    }

    private function calls_left(): bool {
        return (int) get_transient( self::cap_key() ) < self::DAILY_CAP;
    }

    /** Only answered calls count: a bad key or an outage must not use up the day. Not atomic; it guards against loops, not exact counts. */
    private function count_call(): void {
        set_transient( self::cap_key(), (int) get_transient( self::cap_key() ) + 1, DAY_IN_SECONDS );
    }

    private static function cap_key(): string {
        return 'yaymatik_mati_calls_' . gmdate( 'Ymd' );
    }

    /**
     * @param int   $status
     * @param array $answer
     */
    private function refused( int $status, array $answer ): \WP_Error {
        $said = $this->redact( (string) ( $answer['error']['message'] ?? ( $answer[0]['error']['message'] ?? '' ) ) );
        if ( 401 === $status || 403 === $status ) {
            $message = __( 'The AI provider refused the key. Check YAYMATIK_AI_KEY in wp-config.php.', 'yaymatik-automation-for-woocommerce' );
        } elseif ( 429 === $status ) {
            $message = __( 'The AI provider’s rate limit was reached. Wait a minute and try again.', 'yaymatik-automation-for-woocommerce' );
        } else {
            /* translators: %d: HTTP status, e.g. 503 */
            $message = sprintf( __( 'The AI provider answered %d.', 'yaymatik-automation-for-woocommerce' ), $status ) . ( '' === $said ? '' : ' ' . $said );
        }
        return new \WP_Error( 'yaymatik_mati_refused', $message, [ 'status' => 502 ] );
    }

    /**
     * @param string $text
     */
    private function redact( string $text ): string {
        return str_replace( $this->key, '••••', $text );
    }
}
