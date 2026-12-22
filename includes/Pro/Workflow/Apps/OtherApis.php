<?php
namespace YayMatik\Pro\Workflow\Apps;

use YayMatik\Workflow\Core\Apps\AppType;

defined( 'ABSPATH' ) || exit;

/** A named API key sent in a header, for outside services YayMatik has no app for. */
final class OtherApis extends AppType {

    public const ID = 'other_apis';

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return __( 'Other APIs', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'API keys for outside services that have no app here.', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'key-round';
    }

    public function kind(): string {
        return self::KIND_API;
    }

    public function secret_label(): string {
        return __( 'API key', 'yaymatik-automation-for-woocommerce' );
    }

    public function fields(): array {
        return [
            'header' => [
                'label'       => __( 'Header name', 'yaymatik-automation-for-woocommerce' ),
                'placeholder' => 'X-API-Key',
                'help'        => __( 'The request header the service reads the key from. For a bearer token, use Authorization and enter the key as “Bearer …”.', 'yaymatik-automation-for-woocommerce' ),
            ],
        ];
    }

    /**
     * There is no address to call until a step sends a request, so only the header is checked.
     *
     * @param string $secret
     * @param array  $meta
     */
    public function check( string $secret, array $meta ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- any key is sent as typed.
        $header = (string) ( $meta['header'] ?? '' );
        // RFC 9110 token characters.
        if ( ! preg_match( "/^[A-Za-z0-9!#$%&'*+.^_`|~-]+$/", $header ) ) {
            return [
                'ok'      => false,
                'message' => __( 'Enter a header name with no spaces, e.g. X-API-Key.', 'yaymatik-automation-for-woocommerce' ),
            ];
        }
        return [
            'ok'      => true,
            'message' => sprintf(
                /* translators: %s: header name, e.g. X-API-Key */
                __( 'Ready. Requests send the key in the %s header.', 'yaymatik-automation-for-woocommerce' ),
                $header
            ),
        ];
    }
}
