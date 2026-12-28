<?php
namespace YayMatik\Pro\Workflow\Apps;

use YayMatik\Workflow\Core\Apps\AppType;

defined( 'ABSPATH' ) || exit;

/** A Brevo account, signed in with an API key. */
final class Brevo extends AppType {

    public const ID = 'brevo';

    public const API = 'https://api.brevo.com/v3/';

    // Brevo lists at most 50 lists a page.
    private const PAGE = 50;

    private const MAX_LISTS = 1000;

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return 'Brevo';
    }

    public function description(): string {
        return __( 'Add customers to a contact list.', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'mail';
    }

    public function kind(): string {
        return 'service';
    }

    public function used_in(): string {
        return __( 'Use it in the Add or update Brevo contact step.', 'yaymatik-automation-for-woocommerce' );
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
                'body'  => __( 'In Brevo, open your profile › SMTP & API › API keys, then click Generate a new API key.', 'yaymatik-automation-for-woocommerce' ),
                'link'  => [
                    'label' => __( 'Open API keys', 'yaymatik-automation-for-woocommerce' ),
                    'url'   => 'https://app.brevo.com/settings/keys/api',
                ],
            ],
            [
                'title' => __( 'Paste the key', 'yaymatik-automation-for-woocommerce' ),
                'body'  => __( 'It starts with xkeysib-.', 'yaymatik-automation-for-woocommerce' ),
            ],
        ];
    }

    /**
     * `GET /account`: the company name becomes the account's name when none is given.
     *
     * @param string $secret
     * @param array  $meta
     */
    public function check( string $secret, array $meta ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- a key has no settings.
        // Brevo's SMTP keys sit on the same page and look alike, but only sign in to its mail relay.
        if ( 0 === strpos( $secret, 'xsmtpsib-' ) ) {
            return [
                'ok'      => false,
                'message' => __( 'This is an SMTP key. Open the API keys tab and paste an API key, starting with xkeysib-.', 'yaymatik-automation-for-woocommerce' ),
            ];
        }
        $account = self::call( 'account', $secret );
        if ( is_wp_error( $account ) ) {
            return [
                'ok'      => false,
                'message' => $account->get_error_message(),
            ];
        }
        $name = trim( (string) ( $account['companyName'] ?? '' ) );
        $name = '' === $name ? (string) ( $account['email'] ?? '' ) : $name;
        return [
            'ok'      => true,
            /* translators: %s: Brevo company name, e.g. "Acme Store" */
            'message' => sprintf( __( 'Connected to %s.', 'yaymatik-automation-for-woocommerce' ), $name ),
            'label'   => $name,
        ];
    }

    /**
     * `lists`: the account's contact lists, their contact count as the hint.
     *
     * @param string $list
     * @param string $secret
     * @param array  $meta
     * @return array[]|\WP_Error
     */
    public function remote_list( string $list, string $secret, array $meta ) {
        if ( 'lists' !== $list ) {
            return parent::remote_list( $list, $secret, $meta );
        }
        $items = [];
        for ( $offset = 0; $offset < self::MAX_LISTS; $offset += self::PAGE ) {
            $answer = self::call( 'contacts/lists?limit=' . self::PAGE . '&offset=' . $offset, $secret );
            if ( is_wp_error( $answer ) ) {
                return $answer;
            }
            $page = array_filter( (array) ( $answer['lists'] ?? [] ), 'is_array' );
            foreach ( $page as $brevo_list ) {
                $items[] = [
                    'value' => (string) ( $brevo_list['id'] ?? '' ),
                    'label' => (string) ( $brevo_list['name'] ?? '' ),
                    'hint'  => number_format_i18n( (int) ( $brevo_list['uniqueSubscribers'] ?? $brevo_list['totalSubscribers'] ?? 0 ) ),
                ];
            }
            if ( count( $page ) < self::PAGE || count( $items ) >= (int) ( $answer['count'] ?? 0 ) ) {
                break;
            }
        }
        usort( $items, fn( array $a, array $b ) => strnatcasecmp( $a['label'], $b['label'] ) );
        return $items;
    }

    /**
     * What a refusal means for the store owner.
     *
     * @param int    $status
     * @param string $reason
     */
    public static function error_message( int $status, string $reason ): string {
        if ( 401 === $status && self::unknown_ip( $reason ) ) {
            /* translators: %s: Brevo's reason, naming the site's IP address */
            return sprintf( __( 'Brevo blocked this site’s IP address. Add it in Brevo › Security › Authorised IPs, or turn that protection off. Brevo said: %s', 'yaymatik-automation-for-woocommerce' ), $reason );
        }
        if ( 401 === $status ) {
            return __( 'Brevo rejected the API key. Update it in Integrations › Brevo.', 'yaymatik-automation-for-woocommerce' );
        }
        if ( 429 === $status ) {
            return __( 'Brevo is busy right now. Try again in a minute.', 'yaymatik-automation-for-woocommerce' );
        }
        if ( $status >= 500 ) {
            /* translators: %d: HTTP status, e.g. 503 */
            return sprintf( __( 'Brevo answered %d. Try again later.', 'yaymatik-automation-for-woocommerce' ), $status );
        }
        if ( '' === $reason ) {
            /* translators: %d: HTTP status, e.g. 400 */
            return sprintf( __( 'Brevo answered %d with no reason.', 'yaymatik-automation-for-woocommerce' ), $status );
        }
        /* translators: %s: Brevo's reason, e.g. "Invalid email address" */
        return sprintf( __( 'Brevo refused it: %s', 'yaymatik-automation-for-woocommerce' ), $reason );
    }

    /**
     * A 401 for the site's IP address, not the key: Brevo's "Authorised IPs" protection, on by default for new accounts.
     *
     * @param string $reason
     */
    public static function unknown_ip( string $reason ): bool {
        return false !== stripos( $reason, 'IP address' );
    }

    /**
     * One GET with the key; a refusal is a WP_Error in plain words.
     *
     * @param string $path
     * @param string $key
     * @return array|\WP_Error
     */
    private static function call( string $path, string $key ) {
        $response = wp_remote_request(
            self::API . $path,
            [
                'method'      => 'GET',
                'timeout'     => 15,
                // A redirect would resend the key to an address nobody typed.
                'redirection' => 0,
                'headers'     => [
                    'api-key' => $key,
                    'Accept'  => 'application/json',
                ],
            ]
        );
        if ( is_wp_error( $response ) ) {
            return new \WP_Error(
                'yaymatik_brevo_unreachable',
                /* translators: %s: why, e.g. "Operation timed out" */
                sprintf( __( 'Brevo didn’t answer: %s', 'yaymatik-automation-for-woocommerce' ), $response->get_error_message() ),
                [ 'status' => 502 ]
            );
        }
        $status = (int) wp_remote_retrieve_response_code( $response );
        $answer = json_decode( (string) wp_remote_retrieve_body( $response ), true );
        $answer = is_array( $answer ) ? $answer : [];
        if ( $status < 200 || $status >= 300 ) {
            return new \WP_Error(
                'yaymatik_brevo_error',
                self::error_message( $status, (string) ( $answer['message'] ?? '' ) ),
                [ 'status' => $status >= 500 ? 502 : 400 ]
            );
        }
        return $answer;
    }
}
