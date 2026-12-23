<?php
namespace YayMatik\Pro\Workflow\Core\Http;

use YayMatik\Utils\SecretBox;

defined( 'ABSPATH' ) || exit;

/** Sends one request to an outside service and describes it for run history: secrets masked, bodies cut. */
final class OutgoingRequest {

    public const METHODS = [ 'POST', 'GET', 'PUT', 'PATCH', 'DELETE' ];

    public const TIMEOUT = 15;

    /** Bytes of a body run history keeps. */
    public const CAP = 10240;

    private const MASK = '••••';

    /**
     * @param string      $method
     * @param string      $url
     * @param array       $headers Name => value.
     * @param string|null $body    Null sends none.
     * @param string[]    $secret  Header names whose value is a secret; `Authorization` always is.
     * @param bool        $hide_url The address after its host is a secret too.
     * @return array `ok`, `retry` (the failure may pass), `status` (0 without an answer), `reason`, `ms`, `body`, `message` (the run history line), `detail`.
     */
    public static function send( string $method, string $url, array $headers, ?string $body, array $secret, bool $hide_url = false ): array {
        $start    = microtime( true );
        $args     = [
            'method'      => $method,
            'timeout'     => self::TIMEOUT,
            // A redirect would resend the signed-in key to an address nobody typed: a 3xx is the answer.
            'redirection' => 0,
            'headers'     => $headers,
        ];
        $args    += null === $body ? [] : [ 'body' => $body ];
        $response = wp_remote_request( $url, $args );
        $ms       = (int) round( ( microtime( true ) - $start ) * 1000 );
        $shown    = $hide_url ? self::hidden_url( $url ) : $url;
        $where    = $method . ' ' . ( $hide_url ? $shown : self::short_url( $url ) );
        $request  = self::describe_request( $method, $shown, $headers, $body, $secret );

        if ( is_wp_error( $response ) ) {
            $message = sprintf(
                /* translators: 1: method and address, e.g. "POST api.example.com/leads", 2: why, e.g. "Operation timed out" */
                __( '%1$s → no answer: %2$s', 'yaymatik-automation-for-woocommerce' ),
                $where,
                $response->get_error_message()
            );
            return [
                'ok'      => false,
                'retry'   => true,
                'status'  => 0,
                'reason'  => '',
                'ms'      => $ms,
                'body'    => '',
                'message' => $message,
                'detail'  => [
                    'line'    => $message,
                    'request' => $request,
                ],
            ];
        }

        $status = (int) wp_remote_retrieve_response_code( $response );
        $reason = (string) wp_remote_retrieve_response_message( $response );
        $text   = (string) wp_remote_retrieve_body( $response );
        $ok     = $status >= 200 && $status < 300;
        $line   = $ok
            /* translators: 1: method and address, e.g. "POST api.example.com/leads", 2: HTTP status, e.g. 200, 3: milliseconds */
            ? sprintf( __( '%1$s → %2$d in %3$d ms', 'yaymatik-automation-for-woocommerce' ), $where, $status, $ms )
            /* translators: 1: method and address, e.g. "POST api.example.com/leads", 2: HTTP status and its reason, e.g. "500 Internal Server Error" */
            : sprintf( __( '%1$s → %2$s', 'yaymatik-automation-for-woocommerce' ), $where, trim( $status . ' ' . $reason ) );
        return [
            'ok'      => $ok,
            // A busy or broken server may answer later; any other answer stays the same.
            'retry'   => 429 === $status || $status >= 500,
            'status'  => $status,
            'reason'  => $reason,
            'ms'      => $ms,
            'body'    => $text,
            'message' => $line,
            'detail'  => [
                'line'     => $line,
                'request'  => $request,
                'response' => trim( $status . ' ' . $reason ) . ( '' === $text ? '' : "\n\n" . self::cap( $text ) ),
            ],
        ];
    }

    /**
     * The request as run history shows it: secret header values masked (any whose name says key, token, secret, auth, password or signature), the body cut.
     *
     * @param string      $method
     * @param string      $url
     * @param array       $headers
     * @param string|null $body
     * @param string[]    $secret
     */
    public static function describe_request( string $method, string $url, array $headers, ?string $body, array $secret ): string {
        $secret = array_map( 'strtolower', array_merge( $secret, [ 'Authorization' ] ) );
        $lines  = [ $method . ' ' . $url ];
        foreach ( $headers as $name => $value ) {
            $hide    = in_array( strtolower( (string) $name ), $secret, true ) || preg_match( '/key|token|secret|auth|password|signature/i', (string) $name );
            $lines[] = $name . ': ' . ( $hide ? self::mask( (string) $value ) : $value );
        }
        return implode( "\n", $lines ) . ( null === $body || '' === $body ? '' : "\n\n" . self::cap( $body ) );
    }

    /**
     * `•••• a71c`: the last 4 characters of a long secret, none of a short one.
     *
     * @param string $secret
     */
    public static function mask( string $secret ): string {
        $last4 = SecretBox::last4( $secret );
        return '' === $last4 ? self::MASK : self::MASK . ' ' . $last4;
    }

    /**
     * The first 10 KB of a text, cut on a character boundary.
     *
     * @param string $text
     */
    public static function cap( string $text ): string {
        if ( strlen( $text ) <= self::CAP ) {
            return $text;
        }
        /* translators: %d: size in KB, e.g. 10 */
        return mb_strcut( $text, 0, self::CAP, 'UTF-8' ) . "\n" . sprintf( __( '… cut at %d KB', 'yaymatik-automation-for-woocommerce' ), self::CAP / 1024 );
    }

    /**
     * `hooks.zapier.com/•••• 3xk9`: host, then the rest masked.
     *
     * @param string $url
     */
    private static function hidden_url( string $url ): string {
        preg_match( '#^(?:https?://)?(?:[^/?\#@]*@)?([^/?\#]*)[/?\#]?(.*)$#is', $url, $parts );
        return ( $parts[1] ?? '' ) . '/' . self::mask( rtrim( $parts[2] ?? '', '/' ) );
    }

    /**
     * `api.example.com/leads`: host and path, as a card or run history names the address.
     *
     * @param string $url
     */
    private static function short_url( string $url ): string {
        $parts = wp_parse_url( $url );
        if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
            return $url;
        }
        return $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) . rtrim( (string) ( $parts['path'] ?? '' ), '/' );
    }
}
