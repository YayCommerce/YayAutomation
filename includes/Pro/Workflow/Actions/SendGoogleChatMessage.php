<?php
namespace YayMatik\Pro\Workflow\Actions;

defined( 'ABSPATH' ) || exit;

/** Posts to a Google Chat space by its webhook URL. */
class SendGoogleChatMessage extends SendChatMessage {

    public const ID = 'send_google_chat_message';

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return __( 'Send Google Chat message', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'Post to a Google Chat space by its webhook URL.', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'messages-square';
    }

    protected function url_placeholder(): string {
        return 'https://chat.googleapis.com/v1/spaces/…';
    }

    protected function url_help(): string {
        return __( 'Google Chat › Space › Apps & integrations › Webhooks. Stored encrypted; hidden after you save.', 'yaymatik-automation-for-woocommerce' );
    }

    /**
     * @param string $message
     */
    protected function payload( string $message ): array {
        return [ 'text' => $message ];
    }

    /**
     * A zero-width space after `<`: Google Chat reads `<users/all>` as a mention and `<url|text>` as a link.
     *
     * @param string $text
     */
    protected function escape( string $text ): string {
        return str_replace( '<', "<\u{200B}", $text );
    }
}
