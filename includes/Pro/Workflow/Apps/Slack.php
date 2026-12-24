<?php
namespace YayMatik\Pro\Workflow\Apps;

use YayMatik\Workflow\Core\Apps\AppType;

defined( 'ABSPATH' ) || exit;

/** A Slack workspace, signed in with the bot token of the app the store creates from our manifest. */
final class Slack extends AppType {

    public const ID = 'slack';

    public const API = 'https://slack.com/api/';

    /** Errors that mean the token itself is no good: its account asks for it again. */
    public const TOKEN_ERRORS = [ 'invalid_auth', 'not_authed', 'token_revoked', 'token_expired', 'account_inactive' ];

    private const SCOPES = [ 'chat:write', 'chat:write.public', 'channels:read', 'groups:read', 'users:read', 'im:write' ];

    /** Errors about `thread_ts`: the thread's first message is gone. */
    public const THREAD_ERRORS = [ 'thread_not_found', 'invalid_thread_ts', 'message_not_found' ];

    // Slack lists at most 1,000 items a page; a list past 5 pages is cut.
    private const PAGES = 5;

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return 'Slack';
    }

    public function description(): string {
        return __( 'Post to channels and message people in your workspace.', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'hash';
    }

    public function kind(): string {
        return 'service';
    }

    public function used_in(): string {
        return __( 'Use it in the Send Slack message step.', 'yaymatik-automation-for-woocommerce' );
    }

    public function secret_label(): string {
        return __( 'Bot token', 'yaymatik-automation-for-woocommerce' );
    }

    public function name_placeholder(): string {
        return __( 'e.g. Acme workspace', 'yaymatik-automation-for-woocommerce' );
    }

    public function setup(): array {
        return [
            [
                'title' => __( 'Create a Slack app for your store', 'yaymatik-automation-for-woocommerce' ),
                'body'  => __( 'Opens Slack with everything filled in. Choose your workspace and click Create.', 'yaymatik-automation-for-woocommerce' ),
                'link'  => [
                    'label' => __( 'Open Slack', 'yaymatik-automation-for-woocommerce' ),
                    'url'   => 'https://api.slack.com/apps?new_app=1&manifest_json=' . rawurlencode( self::manifest() ),
                ],
                'copy'  => [
                    'label' => __( 'Copy app settings', 'yaymatik-automation-for-woocommerce' ),
                    'text'  => self::manifest(),
                ],
            ],
            [
                'title' => __( 'Install it to your workspace', 'yaymatik-automation-for-woocommerce' ),
                'body'  => __( 'In the app’s page, click Install to Workspace, then Allow.', 'yaymatik-automation-for-woocommerce' ),
            ],
            [
                'title' => __( 'Paste the Bot User OAuth Token', 'yaymatik-automation-for-woocommerce' ),
                'body'  => __( 'Find it under OAuth & Permissions. It starts with xoxb-.', 'yaymatik-automation-for-woocommerce' ),
            ],
        ];
    }

    /** The app Slack creates for the store: a bot that posts, lists channels and people, and can message a person. */
    public static function manifest(): string {
        return (string) wp_json_encode(
            [
                'display_information' => [
                    'name'        => 'YayMatik',
                    'description' => 'Store alerts from YayMatik workflows.',
                ],
                'features'            => [
                    'app_home' => [
                        'home_tab_enabled'               => false,
                        'messages_tab_enabled'           => true,
                        'messages_tab_read_only_enabled' => true,
                    ],
                    'bot_user' => [
                        'display_name'  => 'YayMatik',
                        'always_online' => false,
                    ],
                ],
                'oauth_config'        => [ 'scopes' => [ 'bot' => self::SCOPES ] ],
                'settings'            => [
                    'org_deploy_enabled'     => false,
                    'socket_mode_enabled'    => false,
                    'token_rotation_enabled' => false,
                ],
            ],
            JSON_UNESCAPED_SLASHES
        );
    }

    /**
     * `auth.test`: the workspace's name becomes the account's name when none is given.
     *
     * @param string $secret
     * @param array  $meta
     */
    public function check( string $secret, array $meta ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- a token has no settings.
        if ( 0 !== strpos( $secret, 'xoxb-' ) ) {
            return [
                'ok'      => false,
                'message' => __( 'Paste the Bot User OAuth Token: it starts with xoxb-.', 'yaymatik-automation-for-woocommerce' ),
            ];
        }
        $answer = self::call( 'auth.test', $secret, [] );
        if ( is_wp_error( $answer ) ) {
            return [
                'ok'      => false,
                'message' => $answer->get_error_message(),
            ];
        }
        $team = (string) ( $answer['team'] ?? '' );
        return [
            'ok'      => true,
            'message' => sprintf(
                /* translators: 1: Slack workspace name, 2: the bot's user name */
                __( 'Connected to %1$s as @%2$s.', 'yaymatik-automation-for-woocommerce' ),
                $team,
                (string) ( $answer['user'] ?? '' )
            ),
            'label'   => $team,
        ];
    }

    /**
     * `channels`: public channels and the private ones the app was invited to; `people`: members who aren't bots.
     *
     * @param string $list
     * @param string $secret
     * @param array  $meta
     * @return array[]|\WP_Error
     */
    public function remote_list( string $list, string $secret, array $meta ) {
        if ( 'channels' === $list ) {
            $items = self::pages(
                'conversations.list',
                'channels',
                $secret,
                [
                    'types'            => 'public_channel,private_channel',
                    'exclude_archived' => 'true',
                ]
            );
            return is_wp_error( $items ) ? $items : array_map(
                fn( array $channel ) => [
                    'value' => (string) ( $channel['id'] ?? '' ),
                    'label' => '#' . (string) ( $channel['name'] ?? '' ),
                    'hint'  => empty( $channel['is_private'] ) ? '' : __( 'private', 'yaymatik-automation-for-woocommerce' ),
                ],
                $items
            );
        }
        if ( 'people' === $list ) {
            $items = self::pages( 'users.list', 'members', $secret, [] );
            if ( is_wp_error( $items ) ) {
                return $items;
            }
            $people = array_filter( $items, fn( array $user ) => empty( $user['deleted'] ) && empty( $user['is_bot'] ) && 'USLACKBOT' !== ( $user['id'] ?? '' ) );
            return array_values(
                array_map(
                    fn( array $user ) => [
                        'value' => (string) ( $user['id'] ?? '' ),
                        'label' => (string) ( ( $user['real_name'] ?? '' ) ?: ( $user['name'] ?? '' ) ),
                        'hint'  => '@' . (string) ( $user['name'] ?? '' ),
                    ],
                    $people
                )
            );
        }
        return parent::remote_list( $list, $secret, $meta );
    }

    /**
     * What a Slack error code means for the store owner.
     *
     * @param string $code
     */
    public static function error_message( string $code ): string {
        if ( '' === $code ) {
            return __( 'Slack answered with no data. Try again later.', 'yaymatik-automation-for-woocommerce' );
        }
        if ( in_array( $code, self::TOKEN_ERRORS, true ) ) {
            return __( 'Slack rejected the bot token. Update it in Integrations › Slack.', 'yaymatik-automation-for-woocommerce' );
        }
        switch ( $code ) {
            case 'not_in_channel':
                return __( 'The app isn’t in this channel. Invite it there with /invite @YayMatik.', 'yaymatik-automation-for-woocommerce' );
            case 'channel_not_found':
                return __( 'Slack can’t find this channel: it was deleted, or it’s private and the app isn’t in it.', 'yaymatik-automation-for-woocommerce' );
            case 'is_archived':
                return __( 'This channel is archived.', 'yaymatik-automation-for-woocommerce' );
            case 'user_not_found':
            case 'cannot_dm_bot':
                return __( 'Slack can’t message this person: they left the workspace or are a bot.', 'yaymatik-automation-for-woocommerce' );
            case 'missing_scope':
                return __( 'The Slack app is missing a permission. Create it again from Integrations › Slack.', 'yaymatik-automation-for-woocommerce' );
            case 'msg_too_long':
                return __( 'The message is too long for Slack.', 'yaymatik-automation-for-woocommerce' );
            case 'ratelimited':
                return __( 'Slack is busy: too many messages at once. Try again in a minute.', 'yaymatik-automation-for-woocommerce' );
        }
        /* translators: %s: Slack's error code, e.g. "no_text" */
        return sprintf( __( 'Slack refused it: %s.', 'yaymatik-automation-for-woocommerce' ), $code );
    }

    /**
     * Every page of a list method's items.
     *
     * @param string $method
     * @param string $key  Where the answer keeps the items.
     * @param string $token
     * @param array  $args
     * @return array[]|\WP_Error
     */
    private static function pages( string $method, string $key, string $token, array $args ) {
        $items  = [];
        $cursor = '';
        for ( $page = 0; $page < self::PAGES; $page++ ) {
            $answer = self::call( $method, $token, $args + [ 'limit' => 1000 ] + ( '' === $cursor ? [] : [ 'cursor' => $cursor ] ) );
            if ( is_wp_error( $answer ) ) {
                return $answer;
            }
            $items  = array_merge( $items, array_filter( (array) ( $answer[ $key ] ?? [] ), 'is_array' ) );
            $cursor = (string) ( $answer['response_metadata']['next_cursor'] ?? '' );
            if ( '' === $cursor ) {
                break;
            }
        }
        return $items;
    }

    /**
     * One Web API call; Slack answers 200 with `ok` false when it refuses.
     *
     * @param string $method
     * @param string $token
     * @param array  $args
     * @return array|\WP_Error The answer.
     */
    private static function call( string $method, string $token, array $args ) {
        $response = wp_remote_post(
            self::API . $method,
            [
                'timeout' => 15,
                'headers' => [ 'Authorization' => 'Bearer ' . $token ],
                'body'    => $args,
            ]
        );
        if ( is_wp_error( $response ) ) {
            return new \WP_Error(
                'yaymatik_slack_unreachable',
                /* translators: %s: why, e.g. "Operation timed out" */
                sprintf( __( 'Slack didn’t answer: %s', 'yaymatik-automation-for-woocommerce' ), $response->get_error_message() ),
                [ 'status' => 502 ]
            );
        }
        $answer = json_decode( (string) wp_remote_retrieve_body( $response ), true );
        if ( ! is_array( $answer ) ) {
            return new \WP_Error(
                'yaymatik_slack_error',
                /* translators: %d: HTTP status, e.g. 503 */
                sprintf( __( 'Slack answered %d with no data. Try again later.', 'yaymatik-automation-for-woocommerce' ), (int) wp_remote_retrieve_response_code( $response ) ),
                [ 'status' => 502 ]
            );
        }
        if ( empty( $answer['ok'] ) ) {
            return new \WP_Error( 'yaymatik_slack_error', self::error_message( (string) ( $answer['error'] ?? '' ) ), [ 'status' => 400 ] );
        }
        return $answer;
    }
}
