<?php
namespace YayMatik\Pro\Workflow\Actions;

use YayMatik\Pro\Workflow\Apps\Telegram;
use YayMatik\Utils\SecretBox;
use YayMatik\Workflow\Core\Data\Values;
use YayMatik\Workflow\Core\Steps\Field;
use YayMatik\Workflow\Core\Steps\Trigger;
use YayMatik\Workflow\Core\Storage\AccountStore;

defined( 'ABSPATH' ) || exit;

/** A Telegram bot's message to a chat or group it has seen. */
class SendTelegramMessage extends SendChatMessage {

    public const ID = 'send_telegram_message';

    // Telegram refuses a longer message.
    private const MAX = 4096;

    /** @var string The sealed token of the last request built, so a refusal empties only that token. */
    private $sealed = '';

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return __( 'Send Telegram message', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'Your bot posts to a chat or group.', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'send';
    }

    public function fields(): array {
        $message = parent::fields()[1];
        return [
            Field::account( __( 'Account', 'yaymatik-automation-for-woocommerce' ), Telegram::ID )
                /* translators: {{ step }}: step name; keep {{ … }} as it is. */
                ->required( __( '{{ step }} needs a Telegram account.', 'yaymatik-automation-for-woocommerce' ) ),
            Field::select( 'chat', __( 'Chat', 'yaymatik-automation-for-woocommerce' ), [] )
                ->remote( 'chats' )
                ->help( __( 'Not listed? Send any message to your bot, or add it to a group and say hi, then Refresh.', 'yaymatik-automation-for-woocommerce' ) )
                /* translators: {{ step }}: step name; keep {{ … }} as it is. */
                ->required( __( '{{ step }} needs a chat.', 'yaymatik-automation-for-woocommerce' ) ),
            $message,
        ];
    }

    /**
     * @param array $config
     */
    public function validate( array $config ) {
        return $this->field_error( $config ) ?? true;
    }

    /**
     * `sendMessage` as plain text; the token is in the address, hidden in run history.
     *
     * @param Values       $values
     * @param Trigger|null $trigger
     * @param array        $config
     * @return array|string
     */
    public function request( Values $values, ?Trigger $trigger, array $config ) {
        // Checked by the field: the account exists.
        $account      = (array) AccountStore::find( (int) $config['account'] );
        $this->sealed = (string) ( $account['secret'] ?? '' );
        $token        = SecretBox::open( $this->sealed );
        if ( null === $token ) {
            /* translators: %s: account name, e.g. "Store alerts bot" */
            return sprintf( __( 'The bot token of “%s” can’t be used. Re-enter it in Integrations › Telegram.', 'yaymatik-automation-for-woocommerce' ), (string) ( $account['label'] ?? '' ) );
        }
        $message = $this->message( $values, $config );
        if ( '' === trim( $message ) ) {
            return __( 'The message is empty once its variables are filled in.', 'yaymatik-automation-for-woocommerce' );
        }
        $body = [ 'chat_id' => (string) ( $config['chat']['value'] ?? '' ) ] + $this->payload( $message );
        return [
            'POST',
            Telegram::API . $token . '/sendMessage',
            [ 'Content-Type' => 'application/json' ],
            (string) wp_json_encode( $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
            [],
            true,
        ];
    }

    /**
     * Telegram's refusal (`ok` false, with or without an error status) in plain words. A refused token asks for it again in Integrations.
     *
     * @param array $sent
     * @param array $config
     */
    public function answered( array $sent, array $config ): array {
        $answer = json_decode( $sent['body'], true );
        if ( ! is_array( $answer ) || ! empty( $answer['ok'] ) ) {
            return $sent;
        }
        $code = (int) ( $answer['error_code'] ?? $sent['status'] );
        if ( in_array( $code, Telegram::TOKEN_ERRORS, true ) ) {
            $row = AccountStore::find( (int) $config['account'] );
            // A token saved since the request was sent stays.
            if ( $row && $row['secret'] === $this->sealed ) {
                // An empty secret is the account's "Re-enter the key" state.
                AccountStore::update( $row['id'], $row['label'], $row['meta'], '' );
            }
        }
        $message                = Telegram::error_message( $code, (string) ( $answer['description'] ?? '' ) );
        $sent['ok']             = false;
        $sent['retry']          = 429 === $code || $code >= 500;
        $sent['message']        = $message;
        $sent['detail']['line'] = $message;
        return $sent;
    }

    protected function url_placeholder(): string {
        return '';
    }

    protected function url_help(): string {
        return '';
    }

    /**
     * @param string $message
     */
    protected function payload( string $message ): array {
        return [ 'text' => mb_substr( $message, 0, self::MAX ) ];
    }

    /**
     * Sent without a parse mode: a variable's text shows as typed, never as formatting or a hidden link.
     *
     * @param string $text
     */
    protected function escape( string $text ): string {
        return $text;
    }
}
