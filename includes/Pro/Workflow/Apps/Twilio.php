<?php
namespace YayMatik\Pro\Workflow\Apps;

use YayMatik\Workflow\Core\Apps\AppType;

defined( 'ABSPATH' ) || exit;

/** A Twilio account: its Account SID in plain sight, its Auth Token as the secret. */
final class Twilio extends AppType {

    public const ID = 'twilio';

    public const API = 'https://api.twilio.com/2010-04-01/Accounts/';

    // The SID goes into the address, so only its own shape is sent.
    private const SID = '/^AC[0-9a-f]{32}$/D';

    // Twilio's error code for an Auth Token or SID it doesn't know.
    public const AUTH_ERROR = 20003;

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return 'Twilio';
    }

    public function description(): string {
        return __( 'Text messages from your Twilio number.', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'message-square';
    }

    public function kind(): string {
        return 'service';
    }

    public function used_in(): string {
        return __( 'Use it in the Send SMS (Twilio) step.', 'yaymatik-automation-for-woocommerce' );
    }

    public function secret_label(): string {
        return __( 'Auth Token', 'yaymatik-automation-for-woocommerce' );
    }

    public function name_placeholder(): string {
        return __( 'e.g. Store texts', 'yaymatik-automation-for-woocommerce' );
    }

    public function setup(): array {
        return [
            [
                'title' => __( 'Get a phone number', 'yaymatik-automation-for-woocommerce' ),
                'body'  => __( 'In the Twilio Console, buy a number that can send SMS, or use your trial number.', 'yaymatik-automation-for-woocommerce' ),
                'link'  => [
                    'label' => __( 'Open the Twilio Console', 'yaymatik-automation-for-woocommerce' ),
                    'url'   => 'https://console.twilio.com/',
                ],
            ],
            [
                'title' => __( 'Copy the Account SID and Auth Token', 'yaymatik-automation-for-woocommerce' ),
                'body'  => __( 'Both are on the Console’s home page, under Account Info.', 'yaymatik-automation-for-woocommerce' ),
            ],
        ];
    }

    public function fields(): array {
        return [
            'sid' => [
                'label'       => __( 'Account SID', 'yaymatik-automation-for-woocommerce' ),
                'placeholder' => 'AC…',
                'default'     => '',
                'tip'         => __( 'Starts with AC, on the Twilio Console’s home page.', 'yaymatik-automation-for-woocommerce' ),
            ],
        ];
    }

    /**
     * The account itself: its friendly name becomes the account's name when none is given.
     *
     * @param string $secret
     * @param array  $meta
     */
    public function check( string $secret, array $meta ): array {
        $sid = self::sid( $meta );
        if ( '' === $sid ) {
            return [
                'ok'      => false,
                'message' => __( 'Paste the Account SID: AC and 32 letters and digits.', 'yaymatik-automation-for-woocommerce' ),
            ];
        }
        $account = self::call( $sid . '.json', $sid, $secret );
        if ( is_wp_error( $account ) ) {
            return [
                'ok'      => false,
                'message' => $account->get_error_message(),
            ];
        }
        if ( 'active' !== ( $account['status'] ?? 'active' ) ) {
            return [
                'ok'      => false,
                /* translators: %s: Twilio account status, e.g. "suspended" */
                'message' => sprintf( __( 'This Twilio account is %s, so it can’t send texts.', 'yaymatik-automation-for-woocommerce' ), (string) $account['status'] ),
            ];
        }
        $name = trim( (string) ( $account['friendly_name'] ?? '' ) );
        $name = '' === $name ? $sid : $name;
        return [
            'ok'      => true,
            /* translators: %s: Twilio account name, e.g. "My first Twilio account" */
            'message' => sprintf( __( 'Connected to %s.', 'yaymatik-automation-for-woocommerce' ), $name ),
            'label'   => $name,
        ];
    }

    /**
     * `numbers`: the account's phone numbers that can send SMS, their name as the hint.
     *
     * @param string $list
     * @param string $secret
     * @param array  $meta
     * @return array[]|\WP_Error
     */
    public function remote_list( string $list, string $secret, array $meta ) {
        if ( 'numbers' !== $list ) {
            return parent::remote_list( $list, $secret, $meta );
        }
        $sid = self::sid( $meta );
        if ( '' === $sid ) {
            return new \WP_Error( 'yaymatik_twilio_sid', __( 'Paste the Account SID in Integrations › Twilio: AC and 32 letters and digits.', 'yaymatik-automation-for-woocommerce' ), [ 'status' => 400 ] );
        }
        $answer = self::call( $sid . '/IncomingPhoneNumbers.json?PageSize=1000', $sid, $secret );
        if ( is_wp_error( $answer ) ) {
            return $answer;
        }
        $items = [];
        foreach ( array_filter( (array) ( $answer['incoming_phone_numbers'] ?? [] ), 'is_array' ) as $number ) {
            if ( empty( $number['capabilities']['sms'] ) ) {
                continue;
            }
            $phone   = (string) ( $number['phone_number'] ?? '' );
            $name    = (string) ( $number['friendly_name'] ?? '' );
            $items[] = [
                'value' => $phone,
                'label' => $phone,
                'hint'  => $name === $phone ? '' : $name,
            ];
        }
        return $items;
    }

    /**
     * The Account SID saved with the account; '' when it isn't one.
     *
     * @param array $meta
     */
    public static function sid( array $meta ): string {
        $sid = trim( (string) ( $meta['sid'] ?? '' ) );
        return preg_match( self::SID, $sid ) ? $sid : '';
    }

    /**
     * HTTP basic sign-in: the SID as the user name, the token as the password.
     *
     * @param string $sid
     * @param string $token
     */
    public static function authorization( string $sid, string $token ): string {
        return 'Basic ' . base64_encode( $sid . ':' . $token ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP basic auth.
    }

    /**
     * What a refusal means for the store owner, by Twilio's error code.
     *
     * @param int    $status
     * @param int    $code
     * @param string $reason
     */
    public static function error_message( int $status, int $code, string $reason ): string {
        if ( 401 === $status || self::AUTH_ERROR === $code ) {
            return __( 'Twilio rejected the Account SID or Auth Token. Update them in Integrations › Twilio.', 'yaymatik-automation-for-woocommerce' );
        }
        if ( 21211 === $code ) {
            return __( 'Twilio says this isn’t a valid phone number.', 'yaymatik-automation-for-woocommerce' );
        }
        if ( 21408 === $code ) {
            return __( 'Your Twilio account can’t text this country yet. Turn it on in the Twilio Console › Messaging › Settings › Geo permissions.', 'yaymatik-automation-for-woocommerce' );
        }
        if ( 21608 === $code ) {
            return __( 'A Twilio trial account only texts numbers you verified. Verify this number in the Twilio Console, or upgrade the account.', 'yaymatik-automation-for-woocommerce' );
        }
        if ( 429 === $status ) {
            return __( 'Twilio is busy right now. Try again in a minute.', 'yaymatik-automation-for-woocommerce' );
        }
        if ( $status >= 500 ) {
            /* translators: %d: HTTP status, e.g. 503 */
            return sprintf( __( 'Twilio answered %d. Try again later.', 'yaymatik-automation-for-woocommerce' ), $status );
        }
        if ( '' === $reason ) {
            /* translators: %d: HTTP status, e.g. 400 */
            return sprintf( __( 'Twilio answered %d with no reason.', 'yaymatik-automation-for-woocommerce' ), $status );
        }
        /* translators: %s: Twilio's reason, e.g. "The 'From' number +15005550001 is not a valid phone number" */
        return sprintf( __( 'Twilio refused it: %s', 'yaymatik-automation-for-woocommerce' ), $reason );
    }

    /**
     * One GET with the SID and token; a refusal is a WP_Error in plain words.
     *
     * @param string $path
     * @param string $sid
     * @param string $token
     * @return array|\WP_Error
     */
    private static function call( string $path, string $sid, string $token ) {
        $response = wp_remote_request(
            self::API . $path,
            [
                'method'      => 'GET',
                'timeout'     => 15,
                // A redirect would resend the token to an address nobody typed.
                'redirection' => 0,
                'headers'     => [ 'Authorization' => self::authorization( $sid, $token ) ],
            ]
        );
        if ( is_wp_error( $response ) ) {
            return new \WP_Error(
                'yaymatik_twilio_unreachable',
                /* translators: %s: why, e.g. "Operation timed out" */
                sprintf( __( 'Twilio didn’t answer: %s', 'yaymatik-automation-for-woocommerce' ), $response->get_error_message() ),
                [ 'status' => 502 ]
            );
        }
        $status = (int) wp_remote_retrieve_response_code( $response );
        $answer = json_decode( (string) wp_remote_retrieve_body( $response ), true );
        $answer = is_array( $answer ) ? $answer : [];
        if ( $status < 200 || $status >= 300 ) {
            return new \WP_Error(
                'yaymatik_twilio_error',
                self::error_message( $status, (int) ( $answer['code'] ?? 0 ), (string) ( $answer['message'] ?? '' ) ),
                [ 'status' => $status >= 500 ? 502 : 400 ]
            );
        }
        return $answer;
    }
}
