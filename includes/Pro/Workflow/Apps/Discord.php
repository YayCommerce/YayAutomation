<?php
namespace YayMatik\Pro\Workflow\Apps;

use YayMatik\Workflow\Core\Apps\AppType;

defined( 'ABSPATH' ) || exit;

/** A Discord bot, signed in with the token from the Developer Portal; it posts to text channels of the servers it was invited to. */
final class Discord extends AppType {

    public const ID = 'discord';

    public const API = 'https://discord.com/api/v10/';

    // Text and announcement channels: the kinds a bot posts a message to.
    private const TEXT_CHANNELS = [ 0, 5 ];

    // Discord's most per page; a store's bot is in a few servers.
    private const GUILDS = 200;

    // The JSON code of a 401 for a bot that was never online, unlike a bad token's 0.
    public const NEVER_ONLINE = 40001;

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return 'Discord';
    }

    public function description(): string {
        return __( 'Your bot posts to any channel of your server.', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'message-circle';
    }

    public function kind(): string {
        return 'service';
    }

    public function used_in(): string {
        return __( 'Use it in the Send Discord message step.', 'yaymatik-automation-for-woocommerce' );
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
                'title' => __( 'Create an application', 'yaymatik-automation-for-woocommerce' ),
                'body'  => __( 'In the Discord Developer Portal, click New Application and name it, e.g. YayMatik.', 'yaymatik-automation-for-woocommerce' ),
                'link'  => [
                    'label' => __( 'Open the Developer Portal', 'yaymatik-automation-for-woocommerce' ),
                    'url'   => 'https://discord.com/developers/applications',
                ],
            ],
            [
                'title' => __( 'Invite the bot to your server', 'yaymatik-automation-for-woocommerce' ),
                'body'  => __( 'Under OAuth2 › URL Generator, tick bot, then View Channels and Send Messages. Open the link it makes and choose your server.', 'yaymatik-automation-for-woocommerce' ),
            ],
            [
                'title' => __( 'Paste the bot token', 'yaymatik-automation-for-woocommerce' ),
                'body'  => __( 'Under Bot, click Reset Token and copy it.', 'yaymatik-automation-for-woocommerce' ),
            ],
        ];
    }

    /**
     * `users/@me`: the bot's name becomes the account's name when none is given.
     *
     * @param string $secret
     * @param array  $meta
     */
    public function check( string $secret, array $meta ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- a token has no settings.
        if ( ! preg_match( '/^[\w-]+\.[\w-]+\.[\w-]+$/', $secret ) ) {
            return [
                'ok'      => false,
                'message' => __( 'Paste the token from Developer Portal › Bot: three parts joined by dots.', 'yaymatik-automation-for-woocommerce' ),
            ];
        }
        $bot = self::call( 'users/@me', $secret );
        if ( is_wp_error( $bot ) ) {
            return [
                'ok'      => false,
                'message' => $bot->get_error_message(),
            ];
        }
        $name = (string) ( ( $bot['username'] ?? '' ) ?: ( $bot['id'] ?? '' ) );
        return [
            'ok'      => true,
            /* translators: %s: the bot's name, e.g. "Acme alerts" */
            'message' => sprintf( __( 'Connected as %s.', 'yaymatik-automation-for-woocommerce' ), $name ),
            'label'   => $name,
        ];
    }

    /**
     * `channels`: the text channels of every server the bot is in, its server as the hint; a server Discord refuses is left out.
     *
     * @param string $list
     * @param string $secret
     * @param array  $meta
     * @return array[]|\WP_Error
     */
    public function remote_list( string $list, string $secret, array $meta ) {
        if ( 'channels' !== $list ) {
            return parent::remote_list( $list, $secret, $meta );
        }
        $guilds = self::call( 'users/@me/guilds?limit=' . self::GUILDS, $secret );
        if ( is_wp_error( $guilds ) ) {
            return $guilds;
        }
        $guilds = array_filter( (array) $guilds, 'is_array' );
        usort( $guilds, fn( array $a, array $b ) => strnatcasecmp( (string) ( $a['name'] ?? '' ), (string) ( $b['name'] ?? '' ) ) );
        $items = [];
        $error = null;
        foreach ( $guilds as $guild ) {
            $channels = self::call( 'guilds/' . rawurlencode( (string) ( $guild['id'] ?? '' ) ) . '/channels', $secret );
            if ( is_wp_error( $channels ) ) {
                $error = $channels;
                continue;
            }
            foreach ( self::text_channels( array_filter( (array) $channels, 'is_array' ) ) as $channel ) {
                $items[] = [
                    'value' => (string) ( $channel['id'] ?? '' ),
                    'label' => '#' . (string) ( $channel['name'] ?? '' ),
                    'hint'  => (string) ( $guild['name'] ?? '' ),
                ];
            }
        }
        return $error && ! $items ? $error : $items;
    }

    /**
     * Text channels in Discord's order: a channel's position counts only within its category.
     *
     * @param array[] $channels
     */
    private static function text_channels( array $channels ): array {
        $categories = [];
        foreach ( $channels as $channel ) {
            if ( 4 === ( $channel['type'] ?? null ) ) {
                $categories[ (string) ( $channel['id'] ?? '' ) ] = (int) ( $channel['position'] ?? 0 );
            }
        }
        $text  = array_filter( $channels, fn( array $channel ) => in_array( $channel['type'] ?? null, self::TEXT_CHANNELS, true ) );
        $order = fn( array $channel ) => [
            // A channel outside any category comes first.
            isset( $channel['parent_id'] ) ? ( $categories[ (string) $channel['parent_id'] ] ?? -1 ) : -1,
            (int) ( $channel['position'] ?? 0 ),
        ];
        usort( $text, fn( array $a, array $b ) => $order( $a ) <=> $order( $b ) );
        return $text;
    }

    /**
     * The headers of a call with the bot's token; Discord asks bots for a `DiscordBot` user agent.
     *
     * @param string $token
     */
    public static function headers( string $token ): array {
        return [
            'Authorization' => 'Bot ' . $token,
            'User-Agent'    => 'DiscordBot (https://yaycommerce.com/yaymatik/, ' . YAYMATIK_VERSION . ')',
        ];
    }

    /**
     * What a refusal means for the store owner.
     *
     * @param int    $status
     * @param int    $code
     * @param string $message
     */
    public static function error_message( int $status, int $code, string $message ): string {
        if ( 401 === $status && self::NEVER_ONLINE === $code ) {
            return __( 'Discord rejected the bot: it has never been online. Discord asks a new bot to connect once before it posts.', 'yaymatik-automation-for-woocommerce' );
        }
        if ( 401 === $status ) {
            return __( 'Discord rejected the bot token. Update it in Integrations › Discord.', 'yaymatik-automation-for-woocommerce' );
        }
        if ( 429 === $status ) {
            return __( 'Discord is busy: too many messages at once. Try again in a minute.', 'yaymatik-automation-for-woocommerce' );
        }
        if ( $status >= 500 ) {
            /* translators: %d: HTTP status, e.g. 503 */
            return sprintf( __( 'Discord answered %d. Try again later.', 'yaymatik-automation-for-woocommerce' ), $status );
        }
        switch ( $code ) {
            case 10003:
                return __( 'Discord can’t find this channel: it was deleted. Click Refresh and choose another.', 'yaymatik-automation-for-woocommerce' );
            case 50001:
                return __( 'The bot can’t see this channel. Give it View Channel there, or invite it to the server again.', 'yaymatik-automation-for-woocommerce' );
            case 50013:
                return __( 'The bot can’t post in this channel. Give it Send Messages there.', 'yaymatik-automation-for-woocommerce' );
        }
        if ( '' === $message ) {
            /* translators: %d: HTTP status, e.g. 400 */
            return sprintf( __( 'Discord answered %d with no reason.', 'yaymatik-automation-for-woocommerce' ), $status );
        }
        /* translators: %s: Discord's reason, e.g. "Cannot send an empty message" */
        return sprintf( __( 'Discord refused it: %s', 'yaymatik-automation-for-woocommerce' ), $message );
    }

    /**
     * One GET; Discord answers a refusal with an error status and `message`, `code`.
     *
     * @param string $path
     * @param string $token
     * @return array|\WP_Error
     */
    private static function call( string $path, string $token ) {
        $response = wp_remote_request(
            self::API . $path,
            [
                'method'  => 'GET',
                'timeout' => 15,
                'headers' => self::headers( $token ),
            ]
        );
        if ( is_wp_error( $response ) ) {
            return new \WP_Error(
                'yaymatik_discord_unreachable',
                /* translators: %s: why, e.g. "Operation timed out" */
                sprintf( __( 'Discord didn’t answer: %s', 'yaymatik-automation-for-woocommerce' ), $response->get_error_message() ),
                [ 'status' => 502 ]
            );
        }
        $status = (int) wp_remote_retrieve_response_code( $response );
        $answer = json_decode( (string) wp_remote_retrieve_body( $response ), true );
        if ( $status < 200 || $status >= 300 ) {
            return new \WP_Error(
                'yaymatik_discord_error',
                self::error_message( $status, (int) ( $answer['code'] ?? 0 ), (string) ( $answer['message'] ?? '' ) ),
                [ 'status' => $status >= 500 ? 502 : 400 ]
            );
        }
        if ( ! is_array( $answer ) ) {
            return new \WP_Error(
                'yaymatik_discord_error',
                /* translators: %d: HTTP status, e.g. 200 */
                sprintf( __( 'Discord answered %d with no data. Try again later.', 'yaymatik-automation-for-woocommerce' ), $status ),
                [ 'status' => 502 ]
            );
        }
        return $answer;
    }
}
