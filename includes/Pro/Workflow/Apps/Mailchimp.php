<?php
namespace YayMatik\Pro\Workflow\Apps;

use YayMatik\Workflow\Core\Apps\AppType;

defined( 'ABSPATH' ) || exit;

/** A Mailchimp account, signed in with an API key whose suffix names its data center. */
final class Mailchimp extends AppType {

    public const ID = 'mailchimp';

    // The data center goes into the host name, so only its own shape (`us21`) is read.
    private const KEY = '/^[0-9a-f]{32}-([a-z]{2,4}[0-9]{1,3})$/D';

    // Mailchimp lists at most 1,000 audiences a page.
    private const MAX_LISTS = 1000;

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return 'Mailchimp';
    }

    public function description(): string {
        return __( 'Add customers to an audience and tag them.', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'mail';
    }

    public function kind(): string {
        return 'service';
    }

    public function used_in(): string {
        return __( 'Use it in the Mailchimp contact and tag steps.', 'yaymatik-automation-for-woocommerce' );
    }

    public function secret_label(): string {
        return __( 'API key', 'yaymatik-automation-for-woocommerce' );
    }

    public function name_placeholder(): string {
        return __( 'e.g. Store newsletter', 'yaymatik-automation-for-woocommerce' );
    }

    public function setup(): array {
        return [
            [
                'title' => __( 'Create an API key', 'yaymatik-automation-for-woocommerce' ),
                'body'  => __( 'In Mailchimp, open your profile › Extras › API keys, then click Create A Key.', 'yaymatik-automation-for-woocommerce' ),
                'link'  => [
                    'label' => __( 'Open API keys', 'yaymatik-automation-for-woocommerce' ),
                    'url'   => 'https://admin.mailchimp.com/account/api/',
                ],
            ],
            [
                'title' => __( 'Paste the key', 'yaymatik-automation-for-woocommerce' ),
                'body'  => __( 'It ends with your data center, e.g. -us21.', 'yaymatik-automation-for-woocommerce' ),
            ],
        ];
    }

    /**
     * `/ping`, then the account's name: "main (us21)" becomes the account's name when none is given.
     *
     * @param string $secret
     * @param array  $meta
     */
    public function check( string $secret, array $meta ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- a key has no settings.
        if ( '' === self::data_center( $secret ) ) {
            return [
                'ok'      => false,
                'message' => __( 'Paste the whole API key: it ends with your data center, e.g. -us21.', 'yaymatik-automation-for-woocommerce' ),
            ];
        }
        $ping = self::call( 'GET', 'ping', $secret );
        if ( is_wp_error( $ping ) ) {
            return [
                'ok'      => false,
                'message' => $ping->get_error_message(),
            ];
        }
        $root = self::call( 'GET', '?fields=account_name', $secret );
        if ( is_wp_error( $root ) ) {
            return [
                'ok'      => false,
                'message' => $root->get_error_message(),
            ];
        }
        $name = trim( (string) ( $root['account_name'] ?? '' ) );
        $name = '' === $name ? self::data_center( $secret ) : $name . ' (' . self::data_center( $secret ) . ')';
        return [
            'ok'      => true,
            /* translators: %s: Mailchimp account name and data center, e.g. "main (us21)" */
            'message' => sprintf( __( 'Connected to %s.', 'yaymatik-automation-for-woocommerce' ), $name ),
            'label'   => $name,
        ];
    }

    /**
     * `audiences`: the account's audiences, their contact count as the hint.
     *
     * @param string $list
     * @param string $secret
     * @param array  $meta
     * @return array[]|\WP_Error
     */
    public function remote_list( string $list, string $secret, array $meta ) {
        if ( 'audiences' !== $list ) {
            return parent::remote_list( $list, $secret, $meta );
        }
        $answer = self::call( 'GET', 'lists?count=' . self::MAX_LISTS . '&fields=lists.id,lists.name,lists.stats.member_count', $secret );
        if ( is_wp_error( $answer ) ) {
            return $answer;
        }
        $items = [];
        foreach ( array_filter( (array) ( $answer['lists'] ?? [] ), 'is_array' ) as $audience ) {
            $items[] = [
                'value' => (string) ( $audience['id'] ?? '' ),
                'label' => (string) ( $audience['name'] ?? '' ),
                'hint'  => number_format_i18n( (int) ( $audience['stats']['member_count'] ?? 0 ) ),
            ];
        }
        usort( $items, fn( array $a, array $b ) => strnatcasecmp( $a['label'], $b['label'] ) );
        return $items;
    }

    /**
     * `us21` from a key ending in `-us21`; '' when it isn't a Mailchimp API key.
     *
     * @param string $key
     */
    public static function data_center( string $key ): string {
        return preg_match( self::KEY, $key, $match ) ? $match[1] : '';
    }

    /**
     * The API address of a path, on the key's data center.
     *
     * @param string $key
     * @param string $path
     */
    public static function url( string $key, string $path ): string {
        return 'https://' . self::data_center( $key ) . '.api.mailchimp.com/3.0/' . $path;
    }

    /**
     * HTTP basic sign-in: any user name, the key as the password.
     *
     * @param string $key
     */
    public static function authorization( string $key ): string {
        return 'Basic ' . base64_encode( 'yaymatik:' . $key ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP basic auth.
    }

    /**
     * Mailchimp ids a contact in an audience by the MD5 of its lowercased email.
     *
     * @param string $email
     */
    public static function subscriber_hash( string $email ): string {
        return md5( strtolower( trim( $email ) ) );
    }

    /**
     * What a refusal means for the store owner.
     *
     * @param int    $status
     * @param string $title
     * @param string $detail
     */
    public static function error_message( int $status, string $title, string $detail ): string {
        if ( 401 === $status ) {
            return __( 'Mailchimp rejected the API key. Update it in Integrations › Mailchimp.', 'yaymatik-automation-for-woocommerce' );
        }
        if ( 429 === $status ) {
            return __( 'Mailchimp is busy right now. Try again in a minute.', 'yaymatik-automation-for-woocommerce' );
        }
        if ( $status >= 500 ) {
            /* translators: %d: HTTP status, e.g. 503 */
            return sprintf( __( 'Mailchimp answered %d. Try again later.', 'yaymatik-automation-for-woocommerce' ), $status );
        }
        $reason = '' === $detail ? $title : $detail;
        if ( '' === $reason ) {
            /* translators: %d: HTTP status, e.g. 400 */
            return sprintf( __( 'Mailchimp answered %d with no reason.', 'yaymatik-automation-for-woocommerce' ), $status );
        }
        /* translators: %s: Mailchimp's reason, e.g. "ann@example looks fake or invalid, please enter a real email address." */
        return sprintf( __( 'Mailchimp refused it: %s', 'yaymatik-automation-for-woocommerce' ), $reason );
    }

    /**
     * One API call with the key; a refusal is a WP_Error in plain words.
     *
     * @param string $method
     * @param string $path
     * @param string $key
     * @return array|\WP_Error
     */
    private static function call( string $method, string $path, string $key ) {
        $response = wp_remote_request(
            self::url( $key, $path ),
            [
                'method'      => $method,
                'timeout'     => 15,
                // A redirect would resend the key to an address nobody typed.
                'redirection' => 0,
                'headers'     => [ 'Authorization' => self::authorization( $key ) ],
            ]
        );
        if ( is_wp_error( $response ) ) {
            return new \WP_Error(
                'yaymatik_mailchimp_unreachable',
                /* translators: %s: why, e.g. "Operation timed out" */
                sprintf( __( 'Mailchimp didn’t answer: %s', 'yaymatik-automation-for-woocommerce' ), $response->get_error_message() ),
                [ 'status' => 502 ]
            );
        }
        $status = (int) wp_remote_retrieve_response_code( $response );
        $answer = json_decode( (string) wp_remote_retrieve_body( $response ), true );
        $answer = is_array( $answer ) ? $answer : [];
        if ( $status < 200 || $status >= 300 ) {
            return new \WP_Error(
                'yaymatik_mailchimp_error',
                self::error_message( $status, (string) ( $answer['title'] ?? '' ), (string) ( $answer['detail'] ?? '' ) ),
                [ 'status' => $status >= 500 ? 502 : 400 ]
            );
        }
        return $answer;
    }
}
