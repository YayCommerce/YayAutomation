<?php
namespace YayMatik\Pro\Workflow\Actions;

use YayMatik\Pro\Workflow\Apps\Slack;
use YayMatik\Pro\Workflow\Core\Http\OutgoingRequest;
use YayMatik\Utils\SecretBox;
use YayMatik\Workflow\Core\Data\Scope;
use YayMatik\Workflow\Core\Data\Values;
use YayMatik\Workflow\Core\Steps\Field;
use YayMatik\Workflow\Core\Steps\StepResult;
use YayMatik\Workflow\Core\Steps\Trigger;
use YayMatik\Workflow\Core\Storage\AccountStore;
use YayMatik\Workflow\Core\Storage\SlackThreadStore;
use YayMatik\Workflow\DataItems\OrderData;

defined( 'ABSPATH' ) || exit;

/** Posts to Slack with a Slack account (a channel or a person, optionally in a thread per order), or to one channel by its webhook URL. */
class SendSlackMessage extends SendChatMessage {

    public const ID = 'send_slack_message';

    public const POST_ACCOUNT = 'account';
    public const POST_URL     = 'url';

    /** @var string The sealed token of the last request built, so a refusal empties only that token. */
    private $sealed = '';

    public function id(): string {
        return self::ID;
    }

    public function label(): string {
        return __( 'Send Slack message', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'Post to a channel or message a person.', 'yaymatik-automation-for-woocommerce' );
    }

    public function icon(): string {
        return 'hash';
    }

    public function fields(): array {
        list( $url, $message ) = parent::fields();
        return [
            Field::select(
                'post_with',
                __( 'Post with', 'yaymatik-automation-for-woocommerce' ),
                [
                    self::POST_ACCOUNT => __( 'A Slack account', 'yaymatik-automation-for-woocommerce' ),
                    self::POST_URL     => __( 'A webhook URL', 'yaymatik-automation-for-woocommerce' ),
                ]
            )
                ->default( self::POST_ACCOUNT )
                ->help( __( 'A webhook URL posts to its one channel. For a channel picker or direct messages, add your Slack app as an account.', 'yaymatik-automation-for-woocommerce' ) ),
            Field::account( __( 'Account', 'yaymatik-automation-for-woocommerce' ), Slack::ID )
                /* translators: {{ step }}: step name; keep {{ … }} as it is. */
                ->required( __( '{{ step }} needs a Slack account.', 'yaymatik-automation-for-woocommerce' ) )
                ->show_if( 'post_with', self::POST_ACCOUNT ),
            $url->show_if( 'post_with', self::POST_URL ),
            Field::select(
                'send_to',
                __( 'Send to', 'yaymatik-automation-for-woocommerce' ),
                [
                    'channel' => __( 'A channel', 'yaymatik-automation-for-woocommerce' ),
                    'person'  => __( 'A person (direct message)', 'yaymatik-automation-for-woocommerce' ),
                ]
            )
                ->default( 'channel' )
                ->show_if( 'post_with', self::POST_ACCOUNT ),
            Field::select( 'channel', __( 'Channel', 'yaymatik-automation-for-woocommerce' ), [] )
                ->remote( 'channels' )
                ->help( __( 'Can’t see a private channel? Invite the app there with /invite @YayMatik, then Refresh.', 'yaymatik-automation-for-woocommerce' ) )
                /* translators: {{ step }}: step name; keep {{ … }} as it is. */
                ->required( __( '{{ step }} needs a channel.', 'yaymatik-automation-for-woocommerce' ) )
                ->show_if( 'send_to', 'channel' ),
            Field::select( 'person', __( 'Person', 'yaymatik-automation-for-woocommerce' ), [] )
                ->remote( 'people' )
                /* translators: {{ step }}: step name; keep {{ … }} as it is. */
                ->required( __( '{{ step }} needs a person.', 'yaymatik-automation-for-woocommerce' ) )
                ->show_if( 'send_to', 'person' ),
            $message,
            Field::toggle( 'thread', __( 'Reply in a thread', 'yaymatik-automation-for-woocommerce' ) )
                ->help( __( 'Groups messages about the same order under its first message.', 'yaymatik-automation-for-woocommerce' ) )
                ->show_if( 'post_with', self::POST_ACCOUNT ),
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
     * @param Values       $values
     * @param Trigger|null $trigger
     * @param array        $config
     * @return array|string
     */
    public function request( Values $values, ?Trigger $trigger, array $config ) {
        return self::POST_URL === $config['post_with'] ? parent::request( $values, $trigger, $config ) : $this->api_request( $values, $config, null );
    }

    /**
     * With an account, the first message about an order is remembered and later ones reply under it.
     *
     * @param Scope $scope
     * @param array $config
     */
    public function run( Scope $scope, array $config ): StepResult {
        if ( self::POST_URL === $config['post_with'] ) {
            return parent::run( $scope, $config );
        }
        $order    = $config['thread'] ? $scope->entity( OrderData::ID ) : null;
        $order_id = $order ? (int) $order->get_id() : 0;
        $account  = (int) $config['account'];
        $target   = self::target( $config );
        $thread   = $order_id ? SlackThreadStore::find( $account, $target, $order_id ) : null;
        $request  = $this->api_request( $scope, $config, $thread );
        if ( is_string( $request ) ) {
            return StepResult::failed( $request );
        }
        $sent = $this->answered( OutgoingRequest::send( ...$request ), $config );
        if ( ! $sent['ok'] && $thread && in_array( self::error_code( $sent ), Slack::THREAD_ERRORS, true ) ) {
            SlackThreadStore::delete( $account, $target, $order_id );
            $thread  = null;
            $request = $this->api_request( $scope, $config, null );
            if ( is_string( $request ) ) {
                return StepResult::failed( $request );
            }
            $sent = $this->answered( OutgoingRequest::send( ...$request ), $config );
        }
        if ( ! $sent['ok'] ) {
            return StepResult::failed( $sent['message'], $sent['retry'] )->with_detail( $sent['detail'] );
        }
        $answer = json_decode( $sent['body'], true );
        if ( $order_id && ! $thread && ! empty( $answer['ts'] ) ) {
            SlackThreadStore::insert( $account, $target, $order_id, (string) ( $answer['channel'] ?? $target ), (string) $answer['ts'] );
        }
        return StepResult::ok( [] )->with_detail( $sent['detail'] );
    }

    /**
     * Slack's Web API answers 200 with `ok` false when it refuses: that is a failure, in plain words. A refused token asks for it again in Integrations.
     *
     * @param array $sent
     * @param array $config
     */
    public function answered( array $sent, array $config ): array {
        if ( self::POST_URL === $config['post_with'] || ! $sent['ok'] ) {
            return $sent;
        }
        $answer = json_decode( $sent['body'], true );
        if ( ! empty( $answer['ok'] ) ) {
            return $sent;
        }
        $code = self::error_code( $sent );
        if ( in_array( $code, Slack::TOKEN_ERRORS, true ) ) {
            $row = AccountStore::find( (int) $config['account'] );
            // A token saved since the request was sent stays.
            if ( $row && $row['secret'] === $this->sealed ) {
                // An empty secret is the account's "Re-enter the key" state.
                AccountStore::update( $row['id'], $row['label'], $row['meta'], '' );
            }
        }
        $message                = Slack::error_message( $code );
        $sent['ok']             = false;
        $sent['retry']          = 'ratelimited' === $code;
        $sent['message']        = $message;
        $sent['detail']['line'] = $message;
        return $sent;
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

    /**
     * `chat.postMessage` with the account's bot token, under `$thread` when given.
     *
     * @param Values     $values
     * @param array      $config
     * @param array|null $thread `channel`, `ts`.
     * @return array|string
     */
    private function api_request( Values $values, array $config, ?array $thread ) {
        // Checked by the field: the account exists.
        $account      = (array) AccountStore::find( (int) $config['account'] );
        $this->sealed = (string) ( $account['secret'] ?? '' );
        $token        = SecretBox::open( $this->sealed );
        if ( null === $token ) {
            /* translators: %s: account name, e.g. "Acme workspace" */
            return sprintf( __( 'The bot token of “%s” can’t be used. Re-enter it in Integrations › Slack.', 'yaymatik-automation-for-woocommerce' ), (string) ( $account['label'] ?? '' ) );
        }
        $message = $this->message( $values, $config );
        if ( '' === trim( $message ) ) {
            return __( 'The message is empty once its variables are filled in.', 'yaymatik-automation-for-woocommerce' );
        }
        $body = [
            'channel' => $thread ? $thread['channel'] : self::target( $config ),
            'text'    => $message,
        ];
        if ( $thread ) {
            $body['thread_ts'] = $thread['ts'];
        }
        return [
            'POST',
            Slack::API . 'chat.postMessage',
            [
                'Authorization' => 'Bearer ' . $token,
                'Content-Type'  => 'application/json; charset=utf-8',
            ],
            (string) wp_json_encode( $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
            [],
        ];
    }

    /**
     * Slack's error code in a refused answer; '' when the body isn't Slack's JSON.
     *
     * @param array $sent
     */
    private static function error_code( array $sent ): string {
        $answer = json_decode( $sent['body'], true );
        return is_array( $answer ) && is_string( $answer['error'] ?? null ) ? $answer['error'] : '';
    }

    /**
     * The channel or person id the step posts to.
     *
     * @param array $config
     */
    private static function target( array $config ): string {
        return (string) ( $config[ 'person' === $config['send_to'] ? 'person' : 'channel' ]['value'] ?? '' );
    }
}
