<?php
namespace YayMatik\Pro\Workflow\Actions;

use YayMatik\Pro\Workflow\Apps\OtherApis;
use YayMatik\Pro\Workflow\Core\Http\OutgoingRequest;
use YayMatik\Pro\Workflow\Core\Http\TriggerPayload;
use YayMatik\Utils\SecretBox;
use YayMatik\Workflow\Core\Data\DataItem;
use YayMatik\Workflow\Core\Data\LearnedFields;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Data\Template;
use YayMatik\Workflow\Core\Data\Type;
use YayMatik\Workflow\Core\Data\Values;
use YayMatik\Workflow\Core\Steps\Action;
use YayMatik\Workflow\Core\Steps\Field;
use YayMatik\Workflow\Core\Steps\StepResult;
use YayMatik\Workflow\Core\Steps\Trigger;
use YayMatik\Workflow\Core\Storage\AccountStore;

defined( 'ABSPATH' ) || exit;

/** Calls an outside API, signed in with an Other APIs key; later steps read the status and the response's top-level fields learned by Send test. */
class SendHttpRequest extends Action {

    public const ID = 'send_http_request';

    public const BODY_ALL    = 'all';
    public const BODY_CUSTOM = 'custom';
    public const BODY_NONE   = 'none';

    /** Output key prefix of a learned response field: `body_id`. */
    public const FIELD_PREFIX = 'body_';

    private const MAX_HEADERS = 20;

    // RFC 9110 token characters.
    private const HEADER_NAME = "/^[A-Za-z0-9!#$%&'*+.^_`|~-]+$/D";

    // The address up to its path is typed, never a variable: a value from a call or an order can't pick the server.
    protected const TYPED_HOST = '#^https?://[^/?\#{}\s]+(?:[/?\#]|$)#i';

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return __( 'Send HTTP request', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'Call an outside API and use its answer.', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'globe';
    }

    public function category(): string {
        return self::CATEGORY_FLOW;
    }

    public function requires(): array {
        return [];
    }

    public function retryable(): bool {
        return true;
    }

    public function fields(): array {
        return [
            Field::select( 'method', __( 'Method', 'yaymatik-automation-for-woocommerce' ), array_combine( OutgoingRequest::METHODS, OutgoingRequest::METHODS ) )->default( 'POST' ),
            Field::text( 'url', __( 'URL', 'yaymatik-automation-for-woocommerce' ) )
                ->variables()
                ->placeholder( 'https://api.example.com/leads' )
                /* translators: {{ step }}: step name; keep {{ … }} as it is. */
                ->required( __( '{{ step }} needs a URL.', 'yaymatik-automation-for-woocommerce' ) ),
            Field::account( __( 'Sign in with', 'yaymatik-automation-for-woocommerce' ), OtherApis::ID )
                ->help( __( 'Adds its key to the request. API keys live in Integrations › Other APIs.', 'yaymatik-automation-for-woocommerce' ) ),
            Field::select(
                'body',
                __( 'Body', 'yaymatik-automation-for-woocommerce' ),
                [
                    self::BODY_ALL    => __( 'All trigger data, as JSON', 'yaymatik-automation-for-woocommerce' ),
                    self::BODY_CUSTOM => __( 'Custom JSON', 'yaymatik-automation-for-woocommerce' ),
                    self::BODY_NONE   => __( 'No body', 'yaymatik-automation-for-woocommerce' ),
                ]
            )->default( self::BODY_ALL )->show_if( 'method', [ 'POST', 'PUT', 'PATCH', 'DELETE' ] ),
            Field::textarea( 'json', __( 'JSON', 'yaymatik-automation-for-woocommerce' ) )
                ->variables()
                ->placeholder( '{ "email": "{{ customer.email }}" }' )
                /* translators: {{ step }}: step name; keep {{ … }} as it is. */
                ->required( __( '{{ step }} needs its JSON.', 'yaymatik-automation-for-woocommerce' ) )
                ->show_if( 'body', self::BODY_CUSTOM ),
            Field::inputs( 'headers', __( 'Headers', 'yaymatik-automation-for-woocommerce' ) ),
            Field::inputs( 'fields', __( 'Fields from a test response', 'yaymatik-automation-for-woocommerce' ) ),
        ];
    }

    public function summary(): string {
        /* translators: {{ config.method }}: e.g. POST, {{ config.url }}: the address; keep {{ … }} as it is. */
        return __( '{{ config.method }} {{ config.url }}', 'yaymatik-automation-for-woocommerce' );
    }

    /**
     * @param mixed $config
     */
    public function sanitize( $config ): array {
        $config            = parent::sanitize( $config );
        $config['headers'] = self::clean_headers( $config['headers'] );
        $config['fields']  = array_values( array_filter( LearnedFields::sanitize( $config['fields'] ), fn( array $field ) => false === strpos( $field['key'], '.' ) ) );
        return $config;
    }

    /**
     * Rows of `name` and `value`; blank rows dropped.
     *
     * @param array $rows
     */
    private static function clean_headers( array $rows ): array {
        $headers = [];
        foreach ( $rows as $row ) {
            $name = is_array( $row ) ? trim( sanitize_text_field( self::scalar( $row['name'] ?? '' ) ) ) : '';
            // Not sanitize_text_field(): it drops `%XX` and anything shaped like a tag, which a token may hold.
            $value = is_array( $row ) ? Field::single_line( self::scalar( $row['value'] ?? '' ) ) : '';
            if ( ( '' !== $name || '' !== $value ) && count( $headers ) < self::MAX_HEADERS ) {
                $headers[] = [
                    'name'  => $name,
                    'value' => $value,
                ];
            }
        }
        return $headers;
    }

    /**
     * @param array $config
     */
    public function validate( array $config ) {
        $error = $this->field_error( $config );
        if ( $error ) {
            return $error;
        }
        if ( ! preg_match( self::TYPED_HOST, $config['url'] ) ) {
            return $this->invalid( __( 'Start the URL with https:// and the server’s address, typed, not a variable.', 'yaymatik-automation-for-woocommerce' ), 'url' );
        }
        if ( self::BODY_CUSTOM === self::body_kind( $config ) && null === json_decode( (string) preg_replace( '/\{\{.*?\}\}/s', '0', $config['json'] ) ) ) {
            return $this->invalid( __( 'This isn’t valid JSON. Check the quotes, commas and brackets.', 'yaymatik-automation-for-woocommerce' ), 'json' );
        }
        foreach ( $config['headers'] as $header ) {
            if ( ! preg_match( self::HEADER_NAME, $header['name'] ) ) {
                return $this->invalid( __( 'Enter each header’s name with no spaces, e.g. X-Source.', 'yaymatik-automation-for-woocommerce' ), 'headers' );
            }
        }
        return true;
    }

    /**
     * `status`, then each learned top-level field of the response.
     *
     * @param array $config
     */
    public function outputs( array $config ): array {
        $outputs = [
            'status' => [
                'label' => __( 'Response status', 'yaymatik-automation-for-woocommerce' ),
                'type'  => Type::from_condition_type( DataItem::TYPE_NUMBER ),
            ],
        ];
        $types   = [
            LearnedFields::TYPE_NUMBER  => Type::from_condition_type( DataItem::TYPE_NUMBER ),
            LearnedFields::TYPE_BOOLEAN => Type::boolean(),
        ];
        foreach ( (array) ( $config['fields'] ?? [] ) as $field ) {
            $outputs[ self::FIELD_PREFIX . $field['key'] ] = [
                /* translators: %s: a field of the response, e.g. "id" */
                'label' => sprintf( __( 'Response %s', 'yaymatik-automation-for-woocommerce' ), $field['key'] ),
                'type'  => $types[ $field['type'] ] ?? Type::string(),
            ];
        }
        return $outputs;
    }

    /**
     * The learned samples, typed.
     *
     * @param array $config
     */
    public function sample_outputs( array $config ): array {
        $outputs = [ 'status' => 200 ];
        foreach ( LearnedFields::body( (array) ( $config['fields'] ?? [] ) ) as $key => $value ) {
            $outputs[ self::FIELD_PREFIX . $key ] = $value;
        }
        return $outputs;
    }

    /**
     * @param Scope $scope
     * @param array $config
     */
    public function run( Scope $scope, array $config ): StepResult {
        $request = $this->request( $scope, $scope->trigger(), $config );
        if ( is_string( $request ) ) {
            return StepResult::failed( $request );
        }
        $sent = $this->answered( OutgoingRequest::send( ...$request ), $config );
        if ( ! $sent['ok'] ) {
            return StepResult::failed( $sent['message'], $sent['retry'] )->with_detail( $sent['detail'] );
        }
        $outputs = [ 'status' => $sent['status'] ];
        foreach ( self::top_level( $sent['body'] ) as $key => $value ) {
            $outputs[ self::FIELD_PREFIX . $key ] = $value;
        }
        return StepResult::ok( $outputs )->with_detail( $sent['detail'] );
    }

    /**
     * The request to send: method, URL, headers, body (null for none) and the secret header names, as `OutgoingRequest::send()` takes them; a string says why it can't be sent.
     *
     * @param Values       $values
     * @param Trigger|null $trigger
     * @param array        $config  Sanitized, valid.
     * @return array|string
     */
    public function request( Values $values, ?Trigger $trigger, array $config ) {
        $headers = [];
        foreach ( $config['headers'] as $header ) {
            $headers[ $header['name'] ] = $header['value'];
        }
        $secret = [];
        if ( $config['account'] ) {
            // Checked by the field: the account exists.
            $account = (array) AccountStore::find( (int) $config['account'] );
            $key     = SecretBox::open( (string) ( $account['secret'] ?? '' ) );
            if ( null === $key ) {
                /* translators: %s: account name, e.g. "ERP API" */
                return sprintf( __( 'The key of “%s” can’t be read since the site moved. Re-enter the key in Integrations › Other APIs.', 'yaymatik-automation-for-woocommerce' ), (string) ( $account['label'] ?? '' ) );
            }
            $name             = (string) ( $account['meta']['header'] ?? '' );
            $headers          = array_filter( $headers, fn( $typed ) => 0 !== strcasecmp( (string) $typed, $name ), ARRAY_FILTER_USE_KEY );
            $headers[ $name ] = $key;
            $secret[]         = $name;
        }
        $body = null;
        $kind = self::body_kind( $config );
        if ( self::BODY_ALL === $kind ) {
            $body = (string) wp_json_encode( (object) TriggerPayload::of( $values, $trigger ) );
        } elseif ( self::BODY_CUSTOM === $kind ) {
            $body = self::render_json( $config['json'], $values );
            if ( null === json_decode( $body ) ) {
                return __( 'The custom JSON isn’t valid once its variables are filled in.', 'yaymatik-automation-for-woocommerce' );
            }
        }
        if ( null !== $body && ! self::has_header( $headers, 'Content-Type' ) ) {
            $headers['Content-Type'] = 'application/json';
        }
        return [ $config['method'], self::render_url( $config['url'], $values ), $headers, $body, $secret ];
    }

    /**
     * `OutgoingRequest::send()`'s result as this step reads the answer: a service that refuses with a 200 turns it into a failure here.
     *
     * @param array $sent
     * @param array $config
     */
    public function answered( array $sent, array $config ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- a step reading its answer may need its config.
        return $sent;
    }

    /**
     * A response body's top-level plain values, when it is a JSON object.
     *
     * @param string $body
     */
    public static function top_level( string $body ): array {
        $data = json_decode( $body, true );
        if ( ! is_array( $data ) || array_keys( $data ) === range( 0, count( $data ) - 1 ) ) {
            return [];
        }
        return array_filter( $data, fn( $value ) => is_scalar( $value ) );
    }

    /**
     * Each variable's text escaped for the JSON string it sits in; outside a string, a number or true/false as it is, other text quoted and an empty value null. The text around stays as typed.
     *
     * @param string $json
     * @param Values $values
     */
    private static function render_json( string $json, Values $values ): string {
        $template  = new Template();
        $out       = '';
        $in_string = false;
        foreach ( $template->parse( $json ) as $token ) {
            if ( 'text' === $token['type'] || null !== $token['error'] ) {
                $text = 'text' === $token['type'] ? $token['text'] : $token['raw'];
                $out .= $text;
                // Variables never add a bare quote: only the typed text opens and closes strings.
                $in_string = self::ends_in_string( $text, $in_string );
                continue;
            }
            $value  = $template->render( $token['raw'], $values );
            $quoted = (string) wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
            if ( $in_string ) {
                $out .= substr( $quoted, 1, -1 );
            } elseif ( '' === $value ) {
                $out .= 'null';
            } elseif ( 'true' === $value || 'false' === $value || preg_match( '/^-?(?:0|[1-9]\d*)(?:\.\d+)?(?:[eE][+-]?\d+)?$/D', $value ) ) {
                $out .= $value;
            } else {
                $out .= $quoted;
            }
        }
        return $out;
    }

    /**
     * Whether JSON text that starts inside a string (or not) ends inside one.
     *
     * @param string $text
     * @param bool   $in_string
     */
    private static function ends_in_string( string $text, bool $in_string ): bool {
        $length = strlen( $text );
        for ( $i = 0; $i < $length; $i++ ) {
            if ( $in_string && '\\' === $text[ $i ] ) {
                ++$i;
            } elseif ( '"' === $text[ $i ] ) {
                $in_string = ! $in_string;
            }
        }
        return $in_string;
    }

    /**
     * Each variable's text URL-encoded, so it can't change the address it sits in.
     *
     * @param string $url
     * @param Values $values
     */
    private static function render_url( string $url, Values $values ): string {
        return self::render_each( $url, $values, 'rawurlencode' );
    }

    /**
     * @param string   $text
     * @param Values   $values
     * @param callable $escape
     */
    private static function render_each( string $text, Values $values, callable $escape ): string {
        $template = new Template();
        $out      = '';
        foreach ( $template->parse( $text ) as $token ) {
            if ( 'text' === $token['type'] ) {
                $out .= $token['text'];
            } elseif ( null !== $token['error'] ) {
                $out .= $token['raw'];
            } else {
                $out .= $escape( $template->render( $token['raw'], $values ) );
            }
        }
        return $out;
    }

    /**
     * @param array $config
     */
    private static function body_kind( array $config ): string {
        return 'GET' === $config['method'] ? self::BODY_NONE : (string) $config['body'];
    }

    /**
     * @param array  $headers
     * @param string $name
     */
    private static function has_header( array $headers, string $name ): bool {
        return in_array( strtolower( $name ), array_map( 'strtolower', array_map( 'strval', array_keys( $headers ) ) ), true );
    }
}
