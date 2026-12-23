<?php
namespace YayMatik\Pro\Workflow\Apps;

use YayMatik\Workflow\Core\Apps\AppType;

defined( 'ABSPATH' ) || exit;

/** Custom API: a named API key sent in a header, for outside services YayMatik has no app for. */
final class OtherApis extends AppType {

    public const ID = 'other_apis';

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return __( 'Custom API', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'Connect a service that has no app here, using its API key.', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'key-round';
    }

    public function kind(): string {
        return self::KIND_API;
    }

    public function used_in(): string {
        return __( 'Use it in the Send HTTP request step.', 'yaymatik-automation-for-woocommerce' );
    }

    public function secret_label(): string {
        return __( 'API key', 'yaymatik-automation-for-woocommerce' );
    }

    public function secret_tip(): string {
        return __( 'A secret code the service gives you, usually under Settings → API or Developers. It’s sent with each request so the service knows it’s you.', 'yaymatik-automation-for-woocommerce' );
    }

    public function fields(): array {
        return [
            'header' => [
                'label'       => __( 'Key header', 'yaymatik-automation-for-woocommerce' ),
                'placeholder' => 'X-API-Key',
                'default'     => 'X-API-Key',
                'tip'         => __( 'Where the service expects the key. Its API docs name it, often X-API-Key. If they say “Bearer token”, enter Authorization and put “Bearer ” before your key.', 'yaymatik-automation-for-woocommerce' ),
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
                'message' => __( 'Enter a key header with no spaces, for example X-API-Key.', 'yaymatik-automation-for-woocommerce' ),
            ];
        }
        return [
            'ok'      => true,
            'message' => sprintf(
                /* translators: %s: header name, e.g. X-API-Key */
                __( 'Ready. The key is sent in the %s header.', 'yaymatik-automation-for-woocommerce' ),
                $header
            ),
        ];
    }
}
