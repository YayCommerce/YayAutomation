<?php
namespace YayMatik\Pro\Workflow\Actions;

use YayMatik\Pro\Workflow\Apps\Telegram;
use YayMatik\Utils\SecretBox;
use YayMatik\Workflow\Core\Apps\Accounts;
use YayMatik\Workflow\Core\Data\Values;
use YayMatik\Workflow\Core\Steps\Field;
use YayMatik\Workflow\Core\Steps\Trigger;
use YayMatik\Workflow\Core\Storage\AccountStore;

defined( 'ABSPATH' ) || exit;

/** A Telegram bot's message to a chat or group it has seen. */
class SendTelegramMessage extends SendChatMessage {

    public const ID = 'send_telegram_message';

    // Telegram refuses a longer message; it counts UTF-16 code units, so an emoji is two.
    private const MAX = 4096;

    /** @var string The sealed token of the last request built, so a refusal marks only that token. */
    private $sealed = '';

    /** @var string The same token, opened: kept out of any error text run history shows. */
    private $token = '';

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
            Field::account( __( 'Connection', 'yaymatik-automation-for-woocommerce' ), Telegram::ID )
                /* translators: {{ step }}: step name; keep {{ … }} as it is. */
                ->required( __( '{{ step }} needs a Telegram connection.', 'yaymatik-automation-for-woocommerce' ) ),
            Field::select( 'chat', __( 'Chat', 'yaymatik-automation-for-woocommerce' ), [] )
                ->remote( 'chats' )
                ->help( __( 'Not listed? Send your bot a message, or add it to a group and say hi, then click Refresh.', 'yaymatik-automation-for-woocommerce' ) )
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
        $this->token  = (string) $token;
        if ( null === $token ) {
            /* translators: %s: account name, e.g. "Store alerts bot" */
            return sprintf( __( 'Update the bot token of “%s” in Integrations › Telegram.', 'yaymatik-automation-for-woocommerce' ), (string) ( $account['label'] ?? '' ) );
        }
        $message = $this->message( $values, $config );
        if ( '' === trim( $message ) ) {
            return __( 'The message is empty once its variables are filled in. Add some fixed text.', 'yaymatik-automation-for-woocommerce' );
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
        if ( '' !== $this->token ) {
            // A transport error may quote the address, and the token is in it.
            $sent['message']        = str_replace( $this->token, '••••', $sent['message'] );
            $sent['detail']['line'] = str_replace( $this->token, '••••', $sent['detail']['line'] );
        }
        $answer = json_decode( $sent['body'], true );
        if ( ! is_array( $answer ) ) {
            return $sent;
        }
        if ( ! empty( $answer['ok'] ) ) {
            Accounts::accepted( (int) $config['account'] );
            return $sent;
        }
        $code = (int) ( $answer['error_code'] ?? $sent['status'] );
        if ( in_array( $code, Telegram::TOKEN_ERRORS, true ) ) {
            Accounts::refused( (int) $config['account'], $this->sealed );
        } elseif ( $code > 0 && $code < 500 ) {
            // Any other refusal means Telegram took the token.
            Accounts::accepted( (int) $config['account'] );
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
        $units = (string) mb_convert_encoding( $message, 'UTF-16LE', 'UTF-8' );
        if ( strlen( $units ) <= self::MAX * 2 ) {
            return [ 'text' => $message ];
        }
        $units = substr( $units, 0, self::MAX * 2 );
        // A cut between the two halves of an emoji drops its first half too.
        if ( ord( $units[ self::MAX * 2 - 1 ] ) >= 0xD8 && ord( $units[ self::MAX * 2 - 1 ] ) <= 0xDB ) {
            $units = substr( $units, 0, -2 );
        }
        return [ 'text' => (string) mb_convert_encoding( $units, 'UTF-8', 'UTF-16LE' ) ];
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
