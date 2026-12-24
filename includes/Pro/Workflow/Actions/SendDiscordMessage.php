<?php
namespace YayMatik\Pro\Workflow\Actions;

use YayMatik\Pro\Workflow\Apps\Discord;
use YayMatik\Utils\SecretBox;
use YayMatik\Workflow\Core\Apps\Accounts;
use YayMatik\Workflow\Core\Data\Values;
use YayMatik\Workflow\Core\Steps\Field;
use YayMatik\Workflow\Core\Steps\Trigger;
use YayMatik\Workflow\Core\Storage\AccountStore;

defined( 'ABSPATH' ) || exit;

/** Posts to a Discord channel with a Discord bot account, or by the channel's webhook URL. */
class SendDiscordMessage extends SendChatMessage {

    public const ID = 'send_discord_message';

    // Discord refuses a longer message with a 400.
    private const MAX = 2000;

    /** @var string The sealed token of the last request built, so a refusal marks only that token. */
    private $sealed = '';

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return __( 'Send Discord message', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'Post to a channel with your bot or a webhook URL.', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'message-circle';
    }

    public function fields(): array {
        list( $url, $message ) = parent::fields();
        return [
            Field::select(
                'post_with',
                __( 'Post with', 'yaymatik-automation-for-woocommerce' ),
                [
                    self::POST_ACCOUNT => __( 'A Discord connection', 'yaymatik-automation-for-woocommerce' ),
                    self::POST_URL     => __( 'A webhook URL', 'yaymatik-automation-for-woocommerce' ),
                ]
            )
                ->default( self::POST_ACCOUNT )
                ->help( __( 'A webhook URL posts to one fixed channel. To choose a channel, use a connection.', 'yaymatik-automation-for-woocommerce' ) ),
            Field::account( __( 'Connection', 'yaymatik-automation-for-woocommerce' ), Discord::ID )
                /* translators: {{ step }}: step name; keep {{ … }} as it is. */
                ->required( __( '{{ step }} needs a Discord connection.', 'yaymatik-automation-for-woocommerce' ) )
                ->show_if( 'post_with', self::POST_ACCOUNT ),
            $url->show_if( 'post_with', self::POST_URL ),
            Field::select( 'channel', __( 'Channel', 'yaymatik-automation-for-woocommerce' ), [] )
                ->remote( 'channels' )
                ->help( __( 'Not listed? Invite the bot to that server, or add it to the private channel, then click Refresh.', 'yaymatik-automation-for-woocommerce' ) )
                /* translators: {{ step }}: step name; keep {{ … }} as it is. */
                ->required( __( '{{ step }} needs a channel.', 'yaymatik-automation-for-woocommerce' ) )
                ->show_if( 'post_with', self::POST_ACCOUNT ),
            $message,
        ];
    }

    /**
     * @param array $config
     */
    public function validate( array $config ) {
        if ( self::POST_URL === $config['post_with'] ) {
            return parent::validate( $config );
        }
        return $this->field_error( $config ) ?? true;
    }

    /**
     * By URL, the webhook's JSON POST; with an account, the bot's message to the picked channel.
     *
     * @param Values       $values
     * @param Trigger|null $trigger
     * @param array        $config
     * @return array|string
     */
    public function request( Values $values, ?Trigger $trigger, array $config ) {
        if ( self::POST_URL === $config['post_with'] ) {
            return parent::request( $values, $trigger, $config );
        }
        // Checked by the field: the account exists.
        $account      = (array) AccountStore::find( (int) $config['account'] );
        $this->sealed = (string) ( $account['secret'] ?? '' );
        $token        = SecretBox::open( $this->sealed );
        if ( null === $token ) {
            /* translators: %s: account name, e.g. "Store alerts bot" */
            return sprintf( __( 'Update the bot token of “%s” in Integrations › Discord.', 'yaymatik-automation-for-woocommerce' ), (string) ( $account['label'] ?? '' ) );
        }
        $message = $this->message( $values, $config );
        if ( '' === trim( $message ) ) {
            return __( 'The message is empty once its variables are filled in. Add some fixed text.', 'yaymatik-automation-for-woocommerce' );
        }
        return [
            'POST',
            Discord::API . 'channels/' . rawurlencode( (string) ( $config['channel']['value'] ?? '' ) ) . '/messages',
            Discord::headers( $token ) + [ 'Content-Type' => 'application/json' ],
            (string) wp_json_encode( $this->payload( $message ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
            [],
        ];
    }

    /**
     * The bot's refusal in plain words. A refused token asks for it again in Integrations.
     *
     * @param array $sent
     * @param array $config
     */
    public function answered( array $sent, array $config ): array {
        if ( self::POST_URL === $config['post_with'] || 0 === $sent['status'] ) {
            return $sent;
        }
        if ( $sent['ok'] ) {
            Accounts::accepted( (int) $config['account'] );
            return $sent;
        }
        $answer = json_decode( $sent['body'], true );
        $code   = (int) ( $answer['code'] ?? 0 );
        if ( 401 === $sent['status'] && Discord::NEVER_ONLINE !== $code ) {
            Accounts::refused( (int) $config['account'], $this->sealed );
        } elseif ( 401 !== $sent['status'] && $sent['status'] < 500 ) {
            // Any other refusal means Discord took the token.
            Accounts::accepted( (int) $config['account'] );
        }
        $message                = Discord::error_message( $sent['status'], $code, (string) ( $answer['message'] ?? '' ) );
        $sent['message']        = $message;
        $sent['detail']['line'] = $message;
        return $sent;
    }

    protected function url_placeholder(): string {
        return 'https://discord.com/api/webhooks/…';
    }

    protected function url_help(): string {
        return __( 'Find it in Discord › Channel settings › Integrations › Webhooks › New webhook. Stored encrypted.', 'yaymatik-automation-for-woocommerce' );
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
