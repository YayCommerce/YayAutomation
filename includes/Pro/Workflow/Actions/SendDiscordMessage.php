<?php
namespace YayMatik\Pro\Workflow\Actions;

defined( 'ABSPATH' ) || exit;

/** Posts to a Discord channel by its webhook URL. */
class SendDiscordMessage extends SendChatMessage {

    public const ID = 'send_discord_message';

    // Discord refuses a longer message with a 400.
    private const MAX = 2000;

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return __( 'Send Discord message', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'Post to a Discord channel by its webhook URL.', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'message-circle';
    }

    protected function url_placeholder(): string {
        return 'https://discord.com/api/webhooks/…';
    }

    protected function url_help(): string {
        return __( 'Discord › Channel settings › Integrations › Webhooks › New webhook. Stored encrypted; hidden after you save.', 'yaymatik-automation-for-woocommerce' );
    }

    /**
     * @param string $message
     */
    protected function payload( string $message ): array {
        return [ 'content' => mb_substr( $message, 0, self::MAX ) ];
    }

    /**
     * A zero-width space breaks `@everyone`, `@here` and `<@123>`; `\[` `\]` stop a `[text](url)` link.
     *
     * @param string $text
     */
    protected function escape( string $text ): string {
        return str_replace( [ '@everyone', '@here', '<@', '[', ']' ], [ "@\u{200B}everyone", "@\u{200B}here", "<\u{200B}@", '\\[', '\\]' ], $text );
    }
}
