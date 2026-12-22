<?php
namespace YayMatik\Pro\Workflow\Actions;

use YayMatik\Workflow\Core\Steps\Field;

defined( 'ABSPATH' ) || exit;

/** Posts to the one Slack channel of an incoming webhook URL. */
class SendSlackMessage extends SendChatMessage {

    public const ID = 'send_slack_message';

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return __( 'Send Slack message', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'Post to a Slack channel by its webhook URL.', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'hash';
    }

    public function fields(): array {
        return array_merge(
            [
                Field::select( 'post_with', __( 'Post with', 'yaymatik-automation-for-woocommerce' ), [ 'url' => __( 'A webhook URL', 'yaymatik-automation-for-woocommerce' ) ] )
                    ->default( 'url' )
                    ->help( __( 'A webhook URL posts to its one channel.', 'yaymatik-automation-for-woocommerce' ) ),
            ],
            parent::fields()
        );
    }

    protected function url_placeholder(): string {
        return 'https://hooks.slack.com/services/…';
    }

    protected function url_help(): string {
        return __( 'Slack › your app › Incoming Webhooks › Add New Webhook. Stored encrypted; hidden after you save.', 'yaymatik-automation-for-woocommerce' );
    }

    /**
     * @param string $message
     */
    protected function payload( string $message ): array {
        return [ 'text' => $message ];
    }

    /**
     * Slack reads `<…>` as a link or mention (`<!channel>`) and asks for these three escaped.
     *
     * @param string $text
     */
    protected function escape( string $text ): string {
        return str_replace( [ '&', '<', '>' ], [ '&amp;', '&lt;', '&gt;' ], $text );
    }
}
