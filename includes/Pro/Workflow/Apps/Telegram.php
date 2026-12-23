<?php
namespace YayMatik\Pro\Workflow\Apps;

use YayMatik\Workflow\Core\Apps\AppType;

defined( 'ABSPATH' ) || exit;

/** A Telegram bot, signed in with the token @BotFather gives. */
final class Telegram extends AppType {

    public const ID = 'telegram';

    public const API = 'https://api.telegram.org/bot';

    /** HTTP statuses that mean the token itself is no good: 404 is Telegram's answer to a malformed one. */
    public const TOKEN_ERRORS = [ 401, 404 ];

    /** Option per bot id: the chats it has seen, chat id => `label`, `hint`. */
    private const CHATS = 'yaymatik_telegram_chats_';

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return 'Telegram';
    }

    public function description(): string {
        return __( 'Messages from your bot to a chat or group.', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'send';
    }

    public function kind(): string {
        return 'service';
    }

    public function used_in(): string {
        return __( 'Use it in the Send Telegram message step.', 'yaymatik-automation-for-woocommerce' );
    }

    public function secret_label(): string {
        return __( 'Bot token', 'yaymatik-automation-for-woocommerce' );
    }

    public function name_placeholder(): string {
        return __( 'e.g. Store alerts bot', 'yaymatik-automation-for-woocommerce' );
    }

    public function setup(): array {
        return [
            [
                'title' => __( 'Create a bot with @BotFather', 'yaymatik-automation-for-woocommerce' ),
                'body'  => __( 'In Telegram, send /newbot to @BotFather, then choose a name and a username for the bot.', 'yaymatik-automation-for-woocommerce' ),
                'link'  => [
                    'label' => __( 'Open @BotFather', 'yaymatik-automation-for-woocommerce' ),
                    'url'   => 'https://t.me/BotFather',
                ],
            ],
            [
                'title' => __( 'Paste the token', 'yaymatik-automation-for-woocommerce' ),
                'body'  => __( 'BotFather answers with it. It looks like 123456789:AAH…', 'yaymatik-automation-for-woocommerce' ),
            ],
            [
                'title' => __( 'Say hi to your bot', 'yaymatik-automation-for-woocommerce' ),
                'body'  => __( 'Send it any message, or add it to a group. Those chats then appear in the step’s Chat list.', 'yaymatik-automation-for-woocommerce' ),
            ],
        ];
    }

    /**
     * `getMe`: the bot's @name becomes the account's name when none is given.
     *
     * @param string $secret
     * @param array  $meta
     */
    public function check( string $secret, array $meta ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- a token has no settings.
        if ( ! preg_match( '/^\d+:[\w-]+$/', $secret ) ) {
            return [
                'ok'      => false,
                'message' => __( 'Paste the token from @BotFather: it looks like 123456789:AAH…', 'yaymatik-automation-for-woocommerce' ),
            ];
        }
        $bot = self::call( 'getMe', $secret, [] );
        if ( is_wp_error( $bot ) ) {
            return [
                'ok'      => false,
                'message' => $bot->get_error_message(),
            ];
        }
        $name = '@' . (string) ( $bot['username'] ?? '' );
        return [
            'ok'      => true,
            /* translators: %s: the bot's user name, e.g. "@acme_store_bot" */
            'message' => sprintf( __( 'Connected as %s.', 'yaymatik-automation-for-woocommerce' ), $name ),
            'label'   => $name,
        ];
    }

    /**
     * `chats`: every chat the bot has seen, kept as found, since `getUpdates` only gives the last day's messages.
     *
     * @param string $list
     * @param string $secret
     * @param array  $meta
     * @return array[]|\WP_Error
     */
    public function remote_list( string $list, string $secret, array $meta ) {
        if ( 'chats' !== $list ) {
            return parent::remote_list( $list, $secret, $meta );
        }
        // No offset: it would mark the updates read for any other app polling the same bot.
        $updates = self::call( 'getUpdates', $secret, [ 'timeout' => 0 ] );
        if ( is_wp_error( $updates ) ) {
            return $updates;
        }
        $bot   = (string) strtok( $secret, ':' );
        $chats = (array) get_option( self::CHATS . $bot, [] );
        foreach ( array_filter( (array) $updates, 'is_array' ) as $update ) {
            $chats = self::seen( $chats, $update, $bot );
        }
        update_option( self::CHATS . $bot, $chats, false );
        $items = [];
        foreach ( $chats as $id => $chat ) {
            $items[] = [
                'value' => (string) $id,
                'label' => (string) $chat['label'],
                'hint'  => (string) $chat['hint'],
            ];
        }
        usort( $items, fn( array $a, array $b ) => strnatcasecmp( $a['label'], $b['label'] ) );
        return $items;
    }

    /**
     * What a refusal means for the store owner.
     *
     * @param int    $code
     * @param string $description
     */
    public static function error_message( int $code, string $description ): string {
        if ( in_array( $code, self::TOKEN_ERRORS, true ) ) {
            return __( 'Telegram rejected the bot token. Update it in Integrations › Telegram.', 'yaymatik-automation-for-woocommerce' );
        }
        if ( 409 === $code && false === stripos( $description, 'webhook' ) ) {
            return __( 'Another app is reading this bot’s messages right now. Refresh again later, or use a bot only for YayMatik.', 'yaymatik-automation-for-woocommerce' );
        }
        if ( 409 === $code ) {
            return __( 'This bot has a webhook set, so YayMatik can’t read the chats it’s in. Remove the webhook or use another bot, then Refresh.', 'yaymatik-automation-for-woocommerce' );
        }
        if ( 429 === $code ) {
            return __( 'Telegram is busy: too many messages at once. Try again in a minute.', 'yaymatik-automation-for-woocommerce' );
        }
        $reasons = [
            'chat not found'        => __( 'Telegram can’t find this chat. Send the bot a message there, click Refresh and choose it again.', 'yaymatik-automation-for-woocommerce' ),
            'blocked by the user'   => __( 'This person blocked the bot.', 'yaymatik-automation-for-woocommerce' ),
            'kicked'                => __( 'The bot was removed from this chat. Add it back, then try again.', 'yaymatik-automation-for-woocommerce' ),
            'not a member'          => __( 'The bot isn’t in this chat. Add it, then try again.', 'yaymatik-automation-for-woocommerce' ),
            'upgraded to a supergroup' => __( 'This group was upgraded and has a new ID. Say hi in it, click Refresh and choose it again.', 'yaymatik-automation-for-woocommerce' ),
            'not enough rights'     => __( 'The bot can’t post in this chat. Let it send messages in the chat’s settings.', 'yaymatik-automation-for-woocommerce' ),
        ];
        foreach ( $reasons as $words => $message ) {
            if ( false !== stripos( $description, $words ) ) {
                return $message;
            }
        }
        if ( '' === $description ) {
            return __( 'Telegram answered with no data. Try again later.', 'yaymatik-automation-for-woocommerce' );
        }
        /* translators: %s: Telegram's reason, e.g. "Bad Request: message text is empty" */
        return sprintf( __( 'Telegram refused it: %s', 'yaymatik-automation-for-woocommerce' ), $description );
    }

    /**
     * The chats after one update: a chat that wrote or added the bot is kept, one that removed it is dropped.
     *
     * @param array  $chats
     * @param array  $update
     * @param string $bot
     */
    private static function seen( array $chats, array $update, string $bot ): array {
        foreach ( [ 'message', 'edited_message', 'channel_post', 'my_chat_member' ] as $kind ) {
            $chat = $update[ $kind ]['chat'] ?? null;
            if ( ! is_array( $chat ) || ! isset( $chat['id'] ) ) {
                continue;
            }
            $id = (string) $chat['id'];
            // A group upgraded to a supergroup goes on under a new id, found by its own next message.
            $removed = in_array( $update[ $kind ]['new_chat_member']['status'] ?? '', [ 'left', 'kicked' ], true ) || (string) ( $update[ $kind ]['left_chat_member']['id'] ?? '' ) === $bot;
            if ( $removed || isset( $update[ $kind ]['migrate_to_chat_id'] ) ) {
                unset( $chats[ $id ] );
                continue;
            }
            $chats[ $id ] = [
                'label' => self::chat_name( $chat ),
                'hint'  => self::chat_kind( (string) ( $chat['type'] ?? '' ) ),
            ];
        }
        return $chats;
    }

    /**
     * A group's title, or a person's name.
     *
     * @param array $chat
     */
    private static function chat_name( array $chat ): string {
        $name = trim( (string) ( $chat['title'] ?? '' ) );
        if ( '' === $name ) {
            $name = trim( ( $chat['first_name'] ?? '' ) . ' ' . ( $chat['last_name'] ?? '' ) );
        }
        if ( '' === $name && ! empty( $chat['username'] ) ) {
            $name = '@' . $chat['username'];
        }
        return '' === $name ? (string) $chat['id'] : $name;
    }

    /**
     * @param string $type
     */
    private static function chat_kind( string $type ): string {
        switch ( $type ) {
            case 'private':
                return __( 'private', 'yaymatik-automation-for-woocommerce' );
            case 'channel':
                return __( 'channel', 'yaymatik-automation-for-woocommerce' );
        }
        return __( 'group', 'yaymatik-automation-for-woocommerce' );
    }

    /**
     * One Bot API call; Telegram answers `ok` false when it refuses.
     *
     * @param string $method
     * @param string $token
     * @param array  $args
     * @return mixed|\WP_Error
     */
    private static function call( string $method, string $token, array $args ) {
        $response = wp_remote_post(
            self::API . $token . '/' . $method,
            [
                'timeout' => 15,
                'body'    => $args,
            ]
        );
        if ( is_wp_error( $response ) ) {
            return new \WP_Error(
                'yaymatik_telegram_unreachable',
                /* translators: %s: why, e.g. "Operation timed out" */
                sprintf( __( 'Telegram didn’t answer: %s', 'yaymatik-automation-for-woocommerce' ), str_replace( $token, '••••', $response->get_error_message() ) ),
                [ 'status' => 502 ]
            );
        }
        $answer = json_decode( (string) wp_remote_retrieve_body( $response ), true );
        if ( ! is_array( $answer ) ) {
            return new \WP_Error(
                'yaymatik_telegram_error',
                /* translators: %d: HTTP status, e.g. 503 */
                sprintf( __( 'Telegram answered %d with no data. Try again later.', 'yaymatik-automation-for-woocommerce' ), (int) wp_remote_retrieve_response_code( $response ) ),
                [ 'status' => 502 ]
            );
        }
        if ( empty( $answer['ok'] ) ) {
            $code = (int) ( $answer['error_code'] ?? wp_remote_retrieve_response_code( $response ) );
            return new \WP_Error( 'yaymatik_telegram_error', self::error_message( $code, (string) ( $answer['description'] ?? '' ) ), [ 'status' => 409 === $code ? 409 : 400 ] );
        }
        return $answer['result'] ?? [];
    }
}
